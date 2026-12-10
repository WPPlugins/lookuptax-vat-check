<?php
/**
 * Customer accounts: the number on My Account › Addresses (billing) and on the
 * WooCommerce registration form, validated on save with the same rules, cache
 * and caps as checkout, and stored on the customer (user meta). Checkout is
 * prefilled from it.
 *
 * Also shows the saved verdict to admins who approve accounts (user profile,
 * Users list, and the New User Approve dashboard). It never approves or denies
 * an account.
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Account.
 */
class LookupTax_VAT_Account {

	const REG_FIELD           = 'lookuptax_reg_vat';
	const COLUMN              = 'lookuptax_vat';
	const META_CHECKED_NUMBER = '_lookuptax_vat_checked_number';

	// User meta holding a verdict (the number itself is billing_lookuptax_vat).
	const VERDICT_KEYS = array( '_lookuptax_vat_status', '_lookuptax_vat_name', '_lookuptax_vat_checked_at', '_lookuptax_vat_receipt_id', '_lookuptax_vat_country', '_lookuptax_vat_checked_number' );

	/**
	 * Checker.
	 *
	 * @var LookupTax_VAT_Checker
	 */
	private static $checker;

	/**
	 * Result of the registration check in this request, for the user created next.
	 *
	 * @var array|null
	 */
	private static $pending = null;

	/**
	 * Hooks.
	 *
	 * @param LookupTax_VAT_Checker $checker Checker.
	 */
	public static function init( LookupTax_VAT_Checker $checker ) {
		self::$checker = $checker;
		self::$pending = null;
		$s             = LookupTax_VAT_Settings::get();
		if ( 'yes' !== $s['enabled'] ) {
			return;
		}
		// My Account › Addresses › Billing: the field comes from woocommerce_billing_fields.
		add_action( 'woocommerce_after_save_address_validation', array( __CLASS__, 'on_save_address' ), 10, 4 );
		if ( 'yes' === $s['registration_field'] ) {
			add_action( 'woocommerce_register_form', array( __CLASS__, 'registration_field' ) );
			add_action( 'woocommerce_register_post', array( __CLASS__, 'on_register_post' ), 10, 3 );
			add_action( 'woocommerce_created_customer', array( __CLASS__, 'on_created_customer' ), 10, 1 );
		}
		// Admin: show the verdict where accounts are reviewed and approved.
		add_action( 'show_user_profile', array( __CLASS__, 'profile_panel' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_panel' ) );
		add_filter( 'manage_users_columns', array( __CLASS__, 'users_column' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'users_column_value' ), 10, 3 );
		add_filter( 'nua_user_data', array( __CLASS__, 'nua_user_data' ), 10, 2 );
		add_filter( 'nua_recent_user_data', array( __CLASS__, 'nua_user_data' ), 10, 2 );
	}

	/**
	 * My Account billing address saved: check the number. WooCommerce verified
	 * its edit-address nonce and already put the posted value on $customer.
	 *
	 * @param int         $user_id      User ID.
	 * @param string      $address_type 'billing' | 'shipping'.
	 * @param array       $address      Address fields.
	 * @param WC_Customer $customer     Customer being saved.
	 */
	public static function on_save_address( $user_id, $address_type, $address, $customer ) {
		unset( $address );
		if ( 'billing' !== $address_type || ! is_object( $customer ) ) {
			return;
		}
		$raw    = (string) $customer->get_meta( LookupTax_VAT_Checkout::FIELD );
		$result = self::$checker->verify( $raw, (string) $customer->get_billing_country(), LookupTax_VAT_Checker::visitor_ip() );
		if ( is_array( $result ) && ! $result['allow'] ) {
			wc_add_notice( LookupTax_VAT_Checker::message( 'invalid' ), 'error', array( 'id' => LookupTax_VAT_Checkout::FIELD ) );
			return;
		}
		if ( is_array( $result ) ) {
			// Store the normalised number so checkout sends the same value.
			$customer->update_meta_data( LookupTax_VAT_Checkout::FIELD, $result['vat'] );
		}
		self::store_user( (int) $user_id, $result );
	}

	/**
	 * Registration form field.
	 */
	public static function registration_field() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- redisplays the posted value after a failed registration; WooCommerce verifies its nonce.
		$value = isset( $_POST[ self::REG_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::REG_FIELD ] ) ) : '';
		echo '<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">';
		echo '<label for="' . esc_attr( self::REG_FIELD ) . '">' . esc_html( LookupTax_VAT_Settings::field_label() ) . ' <span class="optional">' . esc_html__( '(optional)', 'lookuptax-vat-check' ) . '</span></label>';
		echo '<input type="text" class="woocommerce-Input input-text" name="' . esc_attr( self::REG_FIELD ) . '" id="' . esc_attr( self::REG_FIELD ) . '" maxlength="20" autocomplete="off" value="' . esc_attr( $value ) . '">';
		echo '</p>';
	}

	/**
	 * Registration submitted (WooCommerce verified the woocommerce-register
	 * nonce in WC_Form_Handler::process_registration). Other flows that create
	 * customers (checkout) do not post this field and are skipped.
	 *
	 * @param string   $username Username.
	 * @param string   $email    Email.
	 * @param WP_Error $errors   Errors.
	 */
	public static function on_register_post( $username, $email, $errors ) {
		unset( $username, $email );
		self::$pending = null;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by WooCommerce before this action.
		if ( ! isset( $_POST[ self::REG_FIELD ] ) || ! is_string( $_POST[ self::REG_FIELD ] ) ) {
			return;
		}
		$raw     = substr( sanitize_text_field( wp_unslash( $_POST[ self::REG_FIELD ] ) ), 0, 20 );
		$country = isset( $_POST['billing_country'] ) && is_string( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : '';
		// phpcs:enable
		$result = self::$checker->verify( $raw, $country, LookupTax_VAT_Checker::visitor_ip() );
		if ( ! is_array( $result ) ) {
			return;
		}
		if ( ! $result['allow'] ) {
			$errors->add( 'lookuptax_vat', LookupTax_VAT_Checker::message( 'invalid' ) );
			return;
		}
		self::$pending = $result;
	}

	/**
	 * Customer created: save the number and verdict checked just before.
	 *
	 * @param int $customer_id User ID.
	 */
	public static function on_created_customer( $customer_id ) {
		if ( ! is_array( self::$pending ) ) {
			return;
		}
		update_user_meta( (int) $customer_id, LookupTax_VAT_Checkout::FIELD, self::$pending['vat'] );
		self::store_user( (int) $customer_id, self::$pending );
		self::$pending = null;
	}

	/**
	 * Comparable form of a number (letters and digits, upper case).
	 *
	 * @param string $number Number.
	 * @return string
	 */
	public static function norm( $number ) {
		return strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $number ) );
	}

	/**
	 * Save (or clear) the verdict on a user.
	 *
	 * @param int        $user_id User ID.
	 * @param array|null $result  verify()/check() result; null clears it.
	 * @param string     $number  The number as saved on the customer (default: the result's number).
	 */
	public static function store_user( $user_id, $result, $number = null ) {
		if ( ! $user_id ) {
			return;
		}
		if ( ! is_array( $result ) ) {
			foreach ( self::VERDICT_KEYS as $k ) {
				delete_user_meta( $user_id, $k );
			}
			return;
		}
		$v = $result['verdict'];
		update_user_meta( $user_id, LookupTax_VAT_Checkout::META_STATUS, (string) $v['status'] );
		update_user_meta( $user_id, LookupTax_VAT_Checkout::META_NAME, (string) $v['name'] );
		update_user_meta( $user_id, LookupTax_VAT_Checkout::META_CHECKED_AT, (string) $v['checked_at'] );
		delete_user_meta( $user_id, LookupTax_VAT_Checkout::META_RECEIPT );
		update_user_meta( $user_id, LookupTax_VAT_Checkout::META_COUNTRY, (string) $result['country_iso'] );
		update_user_meta( $user_id, self::META_CHECKED_NUMBER, self::norm( null === $number ? $result['vat'] : $number ) );
	}

	/**
	 * Checkout saved a number on the customer: store the checkout's verdict when
	 * it is for that number, otherwise clear the old verdict so it is never
	 * shown against a different number.
	 *
	 * @param int        $user_id User ID.
	 * @param string     $number  Number now saved on the customer.
	 * @param array|null $result  The checkout's checker result.
	 */
	public static function sync_user( $user_id, $number, $result ) {
		if ( ! $user_id ) {
			return;
		}
		$n  = self::norm( $number );
		$rv = is_array( $result ) && isset( $result['vat'] ) ? self::norm( $result['vat'] ) : '';
		// Same number, or the same number typed with its country letters (US12…, AU51…).
		$same = '' !== $n && '' !== $rv && ( $rv === $n || ( strlen( $n ) === strlen( $rv ) + 2 && ctype_alpha( substr( $n, 0, 2 ) ) && substr( $n, 2 ) === $rv ) );
		if ( $same && isset( $result['verdict']['status'] ) && 'NOT_CHECKED' !== $result['verdict']['status'] ) {
			self::store_user( $user_id, $result, $n );
			return;
		}
		if ( self::norm( get_user_meta( $user_id, self::META_CHECKED_NUMBER, true ) ) !== $n ) {
			self::store_user( $user_id, null );
		}
	}

	/**
	 * The saved verdict, only when it was made for the number now saved.
	 *
	 * @param int $user_id User ID.
	 * @return array|null { vat, status, name, checked } or null (no number / stale).
	 */
	public static function saved_verdict( $user_id ) {
		$vat = (string) get_user_meta( $user_id, LookupTax_VAT_Checkout::FIELD, true );
		if ( '' === $vat ) {
			return null;
		}
		$fresh = self::norm( get_user_meta( $user_id, self::META_CHECKED_NUMBER, true ) ) === self::norm( $vat );
		return array(
			'vat'     => $vat,
			'status'  => $fresh ? (string) get_user_meta( $user_id, LookupTax_VAT_Checkout::META_STATUS, true ) : '',
			'name'    => $fresh ? (string) get_user_meta( $user_id, LookupTax_VAT_Checkout::META_NAME, true ) : '',
			'checked' => $fresh ? (string) get_user_meta( $user_id, LookupTax_VAT_Checkout::META_CHECKED_AT, true ) : '',
		);
	}

	/**
	 * "Number registered to <name>" (the number's registered holder; it does
	 * not say the account holder is that business).
	 *
	 * @param string $name Raw name.
	 * @return string Unescaped text.
	 */
	public static function registered_to( $name ) {
		/* translators: %s: business name returned by the registry */
		return sprintf( __( 'Number registered to %s', 'lookuptax-vat-check' ), $name );
	}

	/**
	 * One-line plain-text summary of a user's saved verdict ('' when none).
	 *
	 * @param int $user_id User ID.
	 * @return string Unescaped text.
	 */
	public static function summary( $user_id ) {
		$v = self::saved_verdict( $user_id );
		if ( null === $v ) {
			return '';
		}
		$parts   = array( $v['vat'] );
		$parts[] = '' !== $v['status'] ? LookupTax_VAT_Order_Admin::label( $v['status'] ) : __( 'Not checked', 'lookuptax-vat-check' );
		if ( 'VALID' === $v['status'] && '' !== $v['name'] ) {
			$parts[] = self::registered_to( $v['name'] );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * User profile panel (admins reviewing an account). Read-only.
	 *
	 * @param WP_User $user User.
	 */
	public static function profile_panel( $user ) {
		if ( ! is_object( $user ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		$v = self::saved_verdict( (int) $user->ID );
		if ( null === $v ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Tax ID check (LookupTax)', 'lookuptax-vat-check' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html( LookupTax_VAT_Settings::field_label() ) . '</th><td><strong>' . esc_html( $v['vat'] ) . '</strong> — ';
		echo esc_html( '' !== $v['status'] ? LookupTax_VAT_Order_Admin::label( $v['status'] ) : __( 'Not checked', 'lookuptax-vat-check' ) );
		echo '</td></tr>';
		if ( 'VALID' === $v['status'] && '' !== $v['name'] ) {
			echo '<tr><th scope="row">' . esc_html__( 'Registry', 'lookuptax-vat-check' ) . '</th><td>' . esc_html( self::registered_to( $v['name'] ) ) . '</td></tr>';
		}
		if ( '' !== $v['checked'] ) {
			echo '<tr><th scope="row">' . esc_html__( 'Checked', 'lookuptax-vat-check' ) . '</th><td>' . esc_html( $v['checked'] ) . '</td></tr>';
		}
		echo '</table>';
	}

	/**
	 * Users list column.
	 *
	 * @param array $columns Columns.
	 * @return array
	 */
	public static function users_column( $columns ) {
		$columns[ self::COLUMN ] = esc_html( LookupTax_VAT_Settings::field_label() );
		return $columns;
	}

	/**
	 * Users list column value (escaped).
	 *
	 * @param string $output  Output.
	 * @param string $column  Column.
	 * @param int    $user_id User ID.
	 * @return string
	 */
	public static function users_column_value( $output, $column, $user_id ) {
		if ( self::COLUMN !== $column ) {
			return $output;
		}
		return esc_html( self::summary( (int) $user_id ) );
	}

	/**
	 * New User Approve dashboard: an extra column with the saved verdict. The
	 * dashboard renders values as React text (escaped); the value is plain text.
	 *
	 * @param array  $data User row.
	 * @param object $user WP_User.
	 * @return array
	 */
	public static function nua_user_data( $data, $user ) {
		if ( is_array( $data ) && is_object( $user ) && isset( $user->ID ) ) {
			$data[ self::COLUMN ] = self::summary( (int) $user->ID );
		}
		return $data;
	}
}
