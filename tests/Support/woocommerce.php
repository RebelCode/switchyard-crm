<?php

declare( strict_types=1 );

// Just enough of WooCommerce's order API to run orders through their statuses.
// phpcs:disable Generic.Files.OneObjectStructurePerFile

if ( ! class_exists( 'WooCommerce' ) ) {
	class WooCommerce {}
}

if ( ! class_exists( 'Easy_Digital_Downloads' ) ) {
	class Easy_Digital_Downloads {}
}

if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
	class WC_Order_Item_Product {

		private int $id;
		private int $product_id;
		private int $quantity;

		public function __construct( int $id, int $product_id, int $quantity = 1 ) {
			$this->id         = $id;
			$this->product_id = $product_id;
			$this->quantity   = $quantity;
		}

		public function get_id(): int {
			return $this->id;
		}

		public function get_product_id(): int {
			return $this->product_id;
		}

		public function get_variation_id(): int {
			return 0;
		}

		public function get_quantity(): int {
			return $this->quantity;
		}

		public function get_name(): string {
			return 'Product';
		}

		public function get_total(): string {
			return '10';
		}

		/** @return false */
		public function get_product() {
			return false;
		}
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {

		/** @var array<int, WC_Order> What the database holds. */
		public static array $stored = array();

		public int $id      = 0;
		public int $user_id = 0;
		public string $email  = '';
		public string $status = 'pending';

		public ?DateTime $paid = null;

		/** @var list<WC_Order_Item_Product> */
		public array $items = array();

		/** @var array<int, int> Item ID => refunded quantity, negative like WooCommerce's. */
		public array $refunded = array();

		/** @var array<string, mixed> */
		public array $meta = array();

		public function save(): void {
			self::$stored[ $this->id ] = clone $this;
		}

		public function is_paid(): bool {
			return in_array( $this->status, array( 'processing', 'completed' ), true );
		}

		/** @param string|list<string> $status */
		public function has_status( $status ): bool {
			return in_array( $this->status, (array) $status, true );
		}

		public function get_date_paid(): ?DateTime {
			return $this->paid;
		}

		public function get_qty_refunded_for_item( int $item_id ): int {
			return $this->refunded[ $item_id ] ?? 0;
		}

		/** @return mixed */
		public function get_meta( string $key ) {
			return $this->meta[ $key ] ?? '';
		}

		public function meta_exists( string $key ): bool {
			return isset( $this->meta[ $key ] );
		}

		/** @param mixed $value */
		public function update_meta_data( string $key, $value ): void {
			$this->meta[ $key ] = $value;
		}

		public function delete_meta_data( string $key ): void {
			unset( $this->meta[ $key ] );
		}

		public function get_id(): int {
			return $this->id;
		}

		public function get_user_id(): int {
			return $this->user_id;
		}

		public function get_billing_email(): string {
			return $this->email;
		}

		public function get_status(): string {
			return $this->status;
		}

		/** @return list<WC_Order_Item_Product> */
		public function get_items(): array {
			return $this->items;
		}

		public function get_date_created(): ?DateTime {
			return null;
		}

		/** @param array<mixed> $args */
		public function __call( string $name, array $args ): string {
			return '';
		}
	}
}

if ( ! class_exists( 'WC_Customer' ) ) {
	class WC_Customer {

		public function __construct( int $user_id ) {}

		public function get_order_count(): int {
			return 0;
		}

		public function get_total_spent(): string {
			return '0';
		}
	}
}
