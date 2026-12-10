<?php
/**
 * Removes the plugin's options and transients (all settings, including the 1.1
 * ones, live in lookuptax_vat_check_settings), on every site of a multisite
 * network. Order meta and customer (user) meta are kept: they are part of the
 * merchant's tax records (customers can still have them erased through the
 * WordPress personal-data eraser).
 *
 * @package LookupTax_VAT_Check
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean one site.
 */
function lookuptax_vat_check_uninstall_site() {
	global $wpdb;
	foreach ( array( 'lookuptax_vat_check_settings', 'lookuptax_vat_check_api_key', 'lookuptax_vat_check_key_alert', 'lookuptax_vat_check_hourly', 'lookuptax_vat_check_cap_hit' ) as $option ) {
		delete_option( $option );
	}
	// Cached verdicts and per-IP counters (transients; they also expire on their own).
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_lookuptax\_vat\_%' OR option_name LIKE '\_transient\_timeout\_lookuptax\_vat\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

if ( is_multisite() ) {
	// get_sites() returns 100 sites by default: page through all of them.
	$lookuptax_vat_check_offset = 0;
	do {
		$lookuptax_vat_check_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $lookuptax_vat_check_offset,
			)
		);
		foreach ( $lookuptax_vat_check_sites as $lookuptax_vat_check_site_id ) {
			switch_to_blog( (int) $lookuptax_vat_check_site_id );
			lookuptax_vat_check_uninstall_site();
			restore_current_blog();
		}
		$lookuptax_vat_check_offset += 100;
		$lookuptax_vat_check_page    = count( $lookuptax_vat_check_sites );
	} while ( 100 === $lookuptax_vat_check_page );
} else {
	lookuptax_vat_check_uninstall_site();
}
