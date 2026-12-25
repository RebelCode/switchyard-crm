<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Switchyard\Logger\Logger;
use Switchyard\Sync\ContactResolver;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use WC_Order;

/**
 * Every tag belongs to the orders that give it, whichever store, status or
 * account they came through, and goes when the last of them is refunded.
 */
final class PurchaseTagsTest extends TestCase {

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		$this->open_shop( false );
	}

	private function open_shop( bool $lists_only ): void {
		$this->shop           = new Shop( $this->createMock( Logger::class ), $lists_only );
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
		$this->shop->products = array(
			1 => array( '10' ),
			2 => array( '20' ),
		);
	}

	private function buy( int $id, int $user_id, int $product_id, string $status = 'processing' ): void {
		$this->shop->checkout( $id, $user_id, 'buyer@example.com', array( $product_id ) );
		$this->shop->move( $id, $status, true );
	}

	/** @return array<string, array{0: bool}> */
	public function crm_kinds(): array {
		return array(
			'tags'       => array( false ),
			'lists only' => array( true ),
		);
	}

	/** @return array<string, array{0: bool}> */
	public function profile_sync(): array {
		return array(
			'new address synced'     => array( true ),
			'new address not synced' => array( false ),
		);
	}

	/**
	 * @dataProvider profile_sync
	 */
	public function test_an_edd_refund_takes_the_tags_from_a_buyer_who_changed_email( bool $synced ): void {
		$this->shop->user( 4, 'first@example.com' );
		$this->shop->edd_buy( 70, 4, 'first@example.com', array( 2 ) );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'N1' ) );

		$this->shop->users[4]->user_email = 'second@example.com';

		if ( $synced ) {
			$this->shop->world->users->push( 4 );
		}

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );

		$this->shop->users[4]->user_email = 'first@example.com';
		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame( 'N1', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_an_edd_refund_untags_a_guest(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
	}

	/** Someone who registered with the buyer's address, and hasn't shown EDD that it is theirs. */
	private function pending_account(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_set_pending( 4 );
		$this->shop->crm->contacts['buyer@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                    = array( '99' );
	}

	/**
	 * @dataProvider crm_kinds
	 */
	public function test_an_edd_payment_gives_an_account_awaiting_verification_nothing( bool $lists_only ): void {
		$this->open_shop( $lists_only );
		$this->shop->options['refund_tags'] = array( '99' );
		$this->pending_account();

		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20', '99' ), $this->shop->contact_tags( 'C1' ) );

		$this->shop->edd_move( 70, 'revoked' );
		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: int}> */
	public function attached_orders(): array {
		return array(
			'tags, attached at checkout'      => array( false, 4 ),
			'tags, attached on verification'  => array( false, 0 ),
			'lists, attached at checkout'     => array( true, 4 ),
			'lists, attached on verification' => array( true, 0 ),
		);
	}

	/**
	 * @dataProvider attached_orders
	 */
	public function test_an_account_gets_its_edd_tags_once_verified_and_loses_them_on_a_refund( bool $lists_only, int $attached_to ): void {
		$this->open_shop( $lists_only );
		$this->pending_account();
		$this->shop->edd_buy( 70, $attached_to, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_buy( 71, $attached_to, 'buyer@example.com', array( 1, 2 ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->edd_verify( 4 );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * EDD's link verifies whichever address the account has by then, and leaves
	 * the payments it already attached where they are.
	 *
	 * @dataProvider crm_kinds
	 */
	public function test_an_account_that_verifies_another_address_gets_nothing_from_payments_it_did_not_make( bool $lists_only ): void {
		$this->open_shop( $lists_only );
		$this->shop->options['refund_tags'] = array( '99' );
		$this->pending_account();
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->edd_checkout( 72, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->users[4]->user_email = 'other@example.com';
		$this->shop->hold_jobs            = true;
		$this->shop->edd_verify( 4 );
		$this->shop->users[4]->user_email = 'buyer@example.com';
		$this->shop->run_held_jobs();
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'revoked' );
		$this->shop->edd_move( 70, 'complete' );
		$this->shop->edd_move( 72, 'complete' );
		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10', '20', '99' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_a_payment_counts_once_the_account_verifies_the_address_it_was_made_with(): void {
		$this->pending_account();
		$this->shop->edd_buy( 70, 4, 'Buyer@Example.com', array( 2 ) );

		$this->shop->users[4]->user_email = 'other@example.com';
		$this->shop->edd_verify( 4 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->users[4]->user_email = 'buyer@example.com';
		$this->shop->edd_set_pending( 4 );
		$this->shop->edd_verify( 4 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_verified_account_keeps_getting_tags_for_payments_with_another_billing_address(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'billing@example.com', array( 2 ) );
		$this->shop->edd_set_pending( 4 );
		$this->shop->edd_verify( 4 );
		$this->shop->edd_buy( 71, 4, 'billing@example.com', array( 1 ) );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'revoked' );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_an_account_cannot_keep_a_tag_because_of_a_payment_that_is_not_its_own(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_set_pending( 4 );

		// Paid, but its tags are still queued.
		$this->shop->hold_jobs = true;
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->hold_jobs = false;

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->run_held_jobs();
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_verified_account_gets_nothing_from_a_refunded_payment(): void {
		$this->pending_account();
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_refund( 70 );

		$this->shop->edd_verify( 4 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_an_account_that_awaits_verification_again_keeps_and_loses_its_own_tags(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->edd_set_pending( 4 );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_payment_an_earlier_version_tagged_an_unverified_account_for_is_still_taken_back(): void {
		$this->pending_account();
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->payments[70]['meta']           = array();
		$this->shop->user_meta[4]['switchyard_tags'] = array( '20' );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C1' ) );
	}

	public function test_a_partial_edd_refund_only_removes_the_refunded_downloads_tags(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1, 2 ) );

		$this->shop->edd_refund( 70, 2 );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->edd_refund( 70, 1 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_an_edd_refund_leaves_a_tag_another_payment_gives(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->edd_buy( 71, 0, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_an_edd_refund_leaves_a_tag_the_contact_already_had(): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10' ) );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->edd_refund( 70 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_an_edd_payment_tagged_by_an_earlier_version_still_loses_its_tags(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->payments[70]['meta'] = array();

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: string}> */
	public function undone_statuses(): array {
		return array(
			'revoked'   => array( 'revoked' ),
			'failed'    => array( 'failed' ),
			'cancelled' => array( 'cancelled' ),
			'abandoned' => array( 'abandoned' ),
		);
	}

	/**
	 * @dataProvider undone_statuses
	 */
	public function test_an_edd_payment_that_is_undone_loses_its_tags_until_it_is_paid_again( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_move( 70, $status );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );

		$this->shop->edd_move( 70, 'complete' );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider undone_statuses
	 */
	public function test_an_undone_edd_payment_does_not_keep_the_tags_of_another( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->edd_buy( 71, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_move( 70, $status );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider undone_statuses
	 */
	public function test_an_edd_payment_that_was_never_paid_takes_no_tags_away( string $status ): void {
		$this->shop->linked_user( 4, 'buyer@example.com', array( '10' ) );
		$this->shop->user_meta[4]['switchyard_tags'] = array( '10' );
		$this->shop->edd_checkout( 70, 4, 'buyer@example.com', array( 1 ) );

		$this->shop->edd_move( 70, $status );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	public function test_an_edd_payment_put_on_hold_before_it_was_synced_gets_its_tags_later(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->hold_jobs = true;
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->edd_move( 70, 'on_hold' );
		$this->shop->run_held_jobs();
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		$this->shop->edd_move( 70, 'complete' );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_partial_refund_of_an_order_on_hold_removes_the_products_tags(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->checkout( 50, 4, 'buyer@example.com', array( 1, 2 ) );
		$this->shop->move( 50, 'processing', true );
		$this->shop->move( 50, 'on-hold' );

		$this->shop->refund_product( 50, 2 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public function addresses(): array {
		return array(
			'WooCommerce, not confirmed' => array( false, false ),
			'WooCommerce, confirmed'     => array( false, true ),
			'EDD, not confirmed'         => array( true, false ),
			'EDD, confirmed'             => array( true, true ),
		);
	}

	/**
	 * @dataProvider addresses
	 */
	public function test_orders_under_an_address_only_count_for_an_account_that_confirmed_it( bool $edd, bool $confirmed ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );

		// A guest order from before orders kept a record of their contact.
		if ( $edd ) {
			$this->shop->edd_buy( 80, 0, 'other@example.com', array( 2 ) );
			$this->shop->payments[80]['meta'] = array();
			$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		} else {
			$this->shop->checkout( 80, 0, 'other@example.com', array( 2 ) );
			$this->shop->move( 80, 'processing', true );
			WC_Order::$stored[80]->meta = array( '_switchyard_synced' => 1 );
			$this->buy( 50, 4, 2 );
		}

		$this->shop->users[4]->user_email = 'other@example.com';

		if ( $confirmed ) {
			$this->shop->user_meta[4]['switchyard_confirmed_email'] = ContactResolver::email_hash( 'other@example.com' );
		}

		$edd ? $this->shop->edd_refund( 70 ) : $this->shop->refund( 50 );

		$this->assertSame( $confirmed ? array( '20' ) : array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( $confirmed ? array( '20' ) : array(), $this->shop->contact_tags( 'C4' ) );
	}

	/**
	 * @dataProvider store_statuses
	 */
	public function test_an_order_in_a_status_the_store_defined_counts_as_paid( string $first, string $second ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2, $first );
		$this->buy( 51, 4, 2, $second );

		$this->shop->refund( 50 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->refund( 51 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function store_statuses(): array {
		return array(
			'first order'  => array( 'awaiting-shipment', 'processing' ),
			'second order' => array( 'processing', 'awaiting-shipment' ),
			'both orders'  => array( 'awaiting-shipment', 'awaiting-shipment' ),
		);
	}

	public function test_an_order_moved_to_such_a_status_later_still_counts(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 4, 2 );
		$this->shop->move( 50, 'awaiting-shipment' );

		$this->shop->refund( 51 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider crm_kinds
	 */
	public function test_an_order_that_fails_after_a_dispute_hands_its_tag_on( bool $lists_only ): void {
		$this->open_shop( $lists_only );
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->move( 50, 'on-hold' );
		$this->buy( 51, 4, 2 );

		$this->shop->move( 50, 'failed' );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 51 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider mixed_orders
	 */
	public function test_a_tag_from_guest_and_user_orders_goes_with_the_last_of_them( bool $lists_only, int $first, int $second ): void {
		$this->open_shop( $lists_only );
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 0, 2 );

		$this->shop->refund( $first );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C4' ) );

		$this->shop->refund( $second );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: int, 2: int}> */
	public function mixed_orders(): array {
		return array(
			'tags, user order first'   => array( false, 50, 51 ),
			'tags, guest order first'  => array( false, 51, 50 ),
			'lists, user order first'  => array( true, 50, 51 ),
			'lists, guest order first' => array( true, 51, 50 ),
		);
	}

	public function test_a_guest_refund_reaches_the_user_linked_to_the_contact_at_once(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->buy( 50, 0, 2 );
		$this->shop->world->users->confirm_email( 4 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_tag_from_two_stores_goes_with_the_last_order(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );

		$this->shop->refund( 50 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
	}

	/** User 4's contact is merged into C9, and the CRM tells the site about it or doesn't. */
	private function merge_contact( bool $webhook ): void {
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->crm->tags['C9'] = array( '99' );
		$this->shop->crm->merge_contact( 'C4', 'C9' );

		if ( $webhook ) {
			$this->shop->world->resolver->resolve_by_email( 'buyer@example.com', 4 );
			$this->shop->world->tags->load_tags( 4 );
			$this->assertSame( array( '20', '99' ), $this->shop->user_tags( 4 ) );
		}
	}

	/** @return array<string, array{0: bool}> */
	public function webhooks(): array {
		return array(
			'user already linked to the new contact' => array( true ),
			'user still linked to the old one'       => array( false ),
		);
	}

	/**
	 * @dataProvider webhooks
	 */
	public function test_a_refund_after_the_contact_was_merged_takes_the_tag_from_the_contact_that_is_left( bool $webhook ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->merge_contact( $webhook );

		$this->shop->refund( 50 );
		$this->assertNotContains( '20', $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
	}

	/**
	 * @dataProvider webhooks
	 */
	public function test_a_tag_on_a_merged_contact_stays_until_the_last_order_for_it_is_refunded( bool $webhook ): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 4, 2 );
		$this->merge_contact( $webhook );

		if ( $webhook ) {
			$this->buy( 52, 4, 2 );
			$this->shop->refund( 51 );
			$this->assertSame( array( '20', '99' ), $this->shop->user_tags( 4 ) );
		}

		$this->shop->refund( 50 );
		$this->assertContains( '20', $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20', '99' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->refund( $webhook ? 52 : 51 );
		$this->assertNotContains( '20', $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_guest_refund_after_the_contact_was_merged_takes_the_tag_from_the_contact_that_is_left(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1 ) );
		$this->shop->crm->tags['C9'] = array( '99' );
		$this->shop->crm->merge_contact( 'N1', 'C9' );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_guest_refund_after_a_merge_leaves_a_tag_their_other_order_gives(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1, 2 ) );
		$this->shop->edd_buy( 71, 0, 'guest@example.com', array( 2 ) );
		$this->shop->crm->merge_contact( 'N1', 'C9' );

		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->edd_refund( 71 );
		$this->assertSame( array(), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_refund_after_the_contact_was_deleted_takes_the_tag_from_the_user(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->crm->gone['C4'] = true;
		$this->shop->crm->contacts   = array();

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	/**
	 * The buyer is a guest, a user linked to their contact from before addresses
	 * were confirmed, or a user whose contact was found by their address.
	 *
	 * @return array<string, array{0: string, 1: bool, 2: bool, 3: string, 4: list<string>, 5: list<string>, 6: list<string>}>
	 */
	public function refunds(): array {
		$table = array();

		foreach ( array( 'guest', 'linked', 'found' ) as $buyer ) {
			foreach ( 'guest' === $buyer ? array( false ) : array( true, false ) as $confirmed ) {
				$name = $buyer . ( $confirmed ? ', confirmed' : '' );

				// A linked user has what their contact has, so they lose it along with that.
				$user = 'found' === $buyer ? array( '20' ) : array();

				foreach ( array( 'found', 'empty', 'failed' ) as $lookup ) {
					$table[ "$name, contact there, lookup $lookup" ] = array( $buyer, $confirmed, false, $lookup, array(), array( '99' ), array( '99' ) );
				}

				// Nobody has shown that the address this contact goes by is theirs.
				if ( 'linked' === $buyer && ! $confirmed ) {
					foreach ( array( 'found', 'empty', 'failed' ) as $lookup ) {
						$table[ "$name, contact gone, lookup $lookup" ] = array( $buyer, $confirmed, true, $lookup, array(), array( '20', '99' ), array( '20', '99' ) );
					}

					continue;
				}

				$table[ "$name, contact gone, lookup found" ]  = array( $buyer, $confirmed, true, 'found', array(), array( '99' ), array( '99' ) );
				$table[ "$name, contact gone, lookup empty" ]  = array( $buyer, $confirmed, true, 'empty', array(), array( '20', '99' ), array( '20', '99' ) );
				$table[ "$name, contact gone, lookup failed" ] = array( $buyer, $confirmed, true, 'failed', $user, array( '20', '99' ), array( '99' ) );
			}
		}

		return $table;
	}

	/**
	 * @dataProvider refunds
	 *
	 * @param list<string> $user    What the user has after the refund.
	 * @param list<string> $contact What the contact has, or the one it was merged into.
	 * @param list<string> $later   What that contact has once the CRM answers again and the order is looked at again.
	 */
	public function test_who_loses_a_refunded_tag( string $buyer, bool $confirmed, bool $gone, string $lookup, array $user, array $contact, array $later ): void {
		$user_id    = 'guest' === $buyer ? 0 : 4;
		$contact_id = 'linked' === $buyer ? 'C4' : 'N1';

		if ( 'linked' === $buyer ) {
			$this->shop->linked_user( 4, 'buyer@example.com' );
		} elseif ( 'found' === $buyer ) {
			$this->shop->user( 4, 'buyer@example.com' );
		}

		$this->shop->edd_buy( 70, $user_id, 'buyer@example.com', array( 2 ) );
		$this->shop->crm->tags[ $contact_id ][] = '99';

		// Someone else, who was given the tag by hand.
		$this->shop->crm->contacts['other@example.com'] = 'C8';
		$this->shop->crm->tags['C8']                    = array( '20' );

		if ( $confirmed ) {
			$this->shop->world->resolver->confirm_email( 4 );
		}

		if ( $gone ) {
			$this->shop->crm->merge_contact( $contact_id, 'C9' );
			$contact_id = 'C9';
		}

		if ( 'empty' === $lookup ) {
			unset( $this->shop->crm->contacts['buyer@example.com'] );
		}

		$this->shop->crm->lookups_down = 'failed' === $lookup;
		$this->shop->edd_refund( 70 );
		$this->assertSame( $user, $this->shop->user_tags( 4 ) );
		$this->assertSame( $contact, $this->shop->contact_tags( $contact_id ) );

		$this->shop->crm->lookups_down = false;
		$this->shop->edd->settle_payment_tags( 70 );
		$this->assertSame( array(), array_diff( $this->shop->user_tags( 4 ), array( '99' ) ) );
		$this->assertSame( $later, $this->shop->contact_tags( $contact_id ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C8' ) );

		if ( $gone ) {
			$this->assertNotSame( 'C4', $this->shop->world->resolver->cached_id( 4 ) );
			$this->assertNotSame( 'N1', $this->shop->world->resolver->writable_contact( 4 ) );
		}
	}

	public function test_a_refund_is_not_settled_while_the_crm_finds_a_contact_it_no_longer_has(): void {
		$this->shop->edd_buy( 70, 0, 'guest@example.com', array( 1 ) );
		$this->shop->crm->tags['C9'] = array( '99' );
		$this->shop->crm->merge_contact( 'N1', 'C8' );
		$this->shop->crm->merge_contact( 'C8', 'C9' );

		// An index that is behind.
		$this->shop->crm->contacts['guest@example.com'] = 'C8';
		$this->shop->edd_refund( 70 );
		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( 'C9' ) );

		$this->shop->crm->contacts['guest@example.com'] = 'C9';
		$this->shop->edd->settle_payment_tags( 70 );
		$this->assertSame( array( '99' ), $this->shop->contact_tags( 'C9' ) );
	}

	/** @return array<string, array{0: bool}> */
	public function links(): array {
		return array(
			'linked'     => array( true ),
			'not linked' => array( false ),
		);
	}

	/**
	 * @dataProvider links
	 */
	public function test_a_refund_after_a_merge_cannot_reach_someone_else_by_their_address( bool $linked ): void {
		if ( $linked ) {
			$this->shop->linked_user( 4, 'own@example.com' );
		} else {
			$this->shop->user( 4, 'own@example.com' );
		}

		$this->shop->edd_buy( 70, 4, 'victim@example.com', array( 2 ) );
		$this->shop->crm->gone[ $linked ? 'C4' : 'N1' ]  = true;
		$this->shop->crm->contacts['victim@example.com'] = 'C9';
		$this->shop->crm->tags['C9']                     = array( '20' );
		$this->shop->users[4]->user_email                = 'victim@example.com';

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_refund_after_a_merge_finds_the_contact_by_the_address_it_was_tagged_under(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->shop->world->resolver->confirm_email( 4 );
		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 2 ) );
		$this->shop->users[4]->user_email = 'new@example.com';
		$this->shop->crm->merge_contact( 'C4', 'C9' );

		$this->shop->edd_refund( 70 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_404_for_a_tag_is_not_taken_for_a_missing_contact(): void {
		$logger = $this->createMock( Logger::class );
		$logger->expects( $this->once() )->method( 'error' )->with( 'Could not remove tags.' );

		$this->shop           = new Shop( $logger );
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
		$this->shop->products = array( 2 => array( '20' ) );
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->crm->tags_missing = true;

		$this->shop->move( 50, 'refunded' );

		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_after_a_merge_leaves_the_contact_of_an_address_the_user_has_not_confirmed(): void {
		$this->shop->user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->shop->crm->contacts['other@example.com'] = 'C9';
		$this->shop->crm->tags['C9']                    = array( '20' );
		$this->shop->crm->gone['N1']                    = true;
		$this->shop->users[4]->user_email               = 'other@example.com';

		unset( $this->shop->crm->contacts['buyer@example.com'] );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C9' ) );
	}

	public function test_a_refunded_order_does_not_hold_on_to_a_tag_the_crm_could_not_remove(): void {
		$this->shop->linked_user( 4, 'buyer@example.com' );
		$this->buy( 50, 4, 2 );
		$this->buy( 51, 4, 2 );

		$this->shop->edd_buy( 70, 4, 'buyer@example.com', array( 1 ) );
		$this->shop->crm->down = true;
		$this->shop->refund( 50 );
		$this->shop->crm->down = false;
		$this->shop->refund( 51 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'C4' ) );
	}
}
