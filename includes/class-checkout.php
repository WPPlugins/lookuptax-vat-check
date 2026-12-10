<?php
/**
 * Checkout integration: classic (shortcode) checkout and the Checkout block.
 *
 * Flow (both): the buyer enters a VAT number → we check it (cached) → if the
 * decision is "exempt" the customer is VAT-exempt for this session (WooCommerce
 * then zero-rates the cart) → at order placement the check runs again
 * authoritatively, blocks only when the settings say so, and the verdict is
 * stored on the order.
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checkout.
 */
class LookupTax_VAT_Checkout {

	const FIELD          = 'billing_lookuptax_vat';
	const BLOCKS_FIELD   = 'lookuptax/vat-number';
	const SESSION_RESULT = 'lookuptax_vat_result';
	const SESSION_EXEMPT = 'lookuptax_vat_exempt_set';

	// Order meta keys.
	const META_VAT        = '_lookuptax_vat_number';
	const META_STATUS     = '_lookuptax_vat_status';
	const META_CHECKED_AT = '_lookuptax_vat_checked_at';
	const META_NAME       = '_lookuptax_vat_name';
	const META_REVERSE    = '_lookuptax_vat_reverse_charge';
	const META_FLAG       = '_lookuptax_vat_flag';
	const META_REASON     = '_lookuptax_vat_reason';
	const META_COUNTRY    = '_lookuptax_vat_country';
	const META_SCOPE      = '_lookuptax_vat_scope';

	// Legacy: pre-release builds stored an evidence receipt id. Never written now;
	// only cleaned up by the privacy eraser and the account verdict reset.
	const META_RECEIPT = '_lookuptax_vat_receipt_id';

	// Blocks: the customer meta key WooCommerce uses for this "other" field.
	const BLOCKS_CUSTOMER_META = '_wc_other/lookuptax/vat-number';
	const EXT_NAMESPACE        = 'lookuptax-vat-check';
	const NAME_CLASS           = 'lookuptax-vat-name';

	/**
	 * Checker.
	 *
	 * @var LookupTax_VAT_Checker
	 */
	private static $checker;

	/**
	 * Hooks.
	 *
	 * @param LookupTax_VAT_Checker $checker Checker.
	 */
	public static function init( LookupTax_VAT_Checker $checker ) {
		self::$checker = $checker;
		if ( 'yes' !== LookupTax_VAT_Settings::get()['enabled'] ) {
			return;
		}
		// Classic checkout.
		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'billing_field' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( __CLASS__, 'on_update_order_review' ) );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'on_checkout_process' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'on_after_checkout_validation' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'on_create_order' ), 10, 1 );
		add_action( 'woocommerce_checkout_update_user_meta', array( __CLASS__, 'on_checkout_update_user_meta' ), 10, 2 );
		add_filter( 'woocommerce_form_field_text', array( __CLASS__, 'append_name_placeholder' ), 10, 2 );
		add_filter( 'woocommerce_update_order_review_fragments', array( __CLASS__, 'name_fragment' ) );
		// Checkout block.
		add_action( 'woocommerce_init', array( __CLASS__, 'register_blocks_field' ) );
		add_action( 'woocommerce_init', array( __CLASS__, 'register_store_api_data' ) );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( __CLASS__, 'register_blocks_integration' ) );
		add_filter( 'woocommerce_get_default_value_for_' . self::BLOCKS_FIELD, array( __CLASS__, 'blocks_default_value' ), 10, 3 );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', array( __CLASS__, 'on_blocks_customer_update' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_draft', array( __CLASS__, 'on_blocks_draft_update' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'on_blocks_place_order' ), 10, 2 );
	}

	/**
	 * Classic: the optional VAT field, after Company. `update_totals_on_change`
	 * makes WooCommerce re-run the order review (and so the tax) on change.
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public static function billing_field( $fields ) {
		$fields[ self::FIELD ] = array(
			'label'        => LookupTax_VAT_Settings::field_label(),
			'description'  => __( 'For business purchases.', 'lookuptax-vat-check' ),
			'required'     => false,
			'class'        => array( 'form-row-wide', 'update_totals_on_change' ),
			'priority'     => 35,
			'maxlength'    => 20,
			'autocomplete' => 'off',
		);
		return $fields;
	}

	/**
	 * Apply (or undo) the exemption on the cart customer and remember the result.
	 *
	 * @param array|null $result Checker result.
	 */
	public static function apply( $result ) {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return;
		}
		$exempt = is_array( $result ) && $result['decision']['allow'] && $result['decision']['exempt'];
		$ours   = WC()->session ? (bool) WC()->session->get( self::SESSION_EXEMPT ) : false;
		if ( $exempt ) {
			WC()->customer->set_is_vat_exempt( true );
		} elseif ( $ours ) {
			// Only undo an exemption this plugin set; never one another plugin made.
			WC()->customer->set_is_vat_exempt( false );
		}
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_EXEMPT, $exempt );
			WC()->session->set( self::SESSION_RESULT, $result );
		}
	}

	/**
	 * Classic: AJAX order review refresh. WooCommerce verified its nonce.
	 *
	 * @param string $post_data Serialised checkout form.
	 */
	public static function on_update_order_review( $post_data ) {
		$data = array();
		parse_str( (string) $post_data, $data );
		$vat     = isset( $data[ self::FIELD ] ) && is_string( $data[ self::FIELD ] ) ? sanitize_text_field( $data[ self::FIELD ] ) : '';
		$country = isset( $data['billing_country'] ) && is_string( $data['billing_country'] ) ? sanitize_text_field( $data['billing_country'] ) : '';
		self::apply( self::$checker->check( $vat, $country, LookupTax_VAT_Checker::visitor_ip(), self::classic_ship_country( $data ) ) );
	}

	/**
	 * Classic: the country goods ship to ('' when the cart ships nothing).
	 *
	 * @param array $data Posted checkout fields.
	 * @return string
	 */
	public static function classic_ship_country( array $data ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->cart->needs_shipping() ) {
			return '';
		}
		$key = ! empty( $data['ship_to_different_address'] ) ? 'shipping_country' : 'billing_country';
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? sanitize_text_field( $data[ $key ] ) : '';
	}

	/**
	 * Classic: before WooCommerce recalculates totals for the order (its nonce is
	 * already verified by WC_Checkout::process_checkout).
	 */
	public static function on_checkout_process() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified woocommerce-process-checkout-nonce before this action.
		$vat     = isset( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		$country = isset( $_POST['billing_country'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_country'] ) ) : '';
		$ship    = self::classic_ship_country( wp_unslash( $_POST ) );
		// phpcs:enable
		self::apply( self::$checker->check( $vat, $country, LookupTax_VAT_Checker::visitor_ip(), $ship ) );
	}

	/**
	 * Classic: block the order only when the decision says so.
	 *
	 * @param array    $data   Posted data.
	 * @param WP_Error $errors Errors.
	 */
	public static function on_after_checkout_validation( $data, $errors ) {
		$result = WC()->session ? WC()->session->get( self::SESSION_RESULT ) : null;
		if ( is_array( $result ) && ! $result['decision']['allow'] ) {
			$errors->add( 'lookuptax_vat', self::$checker::message( $result['decision']['message'] ), array( 'id' => self::FIELD ) );
		}
	}

	/**
	 * Classic: store the verdict on the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function on_create_order( $order ) {
		$result = WC()->session ? WC()->session->get( self::SESSION_RESULT ) : null;
		self::store( $order, $result );
	}

	/**
	 * Classic: WooCommerce saved the billing fields (including this number) on
	 * the customer. Keep the customer's saved verdict in step with it.
	 *
	 * @param int   $customer_id Customer ID.
	 * @param array $data        Posted checkout data (already validated by WooCommerce).
	 */
	public static function on_checkout_update_user_meta( $customer_id, $data ) {
		$number = is_array( $data ) && isset( $data[ self::FIELD ] ) && is_string( $data[ self::FIELD ] ) ? $data[ self::FIELD ] : '';
		$result = function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_RESULT ) : null;
		LookupTax_VAT_Account::sync_user( (int) $customer_id, $number, $result );
	}

	/**
	 * Write the verdict as order meta (+ a note when flagged).
	 *
	 * @param WC_Order   $order  Order.
	 * @param array|null $result Checker result.
	 */
	public static function store( $order, $result ) {
		if ( ! is_array( $result ) ) {
			return;
		}
		$v = $result['verdict'];
		$order->update_meta_data( self::META_VAT, $result['vat'] );
		$order->update_meta_data( self::META_STATUS, $v['status'] );
		$order->update_meta_data( self::META_REASON, (string) $v['reason'] );
		$order->update_meta_data( self::META_CHECKED_AT, (string) $v['checked_at'] );
		$order->update_meta_data( self::META_NAME, (string) $v['name'] );
		$order->update_meta_data( self::META_REVERSE, $result['decision']['allow'] && $result['decision']['exempt'] ? 'yes' : 'no' );
		$order->update_meta_data( self::META_FLAG, (string) $result['decision']['flag'] );
		$order->update_meta_data( self::META_COUNTRY, isset( $result['country_iso'] ) ? (string) $result['country_iso'] : '' );
		$order->update_meta_data( self::META_SCOPE, isset( $result['scope'] ) ? (string) $result['scope'] : '' );
		if ( '' !== $result['decision']['flag'] ) {
			/* translators: 1: VAT number, 2: LookupTax status */
			$order->add_order_note( sprintf( __( 'LookupTax: VAT number %1$s returned %2$s. Review before filing.', 'lookuptax-vat-check' ), $result['vat'], $v['status'] ) );
		}
	}

	// ── Registered name under the field ─────────────────────────────────

	/**
	 * The registered name to show for a result: only for a VALID registry
	 * answer that returned a name.
	 *
	 * @param array|null $result Checker result.
	 * @return string Raw (unescaped) name, '' for none.
	 */
	public static function registered_name( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['verdict']['status'] ) || 'VALID' !== $result['verdict']['status'] ) {
			return '';
		}
		return isset( $result['verdict']['name'] ) && is_string( $result['verdict']['name'] ) ? $result['verdict']['name'] : '';
	}

	/**
	 * Escaped HTML for the "Registered to" line (an empty placeholder when
	 * there is nothing to show, so the fragment can fill it later).
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	public static function name_html( $name ) {
		$inner = '';
		if ( '' !== (string) $name ) {
			/* translators: %s: business name returned by the registry */
			$inner = esc_html( sprintf( __( 'Registered to: %s', 'lookuptax-vat-check' ), $name ) );
		}
		return '<div class="' . esc_attr( self::NAME_CLASS ) . ' form-row form-row-wide" aria-live="polite">' . $inner . '</div>';
	}

	/**
	 * Name to show right now: the checkout session result on the checkout, or
	 * the verdict saved on the logged-in customer elsewhere (My Account).
	 *
	 * @return string
	 */
	private static function current_name() {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return self::registered_name( function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_RESULT ) : null );
		}
		$user_id = function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0;
		if ( $user_id && 'VALID' === get_user_meta( $user_id, self::META_STATUS, true ) ) {
			return (string) get_user_meta( $user_id, self::META_NAME, true );
		}
		return '';
	}

	/**
	 * Classic: a placeholder under the field that the order review refresh fills.
	 *
	 * @param string $field Field HTML.
	 * @param string $key   Field key.
	 * @return string
	 */
	public static function append_name_placeholder( $field, $key ) {
		if ( self::FIELD !== $key ) {
			return $field;
		}
		return $field . self::name_html( self::current_name() );
	}

	/**
	 * Classic: refresh the "Registered to" line with the order review. It reads
	 * the result the order review check just stored; it never calls LookupTax.
	 *
	 * @param array $fragments Fragments.
	 * @return array
	 */
	public static function name_fragment( $fragments ) {
		$result                                 = function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_RESULT ) : null;
		$fragments[ 'div.' . self::NAME_CLASS ] = self::name_html( self::registered_name( $result ) );
		return $fragments;
	}

	/**
	 * Checkout block: expose the registered name on the Store API cart
	 * (extensions.lookuptax-vat-check.registered_name). Read from the session
	 * result only, so cart reads never trigger a LookupTax request.
	 */
	public static function register_store_api_data() {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => self::EXT_NAMESPACE,
				'data_callback'   => array( __CLASS__, 'store_api_data' ),
				'schema_callback' => array( __CLASS__, 'store_api_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Store API data.
	 *
	 * @return array
	 */
	public static function store_api_data() {
		$result = function_exists( 'WC' ) && WC()->session ? WC()->session->get( self::SESSION_RESULT ) : null;
		return array( 'registered_name' => self::registered_name( $result ) );
	}

	/**
	 * Store API schema.
	 *
	 * @return array
	 */
	public static function store_api_schema() {
		return array(
			'registered_name' => array(
				'description' => __( 'Registered business name for the entered number.', 'lookuptax-vat-check' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Checkout block: register the small bundled script that shows the name
	 * in the order summary.
	 *
	 * @param object $registry IntegrationRegistry.
	 */
	public static function register_blocks_integration( $registry ) {
		if ( ! interface_exists( '\Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) || ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}
		require_once __DIR__ . '/class-blocks-integration.php';
		$registry->register( new LookupTax_VAT_Blocks_Integration() );
	}

	/**
	 * Checkout block: prefill the field from the number saved on the customer
	 * (My Account / registration), only when the block field was never saved,
	 * so clearing it at checkout sticks.
	 *
	 * @param mixed  $value  Default (null).
	 * @param string $group  Group.
	 * @param object $wc_object WC_Customer|WC_Order.
	 * @return mixed
	 */
	public static function blocks_default_value( $value, $group, $wc_object ) {
		unset( $group );
		if ( null !== $value || ! ( $wc_object instanceof WC_Customer ) || $wc_object->meta_exists( self::BLOCKS_CUSTOMER_META ) ) {
			return $value;
		}
		$saved = (string) $wc_object->get_meta( self::FIELD );
		return '' !== $saved ? $saved : $value;
	}

	// ── Checkout block ───────────────────────────────────────────────────

	/**
	 * Register the VAT field with the Additional Checkout Fields API (WC 8.9+).
	 */
	public static function register_blocks_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => self::BLOCKS_FIELD,
				'label'             => LookupTax_VAT_Settings::field_label(),
				/* translators: %s: field label, "VAT number" or "Tax ID" */
				'optionalLabel'     => sprintf( __( '%s (optional)', 'lookuptax-vat-check' ), LookupTax_VAT_Settings::field_label() ),
				'location'          => 'contact',
				'type'              => 'text',
				'required'          => false,
				'attributes'        => array(
					'autocomplete' => 'off',
					'maxLength'    => 20,
				),
				'sanitize_callback' => static function ( $value ) {
					return substr( sanitize_text_field( (string) $value ), 0, 20 );
				},
				'validate_callback' => static function ( $value ) {
					$value = trim( (string) $value );
					if ( '' !== $value && ! preg_match( '/^[A-Za-z0-9 .\-\/+*]{2,20}$/', $value ) ) {
						return new WP_Error( 'lookuptax_vat_format', __( 'Use letters and digits only.', 'lookuptax-vat-check' ) );
					}
					return true;
				},
			)
		);
	}

	/**
	 * Read the block field from a customer or order object.
	 *
	 * @param object $obj WC_Customer|WC_Order.
	 * @return string
	 */
	private static function blocks_value( $obj ) {
		try {
			if ( class_exists( '\Automattic\WooCommerce\Blocks\Package' ) && class_exists( '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields' ) ) {
				$fields = \Automattic\WooCommerce\Blocks\Package::container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
				return (string) $fields->get_field_from_object( self::BLOCKS_FIELD, $obj, 'other' );
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return '';
	}

	/**
	 * Checkout block: the customer's details changed → re-decide the exemption
	 * so the order summary shows the right tax before the buyer pays.
	 *
	 * @param WC_Customer     $customer Customer.
	 * @param WP_REST_Request $request  Request.
	 */
	public static function on_blocks_customer_update( $customer, $request ) {
		unset( $request );
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return; // Nothing to pay for: no check, no credit.
		}
		$vat  = self::blocks_value( $customer );
		$ship = function_exists( 'WC' ) && WC()->cart && WC()->cart->needs_shipping() ? (string) $customer->get_shipping_country() : '';
		self::apply( self::$checker->check( $vat, (string) $customer->get_billing_country(), LookupTax_VAT_Checker::visitor_ip(), $ship ) );
	}

	/**
	 * Checkout block (WooCommerce 10.8+): a change to the VAT field (a contact
	 * field) is sent as a checkout PUT, not to cart/update-customer. WooCommerce
	 * has saved the field on the session customer; re-decide the exemption and,
	 * when it changed, recalculate the cart so the summary in this response
	 * shows the right tax.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function on_blocks_draft_update( $request ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() || ! WC()->customer ) {
			return;
		}
		$before = WC()->session ? (bool) WC()->session->get( self::SESSION_EXEMPT ) : false;
		self::on_blocks_customer_update( WC()->customer, $request );
		$after = WC()->session ? (bool) WC()->session->get( self::SESSION_EXEMPT ) : false;
		if ( $before !== $after ) {
			WC()->cart->calculate_totals();
		}
	}

	/**
	 * Checkout block: authoritative check when the order is placed.
	 *
	 * @param WC_Order        $order   Order.
	 * @param WP_REST_Request $request Request.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When the settings block this verdict.
	 */
	public static function on_blocks_place_order( $order, $request ) {
		unset( $request );
		$was_ours = function_exists( 'WC' ) && WC()->session ? (bool) WC()->session->get( self::SESSION_EXEMPT ) : false;
		$ship     = $order->needs_shipping_address() ? (string) $order->get_shipping_country() : '';
		$result   = self::$checker->check( self::blocks_value( $order ), (string) $order->get_billing_country(), LookupTax_VAT_Checker::visitor_ip(), $ship );
		self::apply( $result );
		if ( is_array( $result ) && ! $result['decision']['allow'] ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'lookuptax_vat_rejected', self::$checker::message( $result['decision']['message'] ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error, not HTML.
		}
		$exempt = is_array( $result ) && $result['decision']['exempt'];
		$order->update_meta_data( 'is_vat_exempt', $exempt ? 'yes' : 'no' );
		if ( $exempt && $order->get_total_tax() > 0 ) {
			// The draft order was priced before the exemption: zero-rate it. With
			// is_vat_exempt set, calculate_taxes() clears every item tax and the
			// order tax totals (calculate_totals( false ) would keep the old cart tax).
			$order->calculate_totals( true );
		} elseif ( ! $exempt && $was_ours && 0.0 === (float) $order->get_total_tax() ) {
			// Priced while our exemption applied, but it no longer does. Never raise
			// a total the buyer has not seen: send them back to review it.
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'lookuptax_vat_totals_changed', __( 'Your order total changed because VAT now applies. Review it and place the order again.', 'lookuptax-vat-check' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API error, not HTML.
		}
		self::store( $order, $result );
		$number = self::blocks_value( $order );
		if ( '' !== $number && method_exists( $order, 'get_customer_id' ) && $order->get_customer_id() ) {
			// Mirror the classic checkout: the number becomes the customer's saved one.
			update_user_meta( (int) $order->get_customer_id(), self::FIELD, $number );
			LookupTax_VAT_Account::sync_user( (int) $order->get_customer_id(), $number, $result );
		}
	}
}
