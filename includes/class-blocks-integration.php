<?php
/**
 * Checkout block integration: loads the bundled script that shows
 * "Registered to: <name>" in the order summary. Loaded only when the
 * WooCommerce Blocks IntegrationInterface exists.
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Blocks integration.
 */
class LookupTax_VAT_Blocks_Integration implements \Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface {

	const HANDLE = 'lookuptax-vat-check-blocks';

	/**
	 * Integration name (also the wcSettings key prefix: lookuptax-vat-check_data).
	 *
	 * @return string
	 */
	public function get_name() {
		return 'lookuptax-vat-check';
	}

	/**
	 * Register the script (bundled, no remote assets).
	 */
	public function initialize() {
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/js/blocks-vat-name.js', LOOKUPTAX_VAT_CHECK_FILE ),
			array( 'wc-blocks-checkout', 'wc-settings', 'wp-element', 'wp-plugins' ),
			LOOKUPTAX_VAT_CHECK_VERSION,
			true
		);
	}

	/**
	 * Frontend scripts.
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( self::HANDLE );
	}

	/**
	 * Editor scripts (none).
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array();
	}

	/**
	 * Data for the script.
	 *
	 * @return array
	 */
	public function get_script_data() {
		return array(
			/* translators: %s: business name returned by the registry */
			'registeredTo' => __( 'Registered to: %s', 'lookuptax-vat-check' ),
		);
	}
}
