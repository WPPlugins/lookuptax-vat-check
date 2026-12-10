<?php
/**
 * Settings page (WooCommerce → LookupTax VAT). manage_woocommerce + nonce.
 * The API key is stored in its own non-autoloaded option and never printed
 * back: the page shows only its last four characters.
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
class LookupTax_VAT_Settings {

	const OPTION     = 'lookuptax_vat_check_settings';
	const KEY_OPTION = 'lookuptax_vat_check_api_key';
	const KEY_ALERT  = 'lookuptax_vat_check_key_alert';
	const ACTION     = 'lookuptax_vat_save';
	const PAGE       = 'lookuptax-vat-check';
	const CAP        = 'manage_woocommerce';

	const DEFAULTS = array(
		'enabled'               => 'yes',
		'on_invalid'            => 'block',
		'on_unavailable'        => 'charge_vat',
		'require_country_match' => 'yes',
		'timeout'               => 10,
		'check_all'             => 'no',
		'field_label'           => 'vat',
		'registration_field'    => 'no',
		'renewal_recheck'       => 'yes',
		'pdf_invoice'           => 'yes',
	);

	/**
	 * Settings with defaults.
	 *
	 * @return array
	 */
	public static function get() {
		$s = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $s ) ? $s : array() );
	}

	/**
	 * The stored API key ('' when none).
	 *
	 * @return string
	 */
	public static function api_key() {
		$k = get_option( self::KEY_OPTION, '' );
		return is_string( $k ) ? $k : '';
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/**
	 * Submenu under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'LookupTax VAT check', 'lookuptax-vat-check' ), __( 'LookupTax VAT', 'lookuptax-vat-check' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Sanitise posted settings (pure; unit-tested).
	 *
	 * @param array $in Raw posted values (already unslashed).
	 * @return array
	 */
	public static function sanitize( array $in ) {
		$pick = static function ( $v, array $allowed, $def ) {
			$v = is_string( $v ) ? $v : '';
			return in_array( $v, $allowed, true ) ? $v : $def;
		};
		return array(
			'enabled'               => empty( $in['enabled'] ) ? 'no' : 'yes',
			'on_invalid'            => $pick( isset( $in['on_invalid'] ) ? $in['on_invalid'] : '', array( 'block', 'charge_vat' ), 'block' ),
			'on_unavailable'        => $pick( isset( $in['on_unavailable'] ) ? $in['on_unavailable'] : '', array( 'charge_vat', 'reverse_charge', 'block' ), 'charge_vat' ),
			'require_country_match' => empty( $in['require_country_match'] ) ? 'no' : 'yes',
			'timeout'               => max( 3, min( 30, isset( $in['timeout'] ) ? (int) $in['timeout'] : 10 ) ),
			'check_all'             => empty( $in['check_all'] ) ? 'no' : 'yes',
			'field_label'           => $pick( isset( $in['field_label'] ) ? $in['field_label'] : '', array( 'vat', 'tax_id' ), 'vat' ),
			'registration_field'    => empty( $in['registration_field'] ) ? 'no' : 'yes',
			'renewal_recheck'       => empty( $in['renewal_recheck'] ) ? 'no' : 'yes',
			'pdf_invoice'           => empty( $in['pdf_invoice'] ) ? 'no' : 'yes',
		);
	}

	/**
	 * The buyer-facing field label ("VAT number" or "Tax ID").
	 *
	 * @return string
	 */
	public static function field_label() {
		return 'tax_id' === self::get()['field_label'] ? __( 'Tax ID', 'lookuptax-vat-check' ) : __( 'VAT number', 'lookuptax-vat-check' );
	}

	/**
	 * Is this a plausible API key?
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function is_plausible_key( $key ) {
		return (bool) preg_match( '/^[A-Za-z0-9_\-]{8,200}$/', $key );
	}

	/**
	 * Handle the settings form (admin-post.php).
	 */
	public static function save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'lookuptax-vat-check' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );

		$posted = isset( $_POST['lookuptax'] ) && is_array( $_POST['lookuptax'] ) ? wp_unslash( $_POST['lookuptax'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised field by field in sanitize().
		update_option( self::OPTION, self::sanitize( $posted ), false );

		$result = 'saved';
		if ( ! empty( $posted['remove_key'] ) ) {
			delete_option( self::KEY_OPTION );
			delete_option( self::KEY_ALERT );
		} elseif ( isset( $posted['api_key'] ) && is_string( $posted['api_key'] ) && '' !== trim( $posted['api_key'] ) ) {
			$key = trim( sanitize_text_field( $posted['api_key'] ) );
			if ( self::is_plausible_key( $key ) ) {
				update_option( self::KEY_OPTION, $key, false );
				delete_option( self::KEY_ALERT );
			} else {
				$result = 'bad_key';
			}
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => self::PAGE,
					'lookuptax_result' => $result,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Admin notice when LookupTax rejected the key (set by the checker).
	 */
	public static function notice() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$hit = (int) get_option( LookupTax_VAT_Checker::CAP_HIT_OPTION, 0 );
		if ( $hit && time() - $hit < 3600 ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'LookupTax: the hourly check limit for this store was reached. Numbers were not verified meanwhile; VAT was charged.', 'lookuptax-vat-check' ) . '</p></div>';
		}
		if ( ! get_option( self::KEY_ALERT ) ) {
			return;
		}
		$url = add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
		echo '<div class="notice notice-error"><p>' . esc_html__( 'LookupTax rejected your API key. VAT numbers are not being verified; VAT is charged as normal.', 'lookuptax-vat-check' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Update the key', 'lookuptax-vat-check' ) . '</a></p></div>';
	}

	/**
	 * Settings page.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$s      = self::get();
		$key    = self::api_key();
		$result = isset( $_GET['lookuptax_result'] ) ? sanitize_key( wp_unslash( $_GET['lookuptax_result'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$sel    = static function ( $a, $b ) {
			return $a === $b ? ' selected' : '';
		};
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'LookupTax VAT check', 'lookuptax-vat-check' ); ?></h1>
			<?php if ( 'saved' === $result ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Settings saved.', 'lookuptax-vat-check' ); ?></p></div>
			<?php elseif ( 'bad_key' === $result ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'That does not look like a LookupTax API key. The previous key was kept.', 'lookuptax-vat-check' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="lookuptax_api_key"><?php esc_html_e( 'API key', 'lookuptax-vat-check' ); ?></label></th>
						<td>
							<input type="password" id="lookuptax_api_key" name="lookuptax[api_key]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $key ? __( 'Leave blank to keep the saved key', 'lookuptax-vat-check' ) : '' ); ?>">
							<p class="description">
								<?php
								if ( '' !== $key ) {
									/* translators: %s: last four characters of the saved API key */
									echo esc_html( sprintf( __( 'Saved key ending in %s.', 'lookuptax-vat-check' ), substr( $key, -4 ) ) );
								} else {
									esc_html_e( 'Create a key under API keys in your LookupTax account.', 'lookuptax-vat-check' );
								}
								?>
							</p>
							<?php if ( '' !== $key ) : ?>
								<label><input type="checkbox" name="lookuptax[remove_key]" value="1"> <?php esc_html_e( 'Remove the saved key', 'lookuptax-vat-check' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'VAT check at checkout', 'lookuptax-vat-check' ); ?></th>
						<td><label><input type="checkbox" name="lookuptax[enabled]" value="1"<?php checked( 'yes', $s['enabled'] ); ?>> <?php esc_html_e( 'Show an optional field and verify it', 'lookuptax-vat-check' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="lookuptax_field_label"><?php esc_html_e( 'Field label', 'lookuptax-vat-check' ); ?></label></th>
						<td><select id="lookuptax_field_label" name="lookuptax[field_label]">
							<option value="vat"<?php echo esc_attr( $sel( 'vat', $s['field_label'] ) ); ?>><?php esc_html_e( 'VAT number', 'lookuptax-vat-check' ); ?></option>
							<option value="tax_id"<?php echo esc_attr( $sel( 'tax_id', $s['field_label'] ) ); ?>><?php esc_html_e( 'Tax ID', 'lookuptax-vat-check' ); ?></option>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Every country', 'lookuptax-vat-check' ); ?></th>
						<td><label><input type="checkbox" name="lookuptax[check_all]" value="1"<?php checked( 'yes', $s['check_all'] ); ?>> <?php esc_html_e( 'Check tax IDs from every country', 'lookuptax-vat-check' ); ?></label>
						<p class="description"><?php esc_html_e( 'Domestic and non-EU numbers are checked and recorded on the order; tax is not changed. Each uncached check uses one credit.', 'lookuptax-vat-check' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Registration', 'lookuptax-vat-check' ); ?></th>
						<td><label><input type="checkbox" name="lookuptax[registration_field]" value="1"<?php checked( 'yes', $s['registration_field'] ); ?>> <?php esc_html_e( 'Ask for it on the account registration form', 'lookuptax-vat-check' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Subscription renewals', 'lookuptax-vat-check' ); ?></th>
						<td><label><input type="checkbox" name="lookuptax[renewal_recheck]" value="1"<?php checked( 'yes', $s['renewal_recheck'] ); ?>> <?php esc_html_e( 'Re-check the number on each renewal (WooCommerce Subscriptions)', 'lookuptax-vat-check' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'PDF invoices', 'lookuptax-vat-check' ); ?></th>
						<td><label><input type="checkbox" name="lookuptax[pdf_invoice]" value="1"<?php checked( 'yes', $s['pdf_invoice'] ); ?>> <?php esc_html_e( 'Print the number and check result on invoices (PDF Invoices & Packing Slips)', 'lookuptax-vat-check' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="lookuptax_on_invalid"><?php esc_html_e( 'Invalid VAT number', 'lookuptax-vat-check' ); ?></label></th>
						<td><select id="lookuptax_on_invalid" name="lookuptax[on_invalid]">
							<option value="block"<?php echo esc_attr( $sel( 'block', $s['on_invalid'] ) ); ?>><?php esc_html_e( 'Ask the buyer to correct or remove it', 'lookuptax-vat-check' ); ?></option>
							<option value="charge_vat"<?php echo esc_attr( $sel( 'charge_vat', $s['on_invalid'] ) ); ?>><?php esc_html_e( 'Allow the order, charge VAT and flag it', 'lookuptax-vat-check' ); ?></option>
						</select></td>
					</tr>
					<tr>
						<th scope="row"><label for="lookuptax_on_unavailable"><?php esc_html_e( 'Registry unavailable', 'lookuptax-vat-check' ); ?></label></th>
						<td><select id="lookuptax_on_unavailable" name="lookuptax[on_unavailable]">
							<option value="charge_vat"<?php echo esc_attr( $sel( 'charge_vat', $s['on_unavailable'] ) ); ?>><?php esc_html_e( 'Allow the order, charge VAT and flag it (recommended)', 'lookuptax-vat-check' ); ?></option>
							<option value="reverse_charge"<?php echo esc_attr( $sel( 'reverse_charge', $s['on_unavailable'] ) ); ?>><?php esc_html_e( 'Allow the order, apply reverse charge and flag it for review', 'lookuptax-vat-check' ); ?></option>
							<option value="block"<?php echo esc_attr( $sel( 'block', $s['on_unavailable'] ) ); ?>><?php esc_html_e( 'Ask the buyer to try again later', 'lookuptax-vat-check' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'When the tax authority cannot answer, LookupTax returns INDETERMINATE. The default never blocks checkout.', 'lookuptax-vat-check' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Country match', 'lookuptax-vat-check' ); ?></th>
						<td><label><input type="checkbox" name="lookuptax[require_country_match]" value="1"<?php checked( 'yes', $s['require_country_match'] ); ?>> <?php esc_html_e( 'Only apply reverse charge when the VAT number’s country is the billing country', 'lookuptax-vat-check' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="lookuptax_timeout"><?php esc_html_e( 'Timeout (seconds)', 'lookuptax-vat-check' ); ?></label></th>
						<td><input type="number" id="lookuptax_timeout" name="lookuptax[timeout]" min="3" max="30" value="<?php echo esc_attr( (string) $s['timeout'] ); ?>" class="small-text"></td>
					</tr>
				</table>
				<p class="description"><?php esc_html_e( 'Only the number and its country are sent to LookupTax. Results are cached for 24 hours per number.', 'lookuptax-vat-check' ); ?></p>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
