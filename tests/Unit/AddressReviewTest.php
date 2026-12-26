<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use RuntimeException;
use Switchyard\Admin\AdminPages;
use Switchyard\Admin\IntegrationSettings;
use Switchyard\Admin\TagPicker;
use Switchyard\Admin\UserPanel;
use Switchyard\Container;
use Switchyard\Integration\Registry;
use Switchyard\Logger\Logger;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;

/**
 * An administrator vouches for the address they saw, not for whatever the
 * account holds by the time the confirmation runs.
 */
final class AddressReviewTest extends TestCase {

	private Shop $shop;

	/** @var array<string, callable> */
	private array $callbacks = array();

	/** @var list<array{0: string, 1: array<mixed>}> */
	private array $jobs = array();

	private string $redirect = '';

	protected function setUp(): void {
		parent::setUp();

		$this->shop = new Shop( $this->createMock( Logger::class ) );
		$this->shop->user( 4, 'own@example.com' );

		$this->shop->crm->contacts['member@example.com'] = 'C1';
		$this->shop->crm->tags['C1']                     = array( '99' );

		foreach ( array( 'sanitize_key', 'wp_unslash', 'esc_url', 'admin_url' ) as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}

		Functions\when( 'absint' )->alias( 'intval' );
		Functions\when( 'wp_nonce_url' )->returnArg( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'get_edit_user_link' )->justReturn( 'user-edit.php' );
		Functions\when( 'add_query_arg' )->alias(
			static fn ( $key, $value = '', string $url = '' ): string => is_array( $key )
				? $value . ( false === strpos( $value, '?' ) ? '?' : '&' ) . http_build_query( $key )
				: $url . '?' . $key . '=' . $value
		);
		Functions\when( 'add_action' )->alias(
			function ( string $hook, callable $callback ): bool {
				$this->callbacks[ $hook ] = $callback;

				return true;
			}
		);
		Functions\when( 'get_users' )->alias(
			fn ( array $query ): array => array_map(
				static fn ( $user ) => 'ID' === $query['fields'] ? $user->ID : (object) array(
					'ID'         => (string) $user->ID,
					'user_email' => $user->user_email,
				),
				array_values( $this->shop->users )
			)
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( string $url ): void {
				$this->redirect = $url;

				throw new RuntimeException( 'redirected' );
			}
		);

		$this->shop->world->users->register_hooks();
	}

	protected function tearDown(): void {
		$_GET = array();

		parent::tearDown();
	}

	private function queue_confirmations(): void {
		$world = $this->shop->world;
		$store = $this->createMock( Logger::class );
		$list  = new Registry( new Container(), $store, $world->settings );
		$pages = new AdminPages(
			$world->settings,
			$world->registry,
			$world->fields,
			$list,
			new IntegrationSettings( $world->settings, new TagPicker( $world->tags ), $world->registry, $list )
		);

		Functions\when( 'as_enqueue_async_action' )->alias(
			function ( string $hook, array $args ): int {
				$this->jobs[] = array( $hook, $args );

				return 1;
			}
		);

		$_GET = array( 'do' => 'confirm_emails' );
		$this->until_redirect( array( $pages, 'handle_action' ) );

		$this->assertCount( 1, $this->jobs );
		$this->assertSame( 'switchyard_confirm_user_email', $this->jobs[0][0] );
	}

	private function run_confirmations(): void {
		foreach ( $this->jobs as $job ) {
			$this->callbacks[ $job[0] ]( ...$job[1] );
		}
	}

	private function panel(): UserPanel {
		$world = $this->shop->world;

		return new UserPanel( $world->users, $world->resolver, $world->tags, new TagPicker( $world->tags ), $world->registry );
	}

	private function follow_confirm_link(): void {
		Functions\when( 'human_time_diff' )->justReturn( '' );

		ob_start();
		$this->panel()->render( clone $this->shop->users[4] );
		$html = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '/href="[^"?]*\?([^"]*do=confirm[^"]*)"/', $html, $link ) );
		parse_str( $link[1], $query );

		$_GET = $query;
	}

	private function until_redirect( callable $callback ): void {
		try {
			$callback();
			$this->fail( 'Nothing was redirected.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
	}

	public function test_a_queued_confirmation_applies_to_an_unchanged_address(): void {
		$this->queue_confirmations();
		$this->run_confirmations();

		$this->assertTrue( $this->shop->world->resolver->email_confirmed( 4 ) );
	}

	public function test_a_queued_confirmation_does_nothing_once_the_address_changes(): void {
		$this->queue_confirmations();
		$this->shop->users[4]->user_email = 'member@example.com';
		$this->run_confirmations();

		$this->assertFalse( $this->shop->world->resolver->email_confirmed( 4 ) );
		$this->assertNull( $this->shop->world->resolver->resolve( 4 ) );
	}

	public function test_a_queued_confirmation_without_an_address_does_nothing(): void {
		$this->callbacks['switchyard_confirm_user_email']( 4 );

		$this->assertFalse( $this->shop->world->resolver->email_confirmed( 4 ) );
	}

	public function test_the_profile_link_confirms_an_unchanged_address(): void {
		$this->follow_confirm_link();
		$this->until_redirect( array( $this->panel(), 'handle' ) );

		$this->assertTrue( $this->shop->world->resolver->email_confirmed( 4 ) );
		$this->assertStringContainsString( 'confirmed', $this->redirect );
	}

	public function test_the_profile_link_does_nothing_once_the_address_changes(): void {
		$this->follow_confirm_link();
		$this->shop->users[4]->user_email = 'member@example.com';
		$this->until_redirect( array( $this->panel(), 'handle' ) );

		$this->assertFalse( $this->shop->world->resolver->email_confirmed( 4 ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertStringContainsString( 'changed', $this->redirect );
	}
}
