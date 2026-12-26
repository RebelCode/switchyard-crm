<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use FluentCrm\App\Models\Subscriber;
use Switchyard\Crm\Contracts\Provider;
use Switchyard\Crm\Http\Client;
use Switchyard\Crm\Provider\ActiveCampaign;
use Switchyard\Crm\Provider\FluentCrm;
use Switchyard\Crm\Provider\Kit;
use Switchyard\Crm\Provider\Mailchimp;
use Switchyard\Integration\Ecommerce\PurchaseTags;
use Switchyard\Logger\Logger;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use WC_Order;

/**
 * What happens when the address of a linked user belongs to another contact, in
 * CRMs that keep their contacts between requests.
 */
final class ContactCollisionTest extends TestCase {

	private const OLD = 'old@example.com';
	private const NEW = 'new@example.com';

	private Shop $shop;

	/** @var array<array-key, array<string, mixed>> Contact ID => address and first name. */
	private array $contacts = array();

	/** @var array<array-key, list<string>> Contact ID => tags. */
	private array $tags = array();

	/** @var callable(string, string, array<string, mixed>, array<string, mixed>): array{0: int, 1: array<string, mixed>} Takes method, path, body and query, returns status and body. */
	private $respond;

	protected function setUp(): void {
		parent::setUp();

		$this->shop           = new Shop( $this->createMock( Logger::class ) );
		$this->shop->products = array( 5 => array( 'Customer' ) );

		Functions\when( 'wp_safe_remote_request' )->alias(
			function ( string $url, array $args ): array {
				parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

				list( $status, $answer ) = ( $this->respond )(
					$args['method'],
					(string) parse_url( $url, PHP_URL_PATH ),
					(array) json_decode( $args['body'] ?? '', true ),
					$query
				);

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

	/** @return array<string, array{0: string}> */
	public function crms(): array {
		return array(
			'ActiveCampaign' => array( 'activecampaign' ),
			'Kit'            => array( 'kit' ),
			'Mailchimp'      => array( 'mailchimp' ),
			'FluentCRM'      => array( 'fluentcrm' ),
		);
	}

	/** The contact with this address, other than the given one. */
	private function holder( string $email, string $except = '' ): ?string {
		foreach ( $this->contacts as $id => $contact ) {
			if ( $contact['email'] === $email && (string) $id !== $except ) {
				return (string) $id;
			}
		}

		return null;
	}

	private function connect( string $crm ): void {
		$client = new Client( $this->createMock( Logger::class ) );

		switch ( $crm ) {
			case 'activecampaign':
				$this->respond = array( $this, 'activecampaign' );
				$this->use_crm( new ActiveCampaign( $client ), 'email', 'firstName' );
				break;
			case 'kit':
				$this->respond = array( $this, 'kit' );
				$this->use_crm( new Kit( $client ), 'email_address', 'first_name' );
				break;
			case 'mailchimp':
				$this->respond = array( $this, 'mailchimp' );
				$this->use_crm( new Mailchimp( $client ), 'email_address', 'merge_FNAME' );
				break;
			case 'fluentcrm':
				require_once dirname( __DIR__ ) . '/Support/fluentcrm.php';

				if ( ! defined( 'FLUENTCRM' ) ) {
					define( 'FLUENTCRM', 'fluentcrm' );
				}

				Subscriber::$rows     = &$this->contacts;
				Subscriber::$attached = &$this->tags;

				$this->use_crm( new FluentCrm( $client ), 'email', 'first_name' );
		}
	}

	private function use_crm( Provider $provider, string $email_field, string $name_field ): void {
		foreach ( array( 'user_email' => $email_field, 'first_name' => $name_field ) as $key => $crm_field ) {
			$this->shop->field_map[ $key ] = array(
				'crm_field' => $crm_field,
				'type'      => 'text',
				'active'    => true,
			);
		}

		$provider->connect(
			array(
				'api_url'     => 'https://acme.api-us1.com',
				'api_key'     => 'test-us1',
				'audience_id' => 'aud1',
			)
		);

		$this->shop->world->connect( $provider );
	}

	/**
	 * @param array<string, mixed> $body
	 * @param array<string, mixed> $query
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function activecampaign( string $method, string $path, array $body, array $query ): array {
		$path = substr( $path, strlen( '/api/3' ) );
		$sent = $body['contact'] ?? array();

		if ( '/tags' === $path ) {
			return array( 200, array( 'tags' => array( array( 'id' => '10', 'tag' => 'Customer' ) ) ) );
		}

		if ( '/contacts' === $path ) {
			$id = $this->holder( $query['email'] );

			return array( 200, array( 'contacts' => null === $id ? array() : array( array( 'id' => $id ) ) ) );
		}

		if ( '/contact/sync' === $path ) {
			$id = $this->holder( $sent['email'] ) ?? (string) ( max( array_keys( $this->contacts ) ) + 1 );

			$this->contacts[ $id ] = array_merge( $this->contacts[ $id ] ?? array(), $sent );

			return array( 200, array( 'contact' => array( 'id' => $id ) ) );
		}

		if ( '/contactTags' === $path ) {
			$this->tags[ $body['contactTag']['contact'] ][] = $body['contactTag']['tag'];

			return array( 201, array() );
		}

		if ( 1 !== preg_match( '#^/contacts/(\d+)(/contactTags)?$#', $path, $found ) ) {
			return array( 200, array() );
		}

		if ( isset( $found[2] ) ) {
			return array( 200, array( 'contactTags' => array_map( static fn ( string $tag ): array => array( 'tag' => $tag ), $this->tags[ $found[1] ] ?? array() ) ) );
		}

		if ( isset( $sent['email'] ) && null !== $this->holder( $sent['email'], $found[1] ) ) {
			return array(
				422,
				array(
					'errors' => array(
						array(
							'title' => 'Email address already exists in the system',
							'code'  => 'duplicate',
						),
					),
				),
			);
		}

		$this->contacts[ $found[1] ] = array_merge( $this->contacts[ $found[1] ], $sent );

		return array( 200, array( 'contact' => array( 'id' => $found[1] ) ) );
	}

	/**
	 * @param array<string, mixed> $body
	 * @param array<string, mixed> $query
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function kit( string $method, string $path, array $body, array $query ): array {
		if ( '/v4/tags' === $path ) {
			return array( 200, array( 'tags' => array( array( 'id' => 10, 'name' => 'Customer' ) ) ) );
		}

		if ( '/v4/subscribers' === $path ) {
			$id     = $this->holder( $query['email_address'] );
			$status = $query['status'] ?? 'active';

			if ( null !== $id && ! in_array( $status, array( 'all', $this->contacts[ $id ]['status'] ?? 'active' ), true ) ) {
				$id = null;
			}

			return array( 200, array( 'subscribers' => null === $id ? array() : array( array( 'id' => (int) $id ) ) ) );
		}

		if ( 1 === preg_match( '#^/v4/tags/(\d+)/subscribers/(\d+)$#', $path, $found ) ) {
			$this->tags[ $found[2] ][] = $found[1];

			return array( 201, array() );
		}

		if ( 1 !== preg_match( '#^/v4/subscribers/(\d+)(/tags)?$#', $path, $found ) ) {
			return array( 200, array() );
		}

		if ( isset( $found[2] ) ) {
			return array( 200, array( 'tags' => array_map( static fn ( string $tag ): array => array( 'id' => (int) $tag ), $this->tags[ $found[1] ] ?? array() ) ) );
		}

		if ( 'PUT' === $method ) {
			if ( null !== $this->holder( $body['email_address'], $found[1] ) ) {
				return array( 422, array( 'errors' => array( 'Email address has already been taken' ) ) );
			}

			$this->contacts[ $found[1] ] = array(
				'email'      => $body['email_address'],
				'first_name' => $body['first_name'] ?? '',
			);
		}

		return array( 200, array( 'subscriber' => array( 'id' => (int) $found[1], 'email_address' => $this->contacts[ $found[1] ]['email'] ) ) );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function mailchimp( string $method, string $path, array $body ): array {
		if ( 1 !== preg_match( '#/members/([a-f0-9]+)(/tags)?$#', $path, $found ) ) {
			return array( 200, array( 'segments' => array( array( 'name' => 'Customer' ) ) ) );
		}

		$id = $found[1];

		if ( ! isset( $this->contacts[ $id ] ) ) {
			return array( 404, array( 'title' => 'Resource Not Found' ) );
		}

		if ( isset( $found[2] ) ) {
			if ( 'POST' === $method ) {
				$this->tags[ $id ] = array_merge( $this->tags[ $id ] ?? array(), array_column( $body['tags'], 'name' ) );
			}

			return array( 200, array( 'tags' => array_map( static fn ( string $tag ): array => array( 'name' => $tag ), $this->tags[ $id ] ?? array() ) ) );
		}

		if ( isset( $body['email_address'] ) && null !== $this->holder( $body['email_address'], $id ) ) {
			return array(
				400,
				array(
					'title'  => 'Member Exists',
					'detail' => $body['email_address'] . ' is already a list member. Use PUT to insert or update list members.',
				),
			);
		}

		if ( isset( $body['merge_fields'] ) ) {
			$this->contacts[ $id ]['first_name'] = $body['merge_fields']['FNAME'];
		}

		return array( 200, array( 'id' => $id ) );
	}

	/**
	 * A user who has confirmed their new address, while the contact they are linked
	 * to has the old one and another contact has the new one.
	 *
	 * @return array{0: string, 1: string} Their contact, and the other one.
	 */
	private function collide( string $crm ): array {
		$this->connect( $crm );

		$ids = 'mailchimp' === $crm ? array( md5( self::OLD ), md5( self::NEW ) ) : array( '42', '43' );

		$this->contacts[ $ids[0] ] = array( 'email' => self::OLD );
		$this->contacts[ $ids[1] ] = array( 'email' => self::NEW );

		$this->shop->user( 4, self::NEW );
		$this->shop->world->resolver->store_id( 4, $ids[0] );
		$this->shop->world->resolver->confirm_email( 4 );

		return $ids;
	}

	private function guest_buys( int $id ): void {
		$this->shop->checkout( $id, 0, self::NEW, array( 5 ) );
		$this->shop->move( $id, 'processing' );
		$this->shop->move( $id, 'completed' );
	}

	private function is_tagged( int $order_id ): bool {
		$record = WC_Order::$stored[ $order_id ]->get_meta( PurchaseTags::META_RECORD );

		return $record['tagged'] ?? false;
	}

	/** @dataProvider crms */
	public function test_a_guest_order_is_tagged_when_another_contact_has_the_users_new_address( string $crm ): void {
		list( $own, $other ) = $this->collide( $crm );

		$this->guest_buys( 1 );

		$this->assertTrue( $this->is_tagged( 1 ) );
		$this->assertSame( array( $own ), array_map( 'strval', array_keys( $this->tags ) ) );
		$this->assertCount( 1, $this->tags[ $own ] );
		$this->assertSame( self::OLD, $this->contacts[ $own ]['email'] );
		$this->assertSame( array( 'email' => self::NEW ), $this->contacts[ $other ] );
		$this->assertSame( $own, $this->shop->world->resolver->cached_id( 4 ) );
	}

	/** @dataProvider crms */
	public function test_the_other_fields_of_a_guest_still_reach_the_contact( string $crm ): void {
		list( $own, $other ) = $this->collide( $crm );

		$map = $this->shop->field_map;

		$contact_id = $this->shop->world->guests->push(
			self::NEW,
			array(
				$map['user_email']['crm_field'] => self::NEW,
				$map['first_name']['crm_field'] => 'Ann',
			),
			array( 'Customer' )
		);

		$this->assertSame( $own, $contact_id );
		$this->assertContains( 'Ann', $this->contacts[ $own ] );
		$this->assertSame( self::OLD, $this->contacts[ $own ]['email'] );
		$this->assertSame( array( 'email' => self::NEW ), $this->contacts[ $other ] );
		$this->assertCount( 1, $this->tags[ $own ] );
	}

	/** @dataProvider crms */
	public function test_several_such_orders_do_not_pause_the_crm( string $crm ): void {
		$this->collide( $crm );

		// One more failure would pause it.
		$this->transients[ 'switchyard_circuit_' . $crm ] = array(
			'open'     => false,
			'failures' => 4,
		);

		for ( $id = 1; $id <= 6; $id++ ) {
			$this->guest_buys( $id );

			$this->assertTrue( $this->is_tagged( $id ), "Order $id" );
			$this->assertFalse( $this->transients[ 'switchyard_circuit_' . $crm ]['open'] ?? false );
		}
	}

	public function test_a_guest_order_is_tagged_when_the_other_kit_subscriber_has_unsubscribed(): void {
		list( $own, $other ) = $this->collide( 'kit' );

		$this->contacts[ $other ]['status'] = 'cancelled';

		$this->guest_buys( 1 );

		$this->assertTrue( $this->is_tagged( 1 ) );
		$this->assertSame( array( $own => array( '10' ) ), array_map( 'array_unique', $this->tags ) );
		$this->assertSame(
			array(
				'email'  => self::NEW,
				'status' => 'cancelled',
			),
			$this->contacts[ $other ]
		);
	}

	/** @return array<string, array{0: bool}> Whether the first user had confirmed the old address. */
	public function first_users(): array {
		return array(
			'confirmed'                    => array( true ),
			'linked by an earlier version' => array( false ),
		);
	}

	/**
	 * Ann leaves her address, and Bob registers with it and confirms it, which links
	 * them both to the same contact.
	 */
	private function share( bool $confirmed ): void {
		$this->connect( 'activecampaign' );

		$world = $this->shop->world;

		$this->contacts['42'] = array( 'email' => self::OLD );
		$this->tags['42']     = array( '10' );

		$this->shop->user( 4, self::OLD );
		$this->shop->user_meta[4]['first_name'] = 'Ann';
		$world->resolver->store_id( 4, '42' );

		if ( $confirmed ) {
			$world->resolver->confirm_email( 4 );
		}

		$world->tags->load_tags( 4 );
		$this->shop->users[4]->user_email = self::NEW;

		$this->shop->user( 5, self::OLD );
		$this->shop->user_meta[5]['first_name'] = 'Bob';
		$world->users->confirm_email( 5 );
		$world->users->push( 5 );

		$this->assertSame( array( '42', '42' ), array( $world->resolver->cached_id( 4 ), $world->resolver->cached_id( 5 ) ) );
	}

	private function assert_both_have_their_own_contact(): void {
		$this->assertSame(
			array(
				42 => array(
					'email'     => self::OLD,
					'firstName' => 'Bob',
				),
				43 => array(
					'email'     => self::NEW,
					'firstName' => 'Ann',
				),
			),
			$this->contacts
		);
	}

	/** @dataProvider first_users */
	public function test_a_user_does_not_rename_a_contact_that_another_user_is_linked_to( bool $confirmed ): void {
		$this->share( $confirmed );
		$world = $this->shop->world;

		$world->users->confirm_email( 4 );
		$this->assert_both_have_their_own_contact();

		$world->users->push( 5 );
		$world->users->push( 4 );
		$this->assert_both_have_their_own_contact();

		// The tags that give access are still where they were.
		$world->tags->load_tags( 4 );
		$this->assertSame( '42', $world->resolver->cached_id( 4 ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
	}

	/** @dataProvider first_users */
	public function test_orders_do_not_rename_a_contact_that_another_user_is_linked_to( bool $confirmed ): void {
		$this->share( $confirmed );
		$this->tags = array();

		$this->shop->world->resolver->confirm_email( 4 );
		$this->guest_buys( 1 );

		$this->assertTrue( $this->is_tagged( 1 ) );
		$this->assertSame( array( 42 => array( '10' ) ), $this->tags );
		$this->assertSame( self::OLD, $this->contacts['42']['email'] );

		$this->shop->checkout( 2, 4, self::NEW, array( 5 ) );
		$this->shop->move( 2, 'processing' );

		$this->assertTrue( $this->is_tagged( 2 ) );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ) );
		$this->assert_both_have_their_own_contact();
	}

	public function test_a_contact_with_one_user_still_gets_their_new_address(): void {
		$this->share( true );

		$this->shop->user_meta[5] = array();
		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame(
			array(
				42 => array(
					'email'     => self::NEW,
					'firstName' => 'Ann',
				),
			),
			$this->contacts
		);
	}
}
