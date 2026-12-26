<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Switchyard\EmailMatch;
use Switchyard\Logger\Logger;
use Switchyard\Privacy;
use Switchyard\Sync\GuestSync;
use Switchyard\Sync\Queue;
use Switchyard\Tests\Support\JobTable;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;

/**
 * A personal-data request is about one address, not about those that contain it.
 */
final class WholeAddressTest extends TestCase {

	private Shop $shop;
	private JobTable $jobs;

	protected function setUp(): void {
		parent::setUp();

		$this->jobs      = new JobTable();
		$GLOBALS['wpdb'] = $this->jobs;
		$this->shop      = new Shop( $this->createMock( Logger::class ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );

		parent::tearDown();
	}

	private function privacy(): Privacy {
		$world = $this->shop->world;

		return new Privacy( $world->resolver, $world->tags, $world->purchases, $world->queue );
	}

	/** @return array<string, array{0: string, 1: string}> Text and the address it mentions. */
	public function mentions(): array {
		$long = str_repeat( 'Long Street ', 20 );

		return array(
			'alone'                   => array( 'ann@example.com', 'ann@example.com' ),
			'in a sentence'           => array( 'Could not add ann@example.com.', 'ann@example.com' ),
			'before a full stop'      => array( 'Sent to ann@example.com. Then stopped.', 'ann@example.com' ),
			'after dots'              => array( 'Adding ...ann@example.com', 'ann@example.com' ),
			'in another case'         => array( 'Ann@Example.COM', 'ann@example.com' ),
			'in curly quotes'         => array( '“ann@example.com”', 'ann@example.com' ),
			'after another address'   => array( 'joann@example.com, ann@example.com', 'ann@example.com' ),
			'in a path'               => array( 'GET /subscribers/ann@example.com responded 500.', 'ann@example.com' ),
			'in an encoded path'      => array( 'GET /subscribers/ann%40example.com responded 500.', 'ann@example.com' ),
			'encoded, in lower case'  => array( '/x?filter=equals%28email%2c%22ann%40example.com%22%29', 'ann@example.com' ),
			'encoded twice'           => array( '/x?next=%2Fsubscribers%2Fann%2540example.com', 'ann@example.com' ),
			'plus, encoded'           => array( '/subscribers/ann%2Bnews%40example.com', 'ann+news@example.com' ),
			'JSON'                    => array( (string) json_encode( array( 'a' => 'ann@example.com' ) ), 'ann@example.com' ),
			'JSON after a new line'   => array( (string) json_encode( "To:\nann@example.com\nand" ), 'ann@example.com' ),
			'JSON after a tab'        => array( (string) json_encode( "To:\tann@example.com" ), 'ann@example.com' ),
			'slash, in JSON'          => array( (string) json_encode( 'o/ann@example.com' ), 'o/ann@example.com' ),
			'slash, in JSON in JSON'  => array( (string) json_encode( (string) json_encode( 'o/ann@example.com' ) ), 'o/ann@example.com' ),
			'slash, encoded, in JSON' => array( (string) json_encode( '/subscribers/o%2Fann%40example.com' ), 'o/ann@example.com' ),
			'quote, in HTML'          => array( 'o&#039;brien@example.com is not valid.', "o'brien@example.com" ),
			'accents, in JSON'        => array( (string) json_encode( 'renée@example.com' ), 'renée@example.com' ),
			'accents, encoded'        => array( '/subscribers/' . rawurlencode( 'renée@example.com' ), 'renée@example.com' ),
			'in broken text'          => array( "\xE9\xFF ann@example.com \xFF", 'ann@example.com' ),
			'broken when decoded'     => array( '/x%FF/ann%40example.com', 'ann@example.com' ),
			'far into a long text'    => array( (string) json_encode( array( $long, 'ann@example.com' ) ), 'ann@example.com' ),
		);
	}

	/** @return array<string, array{0: string, 1: string}> Text and an address it does not mention. */
	public function others(): array {
		return array(
			'longer name'             => array( 'joann@example.com', 'ann@example.com' ),
			'longer name, encoded'    => array( '/subscribers/joann%40example.com', 'ann@example.com' ),
			'longer name, in JSON'    => array( (string) json_encode( 'joann@example.com' ), 'ann@example.com' ),
			'name with a dot'         => array( 'jo.ann@example.com', 'ann@example.com' ),
			'name with a hyphen'      => array( 'jo-ann@example.com', 'ann@example.com' ),
			'name with underscores'   => array( 'jo__ann@example.com', 'ann@example.com' ),
			'name with a plus'        => array( 'jo+ann@example.com', 'ann@example.com' ),
			'plus, encoded'           => array( '/subscribers/jo%2Bann%40example.com', 'ann@example.com' ),
			'plus, encoded twice'     => array( '/x?next=jo%252Bann%2540example.com', 'ann@example.com' ),
			'digit'                   => array( '2ann@example.com', 'ann@example.com' ),
			'accent'                  => array( 'éann@example.com', 'ann@example.com' ),
			'accent, in JSON'         => array( (string) json_encode( 'éann@example.com' ), 'ann@example.com' ),
			'tag'                     => array( 'ann+news@example.com', 'ann@example.com' ),
			'longer domain'           => array( 'ann@example.com.au', 'ann@example.com' ),
			'longer top-level domain' => array( 'ann@example.community', 'ann@example.com' ),
			'domain with a hyphen'    => array( 'ann@example.com-shop.net', 'ann@example.com' ),
			'subdomain'               => array( 'ann@mail.example.com', 'ann@example.com' ),
			'any character for a dot' => array( 'ann@exampleXcom', 'ann@example.com' ),
			'underscore'              => array( 'anXn@example.com', 'an_n@example.com' ),
			'two others'              => array( 'joann@example.com ann@example.com.au', 'ann@example.com' ),
		);
	}

	/**
	 * @dataProvider mentions
	 */
	public function test_text_that_mentions_the_address( string $text, string $email ): void {
		$this->assertTrue( EmailMatch::mentions( $text, $email ) );

		$this->jobs->add_log( $text );
		$this->jobs->add_log( 'Something else.', $text );
		$this->jobs->add_log( 'Something else.' );

		$this->assertSame( array( 'switchyard-crm-log-1', 'switchyard-crm-log-2' ), array_column( $this->privacy()->export( $email )['data'], 'item_id' ) );
		$this->assertTrue( $this->privacy()->erase( $email )['items_removed'] );
		$this->assertSame( array( 3 ), $this->jobs->log_ids() );
	}

	/**
	 * @dataProvider others
	 */
	public function test_text_that_mentions_another_address( string $text, string $email ): void {
		$this->assertFalse( EmailMatch::mentions( $text, $email ) );

		$this->jobs->add_log( $text );
		$this->jobs->add_log( 'Something else.', $text );

		$this->assertSame( array(), $this->privacy()->export( $email )['data'] );
		$this->assertFalse( $this->privacy()->erase( $email )['items_removed'] );
		$this->assertSame( array( 1, 2 ), $this->jobs->log_ids() );
	}

	public function test_an_erasure_only_withdraws_the_jobs_of_that_person(): void {
		$people = array( 'ann@example.com', 'joann@example.com', 'jo.ann@example.com', 'ann@example.com.au' );
		$street = array( 'street' => str_repeat( 'Long Street ', 20 ) );

		foreach ( $people as $email ) {
			$this->jobs->add( GuestSync::HOOK, array( $email, array(), array( '10' ) ), Queue::GROUP );
			$this->jobs->add( GuestSync::HOOK, array( $email, $street, array( '10' ) ), Queue::GROUP );
		}

		$this->jobs->add( GuestSync::HOOK, array( 'ann@example.com' ), 'other-plugin' );
		$this->jobs->add( GuestSync::HOOK, array( 'form@example.com', array( 'page' => 'https://example.com/?email=Ann%40example.com' ) ), Queue::GROUP );

		$this->privacy()->erase( 'ann@example.com' );

		$this->assertSame( array( 1, 2, 10 ), array_map( 'intval', array_column( $this->jobs->rows( 'canceled' ), 'action_id' ) ) );
		$this->assertSame( array( 3, 4, 5, 6, 7, 8, 9 ), array_map( 'intval', array_column( $this->jobs->rows( 'pending' ), 'action_id' ) ) );
	}

	public function test_every_job_and_log_row_is_found_when_there_are_many(): void {
		for ( $i = 0; $i < 1100; $i++ ) {
			$this->jobs->add( GuestSync::HOOK, array( 0 === $i % 2 ? 'ann@example.com' : 'joann@example.com' ), Queue::GROUP );
			$this->jobs->add_log( 0 === $i % 2 ? 'ann@example.com' : 'joann@example.com' );
		}

		$this->privacy()->erase( 'ann@example.com' );

		$this->assertCount( 550, $this->jobs->rows( 'canceled' ) );
		$this->assertCount( 550, $this->jobs->rows( 'pending' ) );
		$this->assertCount( 550, $this->jobs->log_ids() );
	}

	public function test_a_job_queued_by_one_that_is_being_withdrawn_is_withdrawn_as_well(): void {
		$this->shop->settings = array( 'async_sync' => true );
		$queue                = $this->shop->world->queue;
		$args                 = array( 'ann@example.com', array(), array( '10' ) );

		$queue->on_job_started( $this->jobs->add( GuestSync::HOOK, $args, Queue::GROUP ) );

		$this->jobs->after_search = static function () use ( $queue, $args ): void {
			$queue->schedule( time() + 60, GuestSync::HOOK, $args );
		};

		$this->privacy()->erase( 'ann@example.com' );

		$this->assertNull( $this->jobs->after_search );
		$this->assertCount( 2, $this->jobs->rows( 'canceled' ) );
		$this->assertStringNotContainsString( 'ann@', (string) json_encode( $this->jobs->rows() ) );
	}
}
