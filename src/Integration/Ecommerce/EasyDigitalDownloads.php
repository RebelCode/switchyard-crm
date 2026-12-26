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
use WP_User;

/**
 * Easy Digital Downloads.
 *
 * Covers both the 3.x order tables and the legacy payment post type, because
 * plenty of stores are still on the old data model.
 */
final class EasyDigitalDownloads extends AbstractIntegration implements OrderStore {

	public const HOOK_SYNC_PAYMENT = 'switchyard_sync_payment';

	public const HOOK_SETTLE_TAGS = 'switchyard_settle_payment_tags';

	public const HOOK_SETTLE_USER = 'switchyard_settle_edd_user';

	private const PAID_STATUSES = array( 'publish', 'complete', 'completed', 'partially_refunded', 'edd_subscription' );

	private const REVERSED_STATUSES = array( 'refunded', 'revoked', 'failed', 'abandoned', 'cancelled' );

	private ContactResolver $resolver;
	private GuestSync $guests;
	private PurchaseTags $purchases;

	/** @var array<int, bool> Users who registered during this request. */
	private array $registered = array();

	public function __construct( UserSync $sync, TagEngine $tags, Queue $queue, Features $features, Logger $logger, ContactResolver $resolver, GuestSync $guests, PurchaseTags $purchases ) {
		$this->resolver  = $resolver;
		$this->guests    = $guests;
		$this->purchases = $purchases;
		parent::__construct( $sync, $tags, $queue, $features, $logger );

		$purchases->add_store( $this );
	}

	public function get_slug(): string {
		return 'edd';
	}

	public function get_name(): string {
		return 'Easy Digital Downloads';
	}

	public function is_available(): bool {
		return class_exists( 'Easy_Digital_Downloads' ) || function_exists( 'EDD' );
	}

	public function order_jobs(): array {
		return array( self::HOOK_SYNC_PAYMENT, self::HOOK_SETTLE_TAGS );
	}

	public function register_hooks(): void {
		add_action( 'user_register', array( $this, 'on_user_registered' ) );

		// EDD can create the buyer's account on the second one, at 10.
		add_action( 'edd_insert_payment', array( $this, 'on_payment_built' ), 20 );
		add_action( 'edd_built_order', array( $this, 'on_payment_built' ), 20 );

		add_action( 'edd_complete_purchase', array( $this, 'on_complete' ), 20 );
		add_action( 'edd_update_payment_status', array( $this, 'on_status_changed' ), 20, 3 );
		add_action( 'edd_post_refund_payment', array( $this, 'on_refund' ), 20 );

		// EDD hands the user the guest orders under their address at 10.
		add_action( 'edd_post_set_user_to_active', array( $this, 'on_user_verified' ), 20 );
		add_action( 'switchyard_email_confirmed', array( $this, 'on_user_verified' ) );

		add_action( self::HOOK_SYNC_PAYMENT, array( $this, 'sync_payment' ) );
		add_action( self::HOOK_SETTLE_TAGS, array( $this, 'settle_payment_tags' ) );
		add_action( self::HOOK_SETTLE_USER, array( $this, 'settle_user_payments' ) );
		add_filter( 'switchyard_wp_fields', array( $this, 'add_fields' ) );
	}

	/**
	 * @param array<string, array<string, string>> $fields
	 * @return array<string, array<string, string>>
	 */
	public function add_fields( array $fields ): array {
		$fields[ __( 'Easy Digital Downloads', 'switchyard-crm' ) ] = array(
			'switchyard_edd_purchase_count' => __( 'Purchase Count', 'switchyard-crm' ),
			'switchyard_edd_lifetime_value' => __( 'Lifetime Value', 'switchyard-crm' ),
			'edd_customer_address'          => __( 'Customer Address', 'switchyard-crm' ),
		);

		return $fields;
	}

	public function on_user_registered( int $user_id ): void {
		$this->registered[ $user_id ] = true;
	}

	/**
	 * Notes who made a payment, while the request that made it can still tell:
	 * the user who is logged in, or whose account this checkout has just created.
	 */
	public function on_payment_built( int $payment_id ): void {
		$this->guard(
			function () use ( $payment_id ): void {
				$user_id = max( 0, (int) edd_get_payment_user_id( $payment_id ) );
				$made_it = $user_id > 0 && ( get_current_user_id() === $user_id || isset( $this->registered[ $user_id ] ) );

				$this->purchases->made_by( $this, $payment_id, $made_it ? $user_id : 0 );
			}
		);
	}

	public function on_complete( int $payment_id ): void {
		$this->guard(
			function () use ( $payment_id ): void {
				$email = (string) edd_get_payment_user_email( $payment_id );

				if ( '' === $email ) {
					return;
				}

				$user_id = $this->buyer_id( $payment_id );

				if ( $user_id > 0 ) {
					$this->store_customer_stats( $user_id, $email );
				}

				// Tells this payment apart from those tagged by earlier versions.
				if ( ! is_array( edd_get_payment_meta( $payment_id, PurchaseTags::META_RECORD, true ) ) ) {
					$this->save_purchase_meta( $payment_id, array( PurchaseTags::META_RECORD => array() ) );
				}

				$this->queue->dispatch( self::HOOK_SYNC_PAYMENT, array( $payment_id ) );

				/**
				 * Fires once an EDD order has been synced to the CRM.
				 *
				 * @param \Switchyard\Crm\Order $order   Normalised order, with line items.
				 * @param int                $user_id Customer user ID, 0 for a guest.
				 */
				do_action( 'switchyard_order_synced', $this->to_order( $payment_id, $email ), $user_id );
			}
		);
	}

	/**
	 * EDD only completes a payment once, so one that is paid again after it was
	 * undone or on hold gets its tags here.
	 */
	public function on_status_changed( int $payment_id, string $to, string $from ): void {
		$this->guard(
			function () use ( $payment_id, $to, $from ): void {
				$undone = in_array( $to, self::REVERSED_STATUSES, true );
				$repaid = in_array( $to, self::PAID_STATUSES, true )
					&& ! in_array( $from, self::PAID_STATUSES, true )
					&& ! empty( edd_get_payment_completed_date( $payment_id ) );

				if ( $undone || $repaid ) {
					$this->queue->dispatch( self::HOOK_SETTLE_TAGS, array( $payment_id ) );
				}
			}
		);
	}

	/**
	 * EDD 3 calls this for partial refunds as well.
	 *
	 * @param mixed $payment
	 */
	public function on_refund( $payment ): void {
		$this->guard(
			function () use ( $payment ): void {
				$payment_id = is_object( $payment ) && isset( $payment->ID ) ? (int) $payment->ID : (int) $payment;

				$user_id = $this->buyer_id( $payment_id );
				$options = $this->options();

				$refund_tags = $options['refund_tags'] ?? array();

				if ( is_array( $refund_tags ) && ! empty( $refund_tags ) && $user_id > 0 ) {
					/** @var list<string> $refund_tags */
					$this->tag_user( $user_id, $refund_tags );
				}

				$this->queue->dispatch( self::HOOK_SETTLE_TAGS, array( $payment_id ) );
			}
		);
	}

	/**
	 * EDD or this plugin takes the user's address as confirmed, so more of their
	 * payments can count as theirs.
	 */
	public function on_user_verified( int $user_id ): void {
		$this->queue->dispatch( self::HOOK_SETTLE_USER, array( $user_id ) );
	}

	public function settle_user_payments( int $user_id ): void {
		$this->guard(
			function () use ( $user_id ): void {
				$user = get_userdata( $user_id );

				if ( $user instanceof WP_User && $this->resolver->email_confirmed( $user_id ) ) {
					$this->store_customer_stats( $user_id, $user->user_email );
				}

				foreach ( $this->purchase_ids( $user_id, array(), '' ) as $payment_id ) {
					$this->settle_payment_tags( $payment_id );
					$this->purchases->give_to_user( $this, $payment_id );
				}
			}
		);
	}

	public function sync_payment( int $payment_id ): void {
		$this->guard(
			function () use ( $payment_id ): void {
				$contact_id = $this->push_contact( $payment_id );

				$this->settle( $payment_id, static fn (): ?string => $contact_id );
			}
		);
	}

	public function settle_payment_tags( int $payment_id ): void {
		$this->guard(
			function () use ( $payment_id ): void {
				$this->settle( $payment_id, fn (): ?string => $this->push_contact( $payment_id ) );
			}
		);
	}

	/**
	 * The account a payment belongs to, or 0 for a guest.
	 *
	 * EDD puts a payment on whichever account or customer record has the address
	 * the buyer typed, which says nothing about who that account is. So it only
	 * counts as the account's when there is proof. While EDD itself is waiting for
	 * the account to be verified, that starts with a confirmed address. What an
	 * account was already tagged for stays its own.
	 */
	private function buyer_id( int $payment_id ): int {
		$user_id = max( 0, (int) edd_get_payment_user_id( $payment_id ) );

		if ( $user_id <= 0 || $this->is_tagged_for( $payment_id, $user_id ) ) {
			return $user_id;
		}

		$pending = function_exists( 'edd_user_pending_verification' ) && edd_user_pending_verification( $user_id );

		if ( $pending && ! $this->resolver->email_confirmed( $user_id ) ) {
			return 0;
		}

		return $this->is_proven( $payment_id, $user_id ) ? $user_id : 0;
	}

	/**
	 * Whether the user was there when the payment was made, or the one it renews,
	 * or has confirmed the address it was made with.
	 */
	private function is_proven( int $payment_id, int $user_id ): bool {
		if ( $user_id === $this->record_of( $payment_id )['buyer'] ) {
			return true;
		}

		$parent_id = $this->parent_id( $payment_id );

		if ( $parent_id > 0 && ( $user_id === $this->record_of( $parent_id )['buyer'] || $this->is_tagged_for( $parent_id, $user_id ) ) ) {
			return true;
		}

		$user = get_userdata( $user_id );

		return $user instanceof WP_User
			&& 0 === strcasecmp( (string) edd_get_payment_user_email( $payment_id ), $user->user_email )
			&& $this->resolver->email_confirmed( $user_id );
	}

	private function is_tagged_for( int $payment_id, int $user_id ): bool {
		return $user_id === $this->record_of( $payment_id )['user'];
	}

	/**
	 * @return array{buyer: int, user: int}
	 */
	private function record_of( int $payment_id ): array {
		$record = edd_get_payment_meta( $payment_id, PurchaseTags::META_RECORD, true );
		$record = is_array( $record ) ? $record : array();

		return array(
			'buyer' => (int) ( $record['buyer'] ?? 0 ),
			'user'  => (int) ( $record['user'] ?? 0 ),
		);
	}

	private function parent_id( int $payment_id ): int {
		if ( ! function_exists( 'edd_get_order' ) ) {
			return (int) wp_get_post_parent_id( $payment_id );
		}

		$order = edd_get_order( $payment_id );

		return is_object( $order ) ? (int) ( $order->parent ?? 0 ) : 0;
	}

	/**
	 * @param callable(): ?string $find_contact
	 */
	private function settle( int $payment_id, callable $find_contact ): void {
		$this->purchases->settle( $this, $payment_id, $find_contact, ! empty( $this->options()['remove_tags_on_refund'] ) );
	}

	private function push_contact( int $payment_id ): ?string {
		$user_id = $this->buyer_id( $payment_id );
		$email   = (string) edd_get_payment_user_email( $payment_id );

		if ( $user_id > 0 ) {
			// A push with nothing to send names no contact, though there may be one.
			$contact_id = $this->sync->push( $user_id ) ?? $this->resolver->writable_contact( $user_id );
		} else {
			$contact_id = $this->guests->push( $email, $this->guest_fields( $payment_id, $email ) );
		}

		if ( null !== $contact_id ) {
			$this->purchases->synced( $this, $payment_id, $contact_id );
		}

		return $contact_id;
	}

	/**
	 * EDD answers with false for a status it doesn't register, like 'cancelled'.
	 */
	private function status_of( int $payment_id ): string {
		$status = (string) edd_get_payment_status( $payment_id );

		if ( '' !== $status ) {
			return $status;
		}

		$order = function_exists( 'edd_get_order' ) ? edd_get_order( $payment_id ) : get_post( $payment_id );

		return is_object( $order ) ? (string) ( $order->status ?? $order->post_status ?? '' ) : '';
	}

	public function purchase( int $order_id ): ?Purchase {
		$status = $this->status_of( $order_id );

		if ( '' === $status || 'trash' === $status ) {
			return null;
		}

		$record = edd_get_payment_meta( $order_id, PurchaseTags::META_RECORD, true );

		$purchase           = new Purchase( $this, $order_id );
		$purchase->user_id  = $this->buyer_id( $order_id );
		$purchase->email    = (string) edd_get_payment_user_email( $order_id );
		$purchase->paid     = in_array( $status, self::PAID_STATUSES, true );
		$purchase->reversed = in_array( $status, self::REVERSED_STATUSES, true );
		$purchase->record   = is_array( $record ) ? $record : array();

		// Earlier versions gave the tags on completion and kept no record of them.
		$purchase->legacy = ! is_array( $record ) && ! empty( edd_get_payment_completed_date( $order_id ) );

		// They tagged the account whether it was verified or not, so it can still lose them.
		if ( $purchase->legacy ) {
			$purchase->user_id = max( 0, (int) edd_get_payment_user_id( $order_id ) );
		}

		// Only EDD 3 can refund part of a payment.
		if ( function_exists( 'edd_get_order_items' ) ) {
			$items = edd_get_order_items(
				array(
					'order_id' => $order_id,
					'status'   => 'refunded',
					'number'   => 9999,
				)
			);

			foreach ( $items as $item ) {
				$purchase->refunded_items[] = (int) $item->id;
			}
		}

		return $purchase;
	}

	public function purchase_ids( int $user_id, array $emails, string $contact_id ): array {
		$ids = array();

		if ( $user_id > 0 ) {
			foreach ( $this->payments_with( 'user_id', '_edd_payment_user_id', $user_id ) as $id ) {
				if ( $this->buyer_id( $id ) === $user_id ) {
					$ids[] = $id;
				}
			}
		}

		foreach ( $emails as $email ) {
			$ids = array_merge( $ids, $this->payments_with( 'email', '_edd_payment_user_email', $email ) );
		}

		$ids = array_merge( $ids, $this->payments_with( '', PurchaseTags::META_CONTACT, $contact_id ) );

		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param string     $column   EDD 3's order column, empty when there is none.
	 * @param string     $meta_key The payment meta that holds the same.
	 * @param int|string $value
	 * @return list<int>
	 */
	private function payments_with( string $column, string $meta_key, $value ): array {
		if ( '' === $value ) {
			return array();
		}

		$by_meta = array(
			// phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_query' => array(
				array(
					'key'   => $meta_key,
					'value' => $value,
				),
			),
		);

		if ( ! function_exists( 'edd_get_orders' ) ) {
			$found = get_posts(
				array_merge(
					$by_meta,
					array(
						'post_type'   => 'edd_payment',
						'post_status' => 'any',
						'numberposts' => -1,
						'fields'      => 'ids',
					)
				)
			);

			return array_values( array_map( 'intval', $found ) );
		}

		$ids    = array();
		$orders = edd_get_orders(
			array_merge(
				'' !== $column ? array( $column => $value ) : $by_meta,
				array(
					'type'   => 'sale',
					'number' => 9999,
				)
			)
		);

		foreach ( $orders as $order ) {
			$ids[] = (int) $order->id;
		}

		return $ids;
	}

	public function purchase_tags( int $order_id ): array {
		$cart  = edd_get_payment_meta_cart_details( $order_id );
		$items = array();

		foreach ( is_array( $cart ) ? $cart : array() as $key => $item ) {
			$download_id   = isset( $item['id'] ) ? (int) $item['id'] : 0;
			$download_tags = $download_id > 0 ? get_post_meta( $download_id, PostMetaBox::META_PURCHASE_TAGS, true ) : array();

			$items[ (int) ( $item['order_item_id'] ?? $key ) ] = is_array( $download_tags ) ? array_values( array_map( 'strval', $download_tags ) ) : array();
		}

		$every_order = $this->option_tags( 'purchase_tags' );

		/** @var list<string> $all */
		$all = apply_filters(
			'switchyard_edd_payment_tags',
			array_values( array_unique( array_merge( array(), ...array_values( $items ), ...array( $every_order ) ) ) ),
			$order_id
		);

		return array(
			'all'         => $all,
			'every_order' => $every_order,
			'items'       => $items,
		);
	}

	public function save_purchase_meta( int $order_id, array $meta ): void {
		foreach ( $meta as $key => $value ) {
			edd_update_payment_meta( $order_id, $key, $value );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function guest_fields( int $payment_id, string $email ): array {
		$map = get_option( 'switchyard_field_map', array() );

		if ( ! is_array( $map ) ) {
			return array();
		}

		$user_info = edd_get_payment_meta_user_info( $payment_id );

		$source = array(
			'user_email' => $email,
			'first_name' => is_array( $user_info ) ? ( $user_info['first_name'] ?? '' ) : '',
			'last_name'  => is_array( $user_info ) ? ( $user_info['last_name'] ?? '' ) : '',
		);

		$fields = array();

		foreach ( $map as $wp_key => $entry ) {
			if ( empty( $entry['active'] ) || empty( $entry['crm_field'] ) ) {
				continue;
			}

			if ( ! empty( $source[ $wp_key ] ) ) {
				$fields[ $entry['crm_field'] ] = $source[ $wp_key ];
			}
		}

		return $fields;
	}

	private function store_customer_stats( int $user_id, string $email ): void {
		if ( ! function_exists( 'edd_get_customer_by' ) ) {
			return;
		}

		$customer = edd_get_customer_by( 'email', $email );

		if ( ! $customer ) {
			return;
		}

		update_user_meta( $user_id, 'switchyard_edd_purchase_count', $customer->purchase_count ?? 0 );
		update_user_meta( $user_id, 'switchyard_edd_lifetime_value', $customer->purchase_value ?? 0 );
	}

	private function to_order( int $payment_id, string $email ): Order {
		$lines = array();

		$cart = edd_get_payment_meta_cart_details( $payment_id );

		if ( is_array( $cart ) ) {
			foreach ( $cart as $item ) {
				$qty = max( 1, (int) ( $item['quantity'] ?? 1 ) );

				$lines[] = new OrderLine(
					(string) ( $item['id'] ?? 0 ),
					(string) ( $item['name'] ?? '' ),
					$qty,
					(float) ( $item['subtotal'] ?? 0 ) / $qty,
					null,
					get_permalink( (int) ( $item['id'] ?? 0 ) ) ? (string) get_permalink( (int) ( $item['id'] ?? 0 ) ) : null
				);
			}
		}

		$date = edd_get_payment_completed_date( $payment_id );

		return new Order(
			'edd',
			(string) $payment_id,
			$email,
			(float) edd_get_payment_amount( $payment_id ),
			(string) edd_get_payment_currency_code( $payment_id ),
			is_string( $date ) && '' !== $date ? (int) strtotime( $date ) : time(),
			$lines,
			0.0,
			(float) edd_get_payment_tax( $payment_id ),
			0.0,
			$this->status_of( $payment_id )
		);
	}
}
