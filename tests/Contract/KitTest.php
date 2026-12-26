<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Contract;

use Switchyard\Crm\Contracts\Provider;
use Switchyard\Crm\Exception\CrmException;
use Switchyard\Crm\Exception\NotFoundException;
use Switchyard\Crm\Provider\Kit;

final class KitTest extends ProviderContractTestCase {

	protected function fresh_provider(): Provider {
		return new Kit( $this->client() );
	}

	protected function provider(): Provider {
		$provider = $this->fresh_provider();
		$provider->connect( $this->credentials() );

		return $provider;
	}

	protected function credentials(): array {
		return array( 'api_key' => 'kit-test-key' );
	}

	protected function expected_contact_id(): string {
		return '5501';
	}

	protected function sample_fields(): array {
		return array(
			'email_address' => 'person@example.com',
			'first_name'    => 'Ada',
			'field_company' => 'Acme',
		);
	}

	protected function fixtures(): array {
		return array(
			'GET https://api.kit.com/v4/account'          => array( 'body' => '{"account":{"name":"Test"}}' ),
			'/subscribers/5501/tags'                      => array( 'body' => '{"tags":[{"id":"31","name":"Customer"}]}' ),
			'GET https://api.kit.com/v4/subscribers/5501' => array( 'body' => '{"subscriber":{"id":5501,"email_address":"person@example.com","first_name":"Ada","fields":{"company":"Acme"}}}' ),
			'POST https://api.kit.com/v4/subscribers'     => array( 'body' => '{"subscriber":{"id":5501}}' ),
			'GET https://api.kit.com/v4/subscribers'      => array( 'body' => '{"subscribers":[{"id":5501}],"pagination":{"has_next_page":false,"end_cursor":null}}' ),
			'GET https://api.kit.com/v4/custom_fields'    => array( 'body' => '{"custom_fields":[{"key":"company","label":"Company"}]}' ),
			'GET https://api.kit.com/v4/tags'             => array( 'body' => '{"tags":[{"id":31,"name":"Customer"}],"pagination":{"has_next_page":false,"end_cursor":null}}' ),
			'POST https://api.kit.com/v4/tags'            => array( 'body' => '{"tag":{"id":32}}' ),
		);
	}

	public function test_it_nests_custom_fields_under_fields(): void {
		$this->provider()->add_contact( $this->sample_fields() );

		$body = $this->requests[ count( $this->requests ) - 1 ]['body'];

		$this->assertSame( 'person@example.com', $body['email_address'] );
		$this->assertSame( array( 'company' => 'Acme' ), $body['fields'] );
		$this->assertArrayNotHasKey( 'field_company', $body );
	}

	/**
	 * Kit tags a subscriber through the tag resource, not the subscriber one.
	 */
	public function test_it_applies_a_tag_through_the_tag_endpoint(): void {
		$this->provider()->apply_tags( '5501', array( '31' ) );

		$this->assertRequested( 'POST https://api.kit.com/v4/tags/31/subscribers/5501' );
	}

	public function test_it_removes_a_tag_through_the_tag_endpoint(): void {
		$this->provider()->remove_tags( '5501', array( '31' ) );

		$this->assertRequested( 'DELETE https://api.kit.com/v4/tags/31/subscribers/5501' );
	}

	/**
	 * Like Kit, refuses an update without an address.
	 */
	private function require_an_address(): void {
		$this->install_transport(
			array(
				'PUT https://api.kit.com/v4/subscribers/5501' => static fn ( array $body ): array => isset( $body['email_address'] )
					? array( 'body' => '{"subscriber":{"id":5501}}' )
					: array(
						'status' => 422,
						'body'   => '{"errors":["Email address is required"]}',
					),
			) + $this->fixtures()
		);
	}

	public function test_an_update_without_an_address_sends_the_one_the_subscriber_has(): void {
		$this->require_an_address();

		$provider = $this->provider();

		for ( $i = 0; $i < 6; $i++ ) {
			$provider->update_contact( '5501', array( 'first_name' => 'Grace' ) );
		}

		$this->assertSame(
			array(
				'first_name'    => 'Grace',
				'email_address' => 'person@example.com',
			),
			$this->requests[ count( $this->requests ) - 1 ]['body']
		);
	}

	public function test_an_update_with_an_address_sends_it_without_loading_the_subscriber(): void {
		$this->require_an_address();

		$provider       = $this->provider();
		$this->requests = array();

		$provider->update_contact( '5501', array( 'email_address' => 'new@example.com' ) );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( array( 'email_address' => 'new@example.com' ), $this->requests[0]['body'] );
	}

	public function test_updating_missing_subscribers_does_not_pause_the_crm(): void {
		$this->answer( array( 'https://api.kit.com/v4/subscribers/5501' => 404 ) );

		$provider = $this->provider();
		$missing  = 0;

		for ( $i = 0; $i < 6; $i++ ) {
			try {
				$provider->update_contact( '5501', array( 'first_name' => 'Grace' ) );
			} catch ( NotFoundException $exception ) {
				++$missing;
			}
		}

		$this->assertSame( 6, $missing );
	}

	/** @param array<string, int> $statuses Request => status. */
	private function answer( array $statuses ): void {
		$fixtures = array();

		foreach ( $statuses as $request => $status ) {
			$fixtures[ $request ] = array(
				'status' => $status,
				'body'   => '{}',
			);
		}

		$this->install_transport( $fixtures + $this->fixtures() );
	}

	public function test_a_404_for_one_tag_does_not_stop_the_others(): void {
		$this->answer( array( 'DELETE https://api.kit.com/v4/tags/31/subscribers/5501' => 404 ) );

		$this->provider()->remove_tags( '5501', array( '31', '32' ) );

		$this->assertRequested( 'DELETE https://api.kit.com/v4/tags/32/subscribers/5501' );
	}

	public function test_404s_for_every_tag_are_ignored_while_the_subscriber_exists(): void {
		$this->answer(
			array(
				'DELETE https://api.kit.com/v4/tags/31/subscribers/5501' => 404,
				'DELETE https://api.kit.com/v4/tags/32/subscribers/5501' => 404,
			)
		);

		$this->provider()->remove_tags( '5501', array( '31', '32' ) );

		$this->assertRequested( 'DELETE https://api.kit.com/v4/tags/32/subscribers/5501' );
	}

	public function test_a_missing_subscriber_is_reported(): void {
		$this->answer(
			array(
				'DELETE https://api.kit.com/v4' => 404,
				'GET https://api.kit.com/v4/subscribers/5501' => 404,
			)
		);

		$this->expectException( NotFoundException::class );

		$this->provider()->remove_tags( '5501', array( '31', '32' ) );
	}

	public function test_another_error_for_a_tag_is_reported(): void {
		$this->answer(
			array(
				'DELETE https://api.kit.com/v4/tags/31/subscribers/5501' => 404,
				'DELETE https://api.kit.com/v4/tags/32/subscribers/5501' => 400,
			)
		);

		$this->expectException( CrmException::class );

		$this->provider()->remove_tags( '5501', array( '31', '32' ) );
	}
}
