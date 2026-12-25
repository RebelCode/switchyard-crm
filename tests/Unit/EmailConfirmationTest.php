<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use Switchyard\Logger\Logger;
use Switchyard\Sync\ContactResolver;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use Switchyard\Webhook\Listener;
use Switchyard\Webhook\Payload;
use WP_REST_Request;

final class EmailConfirmationTest extends TestCase {

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		$this->shop = new Shop( $this->createMock( Logger::class ) );

		$this->shop->crm->contacts['member@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                     = array( '99' );
		$this->shop->crm->records['C1']                  = array( 'email' => 'member@example.com' );

		$this->shop->user( 4, 'member@example.com' );
	}

	private function assert_not_linked(): void {
		$this->assertNull( $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertNotContains( '99', $this->shop->user_tags( 4 ) );
	}

	/** Puts the shop on a network, where each site has its own links and tags. */
	private function network( int &$blog ): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_current_blog_id' )->alias(
			static function () use ( &$blog ): int {
				return $blog;
			}
		);
	}

	public function test_an_administrators_confirmation_stays_on_their_own_site(): void {
		$blog = 2;
		$this->network( $blog );

		$this->shop->world->users->confirm_email( 4, ContactResolver::email_hash( 'member@example.com' ) );
		$this->assertSame( 'C1', $this->shop->world->resolver->resolve( 4 ) );

		$blog = 1;

		$this->assertFalse( $this->shop->world->resolver->email_confirmed( 4 ) );
		$this->assertNull( $this->shop->world->resolver->resolve( 4 ) );
		$this->assertSame( array(), $this->shop->world->tags->load_tags( 4 ) );
	}

	public function test_a_link_the_user_followed_counts_on_every_site(): void {
		$blog = 2;
		$this->network( $blog );

		$this->shop->world->users->on_email_link_used( $this->shop->users[4] );
		$blog = 1;

		$this->assertSame( 'C1', $this->shop->world->resolver->resolve( 4 ) );
	}

	public function test_registering_and_logging_in_does_not_bring_in_an_existing_contacts_tags(): void {
		$this->shop->settings['register_tags'] = array( '10' );
		$this->shop->world->settings->flush();

		$this->shop->world->users->register_user( 4 );
		$this->shop->world->tags->load_tags( 4 );

		$this->assert_not_linked();
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_pull_does_not_link_an_unconfirmed_user(): void {
		$this->shop->world->users->pull( 4 );

		$this->assert_not_linked();
	}

	public function test_a_guest_order_does_not_link_an_unconfirmed_user(): void {
		$this->shop->world->guests->push( 'member@example.com', array( 'first_name' => 'Gus' ), array( '10' ) );
		$this->shop->world->tags->load_tags( 4 );

		$this->assert_not_linked();
	}

	public function test_a_webhook_does_not_link_an_unconfirmed_user(): void {
		$this->shop->crm->payload  = new Payload( 'member@example.com', 'C1' );
		$request                   = new WP_REST_Request();
		$request->params['provider'] = 'fakecrm';

		$world = $this->shop->world;
		( new Listener( $world->registry, $world->resolver, $world->users, $world->settings, $world->logger ) )->handle( $request );

		$this->assert_not_linked();
	}

	public function test_an_import_does_not_link_an_unconfirmed_user(): void {
		$this->assertNull( $this->shop->world->users->import_contact( 'C1' ) );

		$this->assert_not_linked();
	}

	public function test_a_failed_lookup_does_not_link_an_unconfirmed_user(): void {
		$this->shop->crm->down = true;

		$this->shop->world->users->push( 4 );

		$this->assertSame( array(), $this->shop->crm->added );
		$this->assert_not_linked();
	}

	public function test_a_password_reset_by_email_links_the_user(): void {
		$this->shop->world->users->register_user( 4 );
		$this->assert_not_linked();

		$this->shop->world->users->on_email_link_used( $this->shop->users[4] );

		$this->assertSame( 'C1', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_confirmation_ends_when_the_address_changes(): void {
		$this->shop->user( 5, 'own@example.com' );
		$this->shop->world->users->confirm_email( 5 );
		$this->assertTrue( $this->shop->world->resolver->email_confirmed( 5 ) );

		$this->shop->users[5]->user_email = 'member@example.com';

		$this->assertFalse( $this->shop->world->resolver->email_confirmed( 5 ) );
		$this->assertNull( $this->shop->world->resolver->resolve( 5 ) );
	}

	public function test_a_site_can_vouch_for_addresses_with_the_filter(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, $value ) => 'switchyard_user_email_confirmed' === $hook ? true : $value
		);

		$this->shop->world->tags->load_tags( 4 );

		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );
	}

	public function test_a_user_who_is_already_linked_keeps_getting_their_tags(): void {
		$this->shop->linked_user( 6, 'linked@example.com', array( '10' ) );
		$this->shop->crm->tags['C6'] = array( '10', '99' );

		$this->shop->world->tags->load_tags( 6 );

		$this->assertSame( array( '10', '99' ), $this->shop->user_tags( 6 ) );
		$this->assertSame( 'C6', $this->shop->world->resolver->resolve( 6, true ) );
	}

	public function test_a_woocommerce_email_verification_confirms_the_current_address_only(): void {
		$callbacks = array();

		Functions\when( 'add_action' )->alias(
			static function ( string $hook, callable $callback ) use ( &$callbacks ): bool {
				$callbacks[ $hook ] = $callback;

				return true;
			}
		);

		$this->shop->world->users->register_hooks();
		$this->assertArrayHasKey( 'woocommerce_customer_email_verified', $callbacks );

		$callbacks['woocommerce_customer_email_verified']( 4 );

		$this->assertSame( 'C1', $this->shop->world->resolver->cached_id( 4 ) );
		$this->assertSame( array( '99' ), $this->shop->user_tags( 4 ) );

		$this->shop->users[4]->user_email = 'other@example.com';

		$this->assertFalse( $this->shop->world->resolver->email_confirmed( 4 ) );
	}
}
