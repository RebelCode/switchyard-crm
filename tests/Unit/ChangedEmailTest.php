<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Unit;

use Brain\Monkey\Functions;
use Switchyard\Admin\TagPicker;
use Switchyard\Admin\UserPanel;
use Switchyard\Integration\Forms\GravityForms;
use Switchyard\Logger\Logger;
use Switchyard\Sync\ContactResolver;
use Switchyard\Sync\GuestSync;
use Switchyard\Sync\UserSync;
use Switchyard\Tests\Support\Shop;
use Switchyard\Tests\TestCase;
use Switchyard\Webhook\Listener;
use Switchyard\Webhook\Payload;
use WP_REST_Request;

/**
 * A linked contact only gets a new address once the user has confirmed it.
 */
final class ChangedEmailTest extends TestCase {

	private const OLD = 'old@example.com';
	private const NEW = 'new@example.com';

	private Shop $shop;

	/** @var list<array{0: string, 1: array<mixed>}> Jobs put off after a rate limit. */
	private array $retries = array();

	protected function setUp(): void {
		parent::setUp();

		$this->shop            = new Shop( $this->createMock( Logger::class ) );
		$this->shop->products  = array( 1 => array( '10' ) );
		$this->shop->options   = array( 'remove_tags_on_refund' => true );
		$this->shop->field_map = array(
			'user_email' => $this->mapped_to( 'email' ),
			'first_name' => $this->mapped_to( 'nick' ),
		);

		$this->shop->linked_user( 4, self::OLD );
		$this->shop->user_meta[4]['first_name'] = 'Ann';
		$this->shop->world->resolver->confirm_email( 4 );

		Functions\when( 'as_schedule_single_action' )->alias(
			function ( int $timestamp, string $hook, array $args ): int {
				$this->retries[] = array( $hook, $args );

				return 1;
			}
		);
	}

	/** @return array{crm_field: string, type: string, active: bool} */
	private function mapped_to( string $crm_field ): array {
		return array(
			'crm_field' => $crm_field,
			'type'      => 'text',
			'active'    => true,
		);
	}

	private function change_to( string $email ): void {
		$old = clone $this->shop->users[4];

		$this->shop->users[4]->user_email = $email;
		$this->shop->world->users->on_profile_update( 4, $old );
	}

	private function address_of( string $contact_id ): string {
		return implode( ', ', array_keys( $this->shop->crm->contacts, $contact_id, true ) );
	}

	private function guest_buys( int $id, string $email ): void {
		$this->shop->checkout( $id, 0, $email, array( 1 ) );
		$this->shop->move( $id, 'processing', true );
	}

	public function test_a_guest_order_goes_to_another_contact_than_that_of_a_user_with_the_same_unconfirmed_address(): void {
		$this->change_to( self::NEW );

		$this->guest_buys( 50, self::NEW );
		$this->shop->edd_buy( 70, 0, self::NEW, array( 1 ) );
		$this->shop->world->tags->load_tags( 4 );

		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
		$this->assertSame( array(), $this->shop->contact_tags( 'C4' ) );
		$this->assertSame( array( '10' ), $this->shop->contact_tags( $this->shop->crm->contacts[ self::NEW ] ) );
	}

	/** @return array<string, array{0: string}> */
	public function pushes(): array {
		$cases = array();

		foreach ( array( 'profile', 'store address', 'woo order', 'edd order', 'override', 'bulk', 'registration', 'tags', 'api', 'retry', 'queued before the change' ) as $push ) {
			$cases[ $push ] = array( $push );
		}

		return $cases;
	}

	private function push( string $how, string $email ): void {
		$world = $this->shop->world;

		if ( 'queued before the change' === $how ) {
			$this->shop->hold_jobs = true;
			$world->users->on_profile_update( 4 );
			$this->shop->users[4]->user_email = $email;
			$this->assertCount( 1, $this->shop->held );
			$this->shop->run_held_jobs();

			return;
		}

		$this->shop->users[4]->user_email = $email;

		switch ( $how ) {
			case 'profile':
				$world->users->on_profile_update( 4 );
				break;
			case 'store address':
				$this->shop->store->on_address_saved( 4 );
				break;
			case 'woo order':
				$this->shop->checkout( 50, 4, $email, array( 1 ) );
				$this->shop->move( 50, 'processing', true );
				break;
			case 'edd order':
				$this->shop->edd_buy( 70, 4, $email, array( 1 ) );
				break;
			case 'override':
				$world->users->push( 4, array( 'user_email' => $email ) );
				break;
			case 'bulk':
				$world->queue->dispatch( 'switchyard_batch_push_user', array( 4 ) );
				break;
			case 'registration':
				$world->users->on_register( 4 );
				break;
			case 'tags':
				$world->users->push( 4 );
				$world->users->apply_tags_creating_contact( 4, array( '20' ) );
				break;
			case 'api':
				$world->users->push( 4 );
				break;
			case 'retry':
				$this->shop->crm->limited = true;
				$world->users->push( 4, array( 'user_email' => $email ) );
				$this->assertArrayNotHasKey( 'C4', $this->shop->crm->records );
				$this->assertCount( 1, $this->retries );
				$this->assertSame( UserSync::HOOK_PUSH, $this->retries[0][0] );
				$world->users->push( ...$this->retries[0][1] );
				break;
		}
	}

	/**
	 * @dataProvider pushes
	 */
	public function test_an_unconfirmed_address_stays_out_of_the_linked_contact( string $how ): void {
		$this->push( $how, self::NEW );

		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
		$this->assertSame( array( 'nick' => 'Ann' ), $this->shop->crm->records['C4'] );
		$this->assertSame( 'C4', $this->shop->world->resolver->cached_id( 4 ) );
	}

	/**
	 * @dataProvider pushes
	 */
	public function test_a_confirmed_address_is_sent( string $how ): void {
		$this->shop->user_meta[4][ ContactResolver::META_CONFIRMED_EMAIL ] = ContactResolver::email_hash( self::NEW );

		$this->push( $how, self::NEW );

		$this->assertSame( self::NEW, $this->address_of( 'C4' ) );
	}

	/**
	 * @dataProvider pushes
	 */
	public function test_an_address_that_never_changed_is_sent( string $how ): void {
		$this->push( $how, self::OLD );

		$this->assertSame( self::OLD, $this->shop->crm->records['C4']['email'] );
	}

	public function test_confirming_a_changed_address_sends_it(): void {
		$this->change_to( self::NEW );
		$this->shop->world->users->on_email_link_used( $this->shop->users[4] );

		$this->assertSame( self::NEW, $this->address_of( 'C4' ) );
		$this->assertSame( 'C4', $this->shop->world->resolver->cached_id( 4 ) );

		$this->guest_buys( 50, self::NEW );
		$this->shop->world->tags->load_tags( 4 );
		$this->assertSame( array( '10' ), $this->shop->user_tags( 4 ), 'The address is theirs, so its orders are.' );
	}

	public function test_confirming_the_same_address_again_sends_nothing(): void {
		$this->shop->world->users->on_email_link_used( 4 );

		$this->assertSame( array(), $this->shop->crm->records );
	}

	public function test_a_confirmation_only_counts_for_the_address_it_was_for(): void {
		$this->change_to( self::NEW );

		$this->shop->hold_jobs = true;
		$this->shop->world->users->confirm_email( 4 );
		$this->shop->users[4]->user_email = 'third@example.com';
		$this->shop->run_held_jobs();

		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
	}

	public function test_an_address_that_changes_while_the_push_is_running_is_not_sent(): void {
		$this->shop->user_meta[4][ ContactResolver::META_CONFIRMED_EMAIL ] = ContactResolver::email_hash( self::NEW );

		Functions\when( 'apply_filters' )->alias(
			function ( string $hook, $value ) {
				if ( 'switchyard_sync_fields' === $hook ) {
					// Another request has saved the profile, so it is a new object.
					$this->shop->user( 4, self::NEW );
				}

				return $value;
			}
		);

		$this->shop->users[4]->user_email = 'third@example.com';
		$this->shop->world->users->push( 4 );

		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
	}

	public function test_changing_back_to_the_confirmed_address(): void {
		$this->change_to( self::NEW );
		$this->change_to( self::OLD );
		$this->assertSame( self::OLD, $this->shop->crm->records['C4']['email'] );

		// Confirming another one in between ends the first confirmation.
		$this->change_to( self::NEW );
		$this->shop->world->users->confirm_email( 4 );
		$this->change_to( self::OLD );
		$this->assertSame( self::NEW, $this->address_of( 'C4' ) );

		$this->shop->world->users->confirm_email( 4 );
		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
	}

	public function test_an_address_in_another_case_is_the_same_address(): void {
		$this->shop->crm->contacts = array( 'OLD@example.com' => 'C4' );
		$this->change_to( 'OLD@example.com' );

		$this->assertSame( 'OLD@example.com', $this->shop->crm->records['C4']['email'] );
	}

	public function test_a_second_field_waits_as_well(): void {
		$this->shop->field_map['user_email'] = $this->mapped_to( 'field_7' );

		$this->change_to( self::NEW );
		$this->assertSame( array( 'nick' => 'Ann' ), $this->shop->crm->records['C4'] );

		$this->shop->world->users->confirm_email( 4 );
		$this->assertSame( self::NEW, $this->shop->crm->records['C4']['field_7'] );
	}

	public function test_the_email_field_takes_no_other_address(): void {
		$this->shop->field_map['billing_email']      = $this->mapped_to( 'email' );
		$this->shop->field_map['referrer']           = $this->mapped_to( 'field_8' );
		$this->shop->field_map['user_email']         = array_merge( $this->mapped_to( 'field_8' ), array( 'active' => false ) );
		$this->shop->user_meta[4]['billing_email']   = self::NEW;
		$this->shop->user_meta[4]['referrer']        = 'friend@example.com';

		$this->shop->store->on_address_saved( 4 );
		$this->shop->world->users->push( 4, array( 'billing_email' => 'third@example.com' ) );

		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
		$this->assertSame(
			array(
				'nick'    => 'Ann',
				'field_8' => 'friend@example.com',
			),
			$this->shop->crm->records['C4']
		);
	}

	public function test_the_users_own_address_is_sent_when_another_field_is_mapped_to_the_same_one(): void {
		$this->shop->field_map['billing_email']    = $this->mapped_to( 'email' );
		$this->shop->user_meta[4]['billing_email'] = 'third@example.com';

		$this->change_to( self::NEW );
		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );

		$this->shop->world->users->confirm_email( 4 );
		$this->assertSame( self::NEW, $this->address_of( 'C4' ) );
	}

	public function test_a_filter_cannot_bring_an_unconfirmed_address_in(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, $value ) => 'switchyard_sync_fields' === $hook ? array_merge( $value, array( 'email' => 'NEW@example.com' ) ) : $value
		);

		$this->change_to( self::NEW );

		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
	}

	public function test_a_new_user_gets_a_contact_with_their_address_and_no_other(): void {
		$this->shop->user( 5, 'fresh@example.com' );
		$this->shop->world->users->register_user( 5 );
		$this->assertSame( 'fresh@example.com', $this->address_of( 'N1' ) );

		// The contact is the user's once they confirm, so this would be the same.
		$this->shop->world->users->push( 5, array( 'user_email' => self::NEW ) );
		$this->assertSame( 'fresh@example.com', $this->address_of( 'N1' ) );

		$this->shop->world->users->push( 5 );
		$this->assertSame( 'fresh@example.com', $this->shop->crm->records['N1']['email'] );

		$this->shop->world->users->confirm_email( 5 );
		$this->assertSame( 'N1', $this->shop->world->resolver->cached_id( 5 ) );
		$this->assertSame( 'fresh@example.com', $this->address_of( 'N1' ) );
	}

	public function test_a_new_users_later_address_does_not_reach_their_first_contact(): void {
		$this->shop->user( 5, 'fresh@example.com' );
		$this->shop->world->users->register_user( 5 );
		$this->shop->users[5]->user_email = self::NEW;
		$this->shop->world->users->on_profile_update( 5 );
		$this->guest_buys( 50, self::NEW );

		$this->shop->users[5]->user_email = 'fresh@example.com';
		$this->shop->world->users->on_profile_update( 5 );
		$this->shop->world->users->confirm_email( 5 );

		$this->assertSame( 'N1', $this->shop->world->resolver->cached_id( 5 ) );
		$this->assertSame( 'fresh@example.com', $this->address_of( 'N1' ) );
		$this->assertSame( array(), $this->shop->user_tags( 5 ) );
	}

	public function test_a_user_linked_by_an_earlier_version_goes_on_syncing(): void {
		$this->shop->linked_user( 6, 'early@example.com', array( '10' ) );
		$this->shop->user_meta[6]['first_name'] = 'Eve';
		$this->shop->crm->tags['C6']            = array( '10', '99' );

		$this->shop->world->users->on_profile_update( 6 );
		$this->shop->world->tags->load_tags( 6 );

		$this->assertSame( array( 'nick' => 'Eve' ), $this->shop->crm->records['C6'] );
		$this->assertSame( 'early@example.com', $this->address_of( 'C6' ) );
		$this->assertSame( array( '10', '99' ), $this->shop->user_tags( 6 ) );

		$this->shop->users[6]->user_email = 'later@example.com';
		$this->shop->world->users->on_profile_update( 6 );
		$this->assertSame( 'early@example.com', $this->address_of( 'C6' ) );

		$this->shop->world->users->confirm_email( 6 );
		$this->assertSame( 'later@example.com', $this->address_of( 'C6' ) );
	}

	public function test_a_push_with_only_an_unconfirmed_address_still_names_the_contact(): void {
		$this->shop->field_map            = array( 'user_email' => $this->mapped_to( 'email' ) );
		$this->shop->users[4]->user_email = self::NEW;

		$this->assertSame( 'C4', $this->shop->world->users->push( 4 ) );
		$this->assertSame( array(), $this->shop->crm->records );
	}

	public function test_the_other_fields_still_sync_when_another_contact_got_the_address_first(): void {
		$this->change_to( self::NEW );
		$this->guest_buys( 50, self::NEW );
		$this->shop->user_meta[4]['first_name'] = 'Anna';
		$this->shop->world->users->confirm_email( 4 );

		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
		$this->assertSame( array( 'nick' => 'Anna' ), $this->shop->crm->records['C4'] );
		$this->assertSame( 'C4', $this->shop->world->resolver->cached_id( 4 ) );
	}

	public function test_a_webhook_or_a_pull_sends_no_address_and_moves_no_link(): void {
		$this->shop->crm->contacts['other@example.com'] = 'V';
		$this->shop->crm->tags['V']                      = array( '99' );
		$this->shop->crm->records['C4']                  = array( 'nick' => 'Ann' );
		$this->shop->users[4]->user_email                = 'other@example.com';

		$world                       = $this->shop->world;
		$request                     = new WP_REST_Request();
		$request->params['provider'] = 'fakecrm';

		foreach ( array( 'V', 'C4', null ) as $contact_id ) {
			$this->shop->crm->payload = new Payload( 'other@example.com', $contact_id );
			( new Listener( $world->registry, $world->resolver, $world->users, $world->settings, $world->logger ) )->handle( $request );
		}

		$world->users->pull( 4 );
		$this->assertNull( $world->users->import_contact( 'V' ) );

		$this->assertSame( 'C4', $world->resolver->cached_id( 4 ) );
		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );
		$this->assertSame( 'other@example.com', $this->address_of( 'V' ) );
		$this->assertSame( array(), $this->shop->user_tags( 4 ) );
	}

	public function test_a_form_entry_cannot_give_a_contact_another_address_than_the_one_it_was_found_by(): void {
		$options = $this->shop->options;

		Functions\when( 'get_option' )->alias(
			fn ( string $name, $fallback = false ) => array(
				'switchyard_integration_gravity-forms' => array(
					'forms' => array(
						'3' => array(
							'enabled' => true,
							'map'     => array(
								'1' => 'nick',
								'2' => 'email',
							),
						),
					),
				),
				'switchyard_settings'                  => $this->shop->settings,
				'switchyard_field_map'                 => $this->shop->field_map,
				'switchyard_integration_woocommerce'   => $options,
			)[ $name ] ?? $fallback
		);

		$world = $this->shop->world;
		$forms = new GravityForms( $world->users, $world->tags, $world->queue, $world->features, $world->logger, $world->guests );
		$form  = array(
			'id'     => 3,
			'fields' => array( (object) array( 'id' => 1 ), (object) array( 'id' => 2 ) ),
		);

		$this->shop->session = 4;
		$forms->on_submission( array( '1' => self::OLD, '2' => self::NEW, 'status' => 'active' ), $form );

		$this->assertSame( self::OLD, $this->shop->crm->records['C4']['nick'] );
		$this->assertSame( self::OLD, $this->address_of( 'C4' ) );

		$forms->on_submission( array( '1' => 'Ann', '2' => self::OLD, 'status' => 'active' ), $form );
		$this->assertSame( self::OLD, $this->shop->crm->records['C4']['email'] );
	}

	public function test_a_guest_order_only_writes_its_own_address(): void {
		$this->guest_buys( 50, 'guest@example.com' );
		$this->guest_buys( 51, 'guest@example.com' );
		$this->assertSame( 'guest@example.com', $this->shop->crm->records['N1']['email'] );

		$this->shop->world->queue->dispatch( GuestSync::HOOK, array( 'guest@example.com', array( 'email' => self::NEW ), array(), true ) );
		$this->assertSame( 'guest@example.com', $this->address_of( 'N1' ) );
	}

	public function test_the_administrator_can_confirm_the_changed_address_of_a_linked_user(): void {
		foreach ( array( 'esc_url', 'admin_url', 'wp_nonce_url' ) as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'human_time_diff' )->justReturn( '' );

		$world = $this->shop->world;
		$panel = new UserPanel( $world->users, $world->resolver, $world->tags, new TagPicker( $world->tags ), $world->registry );
		$html  = function () use ( $panel ): string {
			ob_start();
			$panel->render( $this->shop->users[4] );

			return (string) ob_get_clean();
		};

		$this->assertStringNotContainsString( 'do=confirm', $html() );

		// Changed by an administrator or by the user, it is all the same here.
		$this->change_to( self::NEW );
		$this->assertStringContainsString( 'do=confirm', $html() );
		$this->assertStringContainsString( ContactResolver::email_hash( self::NEW ), $html() );

		$world->users->confirm_email( 4, ContactResolver::email_hash( self::NEW ) );
		$this->assertSame( self::NEW, $this->address_of( 'C4' ) );
		$this->assertStringNotContainsString( 'do=confirm', $html() );
	}
}
