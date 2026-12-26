<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use Switchyard\Crm\Http\Client;
use Switchyard\Crm\Provider\Kit;
use Switchyard\Logger\Logger;
use Switchyard\Privacy;
use Switchyard\Sync\GuestSync;
use Switchyard\Sync\UserSync;
use Switchyard\Tests\Support\JobTable;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use WC_Order;

/**
 * Jobs that were queued before a person was erased.
 */
final class QueuedErasureTest extends TestCase {

	private const EMAIL = 'o/buyer@example.com';

	private Shop $shop;
	private JobTable $jobs;

	/** @var list<string> Everything sent to the CRM. */
	private array $sent = array();

	/** @var callable(int): int Takes the number of the request, returns the response code. */
	private $respond;

	protected function setUp(): void {
		parent::setUp();

		$logger = $this->createMock( Logger::class );

		$this->jobs            = new JobTable();
		$GLOBALS['wpdb']       = $this->jobs;
		$this->shop            = new Shop( $logger );
		$this->shop->settings  = array( 'async_sync' => true, 'sync_on_register' => true );
		$this->shop->options   = array( 'remove_tags_on_refund' => true );
		$this->shop->products  = array( 1 => array( '10' ) );
		$this->shop->field_map = array(
			'billing_phone' => array(
				'crm_field' => 'phone',
				'type'      => 'text',
				'active'    => true,
			),
			'user_email'    => array(
				'crm_field' => 'email_address',
				'type'      => 'text',
				'active'    => true,
			),
		);

		$this->respond = static fn ( int $request ): int => 200;

		Functions\when( 'wp_safe_remote_request' )->alias(
			function ( string $url, array $args ): array {
				$this->sent[] = $args['method'] . ' ' . rawurldecode( $url ) . ' ' . stripslashes( $args['body'] ?? '' );

				return array(
					'code' => ( $this->respond )( count( $this->sent ) ),
					'body' => str_ends_with( $url, '/subscribers/77/tags' )
						? '{"tags":[]}'
						: '{"subscribers":[],"subscriber":{"id":77},"tags":[{"id":10,"name":"Customer"}]}',
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn ( array $response ): int => $response['code'] );
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn ( array $response ): string => $response['body'] );

		$kit = new Kit( new Client( $logger, $this->shop->world->queue ) );
		$this->shop->world->connect( $kit );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );

		parent::tearDown();
	}

	private function erase(): void {
		$world  = $this->shop->world;
		$result = ( new Privacy( $world->resolver, $world->tags, $world->purchases, $world->queue ) )->erase( self::EMAIL );

		$this->assertTrue( $result['items_removed'] );
	}

	private function run_jobs(): void {
		$this->sent = array();
		$this->jobs->run( $this->shop->world->queue );
	}

	private function queued(): string {
		return stripslashes( (string) json_encode( $this->jobs->rows() ) );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function work(): array {
		$cases = array();

		foreach ( array( 'profile', 'registration', 'login', 'address', 'retry', 'tags', 'batch', 'woo', 'edd', 'edd user' ) as $work ) {
			$cases[ $work . ', confirmed' ]   = array( $work, 'confirmed' );
			$cases[ $work . ', unconfirmed' ] = array( $work, 'unconfirmed' );
		}

		foreach ( array( 'woo', 'edd', 'form' ) as $work ) {
			$cases[ $work . ', guest' ] = array( $work, 'guest' );
		}

		return $cases;
	}

	private function queue( string $work, string $person ): void {
		$world = $this->shop->world;
		$buyer = 'guest' === $person ? 0 : 4;

		if ( $buyer > 0 ) {
			$this->shop->user( 4, self::EMAIL );
			$this->shop->user_meta[4]['billing_phone'] = '555 0100';
		}

		if ( 'confirmed' === $person ) {
			$world->resolver->confirm_email( 4 );
			$world->resolver->store_id( 4, '77' );
		}

		$billing = array(
			'billing_phone'     => '555 0100',
			'billing_address_1' => str_repeat( 'Long Street ', 20 ),
		);

		switch ( $work ) {
			case 'profile':
				$world->users->on_profile_update( 4 );
				break;
			case 'registration':
				$world->users->on_register( 4 );
				break;
			case 'login':
				// Only asks the CRM about someone it can look up.
				$world->users->on_login( 'buyer', $this->shop->users[4] );
				$world->users->on_profile_update( 4 );
				break;
			case 'address':
				$this->shop->store->on_address_saved( 4 );
				break;
			case 'retry':
				$world->queue->schedule( time() + 60, UserSync::HOOK_PUSH, array( 4, array( 'billing_phone' => '555 0100' ) ) );
				$world->queue->schedule( time() + 60, UserSync::HOOK_PUSH, array( 4, $billing ) );
				break;
			case 'tags':
				$world->queue->dispatch( 'switchyard_apply_tags_async', array( 4, array( '10' ) ) );
				$world->queue->dispatch( 'switchyard_remove_tags_async', array( 4, array( '10' ) ) );
				break;
			case 'batch':
				$world->queue->dispatch( 'switchyard_batch_push_user', array( 4 ) );
				$world->queue->dispatch( UserSync::HOOK_PULL, array( 4 ) );
				$world->queue->dispatch( UserSync::HOOK_CONFIRM_EMAIL, array( 4, $world->resolver::email_hash( self::EMAIL ) ) );
				break;
			case 'woo':
				$this->shop->checkout( 50, $buyer, self::EMAIL, array( 1 ) );
				$this->shop->move( 50, 'processing', true );
				break;
			case 'edd':
				$this->shop->edd_buy( 70, $buyer, self::EMAIL, array( 1 ) );
				break;
			case 'edd user':
				$this->shop->edd_buy( 70, 4, self::EMAIL, array( 1 ) );
				$this->shop->edd->on_user_verified( 4 );
				break;
			case 'form':
				$world->queue->dispatch( GuestSync::HOOK, array( self::EMAIL, array( 'phone' => '555 0100' ), array( '10' ), true ) );
				$world->queue->dispatch( GuestSync::HOOK, array( self::EMAIL, $billing, array( '10' ), true ) );
				break;
		}
	}

	/**
	 * @dataProvider work
	 */
	public function test_work_queued_before_an_erasure_sends_nothing( string $work, string $person ): void {
		$this->queue( $work, $person );
		$this->assertNotEmpty( $this->jobs->rows( 'pending' ) );

		$this->erase();
		$this->run_jobs();

		$this->assertSame( array(), $this->sent );
		$this->assertStringNotContainsString( 'buyer', $this->queued() );
		$this->assertStringNotContainsString( '555 0100', $this->queued() );
		$this->assertStringNotContainsString( 'Long Street', $this->queued() );
	}

	/**
	 * @dataProvider work
	 */
	public function test_the_same_work_does_reach_the_crm_without_an_erasure( string $work, string $person ): void {
		$this->queue( $work, $person );
		$this->run_jobs();

		$this->assertNotEmpty( $this->sent );
	}

	/**
	 * @dataProvider work
	 */
	public function test_jobs_that_have_run_keep_nothing_about_the_person_either( string $work, string $person ): void {
		$this->queue( $work, $person );
		$this->run_jobs();
		$this->erase();

		$this->assertSame( array(), $this->jobs->rows( 'pending' ) );
		$this->assertNotEmpty( $this->jobs->rows( 'complete' ) );
		$this->assertStringNotContainsString( 'buyer', $this->queued() );
		$this->assertStringNotContainsString( '555 0100', $this->queued() );
	}

	/** @return array<string, array{0: string}> */
	public function anonymised_addresses(): array {
		return array(
			'woocommerce' => array( 'deleted@site.invalid' ),
			'edd'         => array( '5d41402abc4b2a76b9719d911017c592@site.invalid' ),
		);
	}

	/**
	 * The store can have taken the address off an order that nothing links to the
	 * person any more, so its jobs are still there.
	 *
	 * @dataProvider anonymised_addresses
	 */
	public function test_an_anonymised_order_creates_and_tags_no_contact( string $address ): void {
		$this->shop->options['status_tags'] = array( 'completed' => array( '10' ) );
		$this->queue( 'woo', 'guest' );
		$this->queue( 'edd', 'guest' );

		WC_Order::$stored[50]->email       = $address;
		$this->shop->payments[70]['email'] = $address;

		$this->assertCount( 3, $this->jobs->rows( 'pending' ) );
		$this->run_jobs();
		$this->assertStringNotContainsString( 'subscribers', implode( "\n", $this->sent ) );

		$this->shop->move( 50, 'completed' );
		$this->shop->edd_move( 70, 'on_hold' );
		$this->shop->edd_move( 70, 'complete' );
		$this->assertCount( 3, $this->jobs->rows( 'pending' ) );
		$this->run_jobs();
		$this->assertStringNotContainsString( 'subscribers', implode( "\n", $this->sent ) );
	}

	public function test_a_job_that_is_already_running_stops_before_its_next_request(): void {
		$this->queue( 'profile', 'unconfirmed' );

		$this->respond = function ( int $request ): int {
			if ( 1 === $request ) {
				$this->erase();
			}

			return 200;
		};

		$this->run_jobs();

		$this->assertCount( 1, $this->sent, 'Looks the address up, then stops before it creates the contact.' );
		$this->assertStringNotContainsString( 'buyer', $this->queued() );
	}

	/** @return array<string, array{0: int}> */
	public function attempts(): array {
		return array(
			'first attempt'  => array( 1 ),
			'second attempt' => array( 2 ),
			'last attempt'   => array( 3 ),
		);
	}

	/**
	 * @dataProvider attempts
	 */
	public function test_a_rate_limited_job_is_not_queued_again_when_the_person_is_erased_meanwhile( int $attempt ): void {
		$this->queue( 'retry', 'confirmed' );

		$this->respond = function ( int $request ) use ( $attempt ): int {
			if ( $request === $attempt ) {
				$this->erase();
			}

			return 429;
		};

		$this->run_jobs();
		$this->assertCount( $attempt, $this->sent );

		$this->respond = static fn ( int $request ): int => 200;
		$this->run_jobs();

		$this->assertSame( array(), $this->sent );
		$this->assertStringNotContainsString( '555 0100', $this->queued() );
	}

	public function test_a_rate_limited_job_is_queued_again_otherwise(): void {
		$this->queue( 'address', 'confirmed' );

		$this->respond = static fn ( int $request ): int => $request > 3 ? 200 : 429;
		$this->run_jobs();

		$this->assertCount( 4, $this->sent );
	}

	public function test_what_the_person_does_after_the_erasure_still_syncs(): void {
		$this->queue( 'woo', 'confirmed' );
		$this->erase();

		$this->shop->world->users->on_profile_update( 4 );
		$this->run_jobs();
		$this->assertStringContainsString( self::EMAIL, implode( "\n", $this->sent ) );

		foreach ( array( 4, 0 ) as $buyer ) {
			$this->shop->checkout( 60 + $buyer, $buyer, self::EMAIL, array( 1 ) );
			$this->shop->move( 60 + $buyer, 'processing', true );
			$this->run_jobs();
			$this->assertStringContainsString( 'tags/10/subscribers', implode( "\n", $this->sent ) );

			$this->shop->edd_buy( 80 + $buyer, $buyer, self::EMAIL, array( 1 ) );
			$this->run_jobs();
			$this->assertStringContainsString( 'tags/10/subscribers', implode( "\n", $this->sent ) );
		}
	}

	public function test_an_order_paid_before_the_erasure_stays_out_of_the_crm_but_one_paid_later_syncs(): void {
		$this->queue( 'woo', 'confirmed' );
		$this->shop->checkout( 51, 4, self::EMAIL, array( 1 ) );
		$this->shop->edd_buy( 70, 4, self::EMAIL, array( 1 ) );
		$this->erase();

		$this->shop->move( 50, 'completed' );
		$this->shop->edd_move( 70, 'on_hold' );
		$this->shop->edd_move( 70, 'complete' );
		$this->run_jobs();
		$this->assertSame( array(), $this->sent );

		$this->shop->move( 51, 'processing', true );
		$this->run_jobs();
		$this->assertStringContainsString( 'tags/10/subscribers', implode( "\n", $this->sent ) );
		$this->assertSame( '', WC_Order::$stored[50]->get_meta( '_switchyard_tagged_contact' ) );
	}

	public function test_the_jobs_of_others_are_left_alone(): void {
		$world = $this->shop->world;
		$this->queue( 'woo', 'confirmed' );
		$this->jobs->add( UserSync::HOOK_PUSH, array( 4 ), 'other-plugin' );

		$before = count( $this->jobs->rows( 'pending' ) );

		foreach ( array( 40, 44, 50 ) as $user_id ) {
			$this->shop->user( $user_id, "user{$user_id}@example.com" );
			$world->users->on_profile_update( $user_id );
			$world->queue->dispatch( 'switchyard_refresh_user_tags', array( $user_id ) );
		}

		$this->shop->checkout( 4, 0, 'other@example.com', array( 1 ) );
		$this->shop->checkout( 500, 0, 'other@example.com', array( 1 ) );

		$others = array_slice( $this->jobs->rows( 'pending' ), $before - 1 );
		$this->assertCount( 9, $others );

		$this->erase();

		$this->assertSame( $others, $this->jobs->rows( 'pending' ) );
	}

	public function test_a_retry_left_with_wp_cron_is_withdrawn_as_well(): void {
		$removed = array();

		Functions\when( '_get_cron_array' )->justReturn(
			array(
				1700000000 => array(
					UserSync::HOOK_PUSH     => array(
						'a' => array( 'args' => array( 4, array( 'billing_phone' => '555 0100' ) ) ),
						'b' => array( 'args' => array( 40, array() ) ),
					),
					'switchyard_prune_logs' => array( 'c' => array( 'args' => array() ) ),
				),
			)
		);
		Functions\when( 'wp_unschedule_event' )->alias(
			static function ( int $timestamp, string $hook, array $args ) use ( &$removed ): bool {
				$removed[] = array( $timestamp, $hook, $args[0] );

				return true;
			}
		);

		$this->shop->user( 4, self::EMAIL );
		$this->erase();

		$this->assertSame( array( array( 1700000000, UserSync::HOOK_PUSH, 4 ) ), $removed );
	}
}
