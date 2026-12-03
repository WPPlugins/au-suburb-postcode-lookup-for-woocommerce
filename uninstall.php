<?php
/**
 * Removes cached suburb lookups when the plugin is deleted.
 *
 * @package AUSL
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_ausl_v3_pc_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_ausl_v3_pc_' ) . '%'
	)
);
