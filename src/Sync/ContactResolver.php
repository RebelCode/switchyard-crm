<?php

declare( strict_types=1 );

namespace Switchyard\Sync;

use Switchyard\Crm\Contracts\ChangesContactIds;
use Switchyard\Crm\Contracts\UpdatesByAddress;
use Switchyard\Crm\Exception\ApiException;
use Switchyard\Crm\Exception\CrmException;
use Switchyard\Crm\ProviderRegistry;
use Switchyard\Logger\Logger;
use WP_User;

/**
 * Maps a WordPress user to a CRM contact and remembers the answer.
 *
 * The cached ID is the difference between one API call per pageview and none,
 * so it is written on every successful lookup and cleared whenever the user's
 * email changes.
 */
final class ContactResolver {

	private ProviderRegistry $registry;
	private Logger $logger;
	public const META_CONTACT_ID = 'switchyard_contact_id';

	/** A contact the sync created for a user whose email isn't confirmed, with a hash of the address it was created for. */
	public const META_PROVISIONAL = 'switchyard_contact_id_provisional';

	/** The contact the sync created for a user and when, for an order that is synced in a later request. */
	public const META_CREATED = 'switchyard_contact_id_created';

	/**
	 * A hash of the address the user has shown to be theirs, which holds on every
	 * site of a network. An administrator's word only holds on their own site, so
	 * it is stored under that site's key.
	 */
	public const META_CONFIRMED_EMAIL = 'switchyard_confirmed_email';

	/** @var array<string, bool> Addresses the CRM has just said it holds no contact for. */
	private array $absent = array();

	/** @var array<string, bool> Contacts created during this request. */
	private array $created = array();

	public function __construct( ProviderRegistry $registry, Logger $logger ) {
		$this->registry = $registry;
		$this->logger   = $logger;
	}

	/**
	 * User meta is shared by every site on a network, but contact IDs and tags
	 * belong to the CRM account of one site, so on multisite the key carries
	 * the blog ID.
	 */
	public static function meta_key( string $base ): string {
		return is_multisite() ? $base . '_' . get_current_blog_id() : $base;
	}

	public function cached_id( int $user_id ): ?string {
		$id = get_user_meta( $user_id, self::meta_key( self::META_CONTACT_ID ), true );

		return is_string( $id ) && '' !== $id ? $id : null;
	}

	public function store_id( int $user_id, string $contact_id ): void {
		delete_user_meta( $user_id, self::meta_key( self::META_PROVISIONAL ) );
		update_user_meta( $user_id, self::meta_key( self::META_CONTACT_ID ), $contact_id );
	}

	/**
	 * Updates a contact. While an address waits to be confirmed, an order or a form
	 * can create another contact with it. Most CRMs then refuse the whole update, so
	 * the other fields go without it.
	 *
	 * @param array<string, mixed> $fields Keyed by CRM field identifier.
	 * @param array<string, mixed> $rest   The same fields without the address.
	 * @param string               $email  The address in the fields.
	 *
	 * @return string The ID the contact has now.
	 *
	 * @throws ApiException When the CRM refuses the update for another reason.
	 * @throws CrmException When the CRM can't answer.
	 */
	public function update( string $contact_id, array $fields, array $rest, string $email, ?int $user_id ): string {
		$provider = $this->registry->active();

		if ( null === $provider ) {
			return $contact_id;
		}

		// Someone else can have confirmed the address this user had before, which
		// links both to one contact. Each then writes to the contact with their own
		// address, and the link stays because their tags are on the shared one.
		if (
			$provider instanceof UpdatesByAddress
			&& $rest !== $fields
			&& null !== $user_id
			&& null !== $this->user_for_contact( $contact_id, $user_id )
			&& $provider->update_by_address( $fields )
		) {
			return $contact_id;
		}

		try {
			$provider->update_contact( $contact_id, $fields );
		} catch ( ApiException $e ) {
			if ( $rest === $fields || in_array( $this->lookup( $email ), array( null, $contact_id ), true ) ) {
				throw $e;
			}

			$this->logger->error(
				'Another contact in the CRM already has the email address of this user, so their own contact keeps its old one. Merge the two in the CRM.',
				array(
					'user_id'    => $user_id ?? 0,
					'contact_id' => $contact_id,
				)
			);

			if ( ! empty( $rest ) ) {
				$provider->update_contact( $contact_id, $rest );
			}
		}

		return $this->follow( $contact_id, $user_id );
	}

	/**
	 * An update gives a contact another ID in some CRMs. A user who is linked to it
	 * stays linked.
	 *
	 * @return string The ID the contact has now.
	 */
	private function follow( string $contact_id, ?int $user_id ): string {
		$provider = $this->registry->active();
		$moved_to = $provider instanceof ChangesContactIds ? $provider->moved_to( $contact_id ) : null;

		if ( null === $moved_to ) {
			return $contact_id;
		}

		if ( null !== $user_id && $this->cached_id( $user_id ) === $contact_id ) {
			$this->store_id( $user_id, $moved_to );
		}

		return $moved_to;
	}

	public function forget( int $user_id ): void {
		delete_user_meta( $user_id, self::meta_key( self::META_PROVISIONAL ) );
		delete_user_meta( $user_id, self::meta_key( self::META_CONTACT_ID ) );
	}

	/**
	 * The contact the sync created for this user, while they have yet to confirm
	 * the address it was created for. Tags the user earns are written to it, but
	 * nothing is read back from it: see resolve(), which turns it into a full
	 * link once the address is confirmed.
	 */
	public function provisional_id( int $user_id ): ?string {
		$link = get_user_meta( $user_id, self::meta_key( self::META_PROVISIONAL ), true );
		$user = get_userdata( $user_id );

		if ( ! is_array( $link ) || ! $user instanceof WP_User || ! hash_equals( $link['email'], self::email_hash( $user->user_email ) ) ) {
			return null;
		}

		return $link['id'];
	}

	public function store_provisional_id( int $user_id, string $contact_id, string $email ): void {
		update_user_meta(
			$user_id,
			self::meta_key( self::META_PROVISIONAL ),
			array(
				'id'    => $contact_id,
				'email' => self::email_hash( $email ),
			)
		);
	}

	/**
	 * Whether this user has shown that they own their current email address.
	 *
	 * An account is no proof on its own: many sites let visitors pick a password
	 * at sign-up. Only a hash is kept, and it stops matching when the address
	 * changes.
	 *
	 * @param string|null $email The address to ask about, when that has to be the one the user has now.
	 */
	public function email_confirmed( int $user_id, ?string $email = null ): bool {
		$user = get_userdata( $user_id );

		if ( ! $user instanceof WP_User || '' === $user->user_email ) {
			return false;
		}

		if ( null !== $email && ! hash_equals( self::email_hash( $user->user_email ), self::email_hash( $email ) ) ) {
			return false;
		}

		$confirmed = false;

		foreach ( array( self::META_CONFIRMED_EMAIL, self::meta_key( self::META_CONFIRMED_EMAIL ) ) as $key ) {
			$stored    = get_user_meta( $user_id, $key, true );
			$confirmed = $confirmed || ( is_string( $stored ) && hash_equals( self::email_hash( $user->user_email ), $stored ) );
		}

		/**
		 * Filters whether a user's email address counts as confirmed, for sites
		 * that verify addresses some other way.
		 *
		 * @param bool   $confirmed Whether the address is confirmed.
		 * @param int    $user_id   User ID.
		 * @param string $email     The user's current email address.
		 */
		return (bool) apply_filters( 'switchyard_user_email_confirmed', $confirmed, $user_id, $user->user_email );
	}

	/**
	 * @param string|null $email_hash The address that was reviewed, when someone other than the user vouches for it.
	 * @return bool False when the user has no address, or it is no longer the reviewed one.
	 */
	public function confirm_email( int $user_id, ?string $email_hash = null ): bool {
		$user = get_userdata( $user_id );

		if ( ! $user instanceof WP_User || '' === $user->user_email ) {
			return false;
		}

		$current = self::email_hash( $user->user_email );

		if ( null !== $email_hash && ! hash_equals( $current, $email_hash ) ) {
			return false;
		}

		$key = null === $email_hash ? self::META_CONFIRMED_EMAIL : self::meta_key( self::META_CONFIRMED_EMAIL );

		update_user_meta( $user_id, $key, $current );

		return true;
	}

	public static function email_hash( string $email ): string {
		return hash( 'sha256', strtolower( $email ) );
	}

	/**
	 * Returns the CRM contact ID for a user, looking it up if necessary.
	 *
	 * The lookup matches on email, so it only runs for a confirmed address. An
	 * existing link is kept either way.
	 */
	public function resolve( int $user_id, bool $refresh = false ): ?string {
		if ( ! $refresh ) {
			$cached = $this->cached_id( $user_id );

			if ( null !== $cached ) {
				return $cached;
			}
		}

		$user = get_userdata( $user_id );

		if ( ! $user instanceof WP_User || '' === $user->user_email ) {
			return null;
		}

		if ( ! $this->email_confirmed( $user_id ) ) {
			return $this->cached_id( $user_id );
		}

		$provisional = $this->provisional_id( $user_id );

		if ( null !== $provisional ) {
			$this->store_id( $user_id, $provisional );

			return $provisional;
		}

		return $this->resolve_by_email( $user->user_email, $user_id );
	}

	/**
	 * The contact this user's own tags are written to. While their email is
	 * unconfirmed it can be a contact they aren't linked to, so never read tags
	 * or fields from it on their behalf.
	 */
	public function writable_contact( int $user_id ): ?string {
		$contact_id = $this->resolve( $user_id );

		if ( null !== $contact_id || $this->email_confirmed( $user_id ) ) {
			return $contact_id;
		}

		$provisional = $this->provisional_id( $user_id );

		if ( null !== $provisional ) {
			return $provisional;
		}

		$user = get_userdata( $user_id );

		return $user instanceof WP_User && '' !== $user->user_email ? $this->resolve_by_email( $user->user_email ) : null;
	}

	/**
	 * Asks the CRM for the contact with this address.
	 *
	 * @throws CrmException When the CRM can't answer.
	 */
	public function lookup( string $email ): ?string {
		$provider = $this->registry->active();

		if ( null === $provider ) {
			return null;
		}

		unset( $this->absent[ $email ] );

		$contact_id = $provider->get_contact_id( $email );

		if ( null === $contact_id ) {
			$this->absent[ $email ] = true;
		}

		return $contact_id;
	}

	/**
	 * Call after adding a contact. It only counts as created when the CRM had
	 * said there was none, since adding one that exists returns the existing one.
	 */
	public function note_created( string $contact_id, string $email, int $user_id = 0 ): void {
		if ( isset( $this->absent[ $email ] ) ) {
			$this->created[ $contact_id ] = true;

			if ( $user_id > 0 ) {
				update_user_meta(
					$user_id,
					self::meta_key( self::META_CREATED ),
					array(
						'id'   => $contact_id,
						'time' => time(),
					)
				);
			}

			unset( $this->absent[ $email ] );
		}
	}

	/**
	 * Whether this contact was created during this request, or for this user in
	 * the last hour: an account made at checkout is synced before the order is.
	 * Only the first caller is told so.
	 */
	public function claim_created( string $contact_id, int $user_id = 0 ): bool {
		$created = isset( $this->created[ $contact_id ] );
		$key     = self::meta_key( self::META_CREATED );
		$note    = $user_id > 0 ? get_user_meta( $user_id, $key, true ) : null;

		if ( is_array( $note ) && $note['id'] === $contact_id ) {
			$created = $created || $note['time'] > time() - HOUR_IN_SECONDS;

			delete_user_meta( $user_id, $key );
		}

		unset( $this->created[ $contact_id ] );

		return $created;
	}

	/**
	 * @param int|null $user_id When given, a successful lookup is cached, as long as the user's email is confirmed.
	 */
	public function resolve_by_email( string $email, ?int $user_id = null ): ?string {
		$provider = $this->registry->active();

		if ( null === $provider ) {
			return null;
		}

		try {
			$contact_id = $this->lookup( $email );
		} catch ( CrmException $e ) {
			$this->logger->warning(
				'Could not look up a contact by email.',
				array(
					'error'   => $e->getMessage(),
					'user_id' => $user_id ?? 0,
				),
				$provider->get_slug()
			);

			return null;
		}

		if ( null !== $contact_id && null !== $user_id && $this->email_confirmed( $user_id ) ) {
			$this->store_id( $user_id, $contact_id );
		}

		return $contact_id;
	}

	/**
	 * Finds the WordPress user behind a CRM contact, by email.
	 */
	public function user_for_email( string $email ): ?int {
		$user = get_user_by( 'email', $email );

		return $user instanceof WP_User ? $user->ID : null;
	}

	/**
	 * Finds a user by their stored contact ID, for webhook payloads that
	 * identify the contact but carry a stale or missing email.
	 *
	 * @param int|null $other_than A user to leave out.
	 */
	public function user_for_contact( string $contact_id, ?int $other_than = null ): ?int {
		// A meta lookup, and deliberately so: this is for webhooks, orders and
		// pushes, not a per-request path.
		// phpcs:disable WordPress.DB.SlowDBQuery
		$users = get_users(
			array(
				'meta_key'   => self::meta_key( self::META_CONTACT_ID ),
				'meta_value' => $contact_id,
				'exclude'    => null !== $other_than ? array( $other_than ) : array(),
				'number'     => 1,
				'fields'     => 'ID',
			)
		);

		// phpcs:enable WordPress.DB.SlowDBQuery

		return empty( $users ) ? null : (int) $users[0];
	}
}
