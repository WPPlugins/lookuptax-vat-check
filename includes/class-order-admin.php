<?php
/**
 * Admin order screen: the stored verdict.
 * Works with both the legacy and HPOS order screens (it reads via WC_Order).
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order admin.
 */
class LookupTax_VAT_Order_Admin {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'render' ) );
	}

	/**
	 * Label for a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function label( $status ) {
		$labels = array(
			'VALID'         => __( 'Valid', 'lookuptax-vat-check' ),
			'INVALID'       => __( 'Invalid', 'lookuptax-vat-check' ),
			'INDETERMINATE' => __( 'Could not verify (registry unavailable)', 'lookuptax-vat-check' ),
			'UNVERIFIED'    => __( 'Format checked only', 'lookuptax-vat-check' ),
			'UNSUPPORTED'   => __( 'Country not supported', 'lookuptax-vat-check' ),
			'NOT_CHECKED'   => __( 'Not checked (no reverse charge possible)', 'lookuptax-vat-check' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * The verdict block on the order screen.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function render( $order ) {
		$vat = (string) $order->get_meta( LookupTax_VAT_Checkout::META_VAT );
		if ( '' === $vat ) {
			return;
		}
		$status  = (string) $order->get_meta( LookupTax_VAT_Checkout::META_STATUS );
		$name    = (string) $order->get_meta( LookupTax_VAT_Checkout::META_NAME );
		$checked = (string) $order->get_meta( LookupTax_VAT_Checkout::META_CHECKED_AT );
		$reverse = 'yes' === $order->get_meta( LookupTax_VAT_Checkout::META_REVERSE );
		$flag    = (string) $order->get_meta( LookupTax_VAT_Checkout::META_FLAG );
		$scope   = (string) $order->get_meta( LookupTax_VAT_Checkout::META_SCOPE );

		echo '<div class="lookuptax-vat"><h3>' . esc_html__( 'VAT number (LookupTax)', 'lookuptax-vat-check' ) . '</h3><p>';
		echo '<strong>' . esc_html( $vat ) . '</strong> — ' . esc_html( self::label( $status ) );
		if ( '' !== $name ) {
			echo '<br>' . esc_html( $name );
		}
		echo '<br>' . esc_html( $reverse ? __( 'Reverse charge applied (0% VAT).', 'lookuptax-vat-check' ) : __( 'VAT charged.', 'lookuptax-vat-check' ) );
		if ( 'record' === $scope ) {
			echo '<br><small>' . esc_html__( 'Checked for your records; tax not changed.', 'lookuptax-vat-check' ) . '</small>';
		}
		if ( LookupTax_VAT_Subscriptions::FLAG_VAT_CHARGED === $flag ) {
			echo '<br><small>' . esc_html__( 'Renewal: number no longer valid, VAT charged.', 'lookuptax-vat-check' ) . '</small>';
		}
		if ( '' !== $flag ) {
			echo '<br><mark class="order-status status-on-hold"><span>' . esc_html__( 'Review', 'lookuptax-vat-check' ) . '</span></mark>';
		}
		if ( '' !== $checked ) {
			/* translators: %s: ISO timestamp */
			echo '<br><small>' . esc_html( sprintf( __( 'Checked %s', 'lookuptax-vat-check' ), $checked ) ) . '</small>';
		}
		echo '</p></div>';
	}
}
