<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Switchyard\Logger\Logger;
use Switchyard\Privacy;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use WC_Order;

final class OrderPrivacyTest extends TestCase {

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		$this->shop           = new Shop( $this->createMock( Logger::class ) );
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
		$this->shop->products = array( 1 => array( '10' ) );

		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';

			public function esc_like( string $text ): string {
				return $text;
			}

			/** @param mixed ...$args */
			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function get_results( string $query ): array {
				return array();
			}

			public function get_var( string $query ): ?string {
				return null;
			}

			public function query( string $query ): int {
				return 0;
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );

		parent::tearDown();
	}

	private function privacy(): Privacy {
		return new Privacy( $this->shop->world->resolver, $this->shop->world->tags, $this->shop->world->purchases, $this->shop->world->queue );
	}

	/** An order in each store, and one in each from someone else. */
	private function buy( int $user_id ): void {
		foreach ( array( array( 0, $user_id, 'buyer@example.com' ), array( 1, 0, 'other@example.com' ) ) as list( $offset, $buyer, $email ) ) {
			$this->shop->checkout( 50 + $offset, $buyer, $email, array( 1 ) );
			$this->shop->move( 50 + $offset, 'processing', true );
			$this->shop->edd_buy( 70 + $offset, $buyer, $email, array( 1 ) );
		}
	}

	/** @return array<string, array{0: int, 1: string}> */
	public function buyers(): array {
		return array(
			'user'  => array( 4, 'C4' ),
			'guest' => array( 0, 'N1' ),
		);
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_the_export_lists_what_the_orders_recorded( int $user_id, string $contact_id ): void {
		if ( $user_id > 0 ) {
			$this->shop->linked_user( $user_id, 'buyer@example.com' );
		}

		$this->buy( $user_id );

		$orders = array_filter(
			$this->privacy()->export( 'buyer@example.com' )['data'],
			static fn ( array $group ): bool => 'switchyard-crm-orders' === $group['group_id']
		);

		$this->assertSame(
			array(
				'switchyard-crm-woocommerce-50' => array( '50', $contact_id, '10' ),
				'switchyard-crm-edd-70'         => array( '70', $contact_id, '10' ),
			),
			array_map( static fn ( array $group ): array => array_column( $group['data'], 'value' ), array_column( $orders, null, 'item_id' ) )
		);
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_the_eraser_clears_the_orders_without_tagging_the_person_again( int $user_id, string $contact_id ): void {
		if ( $user_id > 0 ) {
			$this->shop->linked_user( $user_id, 'buyer@example.com' );
		}

		$this->buy( $user_id );

		$this->assertTrue( $this->privacy()->erase( 'buyer@example.com' )['items_removed'] );

		$erased = (string) json_encode( array( WC_Order::$stored[50]->meta, $this->shop->payments[70]['meta'] ) );
		$kept   = (string) json_encode( array( WC_Order::$stored[51]->meta, $this->shop->payments[71]['meta'] ) );

		$this->assertStringNotContainsString( '"' . $contact_id . '"', $erased );
		$this->assertStringNotContainsString( '"10"', $erased );
		$this->assertSame( 2, substr_count( $kept, '"_switchyard_tagged_contact":"N' ) );

		$this->shop->crm->applied = array();
		$this->shop->move( 50, 'completed' );
		$this->assertSame( array(), $this->shop->crm->applied );
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_a_refund_after_an_erasure_touches_no_contact( int $user_id, string $contact_id ): void {
		if ( $user_id > 0 ) {
			$this->shop->linked_user( $user_id, 'buyer@example.com' );
			$this->shop->world->resolver->confirm_email( $user_id );
		}

		$this->buy( $user_id );
		$this->privacy()->erase( 'buyer@example.com' );

		// The address of an order can change afterwards.
		$this->shop->payments[70]['email'] = 'other@example.com';

		$before = clone $this->shop->crm;
		$this->shop->refund( 50 );
		$this->shop->edd_refund( 70 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( $contact_id ) );
		$this->assertSame( array(), $this->shop->crm->removed_from );
		$this->assertEquals( $before, $this->shop->crm );
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_the_eraser_says_when_a_refund_can_no_longer_take_tags_back( int $user_id ): void {
		if ( $user_id > 0 ) {
			$this->shop->linked_user( $user_id, 'buyer@example.com' );
		}

		$this->buy( $user_id );

		$messages = $this->privacy()->erase( 'buyer@example.com' )['messages'];

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'by hand', $messages[0] );
		$this->assertStringNotContainsString( 'buyer', $messages[0] );
		$this->assertSame( array(), $this->privacy()->erase( 'buyer@example.com' )['messages'], 'Already erased.' );
	}

	/** @return array<string, array{0: string}> */
	public function orders_without_tags(): array {
		return array(
			'no order'           => array( 'none' ),
			'order without tags' => array( 'untagged' ),
			'refunded order'     => array( 'refunded' ),
			'someone else\'s'    => array( 'other' ),
		);
	}

	/**
	 * @dataProvider orders_without_tags
	 */
	public function test_the_eraser_says_nothing_when_no_order_gave_tags( string $order ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );

		if ( 'none' !== $order ) {
			$this->shop->edd_buy( 70, 'other' === $order ? 0 : 4, 'other' === $order ? 'other@example.com' : 'buyer@example.com', array( 'untagged' === $order ? 2 : 1 ) );
		}

		if ( 'refunded' === $order ) {
			$this->shop->edd_refund( 70 );
		}

		$this->assertSame( array(), $this->privacy()->erase( 'buyer@example.com' )['messages'] );
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public function eraser_orders(): array {
		return array(
			'ours first, linked'      => array( true, true ),
			'ours last, linked'       => array( false, true ),
			'ours first, not linked'  => array( true, false ),
			'ours last, not linked'   => array( false, false ),
		);
	}

	/**
	 * WooCommerce empties the customer's address fields, which updates the profile.
	 *
	 * @dataProvider eraser_orders
	 */
	public function test_an_erasure_does_not_sync_the_person_again( bool $first, bool $linked ): void {
		$this->shop->field_map = array(
			'user_email' => array(
				'crm_field' => 'email',
				'type'      => 'text',
				'active'    => true,
			),
		);

		$linked ? $this->shop->linked_user( 4, 'buyer@example.com' ) : $this->shop->user( 4, 'buyer@example.com' );

		$users = $this->shop->world->users;
		$woo   = array(
			'woocommerce-customer-data' => array(
				'eraser_friendly_name' => 'WooCommerce',
				'callback'             => static function ( string $email, int $page ) use ( $users ): array {
					$users->on_profile_update( 4 );

					return array( $email, $page );
				},
			),
		);

		$erasers = $this->privacy()->register_eraser( $woo );
		$erasers = $users->hold_during_erasure( $first ? $erasers : array_reverse( $erasers, true ) );
		$before  = clone $this->shop->crm;

		$this->assertCount( 2, $erasers );

		foreach ( $erasers as $key => $eraser ) {
			$result = call_user_func( $eraser['callback'], 'buyer@example.com', 1 );

			$this->assertSame( 'switchyard-crm' === $key ? 'done' : 1, 'switchyard-crm' === $key ? array_key_last( $result ) : $result[1] );
		}

		$this->assertEquals( $before, $this->shop->crm );
		$this->assertArrayNotHasKey( 'switchyard_last_sync', $this->shop->user_meta[4] ?? array() );

		$users->on_profile_update( 4 );
		$this->assertNotEquals( $before, $this->shop->crm );
		$this->assertArrayHasKey( 'switchyard_last_sync', $this->shop->user_meta[4] );
	}

	public function test_the_eraser_runs_before_the_stores_own(): void {
		$erasers = $this->privacy()->register_eraser( array( 'woocommerce-customer-orders' => array() ) );

		$this->assertSame( array( 'switchyard-crm', 'woocommerce-customer-orders' ), array_keys( $erasers ) );
	}
}
