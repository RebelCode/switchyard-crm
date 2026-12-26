<?php

declare( strict_types=1 );

namespace Switchyard\Sync;

use Switchyard\EmailMatch;
use Switchyard\Logger\Logger;
use Switchyard\Settings;

/**
 * Defers CRM work off the request that triggered it.
 *
 * Action Scheduler is the transport when it is available, which it is on any
 * WooCommerce site and via the bundled copy otherwise. When async is turned
 * off, or the scheduler is missing, work runs inline so behaviour degrades to
 * slower rather than broken.
 */
final class Queue {

	private Settings $settings;
	private Logger $logger;
	public const GROUP = 'switchyard';

	/** What the arguments of a withdrawn job are replaced with. */
	private const WITHDRAWN = '["erased"]';

	/** The Action Scheduler job that is running now, 0 when none is. */
	private int $running = 0;

	public function __construct( Settings $settings, Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	public function register_hooks(): void {
		add_action( 'action_scheduler_begin_execute', array( $this, 'on_job_started' ) );
		add_action( 'action_scheduler_after_execute', array( $this, 'on_job_ended' ) );
		add_action( 'action_scheduler_failed_execution', array( $this, 'on_job_ended' ) );
	}

	public function on_job_started( int $job_id ): void {
		$this->running = $job_id;
	}

	public function on_job_ended(): void {
		$this->running = 0;
	}

	public function available(): bool {
		return function_exists( 'as_enqueue_async_action' );
	}

	private function should_defer(): bool {
		if ( ! $this->settings->bool( 'async_sync' ) || ! $this->available() ) {
			return false;
		}

		// Running inline during WP-CLI and cron keeps batch jobs observable
		// rather than scheduling millions of follow-up actions.
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() ) {
			return false;
		}

		return (bool) apply_filters( 'switchyard_defer_sync', true );
	}

	/**
	 * @param array<mixed> $args
	 */
	public function dispatch( string $hook, array $args = array() ): void {
		if ( ! $this->should_defer() ) {
			if ( ! $this->available() && $this->settings->bool( 'async_sync' ) ) {
				$this->logger->debug(
					'Action Scheduler is unavailable, so this job ran inline.',
					array( 'hook' => $hook )
				);
			}

			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- caller supplies an already-prefixed hook.
				do_action_ref_array( $hook, $args );

			return;
		}

		$this->withdraw_follow_up( (int) as_enqueue_async_action( $hook, $args, self::GROUP ) );
	}

	/**
	 * Schedules work for later, used for retries after a rate limit.
	 *
	 * @param array<mixed> $args
	 */
	public function schedule( int $timestamp, string $hook, array $args = array() ): void {
		if ( ! $this->available() ) {
			wp_schedule_single_event( $timestamp, $hook, $args );

			return;
		}

		$this->withdraw_follow_up( (int) as_schedule_single_action( $timestamp, $hook, $args, self::GROUP ) );
	}

	/**
	 * Whether an identical job is already queued, so repeated triggers within
	 * one request collapse into a single sync.
	 *
	 * @param array<mixed> $args
	 */
	public function is_queued( string $hook, array $args = array() ): bool {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return false;
		}

		return as_has_scheduled_action( $hook, $args, self::GROUP );
	}

	public function cancel( string $hook ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, null, self::GROUP );
		}
	}

	/**
	 * Withdraws the jobs about a person who is being erased, and wipes what they
	 * carry. The rows stay, because Action Scheduler can't finish a running job
	 * whose row is gone.
	 *
	 * @param list<string> $hooks
	 * @param list<int>    $ids   User or order IDs, the first argument of these hooks.
	 * @return int How many jobs there were, finished ones included.
	 */
	public function withdraw( array $hooks, array $ids ): int {
		global $wpdb;

		$count = 0;

		foreach ( array_chunk( $ids, 50 ) as $chunk ) {
			$jobs = array();

			foreach ( $hooks as $hook ) {
				foreach ( $chunk as $id ) {
					$jobs[] = $wpdb->prepare( '( hook = %s AND ( args = %s OR args LIKE %s OR extended_args LIKE %s ) )', $hook, "[{$id}]", "[{$id},%", "[{$id},%" );
				}
			}

			$count += $this->wipe( implode( ' OR ', $jobs ) );
		}

		// Where schedule() leaves a retry when there is no Action Scheduler.
		foreach ( _get_cron_array() as $timestamp => $events ) {
			foreach ( array_intersect_key( $events, array_flip( $hooks ) ) as $hook => $jobs ) {
				foreach ( $jobs as $job ) {
					if ( in_array( $job['args'][0] ?? null, $ids, true ) ) {
						wp_unschedule_event( $timestamp, $hook, $job['args'] );
						++$count;
					}
				}
			}
		}

		return $count;
	}

	/**
	 * Withdraws the jobs that mention an email address, whatever they are for.
	 */
	public function withdraw_email( string $email ): int {
		global $wpdb;

		if ( ! $this->has_table() ) {
			return 0;
		}

		$count = 0;

		// Until there are none left, because a job that was running can have queued
		// another between the search and its own withdrawal.
		do {
			$wiped = 0;
			$jobs  = EmailMatch::rows( $wpdb->prefix . 'actionscheduler_actions', 'action_id', array( 'args', 'extended_args' ), $email );

			foreach ( array_chunk( array_map( 'intval', array_column( $jobs, 'action_id' ) ), 500 ) as $ids ) {
				$wiped += $this->wipe( 'action_id IN ( ' . implode( ', ', $ids ) . ' )' );
			}

			$count += $wiped;
		} while ( $wiped > 0 );

		return $count;
	}

	/**
	 * Whether the job that is running now was withdrawn after it started.
	 */
	public function is_withdrawn(): bool {
		global $wpdb;

		if ( 0 === $this->running ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name; the row can have changed since Action Scheduler read it.
		return self::WITHDRAWN === $wpdb->get_var( $wpdb->prepare( "SELECT args FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id = %d", $this->running ) );
	}

	/**
	 * A withdrawn job can still queue another, like the retry after a rate limit.
	 * It is queued before this looks, so an erasure at any moment finds one of
	 * the two.
	 */
	private function withdraw_follow_up( int $job_id ): void {
		global $wpdb;

		if ( $this->is_withdrawn() ) {
			$this->wipe( $wpdb->prepare( 'action_id = %d', $job_id ) );
		}
	}

	private function has_table(): bool {
		global $wpdb;

		$actions = $wpdb->prefix . 'actionscheduler_actions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $actions ) ) === $actions;
	}

	/**
	 * @param string $where Prepared SQL.
	 */
	private function wipe( string $where ): int {
		global $wpdb;

		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';

		if ( ! $this->has_table() ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$set = $wpdb->prepare(
			"UPDATE {$actions} SET status = CASE WHEN status IN ( 'pending', 'in-progress' ) THEN 'canceled' ELSE status END, args = %s, extended_args = NULL WHERE group_id IN ( SELECT group_id FROM {$groups} WHERE slug = %s )",
			self::WITHDRAWN,
			self::GROUP
		);

		return (int) $wpdb->query( "{$set} AND ( {$where} )" );
		// phpcs:enable
	}
}
