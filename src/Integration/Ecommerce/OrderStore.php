<?php

declare( strict_types=1 );

namespace Switchyard\Integration\Ecommerce;

/**
 * What PurchaseTags needs to know about a store's orders.
 */
interface OrderStore {

	public function get_slug(): string;

	public function is_available(): bool;

	/**
	 * Hooks of the jobs that take an order ID.
	 *
	 * @return list<string>
	 */
	public function order_jobs(): array;

	/**
	 * The order as it stands now, or null when it is gone.
	 */
	public function purchase( int $order_id ): ?Purchase;

	/**
	 * Orders that match any of these. Empty values are left out.
	 *
	 * @param list<string> $emails
	 * @return list<int>
	 */
	public function purchase_ids( int $user_id, array $emails, string $contact_id ): array;

	/**
	 * The tags an order gives by the current settings: all of them, those every
	 * order gives, and those of each item.
	 *
	 * @return array{all: list<string>, every_order: list<string>, items: array<int, list<string>>} Tag identifiers or labels.
	 */
	public function purchase_tags( int $order_id ): array;

	/**
	 * @param array<string, mixed> $meta
	 */
	public function save_purchase_meta( int $order_id, array $meta ): void;
}
