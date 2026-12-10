<?php
/**
 * Plugin Name:       LookupTax VAT Check
 * Description:       Verifies B2B VAT numbers and tax IDs with LookupTax and applies the EU reverse charge to valid ones.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.9
 * WC tested up to:   11.3
 * Author:            LookupTax
 * Author URI:        https://lookuptax.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lookuptax-vat-check
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

define( 'LOOKUPTAX_VAT_CHECK_VERSION', '1.1.0' );
define( 'LOOKUPTAX_VAT_CHECK_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-rules.php';
require_once __DIR__ . '/includes/class-api-client.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-checker.php';
require_once __DIR__ . '/includes/class-checkout.php';
require_once __DIR__ . '/includes/class-order-admin.php';
require_once __DIR__ . '/includes/class-account.php';
require_once __DIR__ . '/includes/class-subscriptions.php';
require_once __DIR__ . '/includes/class-pdf-invoices.php';
require_once __DIR__ . '/includes/class-privacy.php';

// HPOS + Cart/Checkout blocks compatibility.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', LOOKUPTAX_VAT_CHECK_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', LOOKUPTAX_VAT_CHECK_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		$checker = new LookupTax_VAT_Checker();
		LookupTax_VAT_Settings::init();
		LookupTax_VAT_Checkout::init( $checker );
		LookupTax_VAT_Order_Admin::init();
		LookupTax_VAT_Account::init( $checker );
		LookupTax_VAT_Subscriptions::init( $checker ); // Only hooks when WooCommerce Subscriptions is active.
		LookupTax_VAT_Pdf_Invoices::init(); // Only hooks when PDF Invoices & Packing Slips is active.
		LookupTax_VAT_Privacy::init();
	}
);

// Suggested privacy-policy text (Settings → Privacy).
add_action(
	'admin_init',
	static function () {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'LookupTax VAT Check',
				wp_kses_post( '<p>' . __( 'When a customer enters a VAT number or tax ID at checkout, in their account or when registering, the number and its country are sent to LookupTax (lookuptax.com) to check it with the issuing tax authority. No name, address, email or order details are sent. The result and the registered business name returned by the registry are stored with the order and, for account holders, on their customer account. Subscription renewals re-check the saved number. The number and result may be printed on invoices.', 'lookuptax-vat-check' ) . '</p>' )
			);
		}
	}
);
