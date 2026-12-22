<?php
/**
 * Remove the plugin's settings, credentials and queued tasks. Media files are never deleted.
 *
 * @package Bili_Media_Offload
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the data of the current site.
 *
 * @return void
 */
function bilimo_uninstall_site() {
	global $wpdb;

	delete_option( 'bilimo_settings' );
	delete_option( 'bilimo_queue_token' );

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of the plugin's own records and queue rows; no API covers them once the plugin is inactive.

	// Records of items still in the cloud are kept: they are the only link to files that may not be on this server.
	$last_id = 0;
	do {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id FROM {$wpdb->postmeta} WHERE meta_key = 'bilimo_offload_data' AND meta_id > %d ORDER BY meta_id ASC LIMIT 500", $last_id ) );
		foreach ( $rows as $row ) {
			$last_id = (int) $row->meta_id;
			$data    = get_post_meta( (int) $row->post_id, 'bilimo_offload_data', true );
			if ( ! is_array( $data ) || empty( $data['sizes_offloaded'] ) ) {
				delete_metadata_by_mid( 'post', $last_id );
			}
		}
	} while ( $rows );

	$table = $wpdb->prefix . 'actionscheduler_groups';
	if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
		$groups = $wpdb->esc_like( 'bilimo_' ) . '%';
		$wpdb->query( $wpdb->prepare( "DELETE l FROM {$wpdb->prefix}actionscheduler_logs l INNER JOIN {$wpdb->prefix}actionscheduler_actions a ON a.action_id = l.action_id INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE g.slug LIKE %s", $groups ) );
		$wpdb->query( $wpdb->prepare( "DELETE a FROM {$wpdb->prefix}actionscheduler_actions a INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id WHERE g.slug LIKE %s", $groups ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_groups WHERE slug LIKE %s", $groups ) );
	}
	// phpcs:enable
}

if ( is_multisite() ) {
	$bilimo_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $bilimo_site_ids as $bilimo_site_id ) {
		switch_to_blog( $bilimo_site_id );
		bilimo_uninstall_site();
		restore_current_blog();
	}
} else {
	bilimo_uninstall_site();
}
