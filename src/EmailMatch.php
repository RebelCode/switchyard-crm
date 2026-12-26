<?php

declare( strict_types=1 );

namespace Switchyard;

/**
 * Finds stored text that mentions an email address, and not another address that
 * only contains it.
 *
 * The text can be JSON, a URL or HTML, or one inside the other, so the address is
 * looked for in each layer.
 */
final class EmailMatch {

	private const BATCH = 500;

	private const LAYERS = 4;

	/**
	 * @param string       $table     Trusted table name.
	 * @param string       $id_column Its numeric primary key.
	 * @param list<string> $columns   Trusted names of the columns to look in.
	 * @return list<object> Whole rows.
	 */
	public static function rows( string $table, string $id_column, array $columns, string $email ): array {
		global $wpdb;

		// No encoding changes these characters, so this finds at least every row
		// that mentions the address.
		$like  = '%' . implode( '%', array_map( array( $wpdb, 'esc_like' ), (array) preg_split( '/[^a-z0-9._-]+/i', $email ) ) ) . '%';
		$likes = array_fill( 0, count( $columns ), $like );
		$where = implode( ' LIKE %s OR ', $columns ) . ' LIKE %s';
		$last  = 0;
		$found = array();

		do {
			// phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column names, which cannot be bound.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$id_column} > %d AND ( {$where} ) ORDER BY {$id_column} LIMIT %d", ...array_merge( array( $last ), $likes, array( self::BATCH ) ) ) );

			$full = count( $rows ) === self::BATCH;

			foreach ( $rows as $row ) {
				$last = (int) $row->$id_column;

				foreach ( $columns as $column ) {
					if ( self::mentions( (string) $row->$column, $email ) ) {
						$found[] = $row;
						break;
					}
				}
			}
		} while ( $full );

		return $found;
	}

	public static function mentions( string $text, string $email ): bool {
		for ( $layer = 0; $layer < self::LAYERS; $layer++ ) {
			if ( self::contains( $text, $email ) ) {
				return true;
			}

			$decoded = self::decode( $text );

			if ( $decoded === $text ) {
				return false;
			}

			$text = $decoded;
		}

		return false;
	}

	/**
	 * Letters, digits and what can join them make it another address, as in
	 * jo.ann@example.com or ann@example.com.au. Slashes, quotes and the like are
	 * allowed in an address too, but far more often stand next to one, so those
	 * count as the end of it.
	 */
	private static function contains( string $text, string $email ): bool {
		$pattern = '/([\p{L}\p{N}][._+-]*)?' . preg_quote( $email, '/' ) . '(?![\p{L}\p{N}]|\.[\p{L}\p{N}]|-[\p{L}\p{N}.-]*\.\p{L})/iu';

		if ( false === preg_match_all( $pattern, $text, $matches ) ) {
			// Not valid UTF-8, so go by the ASCII in it. When it can't be read at all,
			// removing too much is better than leaving the address.
			$ascii = (string) preg_replace( '/[\x80-\xff]+/', '?', $text );

			return $ascii === $text || self::contains( $ascii, (string) preg_replace( '/[\x80-\xff]+/', '?', $email ) );
		}

		return in_array( '', $matches[1], true );
	}

	private static function decode( string $text ): string {
		$text = (string) preg_replace_callback(
			'/\\\\(?:u([0-9a-f]{4})|(["\\\\\/])|[bfnrt])/',
			static fn ( array $escape ): string => '' !== ( $escape[1] ?? '' ) ? "&#x{$escape[1]};" : ( $escape[2] ?? ' ' ),
			$text
		);

		return html_entity_decode( rawurldecode( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
