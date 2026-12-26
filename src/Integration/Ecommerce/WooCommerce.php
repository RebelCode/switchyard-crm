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

/**
 * WooCommerce.
 *
 * Covers customer sync, per-product and per-status tagging, guest checkout and
 * refund handling. Placing an order syncs the contact; purchase tags wait until
 * the order is paid. Each synced order is also published as an Order value
 * object on the switchyard_order_synced hook, which is the documented way to do
 * something else with the order.
 */
final class WooCommerce extends AbstractIntegration implements OrderStore {

	public const HOOK_SETTLE_TAGS = 'switchyard_settle_order_tags';

	public const HOOK_SYNC_CONTACT = 'switchyard_sync_order_contact';

	private const META_SYNCED = '_switchyard_synced';

	/** Set on an order from an earlier version that left a paid status without a payment date. */
	private const META_WAS_PAID = '_switchyard_was_paid';

	private const REVERSED_STATUSES = array( 'cancelled', 'refunded', 'failed' );

	private ContactResolver $resolver;
	private GuestSync $guests;
	private PurchaseTags $purchases;

	public function __construct( UserSync $sync, TagEngine $tags, Queue $queue, Features $features, Logger $logger, ContactResolver $resolver, GuestSync $guests, PurchaseTags $purchases ) {
		$this->resolver  = $resolver;
		$this->guests    = $guests;
		$this->purchases = $purchases;
		parent::__construct( $sync, $tags, $queue, $features, $logger );

		$purchases->add_store( $this );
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

	public function order_jobs(): array {
		return array( self::HOOK_SYNC_CONTACT, self::HOOK_SETTLE_TAGS );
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
			function () use ( $order_id, $from, $to, $order ): void {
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

				if ( null === $order->get_date_paid() && ! is_array( $order->get_meta( PurchaseTags::META_RECORD ) ) && in_array( $from, wc_get_is_paid_statuses(), true ) ) {
					$order->update_meta_data( self::META_WAS_PAID, 1 );
					$order->save();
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
			$order->update_meta_data( PurchaseTags::META_RECORD, array() );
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
		// no user record to read them from. A push with nothing to send names no
		// contact, though there may be one from when they signed up.
		$contact_id = $user_id > 0
			? $this->sync->push( $user_id, $this->billing_overrides( $order ) ) ?? $this->resolver->cached_id( $user_id ) ?? $this->resolver->provisional_id( $user_id )
			: $this->guests->push( $order->get_billing_email(), $this->guest_fields( $order ) );

		if ( null !== $contact_id ) {
			$this->purchases->synced( $this, $order->get_id(), $contact_id );
		}

		return $contact_id;
	}

	public function settle_order_tags( int $order_id ): void {
		$this->guard(
			function () use ( $order_id ): void {
				$this->purchases->settle(
					$this,
					$order_id,
					fn (): ?string => $this->contact_for( $order_id ),
					! empty( $this->options()['remove_tags_on_refund'] )
				);
			}
		);
	}

	private function contact_for( int $order_id ): ?string {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$user_id = $order->get_user_id();

		return ( $user_id > 0 ? $this->resolver->writable_contact( $user_id ) : null ) ?? $this->push_contact( $order );
	}

	private function has_been_paid( WC_Order $order ): bool {
		if ( $order->is_paid() ) {
			return true;
		}

		return null !== $order->get_date_paid()
			&& ! $order->has_status( array_merge( self::REVERSED_STATUSES, array( 'pending', 'on-hold', 'checkout-draft' ) ) );
	}

	public function purchase( int $order_id ): ?Purchase {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$record      = $order->get_meta( PurchaseTags::META_RECORD );
		$status_tags = $this->options()['status_tags'] ?? array();

		$purchase           = new Purchase( $this, $order_id );
		$purchase->user_id  = $order->get_user_id();
		$purchase->email    = $order->get_billing_email();
		$purchase->paid     = $this->has_been_paid( $order );
		$purchase->reversed = $order->has_status( self::REVERSED_STATUSES );
		$purchase->record   = is_array( $record ) ? $record : array();

		// Earlier versions gave the tags at checkout and kept no record of them. A
		// cash on delivery order has no payment date until it is completed.
		$purchase->legacy = ! is_array( $record ) && $order->get_meta( self::META_SYNCED )
			&& ( null !== $order->get_date_paid() || $order->is_paid() || $order->get_meta( self::META_WAS_PAID ) );

		foreach ( $order->get_items() as $item ) {
			$quantity = abs( $order->get_qty_refunded_for_item( $item->get_id() ) );

			if ( $quantity > 0 && $quantity >= $item->get_quantity() ) {
				$purchase->refunded_items[] = $item->get_id();
			}
		}

		// A guest's status tags aren't recorded anywhere else.
		if ( $purchase->user_id <= 0 && is_array( $status_tags ) ) {
			$purchase->status_tags = array_map( 'strval', array_merge( array(), ...array_values( array_filter( $status_tags, 'is_array' ) ) ) );
		}

		return $purchase;
	}

	public function purchase_ids( int $user_id, array $emails, string $contact_id ): array {
		$customer = array_merge( $user_id > 0 ? array( $user_id ) : array(), array_values( array_filter( $emails, 'is_email' ) ) );
		$queries  = array();

		if ( ! empty( $customer ) ) {
			$queries[] = array( 'customer' => $customer );
		}

		if ( '' !== $contact_id ) {
			// phpcs:disable WordPress.DB.SlowDBQuery
			$queries[] = array(
				'meta_key'   => PurchaseTags::META_CONTACT,
				'meta_value' => $contact_id,
			);
			// phpcs:enable WordPress.DB.SlowDBQuery
		}

		$ids = array();

		foreach ( $queries as $query ) {
			$found = wc_get_orders(
				array_merge(
					$query,
					array(
						'type'   => 'shop_order',
						'limit'  => -1,
						'return' => 'ids',
					)
				)
			);

			$ids = array_merge( $ids, array_map( 'intval', $found ) );
		}

		return array_values( array_unique( $ids ) );
	}

	public function purchase_tags( int $order_id ): array {
		$order = wc_get_order( $order_id );
		$items = array();

		if ( ! $order instanceof WC_Order ) {
			return array(
				'all'         => array(),
				'every_order' => array(),
				'items'       => array(),
			);
		}

		foreach ( $order->get_items() as $item ) {
			$items[ $item->get_id() ] = $this->tags_for_items( array( $item ) );
		}

		return array(
			'all'         => $this->tags_for_order( $order ),
			'every_order' => $this->option_tags( 'purchase_tags' ),
			'items'       => $items,
		);
	}

	public function save_purchase_meta( int $order_id, array $meta ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}

		$order->save();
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
