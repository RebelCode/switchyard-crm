<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Support;

use Switchyard\Crm\Contracts\Provider;
use Switchyard\Crm\Contracts\SupportsTags;
use Switchyard\Crm\Contracts\SupportsWebhooks;
use Switchyard\Crm\Exception\ApiException;
use Switchyard\Crm\Exception\CrmException;
use Switchyard\Crm\Exception\NotFoundException;
use Switchyard\Crm\Exception\RateLimitException;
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

	/** @var array<string, bool> Contacts that were deleted or merged, and answer with a 404. */
	public array $gone = array();

	/** Answers with a 404 for the tags, which were deleted in the CRM. */
	public bool $tags_missing = false;

	/** Like merging two contacts in the CRM: the one that is left has the address and the tags of both. */
	public function merge_contact( string $contact_id, string $into ): void {
		$this->tags[ $into ]       = array_values( array_unique( array_merge( $this->tags[ $into ] ?? array(), $this->tags[ $contact_id ] ?? array() ) ) );
		$this->contacts            = array_map( static fn ( string $id ): string => $id === $contact_id ? $into : $id, $this->contacts );
		$this->gone[ $contact_id ] = true;

		unset( $this->tags[ $contact_id ] );
	}

	private function find( string $contact_id ): void {
		if ( isset( $this->gone[ $contact_id ] ) ) {
			throw new NotFoundException( 'No such contact.' );
		}
	}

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

	/** Answers the next update with a rate limit. */
	public bool $limited = false;

	public function update_contact( string $contact_id, array $fields ): void {
		$this->find( $contact_id );

		if ( $this->limited ) {
			$this->limited = false;

			throw new RateLimitException( 'Slow down.' );
		}

		// The address is what a contact is found by, and no two can have the same.
		if ( isset( $fields['email'] ) ) {
			if ( ( $this->contacts[ $fields['email'] ] ?? $contact_id ) !== $contact_id ) {
				throw new ApiException( 'Another contact has this address.' );
			}

			$this->contacts = array_merge( array_diff( $this->contacts, array( $contact_id ) ), array( $fields['email'] => $contact_id ) );
		}

		$this->records[ $contact_id ] = $fields;
	}

	public function load_contact( string $contact_id ): array {
		$this->find( $contact_id );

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
		$this->find( $contact_id );

		return $this->tags[ $contact_id ] ?? array();
	}

	/** @var array<string, list<string>> */
	public array $applied = array();

	public function apply_tags( string $contact_id, array $tag_ids ): void {
		if ( $this->down ) {
			throw new CrmException( 'Down.' );
		}

		$this->find( $contact_id );

		$this->applied[ $contact_id ] = $tag_ids;

		if ( $this->forgets_tags ) {
			return;
		}

		$this->tags[ $contact_id ]    = array_values( array_unique( array_merge( $this->tags[ $contact_id ] ?? array(), $tag_ids ) ) );
	}

	/** @var list<string> Contacts that were asked to give up tags. */
	public array $removed_from = array();

	public function remove_tags( string $contact_id, array $tag_ids ): void {
		$this->removed_from[] = $contact_id;

		if ( $this->down ) {
			throw new CrmException( 'Down.' );
		}

		$this->find( $contact_id );

		if ( $this->tags_missing ) {
			throw new NotFoundException( 'No such tag.' );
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
