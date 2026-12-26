<?php

declare( strict_types=1 );

namespace Switchyard\Crm\Contracts;

/**
 * Implemented by CRMs whose contact ID depends on the email address, so an
 * update can leave a contact with another one.
 */
interface ChangesContactIds {

	/**
	 * The ID a contact has since the last update that was sent to this one, or
	 * null when that update didn't change it.
	 */
	public function moved_to( string $contact_id ): ?string;
}
