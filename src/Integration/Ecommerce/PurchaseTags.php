<?php

declare( strict_types=1 );

namespace Switchyard\Integration\Ecommerce;

use Switchyard\Crm\Exception\CrmException;
use Switchyard\Logger\Logger;
use Switchyard\Sync\ContactResolver;
use Switchyard\Sync\TagEngine;
use WP_User;

/**
 * Gives and takes back purchase tags, for every store.
 *
 * Each order records which tags it gave, and which of them it answers for on
 * which contacts and users. A tag that was already there isn't the order's to
 * take back. When an order is refunded, the tags it answers for go to the other
 * paid orders that give them, and only the rest are removed.
 *
 * @phpstan-type Record array{tagged: bool, buyer: int, user: int, created: string, contact: string, address: string, order: list<string>, items: array<int, list<string>>, contacts: array<array-key, list<string>>, users: array<array-key, list<string>>}
 */
final class PurchaseTags {

	public const META_RECORD = '_switchyard_order_tags';

	/** The contact an order tagged, on its own so orders can be found by it. */
	public const META_CONTACT = '_switchyard_tagged_contact';

	private ContactResolver $resolver;
	private TagEngine $tags;
	private Logger $logger;

	/** @var array<string, OrderStore> */
	private array $stores = array();

	public function __construct( ContactResolver $resolver, TagEngine $tags, Logger $logger ) {
		$this->resolver = $resolver;
		$this->tags     = $tags;
		$this->logger   = $logger;
	}

	public function register_hooks(): void {
		add_action( 'switchyard_moving_kept_tags', array( $this, 'on_kept_tags_moving' ), 10, 3 );
	}

	public function add_store( OrderStore $store ): void {
		$this->stores[ $store->get_slug() ] = $store;
	}

	/**
	 * Notes the contact an order was synced to, in case it was created for it.
	 */
	public function synced( OrderStore $store, int $order_id, string $contact_id ): void {
		$purchase = $store->purchase( $order_id );

		if ( null !== $purchase && $this->resolver->claim_created( $contact_id, $purchase->user_id ) ) {
			// Another job can have tagged the order in the meantime.
			$purchase          = $store->purchase( $order_id ) ?? $purchase;
			$record            = $this->record( $purchase );
			$record['created'] = $contact_id;

			$this->save( $purchase, $record );
		}
	}

	/**
	 * Notes the user who made an order, 0 when that isn't known.
	 */
	public function made_by( OrderStore $store, int $order_id, int $user_id ): void {
		$purchase = $store->purchase( $order_id );

		if ( null !== $purchase ) {
			$record          = $this->record( $purchase );
			$record['buyer'] = $user_id;

			$this->save( $purchase, $record );
		}
	}

	/**
	 * Makes the user's orders answer for their tags on the contact those are being
	 * copied to, so a refund takes them back from there as well.
	 *
	 * @param list<string> $tags Tag IDs the contact doesn't hold yet.
	 */
	public function on_kept_tags_moving( int $user_id, string $contact_id, array $tags ): void {
		foreach ( $this->stores as $store ) {
			foreach ( $store->is_available() ? $store->purchase_ids( $user_id, array(), '' ) : array() as $id ) {
				$purchase = $store->purchase( $id );

				if ( null === $purchase ) {
					continue;
				}

				$record = $this->record( $purchase );
				$shared = array_intersect( $tags, $record['users'][ $user_id ] ?? array() );

				if ( ! empty( $shared ) ) {
					$record['contacts'] = $this->merge( $record['contacts'], $contact_id, $shared );

					$this->save( $purchase, $record );
				}
			}
		}
	}

	/**
	 * What the orders of a person say about them.
	 *
	 * @return list<array{store: string, id: int, contact: string, tags: list<string>}>
	 */
	public function personal_data( int $user_id, string $email, string $contact_id ): array {
		$data = array();

		foreach ( array_filter( $this->purchases_of( $user_id, $email, $contact_id ), array( $this, 'names_contact' ) ) as $purchase ) {
			$record = $this->record( $purchase );
			$data[] = array(
				'store'   => $purchase->store->get_slug(),
				'id'      => $purchase->id,
				'contact' => '' !== $record['contact'] ? $record['contact'] : $record['created'],
				'tags'    => array_values( array_unique( array_merge( $record['order'], ...array_values( $record['items'] ) ) ) ),
			);
		}

		return $data;
	}

	/**
	 * The jobs that can be queued for the orders of a person.
	 *
	 * @return list<array{0: list<string>, 1: list<int>}> Hooks, and the order IDs they take.
	 */
	public function jobs( int $user_id, string $email, string $contact_id ): array {
		$jobs = array();

		foreach ( $this->stores as $store ) {
			if ( $store->is_available() ) {
				$jobs[] = array( $store->order_jobs(), $store->purchase_ids( $user_id, array( $email ), $contact_id ) );
			}
		}

		return $jobs;
	}

	/**
	 * Forgets who the orders of a person tagged and with what, but not that they
	 * did, or the next status change would tag the person again. The same goes for
	 * a paid order whose job to tag them was withdrawn.
	 *
	 * @return array{found: bool, tagged: bool} Whether there was anything to forget, and tags a refund would have removed.
	 */
	public function erase_personal_data( int $user_id, string $email, string $contact_id ): array {
		$found  = false;
		$tagged = false;

		foreach ( $this->purchases_of( $user_id, $email, $contact_id ) as $purchase ) {
			if ( $this->names_contact( $purchase ) ) {
				$found  = true;
				$tagged = $tagged || ! empty( $this->given( $purchase ) );
			} elseif ( ! $purchase->paid || $purchase->legacy || $this->record( $purchase )['tagged'] ) {
				continue;
			}

			$purchase->store->save_purchase_meta(
				$purchase->id,
				array(
					self::META_RECORD  => array( 'tagged' => true ),
					self::META_CONTACT => '',
				)
			);
		}

		return array(
			'found'  => $found,
			'tagged' => $tagged,
		);
	}

	private function names_contact( Purchase $purchase ): bool {
		$record = $this->record( $purchase );

		return '' !== $record['contact'] . $record['created'];
	}

	/**
	 * @return list<Purchase>
	 */
	private function purchases_of( int $user_id, string $email, string $contact_id ): array {
		$purchases = array();

		foreach ( $this->stores as $store ) {
			foreach ( $store->is_available() ? $store->purchase_ids( $user_id, array( $email ), $contact_id ) : array() as $id ) {
				$purchase = $store->purchase( $id );

				if ( null !== $purchase ) {
					$purchases[] = $purchase;
				}
			}
		}

		return $purchases;
	}

	/**
	 * Brings the customer's tags in line with where the order stands now. It
	 * reads the order afresh, so running it twice or late is harmless.
	 *
	 * @param callable(): ?string $find_contact Returns the customer's contact, creating it when there is none.
	 */
	public function settle( OrderStore $store, int $order_id, callable $find_contact, bool $remove ): void {
		$purchase = $store->purchase( $order_id );

		if ( null === $purchase ) {
			return;
		}

		if ( $purchase->paid && ! $purchase->legacy && ! $this->record( $purchase )['tagged'] ) {
			$this->give( $purchase, $find_contact );
		}

		$purchase = $store->purchase( $order_id );

		if ( null !== $purchase && $remove ) {
			$this->take_back( $purchase );
		}
	}

	/**
	 * @param callable(): ?string $find_contact
	 */
	private function give( Purchase $purchase, callable $find_contact ): void {
		$tags   = $purchase->store->purchase_tags( $purchase->id );
		$record = $this->record( $purchase );
		$lines  = array(
			'order' => array(),
			'items' => array(),
		);

		if ( ! empty( $tags['all'] ) ) {
			$contact_id = $find_contact();

			// Finding the contact can have noted that it was created.
			$purchase = null !== $contact_id ? $purchase->store->purchase( $purchase->id ) : null;

			if ( null === $contact_id || null === $purchase ) {
				return;
			}

			$known = $this->record( $purchase )['created'] === $contact_id ? $this->tag_ids( $purchase->status_tags ) : null;
			$added = $this->tags->apply_to_contact( $contact_id, $tags['all'], $purchase->user_id, $known );

			// Left unmarked, so the next status change tries again.
			if ( null === $added ) {
				return;
			}

			$record            = $this->record( $purchase->store->purchase( $purchase->id ) ?? $purchase );
			$record['contact'] = $contact_id;
			$record['address'] = $this->address_hash( $purchase, $contact_id );
			$lines             = $this->by_line( $tags );
			$given             = $this->tag_ids( $tags['all'] );

			// A tag that is only there because of another paid order belongs to
			// both, so whichever is refunded last removes it.
			$record['contacts'] = $this->merge( $record['contacts'], $contact_id, $added['contact'] );

			foreach ( $this->others( $purchase, 'contacts', $contact_id ) as $other ) {
				$shared             = $this->record( $other )['contacts'][ $contact_id ] ?? array();
				$record['contacts'] = $this->merge( $record['contacts'], $contact_id, array_intersect( $given, $shared ) );
			}

			if ( $purchase->user_id > 0 ) {
				$record['users'] = $this->merge_user( $purchase, $record['users'], $given, $added['user'] );
			}
		}

		$record['tagged'] = true;
		$record['user']   = $purchase->user_id;
		$record['order']  = $lines['order'];
		$record['items']  = $lines['items'];

		$this->save( $purchase, $record );
	}

	/**
	 * Gives the user the tags of an order that was tagged as a guest's, now that
	 * it has turned out to be theirs.
	 */
	public function give_to_user( OrderStore $store, int $order_id ): void {
		$purchase = $store->purchase( $order_id );

		if ( null === $purchase || $purchase->user_id <= 0 ) {
			return;
		}

		$record = $this->record( $purchase );
		$given  = $this->tag_ids( $this->given( $purchase ) );

		if ( ! $record['tagged'] || '' === $record['contact'] || $record['user'] === $purchase->user_id || empty( $given ) ) {
			return;
		}

		$added = $this->tags->apply_to_contact( $record['contact'], $given, $purchase->user_id );

		if ( null === $added ) {
			return;
		}

		$record             = $this->record( $store->purchase( $order_id ) ?? $purchase );
		$record['user']     = $purchase->user_id;
		$record['contacts'] = $this->merge( $record['contacts'], $record['contact'], $added['contact'] );
		$record['users']    = $this->merge_user( $purchase, $record['users'], $given, $added['user'] );

		$this->save( $purchase, $record );
	}

	/**
	 * Makes an order answer for the tags that were new to its user, and for those
	 * they only had from their other orders.
	 *
	 * @param array<array-key, list<string>> $users
	 * @param list<string>                   $given Tag IDs the order gives.
	 * @param list<string>                   $added Those the user didn't have.
	 * @return array<array-key, list<string>>
	 */
	private function merge_user( Purchase $purchase, array $users, array $given, array $added ): array {
		$user  = (string) $purchase->user_id;
		$users = $this->merge( $users, $user, $added );

		foreach ( $this->others( $purchase, 'users', $user ) as $other ) {
			$shared = $this->record( $other )['users'][ $user ] ?? array();
			$users  = $this->merge( $users, $user, array_intersect( $given, $shared ) );
		}

		return $users;
	}

	/**
	 * Takes back the tags the order answers for but no longer gives, which is all
	 * of them once it is reversed.
	 */
	private function take_back( Purchase $purchase ): void {
		$record = $purchase->legacy ? $this->legacy_record( $purchase ) : $this->record( $purchase );

		if ( null === $record ) {
			return;
		}

		$left    = $this->given( $purchase );
		$settled = array();

		foreach ( array( 'contacts', 'users' ) as $kind ) {
			foreach ( $record[ $kind ] as $holder => $owned ) {
				$holder = (string) $holder;
				$lost   = array_values( array_diff( $owned, $left ) );

				if ( empty( $lost ) ) {
					continue;
				}

				$orphan  = $this->hand_over( $purchase, $kind, $holder, $lost );
				$removed = $this->remove( $purchase, $kind, $holder, $orphan );
				$gone    = $holder;
				$missing = array();

				// The contact was merged or deleted, so the tags can be on another one
				// now. That can be gone as well, when the user's link is out of date.
				for ( $tries = 0; null === $removed && $tries < 2; $tries++ ) {
					$missing[] = $gone;

					try {
						$current = $this->current_contact( $purchase, $gone, $record['address'] );
					} catch ( CrmException $exception ) {
						return;
					}

					$orphan  = null === $current ? $orphan : $this->hand_over( $purchase, $kind, $current, $orphan );
					$stray   = null === $current ? $orphan : $this->not_on( $current, $orphan, $record['contacts'][ $current ] ?? array() );
					$removed = null === $current ? true : $this->remove( $purchase, $kind, $current, $orphan );
					$gone    = (string) $current;

					if ( $removed && 'contacts' === $kind && ! empty( $stray ) ) {
						$this->report_left_behind( $purchase, $holder, $stray );
					}
				}

				// Left as it is, so the next status change tries again.
				if ( ! $removed ) {
					return;
				}

				foreach ( $missing as $gone ) {
					$this->relink( $purchase->user_id, $gone );
				}

				$settled[] = array( $kind, $holder, $lost );
			}
		}

		if ( empty( $settled ) && ! ( $purchase->reversed && $record['tagged'] ) ) {
			return;
		}

		// Taking tags from the user can have moved others along with them.
		if ( ! $purchase->legacy ) {
			$record = $this->record( $purchase->store->purchase( $purchase->id ) ?? $purchase );
		}

		foreach ( $settled as list( $kind, $holder, $lost ) ) {
			$record[ $kind ][ $holder ] = array_values( array_diff( $record[ $kind ][ $holder ] ?? array(), $lost ) );
		}

		$record['tagged'] = ! $purchase->reversed && $record['tagged'];

		$this->save( $purchase, $record );
	}

	/**
	 * The customer can have a new contact that isn't the one the old was merged into.
	 *
	 * @param list<string> $tags
	 * @param list<string> $own  Tags the order gave that contact itself.
	 * @return list<string> The tags it can't have from the old one, as far as the CRM can say.
	 */
	private function not_on( string $contact_id, array $tags, array $own ): array {
		$adapter = $this->tags->adapter();

		if ( empty( $tags ) || null === $adapter || ! $adapter->can_read_membership() ) {
			return array();
		}

		try {
			return array_values( array_diff( $tags, array_diff( $adapter->get( $contact_id ), $own ) ) );
		} catch ( CrmException $exception ) {
			return array();
		}
	}

	/**
	 * Merging can leave the tags on a contact with another address. There is no
	 * safe way to tell which, so that one is for the store owner.
	 *
	 * @param list<string> $tags
	 */
	private function report_left_behind( Purchase $purchase, string $contact_id, array $tags ): void {
		$this->logger->error(
			'An order was refunded or cancelled, but the contact it tagged is no longer in the CRM. If that contact was merged into another one, remove these tags from it by hand.',
			array(
				'store'      => $purchase->store->get_slug(),
				'order_id'   => $purchase->id,
				'contact_id' => $contact_id,
				'tags'       => $this->tags->labels( $tags ),
			)
		);
	}

	/**
	 * @param string       $kind   'contacts' or 'users'.
	 * @param string       $holder Contact or user ID.
	 * @param list<string> $tags
	 * @return bool|null False when it failed, null when the CRM no longer has the contact.
	 */
	private function remove( Purchase $purchase, string $kind, string $holder, array $tags ): ?bool {
		if ( empty( $tags ) ) {
			return true;
		}

		return 'contacts' === $kind
			? $this->tags->remove_from_contact( $holder, $tags, $purchase->user_id )
			: $this->tags->remove_from_user( (int) $holder, $tags );
	}

	/**
	 * The contact the customer has now that the one the order tagged is gone.
	 *
	 * An account can carry someone else's address, and so can an order. It is only
	 * looked up when the user has confirmed it, or when the order's own contact
	 * was found by it.
	 *
	 * @param string $hash What address_hash() returned when the order was tagged.
	 * @throws CrmException When the CRM can't answer.
	 */
	private function current_contact( Purchase $purchase, string $gone, string $hash ): ?string {
		$user_id = $purchase->user_id;
		$linked  = $user_id > 0 ? $this->resolver->cached_id( $user_id ) : null;

		if ( null !== $linked && $linked !== $gone ) {
			return $linked;
		}

		$own       = $user_id > 0 ? $this->email_of( $user_id ) : '';
		$confirmed = $user_id > 0 && $this->resolver->email_confirmed( $user_id );
		$current   = null;

		foreach ( array_unique( array_filter( array( $purchase->email, $own ) ) ) as $email ) {
			if ( null === $current && ( ContactResolver::email_hash( $email ) === $hash || ( $confirmed && $email === $own ) ) ) {
				$current = $this->resolver->lookup( $email );
			}
		}

		return $current;
	}

	/**
	 * Points the user at the contact that has their address now. Left as they
	 * are, they would keep the tags of the contact that is gone.
	 */
	private function relink( int $user_id, string $gone ): void {
		if ( $user_id > 0 && in_array( $gone, array( $this->resolver->cached_id( $user_id ), $this->resolver->provisional_id( $user_id ) ), true ) ) {
			$this->resolver->forget( $user_id );
			$this->resolver->resolve( $user_id );
		}
	}

	/**
	 * A hash of the address a contact was found by, empty when it was found some
	 * other way, like an old link of a user who hasn't confirmed their address.
	 */
	private function address_hash( Purchase $purchase, string $contact_id ): string {
		$user_id = $purchase->user_id;

		if ( $user_id > 0 && $this->resolver->cached_id( $user_id ) === $contact_id && ! $this->resolver->email_confirmed( $user_id ) ) {
			return '';
		}

		return ContactResolver::email_hash( $user_id > 0 ? $this->email_of( $user_id ) : $purchase->email );
	}

	/**
	 * Makes the other orders that give these tags answer for them.
	 *
	 * @param string       $kind   'contacts' or 'users'.
	 * @param string       $holder Contact or user ID.
	 * @param list<string> $tags
	 * @return list<string> The tags no other order gives.
	 */
	private function hand_over( Purchase $purchase, string $kind, string $holder, array $tags ): array {
		if ( empty( $tags ) ) {
			return array();
		}

		$orphan = $tags;

		foreach ( $this->others( $purchase, $kind, $holder ) as $other ) {
			$shared = array_intersect( $tags, $this->given( $other ) );
			$orphan = array_values( array_diff( $orphan, $shared ) );

			// An order without a record answers for all of its tags anyway.
			if ( ! empty( $shared ) && ! $other->legacy ) {
				$record          = $this->record( $other );
				$record[ $kind ] = $this->merge( $record[ $kind ], $holder, $shared );

				if ( $record !== $this->record( $other ) ) {
					$this->save( $other, $record );
				}
			}
		}

		return $orphan;
	}

	/**
	 * Other orders that count towards what a contact or a user holds. A user's
	 * orders count for the contact they are linked to, and the other way round.
	 * The two can differ: a user with an unconfirmed email isn't linked to the
	 * contact that has it, so guest orders under that email don't count as theirs.
	 *
	 * @param string $kind   'contacts' or 'users'.
	 * @param string $holder Contact or user ID.
	 * @return list<Purchase>
	 */
	private function others( Purchase $purchase, string $kind, string $holder ): array {
		$emails = array();

		if ( 'users' === $kind ) {
			$user_id    = (int) $holder;
			$contact_id = $this->resolver->cached_id( $user_id ) ?? '';
		} else {
			$contact_id = $holder;
			$user_id    = $this->resolver->cached_id( $purchase->user_id ) === $holder
				? $purchase->user_id
				: (int) $this->resolver->user_for_contact( $holder );

			// The addresses these contacts were looked up by.
			if ( $purchase->user_id <= 0 ) {
				$emails[] = $purchase->email;
			} elseif ( $purchase->legacy && $user_id <= 0 ) {
				$emails[] = $this->email_of( $purchase->user_id );
			}
		}

		// Anyone can put someone else's address on their account, so it only
		// counts once they have shown it is theirs.
		if ( '' !== $contact_id && $user_id > 0 && $this->resolver->email_confirmed( $user_id ) ) {
			$emails[] = $this->email_of( $user_id );
		}

		$emails   = array_values( array_unique( array_filter( $emails ) ) );
		$owner_id = $user_id > 0 ? $user_id : $purchase->user_id;
		$others   = array();

		foreach ( $this->stores as $store ) {
			if ( ! $store->is_available() ) {
				continue;
			}

			foreach ( $store->purchase_ids( $owner_id, $emails, $contact_id ) as $id ) {
				$other = $store === $purchase->store && $id === $purchase->id ? null : $store->purchase( $id );

				if ( null === $other || $other->reversed ) {
					continue;
				}

				$record = $this->record( $other );
				$theirs = $user_id > 0 && $other->user_id === $user_id;

				// An order that tagged another contact says nothing about this one,
				// and one from another account goes with that account's contact.
				if ( ! $theirs && ( $record['tagged'] ? $record['contact'] !== $contact_id : $user_id > 0 && $other->user_id > 0 ) ) {
					continue;
				}

				$others[] = $other;
			}
		}

		return $others;
	}

	private function email_of( int $user_id ): string {
		$user = get_userdata( $user_id );

		return $user instanceof WP_User ? $user->user_email : '';
	}

	/**
	 * The tag IDs an order gives as it stands. An order that wasn't tagged by this
	 * version goes by the current settings, as long as it is paid.
	 *
	 * @return list<string>
	 */
	private function given( Purchase $purchase ): array {
		$record = $this->record( $purchase );

		if ( $purchase->reversed || ( ! $record['tagged'] && ! $purchase->legacy && ! $purchase->paid ) ) {
			return array();
		}

		$lines = $record['tagged'] ? $record : $this->by_line( $purchase->store->purchase_tags( $purchase->id ) );
		$items = array_diff_key( $lines['items'], array_flip( $purchase->refunded_items ) );

		return array_values( array_unique( array_merge( $lines['order'], ...array_values( $items ) ) ) );
	}

	/**
	 * What an order tagged by an earlier version would have recorded.
	 *
	 * @return Record|null Null when its contact can't be found.
	 */
	private function legacy_record( Purchase $purchase ): ?array {
		$contact_id = $purchase->user_id > 0
			? $this->resolver->writable_contact( $purchase->user_id )
			: $this->resolver->resolve_by_email( $purchase->email );

		if ( null === $contact_id ) {
			return null;
		}

		$tags    = $purchase->store->purchase_tags( $purchase->id );
		$record  = array_merge( $this->record( $purchase ), $this->by_line( $tags ) );
		$tags    = $this->tag_ids( $tags['all'] );
		$adapter = $this->tags->adapter();

		// A list can't be read back, and a guest's contact that is linked to a user
		// can have the tags from anywhere.
		$known = null !== $adapter && $adapter->can_read_membership()
			&& ( $purchase->user_id > 0 || null === $this->resolver->user_for_contact( $contact_id ) );

		$record['tagged']   = true;
		$record['contact']  = $contact_id;
		$record['address']  = $this->address_hash( $purchase, $contact_id );
		$record['contacts'] = array( $contact_id => $known ? $tags : array() );
		$record['users']    = $purchase->user_id > 0 ? array( $purchase->user_id => $tags ) : array();

		return $record;
	}

	/**
	 * @return Record
	 */
	private function record( Purchase $purchase ): array {
		/** @var Record $record */
		$record = array_merge(
			array(
				'tagged'   => false,
				'buyer'    => 0,
				'user'     => 0,
				'created'  => '',
				'contact'  => '',
				'address'  => '',
				'order'    => array(),
				'items'    => array(),
				'contacts' => array(),
				'users'    => array(),
			),
			$purchase->record
		);

		return $record;
	}

	/**
	 * @param Record $record
	 */
	private function save( Purchase $purchase, array $record ): void {
		$purchase->store->save_purchase_meta(
			$purchase->id,
			array(
				self::META_RECORD  => $record,
				self::META_CONTACT => $record['contact'],
			)
		);
	}

	/**
	 * @param array<array-key, list<string>> $holders
	 * @param array<string>                  $tags
	 * @return array<array-key, list<string>>
	 */
	private function merge( array $holders, string $holder, array $tags ): array {
		$holders[ $holder ] = array_values( array_unique( array_merge( $holders[ $holder ] ?? array(), $tags ) ) );

		return $holders;
	}

	/**
	 * Splits an order's tags into those of each item and those of the order as a
	 * whole. A tag can be in both.
	 *
	 * @param array{all: list<string>, every_order: list<string>, items: array<int, list<string>>} $tags
	 * @return array{order: list<string>, items: array<int, list<string>>} Tag IDs.
	 */
	private function by_line( array $tags ): array {
		$all   = $this->tag_ids( $tags['all'] );
		$items = array();

		foreach ( $tags['items'] as $id => $item ) {
			$items[ $id ] = array_values( array_intersect( $all, $this->tag_ids( $item ) ) );
		}

		$from_items = array_diff( array_merge( array(), ...array_values( $items ) ), $this->tag_ids( $tags['every_order'] ) );

		return array(
			'order' => array_values( array_diff( $all, $from_items ) ),
			'items' => $items,
		);
	}

	/**
	 * Settings can hold labels, while the CRM and the user cache use IDs.
	 *
	 * @param list<string> $tags
	 * @return list<string>
	 */
	private function tag_ids( array $tags ): array {
		$adapter = $this->tags->adapter();

		return null !== $adapter ? $adapter->resolve( $tags ) : array();
	}
}
