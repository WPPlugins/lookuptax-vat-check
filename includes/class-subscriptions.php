<?php
/**
 * WooCommerce Subscriptions: re-check the stored number on each renewal order
 * and recompute the exemption. Hooked only when Subscriptions is active.
 *
 * Never blocks a renewal: any failure keeps the order as WooCommerce
 * Subscriptions created it, adds an order note, and returns it unchanged.
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Subscriptions.
 */
class LookupTax_VAT_Subscriptions {

	const FLAG_VAT_CHARGED = 'renewal_vat_charged';

	/**
	 * Checker.
	 *
	 * @var LookupTax_VAT_Checker
	 */
	private static $checker;

	/**
	 * Hooks (only when WooCommerce Subscriptions is active).
	 *
	 * @param LookupTax_VAT_Checker $checker Checker.
	 */
	public static function init( LookupTax_VAT_Checker $checker ) {
		self::$checker = $checker;
		$s             = LookupTax_VAT_Settings::get();
		if ( 'yes' !== $s['enabled'] || 'yes' !== $s['renewal_recheck'] || ! self::active() ) {
			return;
		}
		// Filter in wcs_create_renewal_order( $subscription ): ( WC_Order $renewal_order, WC_Subscription $subscription ).
		add_filter( 'wcs_renewal_order_created', array( __CLASS__, 'on_renewal_order_created' ), 20, 2 );
	}

	/**
	 * Is WooCommerce Subscriptions active?
	 *
	 * @return bool
	 */
	public static function active() {
		return class_exists( 'WC_Subscriptions' ) || class_exists( 'WC_Subscriptions_Core_Plugin' ) || function_exists( 'wcs_create_renewal_order' );
	}

	/**
	 * Renewal order created. Always returns the order it was given.
	 *
	 * @param WC_Order $renewal_order Renewal order.
	 * @param object   $subscription  WC_Subscription.
	 * @return WC_Order
	 */
	public static function on_renewal_order_created( $renewal_order, $subscription ) {
		if ( ! is_object( $renewal_order ) || ! method_exists( $renewal_order, 'get_meta' ) ) {
			return $renewal_order;
		}
		try {
			self::recheck( $renewal_order, $subscription );
		} catch ( \Throwable $e ) {
			try {
				$renewal_order->add_order_note( __( 'LookupTax: the renewal VAT re-check failed; the order was left as created. Review before filing.', 'lookuptax-vat-check' ) );
			} catch ( \Throwable $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- never block a renewal.
				unset( $ignored );
			}
		}
		return $renewal_order;
	}

	/**
	 * The stored number for this renewal: the renewal order (copied from the
	 * subscription), the subscription, its parent order, then the customer.
	 *
	 * @param WC_Order $renewal_order Renewal order.
	 * @param object   $subscription  Subscription.
	 * @return string
	 */
	public static function stored_number( $renewal_order, $subscription ) {
		$parent     = is_object( $subscription ) && method_exists( $subscription, 'get_parent' ) ? $subscription->get_parent() : null;
		$candidates = array(
			$renewal_order->get_meta( LookupTax_VAT_Checkout::META_VAT ),
			is_object( $subscription ) && method_exists( $subscription, 'get_meta' ) ? $subscription->get_meta( LookupTax_VAT_Checkout::META_VAT ) : '',
			is_object( $parent ) && method_exists( $parent, 'get_meta' ) ? $parent->get_meta( LookupTax_VAT_Checkout::META_VAT ) : '',
			method_exists( $renewal_order, 'get_customer_id' ) && $renewal_order->get_customer_id() ? get_user_meta( (int) $renewal_order->get_customer_id(), LookupTax_VAT_Checkout::FIELD, true ) : '',
		);
		foreach ( $candidates as $c ) {
			if ( is_string( $c ) && '' !== trim( $c ) ) {
				return trim( $c );
			}
		}
		return '';
	}

	/**
	 * Re-check and recompute.
	 *
	 * @param WC_Order $order        Renewal order.
	 * @param object   $subscription Subscription.
	 */
	private static function recheck( $order, $subscription ) {
		$vat = self::stored_number( $order, $subscription );
		if ( '' === $vat ) {
			return;
		}
		$was_exempt = 'yes' === $order->get_meta( 'is_vat_exempt' ) || 'yes' === $order->get_meta( LookupTax_VAT_Checkout::META_REVERSE );
		$ship       = $order->needs_shipping_address() ? (string) $order->get_shipping_country() : '';
		// No visitor IP: renewals run from cron. The store-wide cap and the cache still apply.
		$result = self::$checker->check( $vat, (string) $order->get_billing_country(), '', $ship );
		if ( ! is_array( $result ) ) {
			return;
		}
		$status = (string) $result['verdict']['status'];

		if ( 'INDETERMINATE' === $status ) {
			// A registry outage keeps the treatment the subscription already had, as
			// long as the order is still eligible (a renewal that became domestic
			// loses it). A cause on our side (caps, key, refused request) proves
			// nothing, so no exemption is carried forward: VAT is charged. Both are
			// flagged; the renewal is never blocked.
			$result['decision'] = array(
				'allow'   => true,
				'exempt'  => $was_exempt && ! empty( $result['eligible'] ) && ! LookupTax_VAT_Rules::is_local_reason( (string) $result['verdict']['reason'] ),
				'flag'    => 'unavailable',
				'message' => '',
			);
		} else {
			// A renewal is never blocked: an INVALID number just loses the exemption.
			$result['decision']['allow']   = true;
			$result['decision']['message'] = '';
		}
		$now_exempt = (bool) $result['decision']['exempt'];

		if ( $now_exempt !== $was_exempt ) {
			$order->update_meta_data( 'is_vat_exempt', $now_exempt ? 'yes' : 'no' );
			$order->calculate_totals( true );
		}
		LookupTax_VAT_Checkout::store( $order, $result );
		if ( $was_exempt && ! $now_exempt ) {
			$order->update_meta_data( LookupTax_VAT_Checkout::META_FLAG, self::FLAG_VAT_CHARGED );
			/* translators: 1: VAT number, 2: LookupTax status */
			$order->add_order_note( sprintf( __( 'LookupTax: VAT number %1$s returned %2$s on renewal. Reverse charge removed; VAT charged.', 'lookuptax-vat-check' ), $result['vat'], $status ) );
		}
		$order->save();
	}
}
