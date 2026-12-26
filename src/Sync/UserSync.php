<?php

declare( strict_types=1 );

namespace Switchyard\Sync;

use Switchyard\Crm\Contracts\Provider;
use Switchyard\Crm\Exception\ApiException;
use Switchyard\Crm\Exception\CircuitOpenException;
use Switchyard\Crm\Exception\CrmException;
use Switchyard\Crm\Exception\RateLimitException;
use Switchyard\Crm\Exception\WithdrawnException;
use Switchyard\Crm\ProviderRegistry;
use Switchyard\Logger\Logger;
use Switchyard\Settings;
use WP_User;

/**
 * Keeps a WordPress user and their CRM contact in step.
 *
 * Every public entry point here is safe to call from a hook on a customer-
 * facing request: failures are logged and swallowed, never thrown upward,
 * because the caller is usually checkout or registration.
 */
final class UserSync {

	private ProviderRegistry $registry;
	private ContactResolver $resolver;
	private FieldMap $fields;
	private TagEngine $tags;
	private Queue $queue;
	private Settings $settings;
	private Logger $logger;
	public const HOOK_PUSH = 'switchyard_push_user';
	public const HOOK_PULL = 'switchyard_pull_user';

	public const HOOK_REGISTER = 'switchyard_register_user';

	public const HOOK_CONFIRM_EMAIL = 'switchyard_confirm_user_email';

	public const META_LAST_SYNC = 'switchyard_last_sync';

	/** @var array<int, bool> */
	private array $in_flight = array();

	private bool $erasing = false;

	public function __construct( ProviderRegistry $registry, ContactResolver $resolver, FieldMap $fields, TagEngine $tags, Queue $queue, Settings $settings, Logger $logger ) {
		$this->registry = $registry;
		$this->resolver = $resolver;
		$this->fields   = $fields;
		$this->tags     = $tags;
		$this->queue    = $queue;
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	public function register_hooks(): void {
		add_action( 'user_register', array( $this, 'on_register' ), 20 );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 20, 2 );
		add_action( 'wp_login', array( $this, 'on_login' ), 20, 2 );
		add_action( 'delete_user', array( $this, 'on_delete' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'hold_during_erasure' ), PHP_INT_MAX );

		// Both follow a link that was sent to the user's address.
		add_action( 'password_reset', array( $this, 'on_email_link_used' ) );
		add_action( 'wpmu_activate_user', array( $this, 'on_email_link_used' ) );

		// WooCommerce passes only the user ID, and fires this in the same request
		// that checked the proof against the account's current address.
		add_action( 'woocommerce_customer_email_verified', array( $this, 'on_email_link_used' ) );

		add_action(
			self::HOOK_PUSH,
			function ( int $user_id, array $overrides = array() ): void {
				$this->push( $user_id, $overrides );
			},
			10,
			2
		);
		add_action( self::HOOK_PULL, array( $this, 'pull' ) );
		add_action( self::HOOK_REGISTER, array( $this, 'register_user' ) );
		add_action(
			self::HOOK_CONFIRM_EMAIL,
			function ( int $user_id, string $email_hash = '' ): void {
				$this->confirm_email( $user_id, $email_hash );
			},
			10,
			2
		);
	}

	public function on_register( int $user_id ): void {
		if ( ! $this->settings->bool( 'sync_on_register' ) ) {
			return;
		}

		$this->queue->dispatch( self::HOOK_REGISTER, array( $user_id ) );
	}

	/**
	 * @param mixed $user User object or ID.
	 */
	public function on_email_link_used( $user ): void {
		$this->confirm_email( $user instanceof WP_User ? $user->ID : (int) $user );
	}

	/**
	 * Records that the user owns their email address, which lets them be linked
	 * to a contact that already had it.
	 *
	 * @param string|null $email_hash Only confirm this address, as hashed by ContactResolver::email_hash().
	 */
	public function confirm_email( int $user_id, ?string $email_hash = null ): bool {
		$known = $this->resolver->email_confirmed( $user_id );

		if ( ! $this->resolver->confirm_email( $user_id, $email_hash ) ) {
			$this->logger->notice(
				'This email was not confirmed, because it is missing or has changed since it was reviewed.',
				array( 'user_id' => $user_id )
			);

			return false;
		}

		if ( null === $this->resolver->cached_id( $user_id ) ) {
			$this->queue->dispatch( 'switchyard_refresh_user_tags', array( $user_id ) );
		} elseif ( ! $known ) {
			// push() has kept the address from their contact until now.
			$this->queue->dispatch( self::HOOK_PUSH, array( $user_id, array() ) );
		}

		/**
		 * Fires once a user has shown that they own their email address.
		 *
		 * @param int $user_id User ID.
		 */
		do_action( 'switchyard_email_confirmed', $user_id );

		return true;
	}

	/**
	 * Pushes a new user, then tags them, in one job so the tags always find the
	 * contact the push just created.
	 */
	public function register_user( int $user_id ): void {
		do_action( self::HOOK_PUSH, $user_id, array() );

		/** @var list<string> $register_tags */
		$register_tags = $this->settings->array( 'register_tags' );

		if ( ! empty( $register_tags ) ) {
			$this->tags->apply_tags( $user_id, $register_tags );
		}
	}

	/**
	 * Applies tags to a user whose contact may not exist yet, creating it
	 * first so the tags are not dropped.
	 *
	 * @param list<string> $tag_list
	 */
	public function apply_tags_creating_contact( int $user_id, array $tag_list ): void {
		if ( $this->tags->apply_tags( $user_id, $tag_list ) || null !== $this->resolver->cached_id( $user_id ) ) {
			return;
		}

		$this->push( $user_id );
		$this->tags->apply_tags( $user_id, $tag_list );
	}

	/**
	 * Erasing a person's data can update their profile, WooCommerce's eraser for
	 * one does. That must not send what is left of it to the CRM again.
	 *
	 * @param array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function hold_during_erasure( array $erasers ): array {
		foreach ( $erasers as $key => $eraser ) {
			$callback = $eraser['callback'] ?? null;

			if ( ! is_callable( $callback ) ) {
				continue;
			}

			$erasers[ $key ]['callback'] = function ( ...$args ) use ( $callback ) {
				$this->erasing = true;

				try {
					return $callback( ...$args );
				} finally {
					$this->erasing = false;
				}
			};
		}

		return $erasers;
	}

	/**
 * @param mixed $old_data
 */
	public function on_profile_update( int $user_id, $old_data = null ): void {
		if ( $this->erasing || ! $this->settings->bool( 'sync_on_profile_update' ) ) {
			return;
		}

		// The cached contact ID stays: it identifies the same CRM contact after
		// an email change. The new address is sent to it once it is confirmed.
		if ( $old_data instanceof WP_User ) {
			$user = get_userdata( $user_id );

			if ( $user instanceof WP_User && $user->user_email !== $old_data->user_email ) {
				$this->logger->info(
					$this->resolver->email_confirmed( $user_id )
						? 'Email changed, so the next push sends the new address to the same CRM contact.'
						: 'Email changed, so the new address is sent to the same CRM contact once it is confirmed.',
					array( 'user_id' => $user_id )
				);
			}
		}

		$this->queue->dispatch( self::HOOK_PUSH, array( $user_id, array() ) );
	}

	/**
 * @param mixed $user
 */
	public function on_login( string $user_login, $user = null ): void {
		if ( ! $user instanceof WP_User ) {
			$user = get_user_by( 'login', $user_login );
		}

		if ( ! $user instanceof WP_User ) {
			return;
		}

		// Tags drive access, so a login is the moment they most need to be
		// current: an entitlement revoked in the CRM should bite immediately.
		$this->queue->dispatch( 'switchyard_refresh_user_tags', array( $user->ID ) );
	}

	public function on_delete( int $user_id ): void {
		do_action( 'switchyard_user_deleted', $user_id, $this->resolver->cached_id( $user_id ) ?? $this->resolver->provisional_id( $user_id ) );
	}

	/**
	 * Pushes a user to the CRM, creating the contact when it does not exist.
	 *
	 * @param array<string, mixed> $overrides
	 */
	public function push( int $user_id, array $overrides = array() ): ?string {
		$provider = $this->registry->active();

		if ( null === $provider ) {
			return null;
		}

		if ( $this->settings->is_staging() ) {
			$this->logger->info( 'Staging mode is on, so this user was not synced.', array( 'user_id' => $user_id ) );

			return null;
		}

		// Guards against an integration hook firing during the write this
		// method performs, which would otherwise recurse.
		if ( isset( $this->in_flight[ $user_id ] ) ) {
			return null;
		}

		$user = get_userdata( $user_id );

		if ( ! $user instanceof WP_User || '' === $user->user_email ) {
			return null;
		}

		if ( ! apply_filters( 'switchyard_should_sync_user', true, $user_id ) ) {
			return null;
		}

		$this->in_flight[ $user_id ] = true;

		try {
			$payload    = $this->fields->to_crm( $user_id, $overrides );
			$contact_id = $this->resolver->resolve( $user_id );
			$confirmed  = $this->resolver->email_confirmed( $user_id, $user->user_email );
			$has_fields = ! empty( $payload );

			// Any other contact than a linked one was found by this address, or is
			// about to be created with it.
			$payload = $this->fields->limit_email( $payload, $user->user_email, $confirmed || null === $contact_id );

			if ( null === $contact_id && ! $confirmed ) {
				$contact_id = $this->resolver->provisional_id( $user_id );
			}

			if ( null === $contact_id && ! $confirmed ) {
				// Asks the CRM directly so a failed lookup ends the push. Carrying
				// on would create the contact, and most CRMs answer that with the
				// existing one.
				$contact_id = $this->resolver->lookup( $user->user_email );

				if ( null !== $contact_id ) {
					$this->logger->notice(
						'A contact with this email already exists, so the user is not linked to it until their email is confirmed.',
						array( 'user_id' => $user_id )
					);
				}
			}

			if ( null === $contact_id ) {
				$email_field = $this->fields->email_field( $provider );

				if ( null !== $email_field ) {
					$payload[ $email_field ] = $user->user_email;
				}

				if ( empty( $payload ) ) {
					return null;
				}

				$contact_id = $provider->add_contact( $payload );

				$this->resolver->note_created( $contact_id, $user->user_email );

				if ( $confirmed ) {
					$this->resolver->store_id( $user_id, $contact_id );
				} else {
					$this->resolver->store_provisional_id( $user_id, $contact_id, $user->user_email );
				}

				do_action( 'switchyard_contact_created', $user_id, $contact_id );
			} else {
				if ( empty( $payload ) ) {
					return $has_fields ? $contact_id : null;
				}

				$this->update( $provider, $user, $contact_id, $payload );

				$contact_id = $this->resolver->follow( $contact_id, $user_id );

				do_action( 'switchyard_contact_updated', $user_id, $contact_id );
			}

			update_user_meta( $user_id, ContactResolver::meta_key( self::META_LAST_SYNC ), time() );

			return $contact_id;
		} catch ( RateLimitException $e ) {
			// Retrying now would only deepen the limit, so hand it back to
			// the scheduler with the delay the CRM asked for.
			$delay = $e->retry_after() > 0 ? $e->retry_after() : MINUTE_IN_SECONDS;

			$this->queue->schedule( time() + $delay, self::HOOK_PUSH, array( $user_id, $overrides ) );

			$this->logger->notice(
				'Rate limited, so this sync was rescheduled.',
				array(
					'user_id' => $user_id,
					'delay'   => $delay,
				)
			);

			return null;
		} catch ( WithdrawnException $exception ) {
			// Stopped on purpose.
			return null;
		} catch ( CircuitOpenException $exception ) {
			// Already logged when the breaker tripped.
			return null;
		} catch ( CrmException $e ) {
			$this->logger->error(
				'Could not sync this user to the CRM.',
				array(
					'user_id' => $user_id,
					'error'   => $e->getMessage(),
				)
			);

			return null;
		} finally {
			unset( $this->in_flight[ $user_id ] );
		}
	}

	/**
	 * While an address waits to be confirmed, an order or a form can create another
	 * contact with it. Most CRMs then refuse the whole update, so the other fields
	 * go without it.
	 *
	 * @param array<string, mixed> $payload
	 * @throws ApiException When the CRM refuses the update for another reason.
	 */
	private function update( Provider $provider, WP_User $user, string $contact_id, array $payload ): void {
		try {
			$provider->update_contact( $contact_id, $payload );
		} catch ( ApiException $e ) {
			$rest = $this->fields->limit_email( $payload, $user->user_email, false );

			if ( $rest === $payload || in_array( $this->resolver->lookup( $user->user_email ), array( null, $contact_id ), true ) ) {
				throw $e;
			}

			$this->logger->error(
				'Another contact in the CRM already has the email address of this user, so their own contact keeps its old one. Merge the two in the CRM.',
				array(
					'user_id'    => $user->ID,
					'contact_id' => $contact_id,
				)
			);

			if ( ! empty( $rest ) ) {
				$provider->update_contact( $contact_id, $rest );
			}
		}
	}

	/**
	 * Pulls CRM values back onto the WordPress user.
	 */
	public function pull( int $user_id ): void {
		$provider = $this->registry->active();

		if ( null === $provider ) {
			return;
		}

		$contact_id = $this->resolver->resolve( $user_id );

		if ( null === $contact_id ) {
			return;
		}

		try {
			$data = $provider->load_contact( $contact_id );
		} catch ( CrmException $e ) {
			$this->logger->error(
				'Could not load this contact from the CRM.',
				array(
					'user_id' => $user_id,
					'error'   => $e->getMessage(),
				)
			);

			return;
		}

		$this->fields->to_wordpress( $user_id, $data );
		$this->tags->load_tags( $user_id );

		do_action( 'switchyard_user_pulled', $user_id, $contact_id );
	}

	/**
	 * Creates a WordPress user from a CRM contact.
	 */
	public function import_contact( string $contact_id, string $role = '' ): ?int {
		$provider = $this->registry->active();

		if ( null === $provider ) {
			return null;
		}

		try {
			$data = $provider->load_contact( $contact_id );
		} catch ( CrmException $e ) {
			$this->logger->error(
				'Could not import this contact.',
				array(
					'contact_id' => $contact_id,
					'error'      => $e->getMessage(),
				)
			);

			return null;
		}

		$email = $this->find_email( $data );

		if ( null === $email ) {
			return null;
		}

		$existing = get_user_by( 'email', $email );

		if ( $existing instanceof WP_User ) {
			if ( $this->resolver->cached_id( $existing->ID ) !== $contact_id && ! $this->resolver->email_confirmed( $existing->ID ) ) {
				$this->logger->notice(
					'This contact was not linked to the user with the same email, because that email is not confirmed.',
					array(
						'contact_id' => $contact_id,
						'user_id'    => $existing->ID,
					)
				);

				return null;
			}

			$this->resolver->store_id( $existing->ID, $contact_id );
			$this->fields->to_wordpress( $existing->ID, $data );
			$this->tags->load_tags( $existing->ID );

			return $existing->ID;
		}

		$user_id = wp_insert_user(
			array(
				'user_login' => $this->unique_login( $email ),
				'user_email' => $email,
				'user_pass'  => wp_generate_password( 24 ),
				'role'       => '' !== $role ? $role : get_option( 'default_role', 'subscriber' ),
			)
		);

		if ( is_wp_error( $user_id ) ) {
			$this->logger->error(
				'Could not create a user for this contact.',
				array(
					'contact_id' => $contact_id,
					'error'      => $user_id->get_error_message(),
				)
			);

			return null;
		}

		$this->resolver->store_id( $user_id, $contact_id );
		$this->fields->to_wordpress( $user_id, $data );
		$this->tags->load_tags( $user_id );

		do_action( 'switchyard_contact_imported', $user_id, $contact_id );

		return $user_id;
	}

	/**
	 * Reads the contact's own email, never another email-shaped value such as
	 * a "referrer email" custom field.
	 *
	 * @param array<string, mixed> $data
	 */
	private function find_email( array $data ): ?string {
		foreach ( FieldMap::EMAIL_FIELDS as $key ) {
			if ( isset( $data[ $key ] ) && is_string( $data[ $key ] ) && is_email( $data[ $key ] ) ) {
				return $data[ $key ];
			}
		}

		return null;
	}

	private function unique_login( string $email ): string {
		$base  = sanitize_user( (string) strstr( $email, '@', true ), true );
		$base  = '' !== $base ? $base : 'user';
		$login = $base;
		$n     = 1;

		while ( username_exists( $login ) ) {
			++$n;
			$login = $base . $n;
		}

		return $login;
	}
}
