<?php
/**
 * Removes UpkeepCheck Visits' table, settings and scheduled event.
 *
 * @package UpkeepVisits
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'upkeep_vis`' );
// Rate limit notes (a hashed address kept for 60 seconds) left in the options table.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_upkeep_vis_rl_' ) . '%', $wpdb->esc_like( '_transient_timeout_upkeep_vis_rl_' ) . '%' ) );
// Notes left by versions before 1.0.2, which used a shorter name.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_upk_rl_' ) . '%', $wpdb->esc_like( '_transient_timeout_upk_rl_' ) . '%' ) );
wp_clear_scheduled_hook( 'upkeep_vis_rl_clean' );
delete_option( 'upkeep_vis_opts' );
delete_option( 'upkeep_vis_db' );
wp_clear_scheduled_hook( 'upkeep_vis_purge' );
