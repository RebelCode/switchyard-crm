<?php

declare( strict_types=1 );

namespace Switchyard\Integration\Ecommerce;

use Switchyard\Admin\PostMetaBox;
use Switchyard\Crm\Order;
use Switchyard\Crm\OrderLine;
use Switchyard\Features;
use Switchyard\Integration\AbstractIntegration;
use Switchyard\Logger\Logger;
use Switchyard\Sync\ContactResolver;
use Switchyard\Sync\GuestSync;
use Switchyard\Sync\Queue;
use Switchyard\Sync\TagEngine;
use Switchyard\Sync\UserSync;
use WC_Order;
use WC_Order_Item_Product;
use WP_User;

/**
 * WooCommerce.
 *
 * Covers customer sync, per-product and per-status tagging, guest checkout and
 * refund handling. Placing an order syncs the contact; purchase tags wait until
 * the order is paid. Each synced order is also published as an Order value
 * object on the switchyard_order_synced hook, which is the documented way to do
 * something else with the order.
 */
final class WooCommerce extends AbstractIntegration {

	public const HOOK_SETTLE_TAGS = 'switchyard_settle_order_tags';

	public const HOOK_SYNC_CONTACT = 'switchyard_sync_order_contact';

	private const META_SYNCED = '_switchyard_synced';

	/** Set once the purchase tags were applied, so an order only does it once. */
	private const META_TAGGED = '_switchyard_tagged';

	/** The tags this order is responsible for, which is what a refund may take back. */
	private const META_ADDED = '_switchyard_added_tags';

	/** The contact those tags went to. The customer's email can change before a refund. */
	private const META_CONTACT = '_switchyard_tagged_contact';

	/** The contact that was created for this order, when there was none before. */
	private const META_CREATED = '_switchyard_created_contact';

	/** Which tags each line of the order gave. The product settings can change before a refund. */
	private const META_GIVEN = '_switchyard_given_tags';

	private const REVERSED_STATUSES = array( 'cancelled', 'refunded', 'failed' );

	private ContactResolver $resolver;
	private GuestSync $guests;

	public function __construct( UserSync $sync, TagEngine $tags, Queue $queue, Features $features, Logger $logger, ContactResolver $resolver, GuestSync $guests ) {
		$this->resolver = $resolver;
		$this->guests   = $guests;
		parent::__construct( $sync, $tags, $queue, $features, $logger );
	}

	public function get_slug(): string {
		return 'woocommerce';
	}

	public function get_name(): string {
		return 'WooCommerce';
	}

	public function is_available(): bool {
		return class_exists( 'WooCommerce' );
	}

	public function register_hooks(): void {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_order_placed' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_payment_complete', array( $this, 'on_payment_complete' ), 20 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_refund' ), 20, 2 );
		add_action( 'woocommerce_customer_save_address', array( $this, 'on_address_saved' ), 20 );
		add_action( self::HOOK_SETTLE_TAGS, array( $this, 'settle_order_tags' ) );
		add_action( self::HOOK_SYNC_CONTACT, array( $this, 'sync_order_contact' ) );

		add_filter( 'switchyard_wp_fields', array( $this, 'add_billing_fields' ) );
	}

	/**
	 * Billing and shipping become mappable fields, which is most of why a
	 * store connects a CRM in the first place.
	 *
	 * @param array<string, array<string, string>> $fields
	 * @return array<string, array<string, string>>
	 */
	public function add_billing_fields( array $fields ): array {
		$fields[ __( 'WooCommerce Billing', 'switchyard-crm' ) ] = array(
			'billing_first_name' => __( 'Billing First Name', 'switchyard-crm' ),
			'billing_last_name'  => __( 'Billing Last Name', 'switchyard-crm' ),
			'billing_company'    => __( 'Billing Company', 'switchyard-crm' ),
			'billing_address_1'  => __( 'Billing Address 1', 'switchyard-crm' ),
			'billing_address_2'  => __( 'Billing Address 2', 'switchyard-crm' ),
			'billing_city'       => __( 'Billing City', 'switchyard-crm' ),
			'billing_state'      => __( 'Billing State', 'switchyard-crm' ),
			'billing_postcode'   => __( 'Billing Postcode', 'switchyard-crm' ),
			'billing_country'    => __( 'Billing Country', 'switchyard-crm' ),
			'billing_phone'      => __( 'Billing Phone', 'switchyard-crm' ),
		);

		$fields[ __( 'WooCommerce Shipping', 'switchyard-crm' ) ] = array(
			'shipping_first_name' => __( 'Shipping First Name', 'switchyard-crm' ),
			'shipping_last_name'  => __( 'Shipping Last Name', 'switchyard-crm' ),
			'shipping_address_1'  => __( 'Shipping Address 1', 'switchyard-crm' ),
			'shipping_city'       => __( 'Shipping City', 'switchyard-crm' ),
			'shipping_postcode'   => __( 'Shipping Postcode', 'switchyard-crm' ),
			'shipping_country'    => __( 'Shipping Country', 'switchyard-crm' ),
		);

		$fields[ __( 'WooCommerce Customer', 'switchyard-crm' ) ] = array(
			'switchyard_wc_order_count' => __( 'Order Count', 'switchyard-crm' ),
			'switchyard_wc_total_spent' => __( 'Lifetime Value', 'switchyard-crm' ),
			'switchyard_wc_last_order'  => __( 'Last Order Date', 'switchyard-crm' ),
		);

		return $fields;
	}

	public function on_order_placed( int $order_id ): void {
		$this->guard(
			function () use ( $order_id ): void {
				$order = wc_get_order( $order_id );

				if ( ! $order instanceof WC_Order ) {
					return;
				}

				$this->sync_order( $order );

				if ( $this->has_been_paid( $order ) ) {
					$this->queue->dispatch( self::HOOK_SETTLE_TAGS, array( $order_id ) );
				}
			}
		);
	}

	/**
	 * Covers stores that move paid orders to a status of their own, which
	 * WooCommerce doesn't count as paid. The status change covers the rest.
	 */
	public function on_payment_complete( int $order_id ): void {
		$this->guard(
			function () use ( $order_id ): void {
				$order = wc_get_order( $order_id );

				if ( $order instanceof WC_Order && ! $order->is_paid() ) {
					$this->queue->dispatch( self::HOOK_SETTLE_TAGS, array( $order_id ) );
				}
			}
		);
	}

	/**
 * @param mixed $order
 */
	public function on_status_changed( int $order_id, string $from, string $to, $order = null ): void {
		$this->guard(
			function () use ( $order_id, $to, $order ): void {
				if ( ! $order instanceof WC_Order ) {
					$order = wc_get_order( $order_id );
				}

				if ( ! $order instanceof WC_Order ) {
					return;
				}

				// The initial sync happens on checkout; this covers later
				// transitions and orders created in the admin.
				if ( ! $order->get_meta( self::META_SYNCED ) ) {
					$this->sync_order( $order );
				}

				if ( $this->has_been_paid( $order ) || in_array( $to, self::REVERSED_STATUSES, true ) ) {
					$this->queue->dispatch( self::HOOK_SETTLE_TAGS, array( $order_id ) );
				}

				$user_id = $order->get_user_id();
				$options = $this->options();

				$status_tags = $options['status_tags'][ $to ] ?? array();

				if ( is_array( $status_tags ) && ! empty( $status_tags ) ) {
					/** @var list<string> $status_tags */
					if ( $user_id > 0 ) {
						$this->tag_user( $user_id, $status_tags );
					} else {
						$this->queue->dispatch(
							GuestSync::HOOK,
							array( $order->get_billing_email(), array(), $status_tags )
						);
					}
				}

				do_action( 'switchyard_woocommerce_status_changed', $this->to_order( $order ), $to, $user_id );
			}
		);
	}

	private function sync_order( WC_Order $order ): void {
		$user_id = $order->get_user_id();
		$email   = $order->get_billing_email();

		if ( '' === $email ) {
			return;
		}

		if ( $user_id > 0 ) {
			$this->store_customer_stats( $user_id, $order );
		}

		if ( ! $order->get_meta( self::META_SYNCED ) ) {
			$order->update_meta_data( self::META_ADDED, $this->no_tags() );
		}

		$order->update_meta_data( self::META_SYNCED, time() );
		$order->save();

		$this->queue->dispatch( self::HOOK_SYNC_CONTACT, array( $order->get_id() ) );

		/**
		 * Fires once a WooCommerce order has been synced to the CRM.
		 *
		 * @param \Switchyard\Crm\Order $order   Normalised order, with line items.
		 * @param int                $user_id Customer user ID, 0 for a guest.
		 */
		do_action( 'switchyard_order_synced', $this->to_order( $order ), $user_id );
	}

	public function on_refund( int $order_id, int $refund_id ): void {
		$this->guard(
			function () use ( $order_id ): void {
				$order = wc_get_order( $order_id );

				if ( ! $order instanceof WC_Order ) {
					return;
				}

				$options = $this->options();
				$user_id = $order->get_user_id();

				$refund_tags = $options['refund_tags'] ?? array();

				if ( is_array( $refund_tags ) && ! empty( $refund_tags ) && $user_id > 0 ) {
					/** @var list<string> $refund_tags */
					$this->tag_user( $user_id, $refund_tags );
				}

				// Purchase tags are removed on refund, otherwise a refunded
				// customer keeps the access their purchase granted.
				$this->queue->dispatch( self::HOOK_SETTLE_TAGS, array( $order_id ) );

				do_action( 'switchyard_order_refunded', $this->to_order( $order ), $user_id );
			}
		);
	}

	public function on_address_saved( int $user_id ): void {
		$this->guard(
			function () use ( $user_id ): void {
				$this->queue->dispatch( UserSync::HOOK_PUSH, array( $user_id, array() ) );
			}
		);
	}

	public function sync_order_contact( int $order_id ): void {
		$this->guard(
			function () use ( $order_id ): void {
				$order = wc_get_order( $order_id );

				if ( $order instanceof WC_Order ) {
					$this->push_contact( $order );
				}
			}
		);
	}

	private function push_contact( WC_Order $order ): ?string {
		$user_id = $order->get_user_id();

		// Field values for a guest come straight off the order, because there is
		// no user record to read them from.
		$contact_id = $user_id > 0
			? $this->sync->push( $user_id, $this->billing_overrides( $order ) )
			: $this->guests->push( $order->get_billing_email(), $this->guest_fields( $order ) );

		if ( null !== $contact_id && $this->resolver->claim_created( $contact_id ) ) {
			$order->update_meta_data( self::META_CREATED, $contact_id );
			$order->save();
		}

		return $contact_id;
	}

	/**
	 * Brings the customer's purchase tags in line with where the order stands
	 * now. It reads the order afresh, so running it twice or late is harmless.
	 */
	public function settle_order_tags( int $order_id ): void {
		$this->guard(
			function () use ( $order_id ): void {
				$order = wc_get_order( $order_id );

				if ( ! $order instanceof WC_Order ) {
					return;
				}

				$paid = $this->has_been_paid( $order );

				if ( $paid && ! $order->get_meta( self::META_TAGGED ) && ! $this->tagged_when_placed( $order ) ) {
					$this->grant_purchase_tags( $order );
				}

				if ( ! empty( $this->options()['remove_tags_on_refund'] ) && ( $paid || $order->has_status( self::REVERSED_STATUSES ) ) ) {
					$this->withdraw_purchase_tags( $order, $paid );
				}
			}
		);
	}

	private function has_been_paid( WC_Order $order ): bool {
		if ( $order->is_paid() ) {
			return true;
		}

		return null !== $order->get_date_paid()
			&& ! $order->has_status( array_merge( self::REVERSED_STATUSES, array( 'pending', 'on-hold', 'checkout-draft' ) ) );
	}

	/**
	 * Orders synced by earlier versions got their tags at checkout and kept no
	 * record of them.
	 */
	private function tagged_when_placed( WC_Order $order ): bool {
		return $order->get_meta( self::META_SYNCED ) && ! $order->meta_exists( self::META_ADDED );
	}

	private function grant_purchase_tags( WC_Order $order ): void {
		$user_id = $order->get_user_id();
		$tags    = $this->tags_for_order( $order );
		$added   = $this->no_tags();

		if ( ! empty( $tags ) ) {
			$contact_id = ( $user_id > 0 ? $this->resolver->writable_contact( $user_id ) : null ) ?? $this->push_contact( $order );

			$added = null !== $contact_id
				? $this->tags->apply_to_contact( $contact_id, $tags, $user_id, $this->known_tags( $order, $contact_id ) )
				: null;

			// Left unmarked, so the next status change tries again.
			if ( null === $added ) {
				return;
			}

			// A tag that is only there because of another paid order belongs to
			// both, so whichever is refunded last removes it.
			$tag_ids = $this->tag_ids( $tags );

			foreach ( $this->other_paid_orders( $order, $contact_id ) as $holder => $others ) {
				foreach ( $others as $other ) {
					$added[ $holder ] = array_merge( $added[ $holder ], array_intersect( $tag_ids, $this->added_tags( $other )[ $holder ] ) );
				}

				$added[ $holder ] = array_values( array_unique( $added[ $holder ] ) );
			}

			$order->update_meta_data( self::META_CONTACT, $contact_id );
		}

		$order->update_meta_data( self::META_ADDED, $added );
		$order->update_meta_data( self::META_GIVEN, $this->tags_by_line( $order, $tags ) );
		$order->update_meta_data( self::META_TAGGED, time() );
		$order->save();
	}

	/**
	 * What the contact is known to hold besides a user's own tags. That is only
	 * known for a contact this order created. A guest's status tags aren't
	 * recorded anywhere else, so any the store has set up may be on it.
	 *
	 * @return list<string>|null
	 */
	private function known_tags( WC_Order $order, string $contact_id ): ?array {
		if ( (string) $order->get_meta( self::META_CREATED ) !== $contact_id ) {
			return null;
		}

		$status_tags = $this->options()['status_tags'] ?? array();

		if ( $order->get_user_id() > 0 || ! is_array( $status_tags ) ) {
			return array();
		}

		return $this->tag_ids( array_merge( array(), ...array_values( array_filter( $status_tags, 'is_array' ) ) ) );
	}

	/**
	 * Takes back the tags this order added, except those another paid order
	 * still accounts for. An order that is still paid only gives up the tags of
	 * products that were refunded in full.
	 */
	private function withdraw_purchase_tags( WC_Order $order, bool $paid ): void {
		$added    = $this->added_tags( $order );
		$refunded = $paid ? $this->refunded_product_tags( $order ) : array();
		$kept     = $this->no_tags();
		$remove   = $added;

		if ( $paid ) {
			foreach ( $added as $holder => $tags ) {
				$kept[ $holder ]   = array_values( array_diff( $tags, $refunded ) );
				$remove[ $holder ] = array_values( array_intersect( $tags, $refunded ) );
			}
		}

		if ( $kept === $added ) {
			return;
		}

		$contact_id = $this->tagged_contact( $order );

		if ( null === $contact_id ) {
			return;
		}

		foreach ( $this->other_paid_orders( $order, $contact_id ) as $holder => $others ) {
			foreach ( $others as $other ) {
				$given             = $this->given_tags( $other );
				$owed              = array_merge( $given['order'], $this->added_tags( $other )[ $holder ], ...array_values( $given['items'] ) );
				$remove[ $holder ] = array_values( array_diff( $remove[ $holder ], array_diff( $owed, $this->refunded_product_tags( $other ) ) ) );
			}
		}

		if ( $this->no_tags() !== $remove && ! $this->tags->remove_from_contact( $contact_id, $remove, $order->get_user_id() ) ) {
			return;
		}

		$order->update_meta_data( self::META_ADDED, $kept );

		if ( ! $paid ) {
			$order->delete_meta_data( self::META_TAGGED );
		}

		$order->save();
	}

	/**
	 * The contact that got this order's tags. Only orders with no record of it
	 * are looked up by email.
	 */
	private function tagged_contact( WC_Order $order ): ?string {
		$contact_id = (string) $order->get_meta( self::META_CONTACT );

		if ( '' !== $contact_id ) {
			return $contact_id;
		}

		return $order->get_user_id() > 0
			? $this->resolver->writable_contact( $order->get_user_id() )
			: $this->resolver->resolve_by_email( $order->get_billing_email() );
	}

	/**
	 * Other paid orders that count towards the contact's tags, and towards the
	 * user's. The two can differ: a user with an unconfirmed email isn't linked
	 * to the contact that has it, so guest orders under that email don't count
	 * as theirs.
	 *
	 * @return array{contact: array<mixed>, user: array<mixed>} Order objects.
	 */
	private function other_paid_orders( WC_Order $order, string $contact_id ): array {
		$user_id = $order->get_user_id();

		if ( $user_id > 0 ) {
			$user     = get_userdata( $user_id );
			$customer = $user instanceof WP_User && '' !== $user->user_email ? array( $user_id, $user->user_email ) : array( $user_id );
		} else {
			$customer = array( $order->get_billing_email() );
		}

		// An order that tagged another contact says nothing about this one.
		$by_customer = array_filter(
			$this->paid_orders( $order, array( 'customer' => $customer ) ),
			static fn ( WC_Order $other ): bool => in_array( (string) $other->get_meta( self::META_CONTACT ), array( '', $contact_id ), true )
		);

		// The contact's orders can also be under an address the customer no longer uses.
		// phpcs:disable WordPress.DB.SlowDBQuery
		$by_contact = $this->paid_orders(
			$order,
			array(
				'meta_key'   => self::META_CONTACT,
				'meta_value' => $contact_id,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery

		$contact_orders = array_merge( $by_customer, $by_contact );

		if ( $user_id <= 0 ) {
			return array(
				'contact' => $contact_orders,
				'user'    => array(),
			);
		}

		$linked = $this->resolver->cached_id( $user_id ) === $contact_id;

		return array(
			'contact' => $contact_orders,
			'user'    => array_merge( $this->paid_orders( $order, array( 'customer' => array( $user_id ) ) ), $linked ? $contact_orders : array() ),
		);
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<mixed> Order objects.
	 */
	private function paid_orders( WC_Order $order, array $query ): array {
		$orders = wc_get_orders(
			array_merge(
				$query,
				array(
					'type'    => 'shop_order',
					'status'  => wc_get_is_paid_statuses(),
					'exclude' => array( $order->get_id() ),
					'limit'   => -1,
				)
			)
		);

		return array_values( array_filter( $orders, static fn ( $other ): bool => $other instanceof WC_Order ) );
	}

	/**
	 * @return array{contact: list<string>, user: list<string>}
	 */
	private function added_tags( WC_Order $order ): array {
		if ( $this->tagged_when_placed( $order ) ) {
			$tags    = null !== $order->get_date_paid() ? $this->tag_ids( $this->tags_for_order( $order ) ) : array();
			$adapter = $this->tags->adapter();

			return array(
				'contact' => null !== $adapter && $adapter->can_read_membership() ? $tags : array(),
				'user'    => $tags,
			);
		}

		$added = $order->get_meta( self::META_ADDED );

		return is_array( $added ) ? array_merge( $this->no_tags(), $added ) : $this->no_tags();
	}

	/**
	 * @return array{contact: list<string>, user: list<string>}
	 */
	private function no_tags(): array {
		return array(
			'contact' => array(),
			'user'    => array(),
		);
	}

	/**
	 * Tag IDs of products refunded in full, leaving out any tag that something
	 * else on the order still gives.
	 *
	 * @return list<string>
	 */
	private function refunded_product_tags( WC_Order $order ): array {
		$given    = $this->given_tags( $order );
		$refunded = array();
		$left     = $given['order'];

		foreach ( $order->get_items() as $item ) {
			$quantity = abs( $order->get_qty_refunded_for_item( $item->get_id() ) );
			$tags     = $given['items'][ $item->get_id() ] ?? array();

			if ( $quantity > 0 && $quantity >= $item->get_quantity() ) {
				$refunded = array_merge( $refunded, $tags );
			} else {
				$left = array_merge( $left, $tags );
			}
		}

		return array_values( array_diff( $refunded, $left ) );
	}

	/**
	 * The tags this order gave, as recorded at the time. Orders with no record
	 * go by the current settings.
	 *
	 * @return array{order: list<string>, items: array<int, list<string>>}
	 */
	private function given_tags( WC_Order $order ): array {
		$given = $order->get_meta( self::META_GIVEN );

		return is_array( $given ) ? $given : $this->tags_by_line( $order, $this->tags_for_order( $order ) );
	}

	/**
	 * Splits an order's tags into those of each item and those of the order as a
	 * whole. A tag can be in both.
	 *
	 * @param list<string> $tags
	 * @return array{order: list<string>, items: array<int, list<string>>}
	 */
	private function tags_by_line( WC_Order $order, array $tags ): array {
		$tag_ids = $this->tag_ids( $tags );
		$items   = array();

		foreach ( $order->get_items() as $item ) {
			$items[ $item->get_id() ] = array_values( array_intersect( $tag_ids, $this->tag_ids( $this->tags_for_items( array( $item ) ) ) ) );
		}

		$from_items = array_diff( array_merge( array(), ...array_values( $items ) ), $this->tag_ids( $this->option_tags( 'purchase_tags' ) ) );

		return array(
			'order' => array_values( array_diff( $tag_ids, $from_items ) ),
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

	/**
	 * @return list<string>
	 */
	private function tags_for_order( WC_Order $order ): array {
		$tags   = $this->tags_for_items( $order->get_items() );
		$global = $this->option_tags( 'purchase_tags' );

		/** @var list<string> $result */
		$result = apply_filters(
			'switchyard_woocommerce_order_tags',
			array_values( array_unique( array_merge( $tags, $global ) ) ),
			$order
		);

		return $result;
	}

	/**
	 * @param array<mixed> $items
	 * @return list<string>
	 */
	private function tags_for_items( array $items ): array {
		$tags = array();

		foreach ( $items as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			foreach ( array( $item->get_product_id(), $item->get_variation_id() ) as $product_id ) {
				if ( $product_id <= 0 ) {
					continue;
				}

				$product_tags = get_post_meta( $product_id, PostMetaBox::META_PURCHASE_TAGS, true );

				if ( is_array( $product_tags ) ) {
					$tags = array_merge( $tags, array_map( 'strval', $product_tags ) );
				}
			}
		}

		return $tags;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function billing_overrides( WC_Order $order ): array {
		return array(
			'billing_first_name' => $order->get_billing_first_name(),
			'billing_last_name'  => $order->get_billing_last_name(),
			'billing_company'    => $order->get_billing_company(),
			'billing_address_1'  => $order->get_billing_address_1(),
			'billing_address_2'  => $order->get_billing_address_2(),
			'billing_city'       => $order->get_billing_city(),
			'billing_state'      => $order->get_billing_state(),
			'billing_postcode'   => $order->get_billing_postcode(),
			'billing_country'    => $order->get_billing_country(),
			'billing_phone'      => $order->get_billing_phone(),
		);
	}

	/**
	 * Guest orders have no user, so the CRM field names have to be resolved
	 * from the map directly rather than through FieldMap::to_crm().
	 *
	 * @return array<string, mixed>
	 */
	private function guest_fields( WC_Order $order ): array {
		$map = get_option( 'switchyard_field_map', array() );

		if ( ! is_array( $map ) ) {
			return array();
		}

		$source = array_merge(
			$this->billing_overrides( $order ),
			array(
				'user_email' => $order->get_billing_email(),
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
			)
		);

		$fields = array();

		foreach ( $map as $wp_key => $entry ) {
			if ( empty( $entry['active'] ) || empty( $entry['crm_field'] ) ) {
				continue;
			}

			if ( isset( $source[ $wp_key ] ) && '' !== $source[ $wp_key ] ) {
				$fields[ $entry['crm_field'] ] = $source[ $wp_key ];
			}
		}

		return $fields;
	}

	private function store_customer_stats( int $user_id, WC_Order $order ): void {
		$customer = new \WC_Customer( $user_id );

		$created = $order->get_date_created();

		update_user_meta( $user_id, 'switchyard_wc_order_count', $customer->get_order_count() );
		update_user_meta( $user_id, 'switchyard_wc_total_spent', $customer->get_total_spent() );
		update_user_meta( $user_id, 'switchyard_wc_last_order', null !== $created ? $created->getTimestamp() : time() );
	}

	/**
	 * Normalizes a WooCommerce order into the store-agnostic shape.
	 */
	private function to_order( WC_Order $order ): Order {
		$lines = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$product = $item->get_product();
			$qty     = max( 1, (int) $item->get_quantity() );

			$lines[] = new OrderLine(
				(string) $item->get_product_id(),
				$item->get_name(),
				$qty,
				(float) $item->get_total() / $qty,
				$product && '' !== (string) $product->get_sku() ? (string) $product->get_sku() : null,
				$product ? ( get_permalink( $product->get_id() ) ? (string) get_permalink( $product->get_id() ) : null ) : null,
				$product ? ( wp_get_attachment_url( (int) $product->get_image_id() ) ? (string) wp_get_attachment_url( (int) $product->get_image_id() ) : null ) : null
			);
		}

		$created = $order->get_date_created();

		return new Order(
			'woocommerce',
			(string) $order->get_id(),
			$order->get_billing_email(),
			(float) $order->get_total(),
			$order->get_currency(),
			null !== $created ? $created->getTimestamp() : time(),
			$lines,
			(float) $order->get_discount_total(),
			(float) $order->get_total_tax(),
			(float) $order->get_shipping_total(),
			$order->get_status(),
			$order->get_view_order_url(),
			array( 'payment_method' => $order->get_payment_method_title() )
		);
	}
}
