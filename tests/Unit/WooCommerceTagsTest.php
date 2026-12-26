<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use DateTime;
use ReflectionProperty;
use Switchyard\Logger\Logger;
use Switchyard\Sync\ContactResolver;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use WC_Order;

final class WooCommerceTagsTest extends TestCase {

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		$this->shop           = new Shop( $this->createMock( Logger::class ) );
		$this->shop->products = array(
			1 => array( '10' ),
			2 => array( '20' ),
		);
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
	}

	public function test_an_unpaid_order_syncs_the_contact_but_gives_no_tags(): void {
		$this->shop->user( 4, 'buyer@example.com' );

		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'on-hold' );

		$this->assertCount( 1, $this->shop->crm->added );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
	}

	public function test_an_unpaid_guest_order_gives_no_tags(): void {
		$this->shop->checkout( 50, 0, 'guest@example.com', array( 1 ) );
		$this->shop->move( 50, 'cancelled' );

		$this->assertCount( 1, $this->shop->crm->added );
		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
	}

	/**
	 * @dataProvider paid_statuses
	 */
	public function test_a_paid_order_gives_its_tags( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );

		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->move( 50, $status, true );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: string}> */
	public function paid_statuses(): array {
		return array(
			'processing'                 => array( 'processing' ),
			'straight to completed'      => array( 'completed' ),
			'a status the store defined' => array( 'awaiting-shipment' ),
		);
	}

	public function test_a_paid_guest_order_tags_the_contact(): void {
		$this->shop->checkout( 50, 0, 'guest@example.com', array( 1 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );

		$this->shop->move( 50, 'processing', true );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
	}

	public function test_an_order_gives_its_tags_only_once(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->world->tags->remove_tags( 4, array( '10' ) );
		$this->shop->move( 50, 'completed' );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_failed_write_is_tried_again_on_the_next_status_change(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->crm->down = true;
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->crm->down = false;
		$this->shop->move( 50, 'completed' );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_job_that_runs_after_the_order_was_cancelled_gives_nothing(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->hold_jobs = true;
		$this->shop->move( 50, 'processing', true );
		$this->shop->move( 50, 'cancelled' );
		$this->shop->run_held_jobs();

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider reversed_statuses
	 */
	public function test_reversing_a_paid_order_removes_the_tags_it_gave( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '99' ) );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '10', '99' ), $this->shop->user_tags( 4 ) );

		$this->shop->move( 50, $status );

		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: string}> */
	public function reversed_statuses(): array {
		return array(
			'cancelled' => array( 'cancelled' ),
			'refunded'  => array( 'refunded' ),
			'failed'    => array( 'failed' ),
		);
	}

	public function test_the_tags_stay_when_the_setting_is_off(): void {
		$this->shop->options = array();
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refunded_guest_order_untags_the_contact(): void {
		$this->shop->checkout( 50, 0, 'guest@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
	}

	public function test_a_tag_the_contact_already_had_survives_a_refund(): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10' ) );
		$this->shop->user_meta[4]['switchyard_tags'] = array();

		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_cancelling_an_unpaid_order_leaves_the_contacts_tags_alone(): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10' ) );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'cancelled' );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_tag_stays_until_the_last_paid_order_for_it_is_refunded(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );

		foreach ( array( 50, 51 ) as $id ) {
			$this->shop->checkout( $id, 4, 'buyer@example.com', array( 1 ) );
			$this->shop->move( $id, 'completed', true );
		}

		$this->shop->refund( 50 );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 51 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_a_partial_refund_only_removes_the_refunded_products_tags(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'completed', true );

		$this->shop->refund_product( 50, 2 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_an_order_paid_again_after_a_cancellation_gives_its_tags_again(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->move( 50, 'cancelled' );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->move( 50, 'processing' );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_an_order_tagged_by_an_earlier_version_still_loses_its_tags_on_refund(): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10', '99' ) );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );

		$order         = WC_Order::$stored[50];
		$order->status = 'processing';
		$order->paid   = new DateTime();
		$order->meta   = array( '_switchyard_synced' => 1700000000 );

		$this->shop->refund( 50 );

		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: string}> */
	public function unpaid_on_upgrade(): array {
		return array(
			'refunded in full'    => array( 'all' ),
			'refunded by product' => array( 'product' ),
		);
	}

	/**
	 * WooCommerce only gives a cash on delivery order a payment date when it is completed.
	 *
	 * @dataProvider unpaid_on_upgrade
	 */
	public function test_a_cash_on_delivery_order_from_an_earlier_version_loses_its_tags_on_refund( string $refund ): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10', '99' ) );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );

		WC_Order::$stored[50]->status = 'processing';
		WC_Order::$stored[50]->meta   = array( '_switchyard_synced' => 1700000000 );

		'all' === $refund ? $this->shop->refund( 50 ) : $this->shop->refund_product( 50, 1 );

		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: list<string>, 1: list<string>}> */
	public function undone_on_upgrade(): array {
		return array(
			'processing, cancelled'          => array( array( 'processing', 'cancelled' ), array( '99' ) ),
			'processing, failed'             => array( array( 'processing', 'failed' ), array( '99' ) ),
			'processing, refunded'           => array( array( 'processing', 'refunded' ), array( '99' ) ),
			'processing, on hold, cancelled' => array( array( 'processing', 'on-hold', 'cancelled' ), array( '99' ) ),
			'on hold, cancelled'             => array( array( 'on-hold', 'cancelled' ), array( '10', '99' ) ),
			'on hold, failed'                => array( array( 'on-hold', 'failed' ), array( '10', '99' ) ),
			'on hold, refunded'              => array( array( 'on-hold', 'refunded' ), array( '10', '99' ) ),
		);
	}

	/**
	 * @dataProvider undone_on_upgrade
	 *
	 * @param list<string> $statuses
	 * @param list<string> $left
	 */
	public function test_an_order_from_an_earlier_version_without_a_payment_date_goes_by_the_status_it_had( array $statuses, array $left ): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10', '99' ) );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );

		WC_Order::$stored[50]->status = (string) array_shift( $statuses );
		WC_Order::$stored[50]->meta   = array( '_switchyard_synced' => 1700000000 );

		foreach ( $statuses as $status ) {
			$this->shop->move( 50, $status );
		}

		$this->assertSame( $left, $this->shop->user_tags( 4 ) );
		$this->assertSame( $left, $this->shop->contact_tags( 'C4' ) );
	}

	public function test_an_order_that_was_refunded_without_ever_being_paid_takes_nothing(): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10', '99' ) );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'on-hold' );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10', '99' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_purchase_works_for_a_user_whose_email_belongs_to_another_contact(): void {
		$this->shop->user( 4, 'member@example.com' );
		$this->shop->crm->contacts['member@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                     = array( '10', '99' );

		$this->shop->checkout( 50, 4, 'member@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->world->tags->load_tags( 4 );

		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10', '20', '99' ), $this->shop->contact_tags( 'C1' ) );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_a_guest_refund_untags_the_contact_that_was_tagged_after_the_billing_email_changes(): void {
		$this->shop->crm->contacts['other@example.com'] = 'C2';
		$this->shop->crm->tags['C2']                    = array( '10' );

		$this->shop->checkout( 50, 0, 'guest@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );

		WC_Order::$stored[50]->email = 'other@example.com';
		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C2' ) );
	}

	/** User 4 buys product 1 as first@example.com (C1), then moves to second@example.com (C2). */
	private function buy_then_change_email(): void {
		$this->shop->crm->contacts = array(
			'first@example.com'  => 'C1',
			'second@example.com' => 'C2',
		);
		$this->shop->crm->tags     = array(
			'C1' => array( '99' ),
			'C2' => array( '10' ),
		);

		$this->shop->user( 4, 'first@example.com' );
		$this->shop->checkout( 50, 4, 'billing@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->users[4]->user_email = 'second@example.com';
	}

	public function test_a_refund_untags_the_contact_that_was_tagged_after_the_user_changes_email(): void {
		$this->buy_then_change_email();
		$this->shop->refund( 50 );

		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C2' ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_leaves_the_tags_of_the_contact_the_user_is_linked_to_now(): void {
		$this->buy_then_change_email();
		$this->shop->world->users->confirm_email( 4 );
		$this->assertSame( 'C2', $this->shop->world->resolver->cached_id( 4 ) );

		$this->shop->refund( 50 );

		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C2' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_an_order_that_tagged_another_contact_does_not_keep_the_first_ones_tag(): void {
		$this->buy_then_change_email();
		$this->shop->crm->tags['C2'] = array();
		$this->shop->checkout( 51, 4, 'billing@example.com', array( 1 ) );
		$this->shop->move( 51, 'processing', true );

		$this->shop->refund( 50 );

		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C2' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_paid_order_under_the_old_address_keeps_the_contacts_tag(): void {
		$this->buy_then_change_email();
		$this->shop->checkout( 51, 0, 'first@example.com', array( 1 ) );
		$this->shop->move( 51, 'processing', true );

		$this->shop->refund( 50 );

		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider crm_kinds
	 */
	public function test_a_refund_takes_the_tags_from_a_user_who_was_linked_after_buying( bool $lists_only ): void {
		$this->use_crm( $lists_only );
		$this->shop->user( 4, 'member@example.com' );
		$this->shop->crm->contacts['member@example.com'] = 'C1';

		$this->shop->checkout( 50, 4, 'member@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->world->users->push( 4 );
		$this->assertSame( 'C1', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool}> */
	public function crm_kinds(): array {
		return array(
			'tags'       => array( false ),
			'lists only' => array( true ),
		);
	}

	public function test_a_tag_the_contact_already_had_stays_with_a_user_linked_after_buying(): void {
		$this->shop->user( 4, 'member@example.com' );
		$this->shop->crm->contacts['member@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                     = array( '10' );

		$this->shop->checkout( 50, 4, 'member@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_linked_user_keeps_a_list_their_paid_guest_order_also_gives(): void {
		$this->use_crm( true );
		$this->shop->linked_user( 4, 'buyer@example.com' );

		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->checkout( 51, 0, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 51, 'processing', true );

		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_a_partial_refund_goes_by_the_tags_the_product_gave(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'completed', true );

		$this->shop->products = array(
			1 => array( '20' ),
			2 => array( '99' ),
		);
		$this->shop->refund_product( 50, 2 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_a_partial_refund_leaves_a_tag_that_every_order_gives(): void {
		$this->shop->options['purchase_tags'] = array( '20' );
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'completed', true );

		unset( $this->shop->options['purchase_tags'] );
		$this->shop->refund_product( 50, 2 );

		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_another_order_only_keeps_the_tags_it_gave(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );

		foreach ( array( 1, 2 ) as $product_id ) {
			$this->shop->checkout( 49 + $product_id, 4, 'buyer@example.com', array( $product_id ) );
			$this->shop->move( 49 + $product_id, 'completed', true );
		}

		$this->shop->products[2] = array( '10' );
		$this->shop->refund( 50 );

		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider new_buyers
	 */
	public function test_a_refund_takes_a_new_contact_off_the_list( int $user_id ): void {
		$this->use_crm( true );
		$this->shop->user( 4, 'member@example.com' );

		$email = $user_id > 0 ? 'member@example.com' : 'guest@example.com';
		$this->shop->checkout( 50, $user_id, $email, array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: int}> */
	public function new_buyers(): array {
		return array(
			'guest'                         => array( 0 ),
			'user with an unconfirmed email' => array( 4 ),
		);
	}

	/**
	 * @dataProvider sign_ups
	 *
	 * @param list<string> $left
	 */
	public function test_a_refund_takes_a_contact_made_at_sign_up_off_the_list( bool $edd, bool $mapped, int $minutes, array $left ): void {
		$this->use_crm( true );
		$this->shop->user( 4, 'member@example.com' );

		if ( $mapped ) {
			$this->shop->field_map = array(
				'user_email' => array(
					'crm_field' => 'email',
					'type'      => 'text',
					'active'    => true,
				),
			);
		}

		$this->shop->world->users->register_user( 4 );
		$this->next_request();

		if ( $minutes > 1 ) {
			$this->shop->user_meta[4]['switchyard_contact_id_created']['time'] = time() - 60 * $minutes;
		}

		if ( $edd ) {
			$this->shop->edd_checkout( 50, 4, 'member@example.com', array( 1 ) );
			$this->next_request();
			$this->shop->edd_move( 50, 'complete' );
		} else {
			$this->shop->checkout( 50, 4, 'member@example.com', array( 1 ) );
			$this->next_request();
			$this->shop->move( 50, 'processing', true );
		}

		$this->next_request();
		$this->assertCount( 1, $this->shop->crm->added );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$edd ? $this->shop->edd_refund( 50 ) : $this->shop->refund( 50 );

		$this->assertSame( $left, $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: bool, 2: int, 3: list<string>}> */
	public function sign_ups(): array {
		return array(
			'WooCommerce'                     => array( false, false, 1, array() ),
			'WooCommerce, address mapped'     => array( false, true, 1, array() ),
			'EDD'                             => array( true, false, 1, array() ),
			'EDD, address mapped'             => array( true, true, 1, array() ),
			'signed up well before the order' => array( false, true, 90, array( '10' ) ),
		);
	}

	public function test_someone_elses_order_does_not_count_a_contact_made_at_sign_up_as_its_own(): void {
		$this->use_crm( true );
		$this->shop->user( 4, 'member@example.com' );
		$this->shop->world->users->register_user( 4 );
		$this->next_request();
		$this->shop->crm->tags['N1'] = array( '10' );

		$this->shop->checkout( 50, 0, 'member@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
	}

	/** Forgets what the resolver only knows for the length of a request. */
	private function next_request(): void {
		foreach ( array( 'absent', 'created' ) as $name ) {
			$property = new ReflectionProperty( ContactResolver::class, $name );
			$property->setAccessible( true );
			$property->setValue( $this->shop->world->resolver, array() );
		}
	}

	public function test_a_refund_leaves_a_linked_users_contact_on_a_list_it_may_have_been_on(): void {
		$this->use_crm( true );
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10' ) );
		$this->shop->user_meta[4]['switchyard_tags'] = array( '99' );

		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '10', '99' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_leaves_an_existing_guest_contact_on_the_list(): void {
		$this->use_crm( true );
		$this->shop->crm->contacts['guest@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                    = array( '10' );

		$this->shop->checkout( 50, 0, 'guest@example.com', array( 1 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_a_contact_found_after_a_failed_lookup_does_not_count_as_new(): void {
		$this->use_crm( true );
		$this->shop->crm->contacts['guest@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                    = array( '10' );

		$this->shop->crm->lookups_down = true;
		$this->shop->checkout( 50, 0, 'guest@example.com', array( 1 ) );
		$this->assertCount( 1, $this->shop->crm->added );

		$this->shop->crm->lookups_down = false;
		$this->shop->move( 50, 'processing', true );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_a_refund_leaves_a_list_that_registration_gave(): void {
		$this->use_crm( true );
		$this->shop->settings['register_tags'] = array( '10' );
		$this->shop->world->settings->flush();
		$this->shop->user( 4, 'member@example.com' );

		Functions\when( 'update_option' )->justReturn( true );
		$this->shop->world->fields->save(
			array(
				'user_email' => array(
					'crm_field' => 'email',
					'type'      => 'text',
					'active'    => true,
				),
			)
		);

		$this->shop->world->users->register_user( 4 );
		$this->shop->checkout( 50, 4, 'member@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_leaves_a_list_that_an_order_status_gave_a_guest(): void {
		$this->use_crm( true );
		$this->shop->options['status_tags'] = array( 'on-hold' => array( '10' ) );

		$this->shop->checkout( 50, 0, 'guest@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'on-hold' );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '10', '20' ), $this->shop->contact_tags( 'N1' ) );

		$this->shop->refund( 50 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
	}

	public function test_a_list_from_an_earlier_version_is_only_removed_on_the_site(): void {
		$this->use_crm( true );
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10', '99' ) );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1 ) );

		$order         = WC_Order::$stored[50];
		$order->status = 'processing';
		$order->paid   = new DateTime();
		$order->meta   = array( '_switchyard_synced' => 1700000000 );

		$this->shop->refund( 50 );

		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( 'C4' ) );
	}

	private function use_crm( bool $lists_only ): void {
		$products = $this->shop->products;

		$this->shop           = new Shop( $this->createMock( Logger::class ), $lists_only );
		$this->shop->products = $products;
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
	}
}
