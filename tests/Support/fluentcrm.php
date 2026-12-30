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

	/** @var array<int, list<string>> Subscriber ID => tag IDs. */
	public static array $attached = array();

	public int $id = 0;

	/** @var list<object> */
	public array $tags = array();

	/** @var array<string, mixed> */
	private array $changes = array();

	public static function find( int $id ): ?self {
		$found       = new self();
		$found->id   = $id;
		$found->tags = array_map( static fn ( string $tag ): object => (object) array( 'id' => $tag ), self::$attached[ $id ] ?? array() );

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

	/** @param list<int> $tags */
	public function attachTags( array $tags ): void {
		self::$attached[ $this->id ] = array_merge( self::$attached[ $this->id ] ?? array(), array_map( 'strval', $tags ) );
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

final class CustomContactField {

	/** @return array<string, list<array<string, string>>> */
	public function getGlobalFields(): array {
		return array(
			'fields' => array(
				array(
					'slug'  => 'renewal_date',
					'label' => 'Renewal date',
					'type'  => 'date',
				),
			),
		);
	}
}

final class Tag {

	/** @return list<object> */
	public static function get(): array {
		return array(
			(object) array(
				'id'    => '10',
				'title' => 'Customer',
			),
		);
	}
}
