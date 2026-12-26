<?php

declare( strict_types=1 );

namespace Switchyard\Sync;

use Switchyard\Crm\Exception\CrmException;
use Switchyard\Crm\Exception\NotFoundException;
use Switchyard\Crm\ProviderRegistry;
use Switchyard\Logger\Logger;
use Switchyard\Settings;

/**
 * Reads and writes a user's CRM tags.
 *
 * Access control consults this on every request, so reads come from user meta
 * and never touch the network. The cache is refreshed on login, on webhook,
 * and whenever this site writes a tag.
 */
final class TagEngine {

	private ProviderRegistry $registry;
	private ContactResolver $resolver;
	private Settings $settings;
	private Logger $logger;
	public const META_TAGS = 'switchyard_tags';

	/**
	 * Tags the user earned here while they weren't linked to the contact those
	 * were written to, each with that contact. If they end up linked to another
	 * one, it is given the tags once, and from then on the CRM decides.
	 */
	public const META_KEPT = 'switchyard_tags_kept';

	private ?SegmentAdapter $adapter = null;

	public function __construct( ProviderRegistry $registry, ContactResolver $resolver, Settings $settings, Logger $logger ) {
		$this->registry = $registry;
		$this->resolver = $resolver;
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	public function adapter(): ?SegmentAdapter {
		if ( null !== $this->adapter ) {
			return $this->adapter;
		}

		$provider = $this->registry->active();

		if ( null === $provider ) {
			return null;
		}

		$this->adapter = new SegmentAdapter( $provider );

		return $this->adapter;
	}

	/**
	 * The user's tags, from cache.
	 *
	 * @return list<string>
	 */
	public function get_tags( int $user_id ): array {
		$tags = get_user_meta( $user_id, ContactResolver::meta_key( self::META_TAGS ), true );

		$tags = is_array( $tags ) ? array_values( array_map( 'strval', $tags ) ) : array();

		/** @var list<string> $tags */
		$tags = apply_filters( 'switchyard_user_tags', $tags, $user_id );

		return $tags;
	}

	/**
	 * @param list<string> $tags
	 */
	public function set_cache( int $user_id, array $tags ): void {
		$tags = array_values( array_unique( array_map( 'strval', $tags ) ) );

		update_user_meta( $user_id, ContactResolver::meta_key( self::META_TAGS ), $tags );

		$kept = $this->kept_tags( $user_id );
		$left = array_intersect_key( $kept, array_flip( $tags ) );

		if ( $left !== $kept ) {
			update_user_meta( $user_id, ContactResolver::meta_key( self::META_KEPT ), $left );
		}

		do_action( 'switchyard_tags_updated', $user_id, $tags );
	}

	/**
	 * @return array<array-key, string> Tag ID => the contact it was written to.
	 */
	private function kept_tags( int $user_id ): array {
		$kept = get_user_meta( $user_id, ContactResolver::meta_key( self::META_KEPT ), true );

		return is_array( $kept ) ? array_map( 'strval', $kept ) : array();
	}

	/**
	 * @param array<string> $tags Tag IDs.
	 */
	private function keep_unlinked( int $user_id, array $tags, string $contact_id ): void {
		if ( $this->resolver->cached_id( $user_id ) === $contact_id ) {
			return;
		}

		update_user_meta(
			$user_id,
			ContactResolver::meta_key( self::META_KEPT ),
			array_fill_keys( $tags, $contact_id ) + $this->kept_tags( $user_id )
		);
	}

	/**
	 * Gives the contact a user is linked to the tags they earned before that.
	 *
	 * @return list<string> The tags it is still waiting for, to try again later.
	 */
	private function hand_over_kept( int $user_id, string $contact_id ): array {
		$adapter = $this->adapter();
		$kept    = $this->kept_tags( $user_id );

		if ( null === $adapter || empty( $kept ) ) {
			return array();
		}

		$waiting = array_map( 'strval', array_keys( array_diff( $kept, array( $contact_id ) ) ) );

		if ( ! empty( $waiting ) && $this->is_staging( $waiting, $user_id ) ) {
			return $waiting;
		}

		try {
			// A tag that was deleted in the CRM since can't be given to anyone.
			$tags     = ! empty( $waiting ) ? array_values( array_intersect( $waiting, array_map( 'strval', array_keys( $adapter->available() ) ) ) ) : array();
			$readable = $adapter->can_read_membership();
			$new      = $readable && ! empty( $tags ) ? array_values( array_diff( $tags, $adapter->get( $contact_id ) ) ) : $tags;

			if ( $readable && ! empty( $new ) ) {
				/**
				 * Fires before a contact is given tags its user earned while they
				 * were written to another one.
				 *
				 * @param int          $user_id    User ID.
				 * @param string       $contact_id The contact that gets them.
				 * @param list<string> $new        The tags it doesn't hold yet.
				 */
				do_action( 'switchyard_moving_kept_tags', $user_id, $contact_id, $new );
			}

			$adapter->apply( $contact_id, $new );

			if ( $readable && ! empty( $new ) && ! empty( array_diff( $new, $adapter->get( $contact_id ) ) ) ) {
				return $waiting;
			}
		} catch ( CrmException $e ) {
			$this->logger->warning(
				'Could not give the contact the tags this user already had, so this will be tried again.',
				array(
					'error'   => $e->getMessage(),
					'tags'    => $waiting,
					'user_id' => $user_id,
				)
			);

			return $waiting;
		}

		delete_user_meta( $user_id, ContactResolver::meta_key( self::META_KEPT ) );

		return array();
	}

	public function has_tag( int $user_id, string $tag ): bool {
		$tags = $this->get_tags( $user_id );

		if ( in_array( $tag, $tags, true ) ) {
			return true;
		}

		// Callers frequently pass a label where an ID is stored.
		$adapter = $this->adapter();

		if ( null === $adapter ) {
			return false;
		}

		$resolved = $adapter->resolve( array( $tag ) );

		return ! empty( $resolved ) && ! empty( array_intersect( $resolved, $tags ) );
	}

	/**
	 * @param list<string> $required
	 */
	public function has_any_tag( int $user_id, array $required ): bool {
		if ( empty( $required ) ) {
			return true;
		}

		$tags = $this->get_tags( $user_id );

		return ! empty( array_intersect( array_map( 'strval', $required ), $tags ) );
	}

	/**
	 * @param list<string> $required
	 */
	public function has_all_tags( int $user_id, array $required ): bool {
		if ( empty( $required ) ) {
			return true;
		}

		$tags = $this->get_tags( $user_id );

		return empty( array_diff( array_map( 'strval', $required ), $tags ) );
	}

	/**
	 * Pulls the authoritative tag set from the CRM.
	 *
	 * @return list<string>
	 */
	public function load_tags( int $user_id ): array {
		$adapter = $this->adapter();

		if ( null === $adapter || ( ! $adapter->can_read_membership() && empty( $this->kept_tags( $user_id ) ) ) ) {
			return $this->get_tags( $user_id );
		}

		$contact_id = $this->resolver->resolve( $user_id );

		if ( null === $contact_id ) {
			return $this->get_tags( $user_id );
		}

		$waiting = $this->hand_over_kept( $user_id, $contact_id );

		if ( ! $adapter->can_read_membership() ) {
			return $this->get_tags( $user_id );
		}

		try {
			$tags = array_values( array_unique( array_merge( $adapter->get( $contact_id ), $waiting ) ) );
		} catch ( CrmException $e ) {
			$this->logger->warning(
				'Could not read tags from the CRM.',
				array(
					'error'   => $e->getMessage(),
					'user_id' => $user_id,
				)
			);

			return $this->get_tags( $user_id );
		}

		$this->set_cache( $user_id, $tags );

		return $tags;
	}

	/**
	 * @param list<string> $tags Identifiers or labels.
	 */
	public function apply_tags( int $user_id, array $tags ): bool {
		return $this->write( $user_id, $tags, true );
	}

	/**
	 * @param list<string> $tags Identifiers or labels.
	 */
	public function remove_tags( int $user_id, array $tags ): bool {
		return $this->write( $user_id, $tags, false );
	}

	/**
	 * @param list<string> $tags
	 */
	private function write( int $user_id, array $tags, bool $applying ): bool {
		if ( empty( $tags ) ) {
			return true;
		}

		$adapter = $this->adapter();

		if ( null === $adapter || ! $adapter->supported() ) {
			return false;
		}

		if ( $this->is_staging( $tags, $user_id ) ) {
			return false;
		}

		$resolved = $adapter->resolve( $tags, $applying );

		if ( empty( $resolved ) ) {
			$this->logger->notice(
				'None of these tags exist in the CRM, so nothing was written.',
				array(
					'tags'    => $tags,
					'user_id' => $user_id,
				)
			);

			return false;
		}

		$current = $this->get_tags( $user_id );

		// Skip the API call when the cache already agrees. This is the single
		// biggest saving on sites that re-run the same automation on every
		// order status change.
		$delta = $applying
			? array_diff( $resolved, $current )
			: array_intersect( $resolved, $current );

		if ( empty( $delta ) ) {
			return true;
		}

		$contact_id = $this->resolver->writable_contact( $user_id );

		if ( null === $contact_id ) {
			return false;
		}

		try {
			if ( $applying ) {
				$adapter->apply( $contact_id, array_values( $delta ) );
			} else {
				$adapter->remove( $contact_id, array_values( $delta ) );
			}
		} catch ( CrmException $e ) {
			$this->logger->error(
				$applying ? 'Could not apply tags.' : 'Could not remove tags.',
				array(
					'error'   => $e->getMessage(),
					'tags'    => $delta,
					'user_id' => $user_id,
				)
			);

			return false;
		}

		$this->set_cache(
			$user_id,
			$applying
				? array_merge( $current, array_values( $delta ) )
				: array_values( array_diff( $current, $delta ) )
		);

		if ( $applying ) {
			$this->keep_unlinked( $user_id, $delta, $contact_id );
		}

		return true;
	}

	/**
	 * Applies tags to a contact and reports which ones were new, so undoing it
	 * later takes back no more than it gave.
	 *
	 * The two lists differ when the user isn't linked to the contact, or the CRM
	 * can't say what it holds: the contact may already hold a tag that is new to
	 * the user.
	 *
	 * @param list<string> $tags    Identifiers or labels.
	 * @param int          $user_id The user the tags are for, 0 for a guest.
	 * @param list<string>|null $known Tag IDs the contact is known to hold besides the user's own, or null
	 *                                 when that isn't known. Only used when the CRM can't say.
	 * @return array{contact: list<string>, user: list<string>}|null Null when nothing was written.
	 */
	public function apply_to_contact( string $contact_id, array $tags, int $user_id = 0, ?array $known = null ): ?array {
		$adapter = $this->adapter();

		if ( null === $adapter || ! $adapter->supported() || $this->is_staging( $tags, $user_id ) ) {
			return null;
		}

		$resolved = $adapter->resolve( $tags, true );

		if ( empty( $resolved ) ) {
			return null;
		}

		$cached   = $user_id > 0 ? $this->get_tags( $user_id ) : array();
		$linked   = $user_id > 0 && $this->resolver->cached_id( $user_id ) === $contact_id;
		$readable = $adapter->can_read_membership();
		$waiting  = $linked ? $this->hand_over_kept( $user_id, $contact_id ) : array();

		try {
			$there = $adapter->get( $contact_id );

			if ( $readable ) {
				$held = array_merge( $there, $waiting );
			} else {
				// With no way to tell what the contact holds, claim nothing.
				$held = null !== $known ? array_merge( $known, $cached ) : $resolved;
			}

			$new = array_values( array_diff( $resolved, $held ) );

			$adapter->apply( $contact_id, array_values( array_diff( $resolved, $there ) ) );
		} catch ( CrmException $e ) {
			$this->logger->error(
				'Could not apply tags.',
				array(
					'error'   => $e->getMessage(),
					'tags'    => $resolved,
					'user_id' => $user_id,
				)
			);

			return null;
		}

		if ( $user_id > 0 ) {
			$this->set_cache( $user_id, array_merge( $linked && $readable ? $held : $cached, $resolved ) );
			$this->keep_unlinked( $user_id, $resolved, $contact_id );
		}

		return array(
			'contact' => $new,
			'user'    => $linked && $readable ? $new : ( $user_id > 0 ? array_values( array_diff( $resolved, $cached ) ) : array() ),
		);
	}

	/**
	 * Reverses what apply_to_contact() did to the contact.
	 *
	 * @param list<string> $tags    Tag IDs.
	 * @param int          $user_id The user they were given for, 0 for a guest.
	 * @return bool|null False when they couldn't be removed, null when the CRM no longer has the contact.
	 */
	public function remove_from_contact( string $contact_id, array $tags, int $user_id = 0 ): ?bool {
		$adapter = $this->adapter();

		if ( null === $adapter || $this->is_staging( $tags, 0 ) ) {
			return false;
		}

		$missing = false;

		try {
			$adapter->remove( $contact_id, $tags );
		} catch ( CrmException $e ) {
			$missing = $e instanceof NotFoundException && $this->is_gone( $contact_id );

			if ( ! $missing ) {
				$this->logger->error(
					'Could not remove tags.',
					array(
						'error'      => $e->getMessage(),
						'tags'       => $tags,
						'contact_id' => $contact_id,
					)
				);

				return false;
			}
		}

		// If the user still has a tag through another order, this contact is no
		// longer where it was written, and will need it again if they are linked.
		$kept = $user_id > 0 ? $this->kept_tags( $user_id ) : array();
		$gone = array_intersect_key( array_intersect( $kept, array( $contact_id ) ), array_flip( $tags ) );

		if ( ! empty( $gone ) ) {
			update_user_meta( $user_id, ContactResolver::meta_key( self::META_KEPT ), array_fill_keys( array_keys( $gone ), '' ) + $kept );
		}

		// The cache mirrors a linked user's contact when the CRM can be read.
		// Otherwise it is the only record of what the user was given.
		$linked = $adapter->can_read_membership() ? $this->resolver->user_for_contact( $contact_id ) : null;

		if ( null !== $linked ) {
			$this->drop_from_cache( $linked, $tags );
		}

		return $missing ? null : true;
	}

	/**
	 * Tells a missing contact from a missing tag, which some CRMs answer with a
	 * 404 as well.
	 */
	private function is_gone( string $contact_id ): bool {
		$provider = $this->registry->active();

		if ( null === $provider ) {
			return false;
		}

		try {
			$provider->load_contact( $contact_id );
		} catch ( NotFoundException $exception ) {
			return true;
		} catch ( CrmException $exception ) {
			return false;
		}

		return false;
	}

	/**
	 * Reverses what apply_to_contact() did to the user.
	 *
	 * @param list<string> $tags Tag IDs.
	 */
	public function remove_from_user( int $user_id, array $tags ): bool {
		$adapter = $this->adapter();

		if ( null === $adapter || $this->is_staging( $tags, $user_id ) ) {
			return false;
		}

		// The contact they are linked to now may hold some of these tags itself.
		if ( $this->drop_from_cache( $user_id, $tags ) && null !== $this->resolver->cached_id( $user_id ) ) {
			$this->load_tags( $user_id );
		}

		return true;
	}

	/**
	 * @param list<string> $tags Tag IDs.
	 * @return bool Whether the user had any of them.
	 */
	private function drop_from_cache( int $user_id, array $tags ): bool {
		$cached = $this->get_tags( $user_id );
		$left   = array_values( array_diff( $cached, $tags ) );

		if ( $left === $cached ) {
			return false;
		}

		$this->set_cache( $user_id, $left );

		return true;
	}

	/**
	 * @param list<string> $tags
	 */
	private function is_staging( array $tags, int $user_id ): bool {
		if ( ! $this->settings->is_staging() ) {
			return false;
		}

		$this->logger->info(
			'Staging mode is on, so this tag change was not sent to the CRM.',
			array(
				'tags'    => $tags,
				'user_id' => $user_id,
			)
		);

		return true;
	}

	/**
	 * Labels for the tag IDs a user holds, for display in the admin.
	 *
	 * @param list<string> $tag_ids
	 * @return array<string, string>
	 */
	public function labels( array $tag_ids ): array {
		$adapter = $this->adapter();

		if ( null === $adapter ) {
			return array();
		}

		try {
			$available = $adapter->available();
		} catch ( CrmException $exception ) {
			return array();
		}

		$labels = array();

		foreach ( $tag_ids as $id ) {
			$labels[ (string) $id ] = $available[ (string) $id ] ?? (string) $id;
		}

		return $labels;
	}
}
