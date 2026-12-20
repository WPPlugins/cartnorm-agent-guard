<?php
/**
 * Uninstall: removes settings, the activity log, placeholders and the AI users created by Agent Guard —
 * only when the owner chose that in Settings.
 *
 * @package Cartnorm\AgentGuard
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean one site.
 */
function cartnorm_ag_uninstall_site() {
	global $wpdb;
	// Placeholders hold real customer data and are useless without the plugin: always removed.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- our own table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'cartnorm_ag_tokens' ) );
	wp_clear_scheduled_hook( 'cartnorm_ag_cleanup' );
	$s = get_option( 'cartnorm_ag_settings', array() );
	if ( ! is_array( $s ) || empty( $s['remove_data'] ) || 'yes' !== $s['remove_data'] ) {
		return; // AI users stay, with their roles reduced to "read" on deactivation.
	}
	if ( ! function_exists( 'wp_delete_user' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php'; // Not loaded when uninstalling from WP-CLI.
	}
	$cartnorm_ag_admins   = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1, 'orderby' => 'ID' ) );
	$cartnorm_ag_reassign = $cartnorm_ag_admins ? (int) $cartnorm_ag_admins[0] : null;
	foreach ( get_users( array( 'meta_key' => '_cartnorm_ag_agent', 'fields' => 'ID', 'number' => 200 ) ) as $cartnorm_ag_uid ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		wp_delete_user( (int) $cartnorm_ag_uid, $cartnorm_ag_reassign ); // Their posts go to an administrator.
	}
	foreach ( array( 'read', 'content', 'shop' ) as $cartnorm_ag_preset ) {
		remove_role( 'cartnorm_ai_agent_' . $cartnorm_ag_preset );
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removing our own data.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'cartnorm_ag_log' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'cartnorm_ag_' ) . '%' ) );
	// phpcs:enable
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $cartnorm_ag_blog ) {
		switch_to_blog( $cartnorm_ag_blog );
		cartnorm_ag_uninstall_site();
		restore_current_blog();
	}
} else {
	cartnorm_ag_uninstall_site();
}
