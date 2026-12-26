<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Support;

use Brain\Monkey\Functions;
use DateTime;
use Switchyard\Admin\PostMetaBox;
use Switchyard\Integration\Ecommerce\EasyDigitalDownloads;
use Switchyard\Integration\Ecommerce\WooCommerce;
use Switchyard\Sync\ContactResolver;
use Switchyard\Sync\GuestSync;
use Switchyard\Sync\UserSync;
use WC_Order;
use WC_Order_Item_Product;
use WP_User;

/**
 * A site with users, products and orders, where queued jobs run straight away
 * unless they are held back.
 */
final class Shop {

	public FakeCrm $crm;
	public World $world;
	public WooCommerce $store;
	public EasyDigitalDownloads $edd;

	/** @var array<int, WP_User> */
	public array $users = array();

	/** @var array<int, array<string, mixed>> */
	public array $user_meta = array();

	/** @var array<int, list<string>> Product ID => purchase tags. */
	public array $products = array();

	/** @var array<string, mixed> Settings of both store integrations. */
	public array $options = array();

	/** @var array<int, array{status: string, user_id: int, parent?: int, email: string, completed: string, items: array<int, array{id: int, status: string}>, meta: array<string, mixed>}> EDD payments. */
	public array $payments = array();

	/** @var array<string, mixed> */
	public array $settings = array( 'async_sync' => false );

	/** @var array<string, array{crm_field: string, type: string, active: bool}> */
	public array $field_map = array();

	public bool $hold_jobs = false;

	/** Who is logged in, 0 for nobody. */
	public int $session = 0;

	/** @var list<array{0: string, 1: array<mixed>}> */
	public array $held = array();

	/** @param mixed $logger */
	public function __construct( $logger, bool $lists_only = false ) {
		$this->crm            = new FakeCrm();
		$this->crm->available = array(
			'10' => 'Customer',
			'20' => 'Course',
			'99' => 'VIP',
		);

		WC_Order::$stored = array();

		$this->stub_functions();
		$this->stub_edd();

		$this->world = new World( $lists_only ? new FakeListCrm( $this->crm ) : $this->crm, $logger );
		$services    = array(
			$this->world->users,
			$this->world->tags,
			$this->world->queue,
			$this->world->features,
			$logger,
			$this->world->resolver,
			$this->world->guests,
			$this->world->purchases,
		);

		$this->store = new WooCommerce( ...$services );
		$this->edd   = new EasyDigitalDownloads( ...$services );
	}

	private function stub_functions(): void {
		Functions\when( 'get_option' )->alias(
			function ( string $name, $fallback = false ) {
				$options = array(
					'switchyard_settings'                => $this->settings,
					'switchyard_field_map'               => $this->field_map,
					'switchyard_integration_woocommerce' => $this->options,
					'switchyard_integration_edd'         => $this->options,
				);

				return $options[ $name ] ?? $fallback;
			}
		);
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'do_action' )->alias( fn ( string $hook, ...$args ) => $this->run( $hook, $args ) );
		Functions\when( 'do_action_ref_array' )->alias(
			function ( string $hook, array $args ): void {
				if ( $this->hold_jobs ) {
					$this->held[] = array( $hook, $args );
				} else {
					$this->run( $hook, $args );
				}
			}
		);
		Functions\when( 'get_userdata' )->alias( fn ( int $id ) => $this->users[ $id ] ?? false );
		Functions\when( 'get_user_by' )->alias(
			function ( string $field, string $value ) {
				foreach ( $this->users as $user ) {
					if ( 'email' === $field && $user->user_email === $value ) {
						return $user;
					}
				}

				return false;
			}
		);
		Functions\when( 'get_users' )->alias(
			fn ( array $query ): array => array_values(
				array_diff(
					array_keys( array_filter( $this->user_meta, static fn ( array $meta ): bool => ( $meta[ $query['meta_key'] ] ?? null ) === $query['meta_value'] ) ),
					$query['exclude'] ?? array()
				)
			)
		);
		Functions\when( 'get_user_meta' )->alias( fn ( int $id, string $key ) => $this->user_meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->user_meta[ $id ][ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_user_meta' )->alias(
			function ( int $id, string $key ): bool {
				unset( $this->user_meta[ $id ][ $key ] );

				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->alias( fn (): int => $this->session );
		Functions\when( 'get_permalink' )->justReturn( false );
		Functions\when( 'get_post_meta' )->alias(
			fn ( int $id, string $key ) => PostMetaBox::META_PURCHASE_TAGS === $key ? ( $this->products[ $id ] ?? '' ) : ''
		);
		Functions\when( 'wc_get_is_paid_statuses' )->justReturn( array( 'processing', 'completed' ) );
		Functions\when( 'wc_get_order' )->alias(
			static fn ( int $id ) => isset( WC_Order::$stored[ $id ] ) ? clone WC_Order::$stored[ $id ] : false
		);
		Functions\when( 'wc_get_orders' )->alias(
			static fn ( array $query ): array => array_map(
				static fn ( WC_Order $order ) => 'ids' === ( $query['return'] ?? '' ) ? $order->id : $order,
				array_filter(
					array_values( WC_Order::$stored ),
					static fn ( WC_Order $order ): bool => ( ! isset( $query['status'] ) || $order->has_status( $query['status'] ) )
						&& ! in_array( $order->id, $query['exclude'] ?? array(), true )
						&& ( ! isset( $query['customer'] ) || in_array( $order->email, $query['customer'], true ) || in_array( $order->user_id, $query['customer'], true ) )
						&& ( ! isset( $query['meta_key'] ) || $order->get_meta( $query['meta_key'] ) === $query['meta_value'] )
				)
			)
		);
	}

	private function stub_edd(): void {
		$field = fn ( string $key ): callable => fn ( int $id ) => $this->payments[ $id ][ $key ] ?? '';

		Functions\when( 'edd_get_order' )->alias(
			fn ( int $id ) => isset( $this->payments[ $id ] )
				? (object) array(
					'parent' => $this->payments[ $id ]['parent'] ?? 0,
					'status' => $this->payments[ $id ]['status'],
				)
				: false
		);

		// Like EDD, it only knows the statuses it registers.
		$known = array( 'pending', 'processing', 'complete', 'refunded', 'partially_refunded', 'revoked', 'failed', 'abandoned', 'on_hold' );
		Functions\when( 'edd_get_payment_status' )->alias(
			fn ( int $id ) => in_array( $this->payments[ $id ]['status'] ?? '', $known, true ) ? $this->payments[ $id ]['status'] : false
		);
		Functions\when( 'edd_get_payment_user_id' )->alias( $field( 'user_id' ) );
		Functions\when( 'edd_get_payment_user_email' )->alias( $field( 'email' ) );
		Functions\when( 'edd_get_payment_meta_user_info' )->justReturn( array() );
		Functions\when( 'edd_user_pending_verification' )->alias( fn ( int $id ): bool => ! empty( $this->user_meta[ $id ]['_edd_pending_verification'] ) );
		Functions\when( 'edd_get_payment_completed_date' )->alias( $field( 'completed' ) );
		Functions\when( 'edd_get_payment_amount' )->justReturn( 10 );
		Functions\when( 'edd_get_payment_currency_code' )->justReturn( 'EUR' );
		Functions\when( 'edd_get_payment_tax' )->justReturn( 0 );
		Functions\when( 'edd_get_customer_by' )->justReturn( false );
		Functions\when( 'edd_get_payment_meta' )->alias( fn ( int $id, string $key ) => $this->payments[ $id ]['meta'][ $key ] ?? '' );
		Functions\when( 'edd_update_payment_meta' )->alias(
			function ( int $id, string $key, $value ): bool {
				$this->payments[ $id ]['meta'][ $key ] = $value;

				return true;
			}
		);
		Functions\when( 'edd_get_payment_meta_cart_details' )->alias(
			fn ( int $id ): array => array_map(
				static fn ( int $item_id, array $item ): array => array(
					'id'            => $item['id'],
					'order_item_id' => $item_id,
				),
				array_keys( $this->payments[ $id ]['items'] ),
				array_values( $this->payments[ $id ]['items'] )
			)
		);
		Functions\when( 'edd_get_order_items' )->alias(
			fn ( array $query ): array => array_map(
				static fn ( int $id ) => (object) array( 'id' => (string) $id ),
				array_keys( array_filter( $this->payments[ $query['order_id'] ]['items'], static fn ( array $item ): bool => $item['status'] === $query['status'] ) )
			)
		);
		Functions\when( 'edd_get_orders' )->alias(
			fn ( array $query ): array => array_map(
				static fn ( int $id ) => (object) array( 'id' => (string) $id ),
				array_keys(
					array_filter(
						$this->payments,
						static function ( array $payment ) use ( $query ): bool {
							$meta = $query['meta_query'][0] ?? null;

							return ( ! isset( $query['user_id'] ) || $payment['user_id'] === $query['user_id'] )
								&& ( ! isset( $query['email'] ) || $payment['email'] === $query['email'] )
								&& ( null === $meta || ( $payment['meta'][ $meta['key'] ] ?? '' ) === $meta['value'] );
						}
					)
				)
			)
		);
	}

	/** @param array<mixed> $args */
	private function run( string $hook, array $args ): void {
		$jobs = array(
			UserSync::HOOK_PUSH               => array( $this->world->users, 'push' ),
			UserSync::HOOK_PULL               => array( $this->world->users, 'pull' ),
			UserSync::HOOK_REGISTER           => array( $this->world->users, 'register_user' ),
			UserSync::HOOK_CONFIRM_EMAIL      => array( $this->world->users, 'confirm_email' ),
			'switchyard_batch_push_user'      => array( $this->world->users, 'push' ),
			GuestSync::HOOK                   => array( $this->world->guests, 'push' ),
			'switchyard_settle_order_tags'    => array( $this->store, 'settle_order_tags' ),
			'switchyard_sync_order_contact'   => array( $this->store, 'sync_order_contact' ),
			'switchyard_sync_payment'         => array( $this->edd, 'sync_payment' ),
			'switchyard_settle_payment_tags'  => array( $this->edd, 'settle_payment_tags' ),
			'switchyard_settle_edd_user'      => array( $this->edd, 'settle_user_payments' ),
			'switchyard_email_confirmed'      => array( $this->edd, 'on_user_verified' ),
			'switchyard_apply_tags_async'     => array( $this->world->users, 'apply_tags_creating_contact' ),
			'switchyard_remove_tags_async'    => array( $this->world->tags, 'remove_tags' ),
			'switchyard_moving_kept_tags'     => array( $this->world->purchases, 'on_kept_tags_moving' ),
			'switchyard_refresh_user_tags'    => array( $this->world->tags, 'load_tags' ),
		);

		if ( isset( $jobs[ $hook ] ) ) {
			$jobs[ $hook ]( ...$args );
		}
	}

	public function run_held_jobs(): void {
		$this->hold_jobs = false;

		foreach ( $this->held as $job ) {
			$this->run( $job[0], $job[1] );
		}

		$this->held = array();
	}

	public function user( int $id, string $email ): WP_User {
		$user             = new WP_User();
		$user->ID         = $id;
		$user->user_email = $email;

		$this->users[ $id ] = $user;

		return $user;
	}

	/**
	 * A user who was linked to their contact before email confirmation existed.
	 *
	 * @param list<string> $tags
	 */
	public function linked_user( int $id, string $email, array $tags = array() ): void {
		$this->user( $id, $email );

		$this->crm->contacts[ $email ] = 'C' . $id;
		$this->crm->tags[ 'C' . $id ]  = $tags;

		$this->user_meta[ $id ][ ContactResolver::META_CONTACT_ID ] = 'C' . $id;
		$this->user_meta[ $id ]['switchyard_tags']                  = $tags;
	}

	/** @param list<int> $product_ids */
	public function checkout( int $id, int $user_id, string $email, array $product_ids ): void {
		$order          = new WC_Order();
		$order->id      = $id;
		$order->user_id = $user_id;
		$order->email   = $email;

		foreach ( $product_ids as $product_id ) {
			$order->items[] = new WC_Order_Item_Product( $id * 100 + $product_id, $product_id );
		}

		$order->save();

		$this->store->on_order_placed( $id );
	}

	public function move( int $id, string $status, bool $payment_complete = false ): void {
		$order         = clone WC_Order::$stored[ $id ];
		$from          = $order->status;
		$order->status = $status;

		if ( null === $order->paid && ( $payment_complete || $order->is_paid() ) ) {
			$order->paid = new DateTime();
		}

		$order->save();

		$this->store->on_status_changed( $id, $from, $status, $order );

		if ( $payment_complete && method_exists( $this->store, 'on_payment_complete' ) ) {
			$this->store->on_payment_complete( $id );
		}
	}

	public function refund( int $id ): void {
		$this->move( $id, 'refunded' );
		$this->store->on_refund( $id, $id + 1000 );
	}

	public function refund_product( int $id, int $product_id ): void {
		WC_Order::$stored[ $id ]->refunded[ $id * 100 + $product_id ] = -1;

		$this->store->on_refund( $id, $id + 1000 );
	}

	/**
	 * @param list<int> $download_ids
	 * @param int|null  $session Who is logged in, when that isn't the user EDD puts the payment on.
	 */
	public function edd_buy( int $id, int $user_id, string $email, array $download_ids, ?int $session = null ): void {
		$this->edd_checkout( $id, $user_id, $email, $download_ids, $session );
		$this->edd_move( $id, 'complete' );
	}

	/**
	 * @param list<int> $download_ids
	 * @param int|null  $session Who is logged in, when that isn't the user EDD puts the payment on.
	 */
	public function edd_checkout( int $id, int $user_id, string $email, array $download_ids, ?int $session = null ): void {
		$items = array();

		foreach ( $download_ids as $download_id ) {
			$items[ $id * 100 + $download_id ] = array(
				'id'     => $download_id,
				'status' => 'pending',
			);
		}

		$this->payments[ $id ] = array(
			'status'    => 'pending',
			'user_id'   => $user_id,
			'email'     => $email,
			'completed' => '',
			'items'     => $items,
			'meta'      => array(),
		);

		$this->session = $session ?? $user_id;

		if ( method_exists( $this->edd, 'on_payment_built' ) ) {
			$this->edd->on_payment_built( $id );
		}

		$this->session = 0;
	}

	/** Like EDD, it only completes a payment once, whatever happens to it later. */
	public function edd_move( int $id, string $to ): void {
		$from = $this->payments[ $id ]['status'];

		$this->payments[ $id ]['status'] = $to;
		$this->edd_status_changed( $id, $to, $from );

		if ( 'complete' === $to && '' === $this->payments[ $id ]['completed'] ) {
			$this->payments[ $id ]['completed'] = '2026-01-01 00:00:00';
			$this->edd->on_complete( $id );
		}
	}

	private function edd_status_changed( int $id, string $to, string $from ): void {
		if ( method_exists( $this->edd, 'on_status_changed' ) ) {
			$this->edd->on_status_changed( $id, $to, $from );
		}
	}

	/** Someone registers with an address that has orders, or a guest uses the address of an account. */
	public function edd_set_pending( int $user_id ): void {
		$this->user_meta[ $user_id ]['_edd_pending_verification'] = '1';
	}

	/** What EDD does with the guest orders under a user's address, on verification or, before 3.7.1, at once. */
	public function edd_attach( int $user_id ): void {
		foreach ( $this->payments as $id => $payment ) {
			if ( 0 === $payment['user_id'] && 0 === strcasecmp( $payment['email'], $this->users[ $user_id ]->user_email ) ) {
				$this->payments[ $id ]['user_id'] = $user_id;
			}
		}
	}

	/** Like EDD, it hands the user the guest orders under their address before the hook reaches the plugin. */
	public function edd_verify( int $user_id ): void {
		unset( $this->user_meta[ $user_id ]['_edd_pending_verification'] );

		$this->edd_attach( $user_id );

		if ( method_exists( $this->edd, 'on_user_verified' ) ) {
			$this->edd->on_user_verified( $user_id );
		}
	}

	/** Refunds one download, or the whole payment. Like EDD 3, it calls the same hook for both. */
	public function edd_refund( int $id, ?int $download_id = null ): void {
		foreach ( $this->payments[ $id ]['items'] as $item_id => $item ) {
			if ( null === $download_id || $item['id'] === $download_id ) {
				$this->payments[ $id ]['items'][ $item_id ]['status'] = 'refunded';
			}
		}

		$left = array_filter( $this->payments[ $id ]['items'], static fn ( array $item ): bool => 'refunded' !== $item['status'] );

		$from = $this->payments[ $id ]['status'];
		$to   = empty( $left ) ? 'refunded' : 'partially_refunded';

		$this->payments[ $id ]['status'] = $to;
		$this->edd_status_changed( $id, $to, $from );
		$this->edd->on_refund( (object) array( 'ID' => $id ) );
	}

	/** @return list<string> */
	public function user_tags( int $user_id ): array {
		return $this->sorted( $this->user_meta[ $user_id ]['switchyard_tags'] ?? array() );
	}

	/** @return list<string> */
	public function contact_tags( string $contact_id ): array {
		return $this->sorted( $this->crm->tags[ $contact_id ] ?? array() );
	}

	/**
	 * @param array<string> $tags
	 * @return list<string>
	 */
	private function sorted( array $tags ): array {
		$tags = array_map( 'strval', array_values( $tags ) );
		sort( $tags );

		return $tags;
	}
}
