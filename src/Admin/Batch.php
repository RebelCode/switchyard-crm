<?php

declare( strict_types=1 );

namespace Switchyard\Admin;

use Switchyard\Sync\ContactResolver;
use Switchyard\Sync\Queue;

/**
 * Fans a job out over every user, one scheduled action per user.
 *
 * Per-user actions rather than one long-running job: a site with 50,000 users
 * would otherwise time out, and a single failure would lose the whole run.
 */
final class Batch {

	private const CHUNK = 500;

	/**
	 * @param bool $with_email Also pass each job a hash of the user's address as it is now.
	 */
	public static function queue_all( string $hook, bool $with_email = false ): int {
		$queued = 0;
		$paged  = 1;

		do {
			$users = get_users(
				array(
					'fields'  => array( 'ID', 'user_email' ),
					'number'  => self::CHUNK,
					'paged'   => $paged,
					'orderby' => 'ID',
				)
			);

			// The hook is supplied by the caller and is always one of this
			// plugin's own switchyard_-prefixed constants; it is never user input.
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
			foreach ( $users as $user ) {
				$args = array( (int) $user->ID );

				if ( $with_email ) {
					$args[] = ContactResolver::email_hash( $user->user_email );
				}

				if ( function_exists( 'as_enqueue_async_action' ) ) {
					as_enqueue_async_action( $hook, $args, Queue::GROUP );
				} else {
					do_action( $hook, ...$args );
				}

				++$queued;
			}
			// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound

			++$paged;
			$fetched = count( $users );
		} while ( self::CHUNK === $fetched );

		return $queued;
	}
}
