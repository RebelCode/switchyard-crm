<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use Switchyard\Logger\Logger;
use Switchyard\Privacy;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;

/**
 * A contact the sync created for a user takes their tags straight away, and
 * gives nothing back until the user confirms the address it was created for.
 */
final class ProvisionalLinkTest extends TestCase {

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'update_option' )->justReturn( true );

		$this->shop                            = new Shop( $this->createMock( Logger::class ) );
		$this->shop->settings['register_tags'] = array( '10' );
		$this->shop->options                   = array( 'remove_tags_on_refund' => true );
		$this->shop->products                  = array( 2 => array( '20' ) );
		$this->shop->world->settings->flush();
		$this->shop->world->fields->save(
			array(
				'first_name' => array(
					'crm_field' => 'nick',
					'type'      => 'text',
					'active'    => true,
				),
			)
		);

		$this->shop->user( 4, 'new@example.com' );
		$this->shop->world->users->register_user( 4 );

		$this->assertSame( array( '10' ), $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );

		$this->shop->crm->tags['N1'][]  = '99';
		$this->shop->crm->records['N1'] = array( 'nick' => 'Ace' );
	}

	private function buy(): void {
		$this->shop->checkout( 50, 4, $this->shop->users[4]->user_email, array( 2 ) );
		$this->shop->move( 50, 'processing', true );
	}

	public function test_nothing_is_read_back_before_the_email_is_confirmed(): void {
		$this->shop->world->tags->load_tags( 4 );
		$this->shop->world->users->pull( 4 );
		$this->shop->world->users->push( 4 );

		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assertArrayNotHasKey( 'first_name', $this->shop->user_meta[4] );
	}

	public function test_purchase_tags_still_reach_the_contact_and_count_at_once(): void {
		$this->buy();

		$this->assertCount( 1, $this->shop->crm->added );
		$this->assertSame( array( '10', '20', '99' ), $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );

		$this->assertSame( array( '10', '99' ), $this->shop->contact_tags( 'N1' ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_confirming_the_email_completes_the_link(): void {
		$this->assertNull( $this->shop->world->resolver->cached_id( 4 ) );

		$this->shop->world->users->confirm_email( 4 );
		$this->shop->world->users->pull( 4 );

		$this->assertSame( 'N1', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertNull( $this->shop->world->resolver->provisional_id( 4 ) );
		$this->assertSame( array( '10', '99' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( 'Ace', $this->shop->user_meta[4]['first_name'] );
	}

	public function test_confirming_another_address_does_not_complete_the_link(): void {
		$this->buy();

		$this->shop->users[4]->user_email = 'other@example.com';
		$this->shop->world->users->push( 4 );
		$this->shop->crm->tags['N2'] = array( '99' );
		$this->shop->crm->tags['N1'] = array( '10', '20', '77' );
		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame( 'N2', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertSame( array( '10', '20', '99' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );
		$this->shop->world->tags->load_tags( 4 );

		$this->assertSame( array( '10', '99' ), $this->shop->user_tags( 4 ) );
		$this->assertSame( array( '10', '77' ), $this->shop->contact_tags( 'N1' ) );
	}

	public function test_a_second_purchase_after_an_address_change_keeps_the_earlier_tags(): void {
		$this->buy();
		$this->shop->users[4]->user_email = 'other@example.com';
		$this->shop->world->users->push( 4 );
		$this->shop->world->users->confirm_email( 4 );

		$this->shop->checkout( 51, 4, 'other@example.com', array( 2 ) );
		$this->shop->move( 51, 'processing', true );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 51 );
		$this->assertSame( array( '10', '20' ), $this->shop->user_tags( 4 ) );

		$this->shop->refund( 50 );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_erasing_a_user_reports_and_clears_the_contact(): void {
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

		$erased = array();

		Functions\when( 'do_action' )->alias(
			static function ( string $hook, ...$args ) use ( &$erased ): void {
				$erased[ $hook ] = $args;
			}
		);

		( new Privacy( $this->shop->world->resolver, $this->shop->world->tags, $this->shop->world->purchases, $this->shop->world->queue ) )->erase( 'new@example.com' );

		unset( $GLOBALS['wpdb'] );

		$this->assertSame( array( 'new@example.com', 'N1' ), $erased['switchyard_erased_personal_data'] );
		$this->assertSame( array(), preg_grep( '/contact_id|tags/', array_keys( $this->shop->user_meta[4] ) ) );
	}
}
