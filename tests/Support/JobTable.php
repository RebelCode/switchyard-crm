<?php

declare( strict_types=1 );

namespace Switchyard\Tests\Support;

use Brain\Monkey\Functions;
use PDO;
use RuntimeException;
use Switchyard\Sync\Queue;

/**
 * Action Scheduler's tables behind $wpdb, and a runner that takes the same steps.
 */
final class JobTable {

	public string $prefix = 'wp_';

	private PDO $db;

	public function __construct() {
		$this->db = new PDO( 'sqlite::memory:' );
		$this->db->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->db->exec( 'CREATE TABLE wp_actionscheduler_groups ( group_id INTEGER PRIMARY KEY, slug TEXT )' );
		$this->db->exec( 'CREATE TABLE wp_actionscheduler_actions ( action_id INTEGER PRIMARY KEY, hook TEXT, status TEXT, args TEXT, extended_args TEXT, group_id INTEGER )' );
		$this->db->exec( "INSERT INTO wp_actionscheduler_groups VALUES ( 1, 'other-plugin' ), ( 2, 'switchyard' )" );

		Functions\when( 'as_enqueue_async_action' )->alias( array( $this, 'add' ) );
		Functions\when( 'as_schedule_single_action' )->alias(
			fn ( int $timestamp, string $hook, array $args, string $group ): int => $this->add( $hook, $args, $group )
		);
	}

	/** @param array<mixed> $args */
	public function add( string $hook, array $args, string $group ): int {
		$json = (string) json_encode( $args );
		$long = strlen( $json ) > 191;

		$this->query(
			$this->prepare(
				"INSERT INTO wp_actionscheduler_actions ( hook, status, args, extended_args, group_id ) SELECT %s, 'pending', %s, " . ( $long ? $this->db->quote( $json ) : 'NULL' ) . ', group_id FROM wp_actionscheduler_groups WHERE slug = %s',
				$hook,
				$long ? md5( $json ) : $json,
				$group
			)
		);

		return (int) $this->db->lastInsertId();
	}

	/** @return list<array<string, mixed>> */
	public function rows( string $status = '' ): array {
		$rows = $this->db->query( 'SELECT * FROM wp_actionscheduler_actions ORDER BY action_id' )->fetchAll( PDO::FETCH_ASSOC );

		return array_values( array_filter( $rows, static fn ( array $row ): bool => '' === $status || $status === $row['status'] ) );
	}

	/** Runs what is pending, and what that queues in turn. */
	public function run( Queue $queue ): void {
		while ( ! empty( $this->rows( 'pending' ) ) ) {
			$id = (int) $this->rows( 'pending' )[0]['action_id'];

			if ( method_exists( $queue, 'on_job_started' ) ) {
				$queue->on_job_started( $id );
			}

			$row = $this->row( $id );
			$this->query( "UPDATE wp_actionscheduler_actions SET status = 'in-progress' WHERE action_id = {$id}" );

			do_action_ref_array( $row['hook'], json_decode( $row['extended_args'] ?? $row['args'], true ) );

			if ( method_exists( $queue, 'on_job_ended' ) ) {
				$queue->on_job_ended();
			}

			if ( 1 !== $this->query( "UPDATE wp_actionscheduler_actions SET status = 'complete' WHERE action_id = {$id}" ) ) {
				throw new RuntimeException( 'Unidentified action. Action Scheduler stops the whole batch here.' );
			}
		}
	}

	/** @return array<string, mixed> */
	private function row( int $id ): array {
		return array_values( array_filter( $this->rows(), static fn ( array $row ): bool => $id === (int) $row['action_id'] ) )[0];
	}

	public function esc_like( string $text ): string {
		return $text;
	}

	/** @param mixed ...$args */
	public function prepare( string $query, ...$args ): string {
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $match ) use ( &$args ): string {
				$value = array_shift( $args );

				return '%d' === $match[0] ? (string) (int) $value : $this->db->quote( (string) $value );
			},
			$query
		);
	}

	public function query( string $query ): int {
		// MySQL's way to delete with a join, and the plugin's own log.
		if ( str_starts_with( $query, 'DELETE' ) ) {
			return 0;
		}

		return (int) $this->db->exec( $query );
	}

	public function get_var( string $query ): ?string {
		if ( str_starts_with( $query, 'SHOW TABLES' ) ) {
			return 'wp_actionscheduler_actions';
		}

		$value = $this->db->query( $query )->fetchColumn();

		return false === $value || null === $value ? null : (string) $value;
	}
}
