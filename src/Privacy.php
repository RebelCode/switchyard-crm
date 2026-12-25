<?php

declare( strict_types=1 );

namespace Switchyard;

use Switchyard\Integration\Ecommerce\EasyDigitalDownloads;
use Switchyard\Integration\Ecommerce\PurchaseTags;
use Switchyard\Logger\LogTable;
use Switchyard\Sync\ContactResolver;
use Switchyard\Sync\Queue;
use Switchyard\Sync\TagEngine;
use Switchyard\Sync\UserSync;

/**
 * Personal-data export and erasure for the data this plugin stores in WordPress.
 */
final class Privacy {

	private const STORE_META = array(
		'switchyard_wc_order_count',
		'switchyard_wc_total_spent',
		'switchyard_wc_last_order',
		'switchyard_edd_purchase_count',
		'switchyard_edd_lifetime_value',
	);

	/** Jobs whose first argument is a user ID. */
	private const USER_JOBS = array(
		UserSync::HOOK_PUSH,
		UserSync::HOOK_PULL,
		UserSync::HOOK_REGISTER,
		UserSync::HOOK_CONFIRM_EMAIL,
		EasyDigitalDownloads::HOOK_SETTLE_USER,
		'switchyard_apply_tags_async',
		'switchyard_remove_tags_async',
		'switchyard_refresh_user_tags',
		'switchyard_batch_push_user',
	);

	private ContactResolver $resolver;
	private TagEngine $tags;
	private PurchaseTags $purchases;
	private Queue $queue;
	public function __construct( ContactResolver $resolver, TagEngine $tags, PurchaseTags $purchases, Queue $queue ) {
		$this->resolver  = $resolver;
		$this->tags      = $tags;
		$this->purchases = $purchases;
		$this->queue     = $queue;
	}
	public function register_hooks(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_policy_text' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['switchyard-crm'] = array(
			'exporter_friendly_name' => __( 'Switchyard CRM', 'switchyard-crm' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * @param array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		// First, because the stores' own erasers take the email off the orders it
		// has to find.
		return array(
			'switchyard-crm' => array(
				'eraser_friendly_name' => __( 'Switchyard CRM', 'switchyard-crm' ),
				'callback'             => array( $this, 'erase' ),
			),
		) + $erasers;
	}

	/**
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( string $email ): array {
		global $wpdb;

		$data = array();
		$user = get_user_by( 'email', $email );
		$id   = null;

		if ( $user instanceof \WP_User ) {
			$rows = array();
			$id   = $this->resolver->cached_id( $user->ID ) ?? $this->resolver->provisional_id( $user->ID );

			if ( null !== $id ) {
				$rows[] = array(
					'name'  => __( 'CRM contact ID', 'switchyard-crm' ),
					'value' => $id,
				);
			}

			$tags = $this->tags->get_tags( $user->ID );

			if ( array() !== $tags ) {
				$rows[] = array(
					'name'  => __( 'CRM tags', 'switchyard-crm' ),
					'value' => implode( ', ', $tags ),
				);
			}

			$synced = get_user_meta( $user->ID, ContactResolver::meta_key( UserSync::META_LAST_SYNC ), true );

			if ( is_scalar( $synced ) && '' !== (string) $synced ) {
				$rows[] = array(
					'name'  => UserSync::META_LAST_SYNC,
					'value' => (string) $synced,
				);
			}

			foreach ( self::STORE_META as $key ) {
				$value = get_user_meta( $user->ID, $key, true );

				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$rows[] = array(
						'name'  => $key,
						'value' => (string) $value,
					);
				}
			}

			if ( array() !== $rows ) {
				$data[] = array(
					'group_id'    => 'switchyard-crm',
					'group_label' => __( 'CRM sync', 'switchyard-crm' ),
					'item_id'     => 'switchyard-crm-' . $user->ID,
					'data'        => $rows,
				);
			}
		}

		foreach ( $this->purchases->personal_data( $user instanceof \WP_User ? $user->ID : 0, $email, $id ?? '' ) as $order ) {
			$data[] = array(
				'group_id'    => 'switchyard-crm-orders',
				'group_label' => __( 'CRM order tags', 'switchyard-crm' ),
				'item_id'     => 'switchyard-crm-' . $order['store'] . '-' . $order['id'],
				'data'        => array(
					array(
						'name'  => __( 'Order', 'switchyard-crm' ),
						'value' => (string) $order['id'],
					),
					array(
						'name'  => __( 'CRM contact ID', 'switchyard-crm' ),
						'value' => $order['contact'],
					),
					array(
						'name'  => __( 'CRM tags', 'switchyard-crm' ),
						'value' => implode( ', ', $order['tags'] ),
					),
				),
			);
		}

		$table = LogTable::name();
		$like  = '%' . $wpdb->esc_like( $email ) . '%';
		$enc   = '%' . $wpdb->esc_like( rawurlencode( $email ) ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$logs = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, level, message FROM {$table} WHERE message LIKE %s OR context LIKE %s OR message LIKE %s OR context LIKE %s", $like, $like, $enc, $enc ) );
		// phpcs:enable

		foreach ( is_array( $logs ) ? $logs : array() as $log ) {
			$data[] = array(
				'group_id'    => 'switchyard-crm-log',
				'group_label' => __( 'CRM sync log', 'switchyard-crm' ),
				'item_id'     => 'switchyard-crm-log-' . (int) $log->id,
				'data'        => array(
					array(
						'name'  => __( 'Time', 'switchyard-crm' ),
						'value' => (string) $log->created_at,
					),
					array(
						'name'  => __( 'Message', 'switchyard-crm' ),
						'value' => (string) $log->message,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email ): array {
		global $wpdb;

		$removed = false;
		$user    = get_user_by( 'email', $email );
		$user_id = $user instanceof \WP_User ? $user->ID : 0;
		$contact = $user_id > 0 ? $this->resolver->cached_id( $user_id ) ?? $this->resolver->provisional_id( $user_id ) : null;

		// First, because the orders are found by what is cleared below.
		$queued = $this->queue->withdraw_email( $email ) + $this->queue->withdraw( self::USER_JOBS, $user_id > 0 ? array( $user_id ) : array() );

		foreach ( $this->purchases->jobs( $user_id, $email, $contact ?? '' ) as list( $hooks, $order_ids ) ) {
			$queued += $this->queue->withdraw( $hooks, $order_ids );
		}

		if ( $user instanceof \WP_User ) {
			foreach ( array( UserSync::META_LAST_SYNC, ContactResolver::META_CONTACT_ID, ContactResolver::META_PROVISIONAL, ContactResolver::META_CONFIRMED_EMAIL, TagEngine::META_TAGS, TagEngine::META_KEPT ) as $key ) {
				$removed = delete_user_meta( $user->ID, ContactResolver::meta_key( $key ) ) || $removed;

				// From before the site joined a network, when keys had no blog ID.
				$removed = delete_user_meta( $user->ID, $key ) || $removed;
			}

			foreach ( self::STORE_META as $key ) {
				$removed = delete_user_meta( $user->ID, $key ) || $removed;
			}
		}

		$orders  = $this->purchases->erase_personal_data( $user_id, $email, $contact ?? '' );
		$removed = $orders['found'] || $removed;

		$table = LogTable::name();
		$like  = '%' . $wpdb->esc_like( $email ) . '%';
		$enc   = '%' . $wpdb->esc_like( rawurlencode( $email ) ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$logs = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE message LIKE %s OR context LIKE %s OR message LIKE %s OR context LIKE %s", $like, $like, $enc, $enc ) );
		// phpcs:enable

		/**
		 * Fires when a person's data is erased, so a site can also remove the
		 * contact from its CRM.
		 *
		 * @param string      $email      The erased email address.
		 * @param string|null $contact_id The CRM contact ID the user was linked to.
		 */
		do_action( 'switchyard_erased_personal_data', $email, $contact );

		return array(
			'items_removed'  => $removed || (int) $logs > 0 || $queued > 0,
			'items_retained' => false,
			'messages'       => $orders['tagged']
				? array( __( 'Orders that gave this person tags in your CRM no longer say so. Refunding them later will not remove those tags, so remove them in the CRM by hand.', 'switchyard-crm' ) )
				: array(),
			'done'           => true,
		);
	}

	public function add_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			'Switchyard CRM',
			wp_kses_post(
				'<h3>' . __( 'CRM sync', 'switchyard-crm' ) . '</h3><p>'
				. __( 'When you register, update your profile, submit a connected form or place an order, your name, email address and the other details you provide are sent to our CRM provider so we can contact you and manage your account. The CRM contact ID and the tags assigned to you are stored on this site to control access to content. Sync activity, including error messages that may mention your email address, is logged here for a limited time. Once your data has been erased from this site, refunding an earlier order no longer changes your tags at our CRM provider.', 'switchyard-crm' )
				. '</p>'
			)
		);
	}
}
