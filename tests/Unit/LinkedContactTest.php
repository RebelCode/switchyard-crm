<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use Switchyard\Crm\Contracts\Provider;
use Switchyard\Crm\Http\Client;
use Switchyard\Crm\Provider\ActiveCampaign;
use Switchyard\Crm\Provider\Mailchimp;
use Switchyard\Logger\Logger;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;

/**
 * What a push of a linked user sends to the CRMs that need more than a plain update.
 */
final class LinkedContactTest extends TestCase {

	private const OLD = 'old@example.com';
	private const NEW = 'new@example.com';

	private Shop $shop;

	/** @var list<array{0: string, 1: string}> Request and body. */
	private array $sent = array();

	/** @var callable(string, string, array<string, mixed>): array{0: int, 1: array<string, mixed>} Takes method, path and body, returns status and body. */
	private $respond;

	protected function setUp(): void {
		parent::setUp();

		$this->shop = new Shop( $this->createMock( Logger::class ) );

		Functions\when( 'wp_safe_remote_request' )->alias(
			function ( string $url, array $args ): array {
				$body = $args['body'] ?? '';
				$path = (string) parse_url( $url, PHP_URL_PATH );

				$this->sent[] = array( $args['method'] . ' ' . $path, $body );

				list( $status, $answer ) = ( $this->respond )( $args['method'], $path, (array) json_decode( $body, true ) );

				return array(
					'status' => $status,
					'body'   => json_encode( $answer ),
				);
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn ( array $response ): int => $response['status'] );
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn ( array $response ): string => $response['body'] );
	}

	/**
	 * @param array<string, string> $credentials
	 */
	private function link( Provider $provider, array $credentials, string $email_field, string $contact_id ): void {
		$this->shop->field_map = array(
			'user_email' => array(
				'crm_field' => $email_field,
				'type'      => 'text',
				'active'    => true,
			),
			'first_name' => array(
				'crm_field' => 'firstName',
				'type'      => 'text',
				'active'    => true,
			),
		);

		$provider->connect( $credentials );

		$this->shop->world->connect( $provider );
		$this->shop->user( 4, self::OLD );
		$this->shop->user_meta[4]['first_name'] = 'Ann';
		$this->shop->world->resolver->confirm_email( 4 );
		$this->shop->world->resolver->store_id( 4, $contact_id );

		$this->sent = array();
	}

	/** @return list<string> */
	private function requests(): array {
		return array_column( $this->sent, 0 );
	}

	/**
	 * Mailchimp, where a member is found by a hash of the address they have now.
	 */
	private function link_to_a_member(): void {
		$member = md5( self::OLD );

		$this->respond = static function ( string $method, string $path, array $body ) use ( &$member ): array {
			if ( ! str_contains( $path, '/members/' ) ) {
				return array( 200, array( 'segments' => array( array( 'name' => 'Customer' ) ) ) );
			}

			if ( ! str_contains( $path, '/members/' . $member ) ) {
				return array( 404, array( 'title' => 'Resource Not Found' ) );
			}

			$member = isset( $body['email_address'] ) ? md5( strtolower( $body['email_address'] ) ) : $member;

			return array( 200, array( 'id' => $member ) );
		};

		$this->link(
			new Mailchimp( new Client( $this->createMock( Logger::class ) ) ),
			array(
				'api_key'     => 'test-us7',
				'audience_id' => 'aud1',
			),
			'email_address',
			$member
		);
	}

	public function test_a_member_is_still_found_after_their_address_changed(): void {
		$this->link_to_a_member();
		$world = $this->shop->world;

		$this->shop->users[4]->user_email = self::NEW;
		$world->users->push( 4 );
		$this->assertSame( md5( self::OLD ), $world->resolver->cached_id( 4 ) );
		$this->assertStringNotContainsString( self::NEW, (string) json_encode( $this->sent ) );

		$world->resolver->confirm_email( 4 );
		$this->assertSame( md5( self::NEW ), $world->users->push( 4 ) );
		$this->assertSame( md5( self::NEW ), $world->resolver->cached_id( 4 ) );

		$this->assertTrue( $world->tags->apply_tags( 4, array( 'Customer' ) ) );
		$this->assertSame( md5( self::NEW ), $world->users->push( 4 ) );
	}

	public function test_a_guest_order_with_the_changed_address_keeps_the_user_linked(): void {
		$this->link_to_a_member();
		$world = $this->shop->world;

		$this->shop->users[4]->user_email = self::NEW;
		$world->resolver->confirm_email( 4 );

		$this->assertSame( md5( self::NEW ), $world->guests->push( self::NEW, array( 'email_address' => self::NEW ), array( 'Customer' ) ) );
		$this->assertSame( md5( self::NEW ), $world->resolver->cached_id( 4 ) );
		$this->assertStringEndsWith( '/members/' . md5( self::NEW ) . '/tags', (string) end( $this->sent )[0] );
	}

	public function test_a_deleted_contact_is_only_created_again_with_a_confirmed_address(): void {
		$this->respond = static function ( string $method, string $path ): array {
			if ( str_ends_with( $path, '/contacts/42' ) ) {
				return array( 404, array( 'message' => 'No Result found for Subscriber with id 42' ) );
			}

			return array( 200, array( 'contact' => array( 'id' => '43' ) ) );
		};

		$this->link(
			new ActiveCampaign( new Client( $this->createMock( Logger::class ) ) ),
			array(
				'api_url' => 'https://acme.api-us1.com',
				'api_key' => 'test-key',
			),
			'email',
			'42'
		);

		$this->shop->users[4]->user_email = self::NEW;

		for ( $i = 0; $i < 6; $i++ ) {
			$this->shop->world->users->push( 4 );
		}

		$this->assertSame( array_fill( 0, 6, 'GET /api/3/contacts/42' ), $this->requests() );
		$this->assertStringNotContainsString( self::NEW, (string) json_encode( $this->sent ) );

		$this->sent = array();
		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame( array( 'PUT /api/3/contacts/42', 'POST /api/3/contact/sync' ), $this->requests() );
		$this->assertStringContainsString( self::NEW, $this->sent[1][1] );
	}
}
