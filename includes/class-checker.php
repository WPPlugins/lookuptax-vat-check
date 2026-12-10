<?php
/**
 * Checks a buyer's VAT number: parse → cache (24 h) → LookupTax → decision.
 *
 * Each distinct number costs the merchant one LookupTax credit, and anyone can
 * type numbers into a checkout, so calls are cached per number and capped per
 * visitor IP. Over the cap the result is INDETERMINATE (VAT charged, flagged).
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checker.
 */
class LookupTax_VAT_Checker {

	const CACHE_TTL        = 86400; // 24 h for a registry answer.
	const UNAVAILABLE_TTL  = 300;   // 5 min for INDETERMINATE: retry soon, but do not hammer an outage.
	const PER_IP_PER_HOUR  = 20;
	const GLOBAL_PER_HOUR  = 200; // Filter: lookuptax_vat_check_hourly_limit.
	const GLOBAL_OPTION    = 'lookuptax_vat_check_hourly';
	const CAP_HIT_OPTION   = 'lookuptax_vat_check_cap_hit';
	const CACHE_GROUP      = 'lookuptax_vat';
	const CACHE_KEY_PREFIX = 'hourly_';

	/**
	 * Client factory (tests inject one).
	 *
	 * @var callable
	 */
	private $client_factory;

	/**
	 * Constructor.
	 *
	 * @param callable|null $client_factory fn( string $key, int $timeout ): LookupTax_VAT_Api_Client.
	 */
	public function __construct( $client_factory = null ) {
		$this->client_factory = $client_factory ? $client_factory : static function ( $key, $timeout ) {
			return new LookupTax_VAT_Api_Client( $key, $timeout );
		};
	}

	/**
	 * Check what the buyer entered.
	 *
	 * @param string $raw             Raw VAT input.
	 * @param string $billing_country Billing country ISO code.
	 * @param string $visitor_ip      Visitor IP (for the per-IP cap).
	 * @param string $ship_country    Shipping country when goods ship ('' = no shipping).
	 * @return array|null null when no VAT number was entered; else
	 *                    { vat, country_iso, verdict: array, eligible: bool, scope: string, decision: array }.
	 *                    scope: 'reverse_charge' (can change the tax), 'record' (every-country
	 *                    mode: checked, tax unchanged) or 'none' (not sent).
	 */
	public function check( $raw, $billing_country, $visitor_ip = '', $ship_country = '' ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		$settings = LookupTax_VAT_Settings::get();
		$parsed   = LookupTax_VAT_Rules::parse( $raw, $billing_country );
		if ( null === $parsed ) {
			return array(
				'vat'         => substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $raw ) ), 0, 20 ),
				'country_iso' => '',
				'verdict'     => self::local_verdict( 'INVALID', 'FORMAT' ),
				'eligible'    => false,
				'scope'       => 'reverse_charge',
				'decision'    => LookupTax_VAT_Rules::decide( 'INVALID', false, $settings['on_invalid'], $settings['on_unavailable'] ),
			);
		}

		$eligible = LookupTax_VAT_Rules::reverse_charge_eligible(
			$parsed['prefix'],
			self::shop_country(),
			$billing_country,
			'yes' === $settings['require_country_match'],
			$ship_country
		);
		if ( ! $eligible ) {
			if ( 'yes' !== $settings['check_all'] ) {
				// The answer cannot change the tax (domestic, non-EU, wrong delivery
				// country): no credit is spent and VAT is charged as normal.
				return self::not_checked( $parsed );
			}
			// "Every country" mode: check and record it, but never change the tax.
			return $this->record_only( $parsed, $settings, $visitor_ip );
		}
		$verdict = $this->verdict( $parsed['country_iso'], $parsed['vat'], $settings, $visitor_ip );
		return array(
			'vat'         => $parsed['vat'],
			'country_iso' => $parsed['country_iso'],
			'verdict'     => $verdict,
			'eligible'    => $eligible,
			'scope'       => 'reverse_charge',
			'decision'    => LookupTax_VAT_Rules::decide( $verdict['status'], $eligible, $settings['on_invalid'], $settings['on_unavailable'], (string) $verdict['reason'] ),
		);
	}

	/**
	 * Check a number outside checkout (My Account, registration). There is no
	 * order, so "could it change the tax" means: an EU number of another member
	 * state than the shop's, or any number in "every country" mode. Same cache
	 * and caps as checkout. Only INVALID is ever refused (when the settings ask
	 * for that); an outage never is.
	 *
	 * @param string $raw        Raw input.
	 * @param string $country    Billing country when known, else ''.
	 * @param string $visitor_ip Visitor IP.
	 * @return array|null null when empty; else { vat, country_iso, verdict, allow: bool }.
	 */
	public function verify( $raw, $country, $visitor_ip = '' ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		$settings = LookupTax_VAT_Settings::get();
		$country  = '' !== (string) $country ? $country : self::shop_country();
		$parsed   = LookupTax_VAT_Rules::parse( $raw, $country );
		if ( null === $parsed ) {
			return array(
				'vat'         => substr( strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $raw ) ), 0, 20 ),
				'country_iso' => '',
				'verdict'     => self::local_verdict( 'INVALID', 'FORMAT' ),
				'allow'       => 'block' !== $settings['on_invalid'],
			);
		}
		$shop_prefix = LookupTax_VAT_Rules::prefix_for_country( self::shop_country() );
		$could_zero  = LookupTax_VAT_Rules::is_eu_prefix( $parsed['prefix'] ) && LookupTax_VAT_Rules::is_eu_prefix( $shop_prefix ) && $parsed['prefix'] !== $shop_prefix;
		if ( ! $could_zero && 'yes' !== $settings['check_all'] ) {
			$r = self::not_checked( $parsed );
			return array(
				'vat'         => $r['vat'],
				'country_iso' => $r['country_iso'],
				'verdict'     => $r['verdict'],
				'allow'       => true,
			);
		}
		$verdict = $this->verdict( $parsed['country_iso'], $parsed['vat'], $settings, $visitor_ip );
		return array(
			'vat'         => $parsed['vat'],
			'country_iso' => $parsed['country_iso'],
			'verdict'     => $verdict,
			'allow'       => ! ( 'INVALID' === $verdict['status'] && 'block' === $settings['on_invalid'] ),
		);
	}

	/**
	 * "Every country" mode: the number is checked and recorded; the decision
	 * never exempts and never blocks.
	 *
	 * @param array  $parsed     Parsed number.
	 * @param array  $settings   Settings.
	 * @param string $visitor_ip Visitor IP.
	 * @return array
	 */
	private function record_only( array $parsed, array $settings, $visitor_ip ) {
		$verdict  = $this->verdict( $parsed['country_iso'], $parsed['vat'], $settings, $visitor_ip );
		$decision = LookupTax_VAT_Rules::decide( $verdict['status'], false, 'charge_vat', 'charge_vat', (string) $verdict['reason'] );
		return array(
			'vat'         => $parsed['vat'],
			'country_iso' => $parsed['country_iso'],
			'verdict'     => $verdict,
			'eligible'    => false,
			'scope'       => 'record',
			'decision'    => array(
				'allow'   => true,
				'exempt'  => false,
				'flag'    => $decision['flag'],
				'message' => '',
			),
		);
	}

	/**
	 * Result for a number that was not sent (no credit spent, VAT charged).
	 *
	 * @param array $parsed Parsed number.
	 * @return array
	 */
	private static function not_checked( array $parsed ) {
		return array(
			'vat'         => $parsed['vat'],
			'country_iso' => $parsed['country_iso'],
			'verdict'     => self::local_verdict( 'NOT_CHECKED', 'NO_REVERSE_CHARGE' ),
			'eligible'    => false,
			'scope'       => 'none',
			'decision'    => array(
				'allow'   => true,
				'exempt'  => false,
				'flag'    => '',
				'message' => '',
			),
		);
	}

	/**
	 * A verdict decided locally, without a request.
	 *
	 * @param string $status Status.
	 * @param string $reason Reason.
	 * @return array
	 */
	private static function local_verdict( $status, $reason ) {
		return array(
			'status'     => $status,
			'reason'     => $reason,
			'message'    => null,
			'retryable'  => false,
			'name'       => null,
			'checked_at' => gmdate( 'c' ),
			'http'       => 0,
		);
	}

	/**
	 * Cached verdict for one number.
	 *
	 * @param string $country_iso Country.
	 * @param string $vat         VAT number.
	 * @param array  $settings    Settings.
	 * @param string $visitor_ip  Visitor IP.
	 * @return array
	 */
	private function verdict( $country_iso, $vat, array $settings, $visitor_ip ) {
		$cache_key = 'lookuptax_vat_' . md5( $country_iso . '|' . $vat );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['status'] ) ) {
			return $cached;
		}
		// Store-wide cap first, read-only: once it is reached, rotating IPs creates
		// no per-IP rows in wp_options.
		if ( ! self::global_slot_free() ) {
			self::note_cap_hit();
			return LookupTax_VAT_Api_Client::indeterminate( 'GLOBAL_RATE_LIMIT', gmdate( 'c' ), 0 );
		}
		if ( ! $this->take_ip_slot( $visitor_ip ) ) {
			return LookupTax_VAT_Api_Client::indeterminate( 'LOCAL_RATE_LIMIT', gmdate( 'c' ), 0 );
		}
		if ( ! self::take_global_slot() ) {
			self::note_cap_hit();
			return LookupTax_VAT_Api_Client::indeterminate( 'GLOBAL_RATE_LIMIT', gmdate( 'c' ), 0 );
		}
		$key     = LookupTax_VAT_Settings::api_key();
		$client  = call_user_func( $this->client_factory, $key, (int) $settings['timeout'] );
		$verdict = $client->validate( $country_iso, $vat );

		if ( 'API_KEY_REJECTED' === $verdict['reason'] ) {
			update_option( LookupTax_VAT_Settings::KEY_ALERT, 1, false );
		}
		if ( in_array( $verdict['reason'], array( 'API_KEY_REJECTED', 'NOT_CONFIGURED' ), true ) ) {
			return $verdict; // Not cached: fixing the key takes effect immediately.
		}
		set_transient( $cache_key, $verdict, 'INDETERMINATE' === $verdict['status'] ? self::UNAVAILABLE_TTL : self::CACHE_TTL );
		return $verdict;
	}

	/**
	 * Per-IP hourly cap on uncached checks.
	 *
	 * @param string $ip Visitor IP.
	 * @return bool
	 */
	private function take_ip_slot( $ip ) {
		if ( '' === $ip ) {
			return true;
		}
		$k = 'lookuptax_vat_ip_' . md5( self::ip_bucket( $ip ) );
		$n = (int) get_transient( $k );
		if ( $n >= self::PER_IP_PER_HOUR ) {
			return false;
		}
		set_transient( $k, $n + 1, 3600 );
		return true;
	}

	/**
	 * The per-IP bucket: the address itself for IPv4, the /64 prefix for IPv6
	 * (one host usually holds a whole /64).
	 *
	 * @param string $ip IP address.
	 * @return string
	 */
	public static function ip_bucket( $ip ) {
		$ip = (string) $ip;
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			if ( false !== $packed && 16 === strlen( $packed ) ) {
				// IPv4-mapped (::ffff:a.b.c.d, dual-stack servers): count the IPv4 address.
				if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
					return (string) inet_ntop( substr( $packed, 12 ) );
				}
				return bin2hex( substr( $packed, 0, 8 ) ) . '/64';
			}
		}
		return $ip;
	}

	/**
	 * Use the persistent object cache for the store-wide counter (atomic incr)?
	 *
	 * @return bool
	 */
	private static function atomic_counter() {
		return function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_incr' );
	}

	/**
	 * This hour's store-wide counter.
	 *
	 * @return array { hour: int, n: int, limit: int }
	 */
	private static function global_count() {
		$limit = (int) apply_filters( 'lookuptax_vat_check_hourly_limit', self::GLOBAL_PER_HOUR );
		$hour  = (int) floor( time() / 3600 );
		if ( self::atomic_counter() ) {
			$v = wp_cache_get( self::CACHE_KEY_PREFIX . $hour, self::CACHE_GROUP );
			$n = false === $v ? 0 : (int) $v;
		} else {
			$c = get_option( self::GLOBAL_OPTION, array() );
			$n = is_array( $c ) && isset( $c['hour'], $c['n'] ) && (int) $c['hour'] === $hour ? (int) $c['n'] : 0;
		}
		return array(
			'hour'  => $hour,
			'n'     => $n,
			'limit' => $limit,
		);
	}

	/**
	 * Is there room under the store-wide cap? Read-only.
	 *
	 * @return bool
	 */
	private static function global_slot_free() {
		$c = self::global_count();
		return $c['n'] < $c['limit'];
	}

	/**
	 * Remember that the store-wide cap was reached (for the admin notice). At
	 * most one write every five minutes.
	 */
	private static function note_cap_hit() {
		$last = (int) get_option( self::CAP_HIT_OPTION, 0 );
		if ( time() - $last >= 300 ) {
			update_option( self::CAP_HIT_OPTION, time(), false );
		}
	}

	/**
	 * Store-wide hourly cap on uncached checks (bounds credit spend even when
	 * an attacker rotates IPs). Fail closed → INDETERMINATE (VAT charged).
	 *
	 * @return bool
	 */
	private static function take_global_slot() {
		$c = self::global_count();
		if ( $c['n'] >= $c['limit'] ) {
			return false;
		}
		if ( self::atomic_counter() ) {
			// Persistent object cache: atomic increment, no overshoot.
			$key = self::CACHE_KEY_PREFIX . $c['hour'];
			wp_cache_add( $key, 0, self::CACHE_GROUP, 3600 );
			$n = wp_cache_incr( $key, 1, self::CACHE_GROUP );
			if ( false !== $n ) {
				return (int) $n <= $c['limit'];
			}
		}
		// Option fallback: a read-modify-write, so concurrent requests can overshoot
		// the cap by a few checks (at most the number of requests in flight at the
		// same moment). Accepted: the cap bounds credit spend, it is not exact.
		$hour = $c['hour'];
		$n    = $c['n'];
		update_option(
			self::GLOBAL_OPTION,
			array(
				'hour' => $hour,
				'n'    => $n + 1,
			),
			false
		);
		return true;
	}

	/**
	 * Shop base country.
	 *
	 * @return string
	 */
	public static function shop_country() {
		if ( function_exists( 'WC' ) && WC()->countries ) {
			return (string) WC()->countries->get_base_country();
		}
		$loc = (string) get_option( 'woocommerce_default_country', '' );
		return strtoupper( substr( $loc, 0, 2 ) );
	}

	/**
	 * Visitor IP for the cap.
	 *
	 * @return string
	 */
	public static function visitor_ip() {
		// REMOTE_ADDR only: forwarded headers are client-controlled. Sites behind a
		// trusted proxy can supply the real client IP with this filter.
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'lookuptax_vat_check_visitor_ip', $ip );
	}

	/**
	 * The buyer-facing error for a blocked decision.
	 *
	 * @param string $code 'invalid' | 'unavailable'.
	 * @return string
	 */
	public static function message( $code ) {
		$tax_id = 'tax_id' === LookupTax_VAT_Settings::get()['field_label'];
		if ( 'unavailable' === $code ) {
			return $tax_id
				? __( 'We could not verify your tax ID right now. Try again shortly, or remove it.', 'lookuptax-vat-check' )
				: __( 'We could not verify your VAT number right now. Try again in a few minutes, or remove it to pay with VAT.', 'lookuptax-vat-check' );
		}
		return $tax_id
			? __( 'This tax ID is not valid. Check it, or remove it.', 'lookuptax-vat-check' )
			: __( 'This VAT number is not valid. Check it, or remove it to pay with VAT.', 'lookuptax-vat-check' );
	}
}
