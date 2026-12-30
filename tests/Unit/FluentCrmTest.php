<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use FluentCrm\App\Models\Subscriber;
use Switchyard\Crm\Http\Client;
use Switchyard\Crm\Provider\FluentCrm;
use Switchyard\Logger\Logger;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;

final class FluentCrmTest extends TestCase {

	private const OLD = 'old@example.com';
	private const NEW = 'new@example.com';

	private Shop $shop;

	protected function setUp(): void {
		parent::setUp();

		require_once dirname( __DIR__ ) . '/Support/fluentcrm.php';

		if ( ! defined( 'FLUENTCRM' ) ) {
			define( 'FLUENTCRM', 'fluentcrm' );
		}

		Subscriber::$rows = array( 7 => array( 'email' => self::OLD ) );

		$this->shop = new Shop( $this->createMock( Logger::class ) );

		foreach ( array( 'user_email' => 'email', 'first_name' => 'first_name' ) as $key => $crm_field ) {
			$this->shop->field_map[ $key ] = array(
				'crm_field' => $crm_field,
				'type'      => 'text',
				'active'    => true,
			);
		}

		$this->shop->world->connect( new FluentCrm( new Client( $this->createMock( Logger::class ) ) ) );
		$this->shop->user( 4, self::NEW );
		$this->shop->user_meta[4]['first_name'] = 'Ann';
		$this->shop->world->resolver->store_id( 4, '7' );
	}

	public function test_custom_fields_are_offered_for_mapping(): void {
		$fields = ( new FluentCrm( new Client( $this->createMock( Logger::class ) ) ) )->get_available_fields();

		$this->assertSame(
			array(
				'label' => 'Renewal date',
				'type'  => 'date',
			),
			$fields['custom_renewal_date']
		);
	}

	public function test_a_changed_address_reaches_the_contact_once_it_is_confirmed(): void {
		$this->shop->world->users->push( 4 );

		$this->assertSame(
			array(
				'email'      => self::OLD,
				'first_name' => 'Ann',
			),
			Subscriber::$rows[7]
		);

		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame( self::NEW, Subscriber::$rows[7]['email'] );
	}

	public function test_the_other_fields_are_saved_when_another_contact_has_the_address(): void {
		Subscriber::$rows[8] = array( 'email' => self::NEW );

		$this->shop->world->resolver->confirm_email( 4 );

		$this->assertSame( '7', $this->shop->world->users->push( 4 ) );
		$this->assertSame(
			array(
				'email'      => self::OLD,
				'first_name' => 'Ann',
			),
			Subscriber::$rows[7]
		);
		$this->assertSame( array( 'email' => self::NEW ), Subscriber::$rows[8] );
	}
}
