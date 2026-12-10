<?php
/**
 * Personal data: WordPress exporter and eraser for the number and verdict
 * saved on a customer account, plus the order meta in WooCommerce's own order
 * export/erasure (which only erases orders when the store enables that).
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Privacy.
 */
class LookupTax_VAT_Privacy {

	const ID = 'lookuptax-vat-check';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_filter( 'woocommerce_privacy_export_order_personal_data_meta', array( __CLASS__, 'order_export_meta' ) );
		add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', array( __CLASS__, 'order_erase_meta' ) );
	}

	/**
	 * User meta keys this plugin writes, with export labels.
	 *
	 * @return array<string,string>
	 */
	public static function user_keys() {
		return array(
			LookupTax_VAT_Checkout::FIELD                => __( 'VAT number / tax ID', 'lookuptax-vat-check' ),
			LookupTax_VAT_Checkout::BLOCKS_CUSTOMER_META => __( 'VAT number / tax ID (checkout)', 'lookuptax-vat-check' ),
			LookupTax_VAT_Checkout::META_STATUS          => __( 'Check result', 'lookuptax-vat-check' ),
			LookupTax_VAT_Checkout::META_NAME            => __( 'Name the number is registered to', 'lookuptax-vat-check' ),
			LookupTax_VAT_Checkout::META_CHECKED_AT      => __( 'Checked at', 'lookuptax-vat-check' ),
			LookupTax_VAT_Checkout::META_COUNTRY         => __( 'Country of the number', 'lookuptax-vat-check' ),
			LookupTax_VAT_Account::META_CHECKED_NUMBER   => __( 'Checked number', 'lookuptax-vat-check' ),
		);
	}

	/**
	 * Register the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'LookupTax VAT Check', 'lookuptax-vat-check' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'LookupTax VAT Check', 'lookuptax-vat-check' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export the account's number and verdict.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (one page only).
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		unset( $page );
		$user = get_user_by( 'email', (string) $email );
		$data = array();
		if ( $user ) {
			foreach ( self::user_keys() as $key => $label ) {
				$value = get_user_meta( $user->ID, $key, true );
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$data[] = array(
						'name'  => $label,
						'value' => (string) $value,
					);
				}
			}
		}
		$items = array();
		if ( $data ) {
			$items[] = array(
				'group_id'    => self::ID,
				'group_label' => __( 'VAT number / tax ID', 'lookuptax-vat-check' ),
				'item_id'     => 'lookuptax-vat-user-' . $user->ID,
				'data'        => $data,
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erase the account's number and verdict. Order records are left to
	 * WooCommerce's order erasure setting.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (one page only).
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		unset( $page );
		$user    = get_user_by( 'email', (string) $email );
		$removed = false;
		if ( $user ) {
			// META_RECEIPT: legacy key, not exported, still erased if present.
			foreach ( array_merge( array_keys( self::user_keys() ), array( LookupTax_VAT_Checkout::META_RECEIPT ) ) as $key ) {
				if ( '' !== get_user_meta( $user->ID, $key, true ) ) {
					$removed = true;
				}
				delete_user_meta( $user->ID, $key );
			}
		}
		// Orders keep the number unless the store erases order data on request.
		$retained = $user && 'yes' !== get_option( 'woocommerce_erasure_request_removes_order_data', 'no' ) && self::has_orders( (int) $user->ID );
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $retained ? array( __( 'The VAT number / tax ID on orders was kept as part of the tax records.', 'lookuptax-vat-check' ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * Does the customer have an order with a number on it?
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function has_orders( $user_id ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return false;
		}
		$ids = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'limit'       => 1,
				'return'      => 'ids',
				'meta_key'    => LookupTax_VAT_Checkout::META_VAT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-row lookup on an erasure request.
			)
		);
		return ! empty( $ids );
	}

	/**
	 * WooCommerce order export: add the number and registered name.
	 *
	 * @param array $meta meta_key => label.
	 * @return array
	 */
	public static function order_export_meta( $meta ) {
		$meta                                      = is_array( $meta ) ? $meta : array();
		$meta[ LookupTax_VAT_Checkout::META_VAT ]  = __( 'VAT number / tax ID', 'lookuptax-vat-check' );
		$meta[ LookupTax_VAT_Checkout::META_NAME ] = __( 'Name the number is registered to', 'lookuptax-vat-check' );
		return $meta;
	}

	/**
	 * WooCommerce order erasure (when the store enables it): anonymise the
	 * number and registered name; keep the verdict.
	 *
	 * @param array $meta meta_key => data type.
	 * @return array
	 */
	public static function order_erase_meta( $meta ) {
		$meta                                      = is_array( $meta ) ? $meta : array();
		$meta[ LookupTax_VAT_Checkout::META_VAT ]  = 'text';
		$meta[ LookupTax_VAT_Checkout::META_NAME ] = 'text';
		return $meta;
	}
}
