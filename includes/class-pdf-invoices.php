<?php
/**
 * PDF Invoices & Packing Slips for WooCommerce (WP Overnight): print the
 * number and the check result under the billing address on
 * invoices. Hooked only when that plugin is active.
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * PDF invoices.
 */
class LookupTax_VAT_Pdf_Invoices {

	/**
	 * Hooks.
	 */
	public static function init() {
		$s = LookupTax_VAT_Settings::get();
		if ( 'yes' !== $s['pdf_invoice'] || ! self::active() ) {
			return;
		}
		// Template action wpo_wcpdf_after_billing_address passes the document type, the order and the document.
		add_action( 'wpo_wcpdf_after_billing_address', array( __CLASS__, 'render' ), 10, 2 );
	}

	/**
	 * Is the PDF invoices plugin active?
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WPO_WCPDF' ) || function_exists( 'WPO_WCPDF' );
	}

	/**
	 * Print the block (invoices only; escaped).
	 *
	 * @param string   $document_type Document type ('invoice', 'packing-slip', …).
	 * @param WC_Order $order         Order.
	 */
	public static function render( $document_type, $order = null ) {
		if ( 'invoice' !== $document_type || ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}
		$vat = (string) $order->get_meta( LookupTax_VAT_Checkout::META_VAT );
		if ( '' === $vat ) {
			return;
		}
		$status  = (string) $order->get_meta( LookupTax_VAT_Checkout::META_STATUS );
		$reverse = 'yes' === $order->get_meta( LookupTax_VAT_Checkout::META_REVERSE );

		echo '<div class="lookuptax-vat">' . esc_html( LookupTax_VAT_Settings::field_label() ) . ': ' . esc_html( $vat );
		if ( '' !== $status && 'NOT_CHECKED' !== $status ) {
			echo '<br>' . esc_html( LookupTax_VAT_Order_Admin::label( $status ) );
		}
		if ( $reverse ) {
			echo '<br>' . esc_html__( 'Reverse charge: VAT to be accounted for by the recipient.', 'lookuptax-vat-check' );
		}
		echo '</div>';
	}
}
