<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Support;

use Switchyard\Crm\Contracts\Provider;
use Switchyard\Crm\Contracts\SupportsLists;

/**
 * The same CRM with lists instead of tags, so membership can't be read back.
 */
final class FakeListCrm implements Provider, SupportsLists {

	private FakeCrm $crm;

	public function __construct( FakeCrm $crm ) {
		$this->crm = $crm;
	}

	public function get_slug(): string {
		return 'fakelists';
	}

	public function get_name(): string {
		return 'Fake list CRM';
	}

	public function get_credential_fields(): array {
		return array();
	}

	public function connect( array $credentials ): void {}

	public function get_contact_id( string $email ): ?string {
		return $this->crm->get_contact_id( $email );
	}

	public function add_contact( array $fields ): string {
		return $this->crm->add_contact( $fields );
	}

	public function update_contact( string $contact_id, array $fields ): void {
		$this->crm->update_contact( $contact_id, $fields );
	}

	public function load_contact( string $contact_id ): array {
		return $this->crm->load_contact( $contact_id );
	}

	public function get_available_fields(): array {
		return $this->crm->get_available_fields();
	}

	public function get_available_lists(): array {
		return $this->crm->get_available_tags();
	}

	public function add_to_lists( string $contact_id, array $list_ids ): void {
		$this->crm->apply_tags( $contact_id, $list_ids );
	}

	public function remove_from_lists( string $contact_id, array $list_ids ): void {
		$this->crm->remove_tags( $contact_id, $list_ids );
	}
}
