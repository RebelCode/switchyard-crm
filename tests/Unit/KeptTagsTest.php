<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Switchyard\Logger\Logger;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;

/**
 * A user who changes address before confirming it takes the tags they earned to
 * the contact they end up linked to. After that the CRM decides, as usual.
 */
final class KeptTagsTest extends TestCase {

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		$this->open_shop( false );
	}

	private function open_shop( bool $lists_only ): void {
		$this->shop           = new Shop( $this->createMock( Logger::class ), $lists_only );
		$this->shop->options  = array( 'remove_tags_on_refund' => true );
		$this->shop->products = array( 2 => array( '20' ) );
	}

	/** User 4 pays for product 2 as first@example.com, which may already have a contact. */
	private function buy( bool $contact_exists ): void {
		if ( $contact_exists ) {
			$this->shop->crm->contacts['first@example.com'] = 'C1';
			$this->shop->crm->tags['C1']                    = array();
		}

		$this->shop->user( 4, 'first@example.com' );
		$this->shop->checkout( 50, 4, 'first@example.com', array( 2 ) );
		$this->shop->move( 50, 'processing', true );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( $contact_exists ? 'C1' : 'N1' ) );

		$this->shop->users[4]->user_email = 'second@example.com';
	}

	/** Links user 4 to C2, the contact of their new address. */
	private function confirm_new_address(): void {
		$this->shop->crm->contacts['second@example.com'] = 'C2';
		$this->shop->world->users->confirm_email( 4 );
		$this->assertSame( 'C2', $this->shop->world->resolver->resolve( 4 ) );
	}

	/** @return array<string, array{0: bool, 1: bool}> */
	public function buyers(): array {
		return array(
			'tags, existing contact'  => array( false, true ),
			'tags, new contact'       => array( false, false ),
			'lists, existing contact' => array( true, true ),
			'lists, new contact'      => array( true, false ),
		);
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_purchase_tags_follow_the_buyer_to_their_new_contact( bool $lists_only, bool $contact_exists ): void {
		$this->open_shop( $lists_only );
		$this->buy( $contact_exists );
		$this->confirm_new_address();

		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C2' ) );

		$this->shop->refund( 50 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );

		if ( ! $lists_only ) {
			$this->assertSame( array(), $this->shop->contact_tags( $contact_exists ? 'C1' : 'N1' ) );
			$this->assertSame( array(), $this->shop->contact_tags( 'C2' ) );
		}
	}

	/**
	 * @dataProvider buyers
	 */
	public function test_the_tags_are_only_written_once( bool $lists_only, bool $contact_exists ): void {
		$this->open_shop( $lists_only );
		$this->buy( $contact_exists );
		$this->confirm_new_address();
		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C2' ) );

		$this->shop->crm->tags['C2'] = array();
		$this->shop->world->tags->load_tags( 4 );

		$this->assertSame( array(), $this->shop->contact_tags( 'C2' ) );
		$this->assertSame( $lists_only ? array( '20' ) : array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_tag_removed_from_the_same_contact_before_the_link_is_not_put_back(): void {
		$this->buy( true );
		$this->shop->users[4]->user_email = 'first@example.com';
		$this->shop->crm->tags['C1']      = array();
		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C1' ) );
	}

	/** @return array<string, array{0: string}> */
	public function failures(): array {
		return array(
			'the CRM is down'             => array( 'down' ),
			'the CRM did not store a tag' => array( 'forgets_tags' ),
		);
	}

	/**
	 * @dataProvider failures
	 */
	public function test_the_tags_stay_until_the_contact_has_them( string $failure ): void {
		$this->buy( true );
		$this->shop->crm->contacts['second@example.com'] = 'C2';
		$this->shop->hold_jobs                           = true;
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->world->resolver->resolve( 4 );

		$this->shop->crm->$failure = true;
		$this->shop->run_held_jobs();
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C2' ) );

		$this->shop->crm->$failure = false;
		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C2' ) );

		$this->shop->refund( 50 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C2' ) );
	}

	public function test_a_refund_leaves_a_tag_the_new_contact_already_had(): void {
		$this->buy( true );
		$this->shop->crm->tags['C2'] = array( '20' );
		$this->confirm_new_address();
		$this->shop->world->tags->load_tags( 4 );

		$this->shop->refund( 50 );

		$this->assertSame( array(), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C2' ) );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_refund_leaves_a_tag_that_was_not_from_the_order(): void {
		$this->shop->user( 4, 'first@example.com' );
		$this->shop->world->users->apply_tags_creating_contact( 4, array( '20' ) );
		$this->buy( false );
		$this->confirm_new_address();
		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C2' ) );

		$this->shop->refund( 50 );

		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C2' ) );
	}

	public function test_a_refund_under_the_new_address_leaves_the_tag_the_first_order_gives(): void {
		$this->buy( true );
		$this->shop->checkout( 51, 4, 'second@example.com', array( 2 ) );
		$this->shop->move( 51, 'processing', true );
		$this->shop->refund( 51 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->world->users->confirm_email( 4 );
		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'N1' ) );

		$this->shop->refund( 50 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'N1' ) );
	}

	public function test_a_refund_that_is_settled_after_the_tags_moved_still_removes_them(): void {
		$this->buy( true );
		$this->shop->hold_jobs = true;
		$this->confirm_new_address();
		$this->shop->refund( 50 );
		$this->shop->run_held_jobs();

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C2' ) );
	}

	public function test_a_guest_order_under_a_users_address_does_not_move_them_to_another_contact(): void {
		$this->shop->linked_user( 4, 'first@example.com' );
		$this->shop->users[4]->user_email = 'second@example.com';
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->checkout( 50, 4, 'second@example.com', array( 2 ) );
		$this->shop->move( 50, 'processing', true );

		$this->shop->checkout( 51, 0, 'second@example.com', array() );
		$this->shop->move( 51, 'processing', true );
		$this->shop->world->tags->load_tags( 4 );

		$this->assertSame( 'C4', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
	}

	public function test_buying_again_as_the_new_contact_before_the_next_login(): void {
		$this->buy( true );
		$this->shop->hold_jobs = true;
		$this->confirm_new_address();
		$this->shop->hold_jobs = false;
		$this->shop->held      = array();

		$this->shop->checkout( 51, 4, 'second@example.com', array( 2 ) );
		$this->shop->move( 51, 'processing', true );

		$this->shop->refund( 51 );
		$this->assertSame( array( '20' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '20' ), $this->shop->contact_tags( 'C2' ) );

		$this->shop->refund( 50 );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C1' ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C2' ) );
	}
}
