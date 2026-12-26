<?php

declare( strict_types=1 );

namespace FluentCrm\App\Models;

use RuntimeException;

/**
 * Stands in for FluentCRM's model, where the address is a unique column and a
 * query that fails throws an exception of its own.
 */
final class Subscriber {

	/** @var array<int, array<string, mixed>> */
	public static array $rows = array();

	public int $id = 0;

	/** @var array<string, mixed> */
	private array $changes = array();

	public static function find( int $id ): ?self {
		$found     = new self();
		$found->id = $id;

		return isset( self::$rows[ $id ] ) ? $found : null;
	}

	/** @param mixed $value */
	public static function where( string $column, $value ): object {
		$ids = array_keys( array_filter( self::$rows, static fn ( array $row ): bool => 0 === strcasecmp( (string) ( $row[ $column ] ?? '' ), $value ) ) );

		return new class( $ids ) {

			/** @var list<int> */
			private array $ids;

			/** @param list<int> $ids */
			public function __construct( array $ids ) {
				$this->ids = $ids;
			}

			public function first(): ?Subscriber {
				return empty( $this->ids ) ? null : Subscriber::find( $this->ids[0] );
			}
		};
	}

	/** @param array<string, mixed> $data */
	public function fill( array $data ): self {
		$this->changes = $data;

		return $this;
	}

	public function save(): bool {
		$owner = self::where( 'email', $this->changes['email'] ?? '' )->first();

		if ( null !== $owner && $owner->id !== $this->id ) {
			throw new RuntimeException( 'Duplicate entry' );
		}

		self::$rows[ $this->id ] = array_merge( self::$rows[ $this->id ], $this->changes );

		return true;
	}
}
