<?php

declare( strict_types=1 );

namespace Switchyard\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase {

	/** @var array<string, mixed> */
	protected array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		Monkey\setUp();

		$this->transients = array();

		$this->stub_wordpress();
	}

	protected function tearDown(): void {
		Monkey\tearDown();

		parent::tearDown();
	}

	/**
	 * The WordPress functions the units under test reach for.
	 *
	 * Transients are backed by a real array so circuit-breaker and cache
	 * behaviour can be asserted rather than mocked away.
	 */
	protected function stub_wordpress(): void {
		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'delete_user_meta' )->justReturn( true );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_js' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'esc_attr' )->returnArg( 1 );
		Functions\when( 'sanitize_title' )->alias( static fn( string $t ): string => strtolower( str_replace( ' ', '-', $t ) ) );
		Functions\when( '_get_cron_array' )->justReturn( array() );
		Functions\when( 'wp_doing_cron' )->justReturn( false );

		// Once a test has defined these they are there for all the others, so they
		// always are. Jobs run straight away unless a test does something else.
		Functions\when( 'as_enqueue_async_action' )->alias(
			static function ( string $hook, array $args ): int {
				do_action_ref_array( $hook, $args );

				return 0;
			}
		);
		Functions\when( 'as_schedule_single_action' )->justReturn( 0 );
		Functions\when( 'home_url' )->justReturn( 'https://example.test' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
		Functions\when( 'is_email' )->alias(
			static fn( $email ): bool => is_string( $email ) && (bool) filter_var( $email, FILTER_VALIDATE_EMAIL )
		);

		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url = '' ) {
				if ( ! is_array( $args ) ) {
					return $url;
				}

				$separator = str_contains( (string) $url, '?' ) ? '&' : '?';
				$pairs     = array();

				// WordPress doesn't encode the values either.
				foreach ( $args as $key => $value ) {
					$pairs[] = $key . '=' . $value;
				}

				return $url . $separator . implode( '&', $pairs );
			}
		);

		Functions\when( 'wp_parse_url' )->alias(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- this stub *is* the wrapper.
			static fn( string $url, int $component = -1 ) => \parse_url( $url, $component )
		);

		Functions\when( 'get_transient' )->alias(
			fn( string $key ) => $this->transients[ $key ] ?? false
		);

		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ): bool {
				$this->transients[ $key ] = $value;

				return true;
			}
		);

		Functions\when( 'delete_transient' )->alias(
			function ( string $key ): bool {
				unset( $this->transients[ $key ] );

				return true;
			}
		);
	}
}
