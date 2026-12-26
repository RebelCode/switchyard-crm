<?php

declare( strict_types=1 );

namespace Switchyard\Integration\Ecommerce;

/**
 * One order, from whichever store it was placed in.
 */
final class Purchase {

	public OrderStore $store;
	public int $id;

	/** 0 for a guest. */
	public int $user_id = 0;

	public string $email = '';

	/** Paid, and not refunded in full. */
	public bool $paid = false;

	/** Refunded in full, or otherwise undone. */
	public bool $reversed = false;

	/** Tagged by a version that kept no record of it. */
	public bool $legacy = false;

	/** @var list<int> Items refunded in full. */
	public array $refunded_items = array();

	/** @var list<string> Tags the contact may have been given for the order's status. */
	public array $status_tags = array();

	/** @var array<string, mixed> What PurchaseTags stored on the order. */
	public array $record = array();

	public function __construct( OrderStore $store, int $id ) {
		$this->store = $store;
		$this->id    = $id;
	}
}
