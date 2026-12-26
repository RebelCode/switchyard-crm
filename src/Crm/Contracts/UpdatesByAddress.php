<?php

declare( strict_types=1 );

namespace Switchyard\Crm\Contracts;

use Switchyard\Crm\Exception\CrmException;

/**
 * Implemented by CRMs that can write to whichever contact has an address. Only
 * for those where creating a contact doesn't sign it up for any mailing.
 */
interface UpdatesByAddress {

	/**
	 * Updates the contact that has the address in the fields, or creates it.
	 *
	 * @param array<string, mixed> $fields Keyed by CRM field identifier.
	 *
	 * @return bool False when the fields hold no address, so nothing was sent.
	 *
	 * @throws CrmException
	 */
	public function update_by_address( array $fields ): bool;
}
