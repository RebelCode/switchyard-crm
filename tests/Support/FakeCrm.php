<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Support;

use Switchyard\Crm\Contracts\Provider;
use Switchyard\Crm\Contracts\SupportsTags;
use Switchyard\Crm\Contracts\SupportsWebhooks;
use Switchyard\Crm\Exception\CrmException;
use Switchyard\Webhook\Payload;
use WP_REST_Request;

final class FakeCrm implements Provider, SupportsTags, SupportsWebhooks {

	/** @var array<string, string> email => contact id */
	public array $contacts = array();

	/** @var array<string, list<string>> contact id => tag ids */
	public array $tags = array();

	/** @var array<string, array<string, mixed>> contact id => fields */
	public array $records = array();

	/** @var list<array{0: string, 1: array<string, mixed>}> */
	public array $added = array();

	public ?Payload $payload = null;

	public function get_slug(): string {
		return 'fakecrm';
	}

	public function get_name(): string {
		return 'Fake CRM';
	}

	public function get_credential_fields(): array {
		return array();
	}

	public function connect( array $credentials ): void {}

	public bool $down = false;

	public bool $lookups_down = false;

	/** Accepts tags without storing them. */
	public bool $forgets_tags = false;

	public function get_contact_id( string $email ): ?string {
		if ( $this->down || $this->lookups_down ) {
			throw new CrmException( 'Down.' );
		}

		return $this->contacts[ $email ] ?? null;
	}

	public function add_contact( array $fields ): string {
		// Like most CRMs, answers with the existing contact when there is one.
		$id            = $this->contacts[ $fields['email'] ?? '' ] ?? 'N' . ( count( $this->added ) + 1 );
		$this->added[] = array( $id, $fields );

		if ( isset( $fields['email'] ) ) {
			$this->contacts[ (string) $fields['email'] ] = $id;
		}

		return $id;
	}

	public function update_contact( string $contact_id, array $fields ): void {
		$this->records[ $contact_id ] = $fields;
	}

	public function load_contact( string $contact_id ): array {
		return $this->records[ $contact_id ] ?? array();
	}

	public function get_available_fields(): array {
		return array(
			'email' => array(
				'label' => 'Email',
				'type'  => 'email',
			),
		);
	}

	/** @var array<string, string> */
	public array $available = array( '10' => 'Customer' );

	public function get_available_tags(): array {
		return $this->available;
	}

	public function get_tags( string $contact_id ): array {
		return $this->tags[ $contact_id ] ?? array();
	}

	/** @var array<string, list<string>> */
	public array $applied = array();

	public function apply_tags( string $contact_id, array $tag_ids ): void {
		if ( $this->down ) {
			throw new CrmException( 'Down.' );
		}

		$this->applied[ $contact_id ] = $tag_ids;

		if ( $this->forgets_tags ) {
			return;
		}

		$this->tags[ $contact_id ]    = array_values( array_unique( array_merge( $this->tags[ $contact_id ] ?? array(), $tag_ids ) ) );
	}

	public function remove_tags( string $contact_id, array $tag_ids ): void {
		if ( $this->down ) {
			throw new CrmException( 'Down.' );
		}

		$this->tags[ $contact_id ] = array_values( array_diff( $this->tags[ $contact_id ] ?? array(), $tag_ids ) );
	}

	public function create_tag( string $label ): string {
		return '1';
	}

	public function verify_webhook( WP_REST_Request $request ): bool {
		return true;
	}

	public function parse_webhook( WP_REST_Request $request ): ?Payload {
		return $this->payload;
	}
}
