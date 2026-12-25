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
		return new Privacy( $this->shop->world->resolver, $this->shop->world->tags, $this->shop->world->purchases );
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

		// Only which tags to take back, and that they were given under the order's address.
		$this->assertStringNotContainsString( $contact_id, $erased );
		$this->assertStringNotContainsString( 'buyer@', $erased );
		$this->assertStringNotContainsString( hash( 'sha256', 'buyer@example.com' ), $erased );
		$this->assertSame( 2, substr_count( $erased, '"contacts":{"":["10"]},"users":[]' ) );
		$this->assertSame( 2, substr_count( $erased, '"buyer":0' ) );
		$this->assertSame( 2, substr_count( $kept, '"_switchyard_tagged_contact":"N' ) );

		$this->shop->crm->applied = array();
		$this->shop->move( 50, 'completed' );
		$this->assertSame( array(), $this->shop->crm->applied );
	}

	/** A linked user who has confirmed their address, or a guest. */
	private function buyer( int $user_id ): void {
		if ( $user_id > 0 ) {
			$this->shop->linked_user( $user_id, 'buyer@example.com' );
			$this->shop->world->resolver->confirm_email( $user_id );
		}
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_a_refund_after_an_erasure_takes_the_tags_back( int $user_id, string $contact_id ): void {
		$this->buyer( $user_id );
		$this->buy( $user_id );
		$this->shop->crm->tags[ $contact_id ][] = '99';
		$this->privacy()->erase( 'buyer@example.com' );

		$this->shop->refund( 50 );
		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( $contact_id ), 'The other order still gives it.' );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( $contact_id ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( $user_id > 0 ? 'N1' : 'N2' ), 'Someone else.' );
		$this->assertStringNotContainsString( $contact_id, (string) json_encode( array( WC_Order::$stored[50]->meta, $this->shop->payments[70]['meta'] ) ) );
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_an_order_after_an_erasure_shares_its_tags_with_the_erased_one( int $user_id, string $contact_id ): void {
		$this->buyer( $user_id );
		$this->shop->edd_buy( 70, $user_id, 'buyer@example.com', array( 1 ) );
		$this->privacy()->erase( 'buyer@example.com' );
		$this->shop->edd_buy( 71, $user_id, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( $contact_id ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->contact_tags( $contact_id ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_after_an_erasure_leaves_a_contact_the_order_did_not_find_by_its_address(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'victim@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->crm->contacts['victim@example.com'] = 'C9';
		$this->shop->crm->tags['C9']                     = array( '10' );
		$this->privacy()->erase( 'buyer@example.com' );

		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_refund_after_the_store_anonymised_the_order_does_nothing(): void {
		$this->shop->edd_buy( 70, 0, 'buyer@example.com', array( 1 ) );
		$this->privacy()->erase( 'buyer@example.com' );
		$this->shop->payments[70]['email'] = 'deleted@site.invalid';

		$this->shop->edd_refund( 70 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
	}

	public function test_an_erased_order_that_is_paid_again_is_recorded_again(): void {
		$this->shop->edd_buy( 70, 0, 'buyer@example.com', array( 1 ) );
		$this->privacy()->erase( 'buyer@example.com' );
		$this->shop->edd_move( 70, 'revoked' );
		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );

		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
		$this->assertCount( 1, $this->shop->world->purchases->personal_data( 0, 'buyer@example.com', '' ) );
	}

	public function test_the_eraser_runs_before_the_stores_own(): void {
		$erasers = $this->privacy()->register_eraser( array( 'woocommerce-customer-orders' => array() ) );

		$this->assertSame( array( 'switchyard-crm', 'woocommerce-customer-orders' ), array_keys( $erasers ) );
	}
}
