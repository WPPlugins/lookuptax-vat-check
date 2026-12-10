<?php
/**
 * Pure VAT rules: parsing, EU membership, reverse-charge eligibility and the
 * checkout decision. No WordPress calls, so it is unit-tested directly.
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * VAT rules.
 */
final class LookupTax_VAT_Rules {

	/**
	 * EU VAT prefixes (VIES). EL = Greece, XI = Northern Ireland (goods).
	 */
	const EU_PREFIXES = array( 'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI' );

	/**
	 * Non-EU countries whose VAT numbers are written with a country prefix.
	 */
	const OTHER_VAT_PREFIXES = array( 'GB', 'CH', 'NO' );

	const STATUSES = array( 'VALID', 'INVALID', 'INDETERMINATE', 'UNVERIFIED', 'UNSUPPORTED' );

	/**
	 * INDETERMINATE reasons that are not a registry outage.
	 */
	const LOCAL_REASONS = array( 'LOCAL_RATE_LIMIT', 'GLOBAL_RATE_LIMIT', 'RATE_LIMITED', 'API_KEY_REJECTED', 'NOT_CONFIGURED', 'CLIENT_ERROR' );

	/**
	 * Is this INDETERMINATE reason caused on our side (caps, key, refused request)?
	 *
	 * @param string $reason Reason code.
	 * @return bool
	 */
	public static function is_local_reason( $reason ) {
		return in_array( (string) $reason, self::LOCAL_REASONS, true );
	}

	/**
	 * ISO country (WooCommerce billing country) → VAT prefix.
	 *
	 * @param string $iso Two-letter ISO code.
	 * @return string
	 */
	public static function prefix_for_country( $iso ) {
		$iso = strtoupper( (string) $iso );
		return 'GR' === $iso ? 'EL' : $iso;
	}

	/**
	 * VAT prefix → the country_iso sent to LookupTax.
	 *
	 * @param string $prefix VAT prefix.
	 * @return string
	 */
	public static function country_iso_for_prefix( $prefix ) {
		return 'EL' === $prefix ? 'GR' : $prefix;
	}

	/**
	 * Is this prefix an EU VAT prefix?
	 *
	 * @param string $prefix VAT prefix.
	 * @return bool
	 */
	public static function is_eu_prefix( $prefix ) {
		return in_array( $prefix, self::EU_PREFIXES, true );
	}

	/**
	 * Is this a prefix that is written in front of the number (EU, XI, GB, CH, NO)?
	 *
	 * @param string $prefix Two letters.
	 * @return bool
	 */
	public static function is_vat_prefix( $prefix ) {
		return self::is_eu_prefix( $prefix ) || in_array( $prefix, self::OTHER_VAT_PREFIXES, true );
	}

	/**
	 * Normalise what the buyer typed. Accepts "DE 811 569 869", "de811569869"
	 * or "811569869" (prefix taken from the billing country). For countries
	 * whose tax IDs carry no country prefix (US, MX, AU…), the number is taken
	 * as typed and the country comes from the billing address.
	 *
	 * @param string $input           Raw input.
	 * @param string $billing_country Billing country ISO code.
	 * @return array|null { prefix, number, vat, country_iso } or null when it cannot be a tax ID.
	 *                    `vat` is what is sent to LookupTax and stored.
	 */
	public static function parse( $input, $billing_country ) {
		$v = strtoupper( preg_replace( '/[\s.\-\/]+/', '', (string) $input ) );
		if ( '' === $v || strlen( $v ) > 20 ) {
			return null;
		}
		$billing        = strtoupper( (string) $billing_country );
		$has_billing    = (bool) preg_match( '/^[A-Z]{2}$/', $billing );
		$billing_prefix = $has_billing ? self::prefix_for_country( $billing ) : '';

		if ( preg_match( '/^([A-Z]{2})([0-9A-Z+*]{2,14})$/', $v, $m )
			&& ( self::is_vat_prefix( $m[1] ) || $m[1] === $billing_prefix || ! $has_billing || self::is_vat_prefix( $billing_prefix ) ) ) {
			$prefix = $m[1];
			$number = $m[2];
		} elseif ( $has_billing && preg_match( '/^[0-9A-Z+*]{2,20}$/', $v ) ) {
			if ( self::is_vat_prefix( $billing_prefix ) && strlen( $v ) > 14 ) {
				return null;
			}
			$prefix = $billing_prefix;
			$number = $v;
			if ( 'CH' === $prefix && ctype_digit( $v ) ) {
				$number = 'E' . $v; // Swiss UID: CHE + 9 digits.
			}
		} else {
			return null;
		}
		return array(
			'prefix'      => $prefix,
			'number'      => $number,
			// Only VAT-style prefixes are written in front of the number.
			'vat'         => self::is_vat_prefix( $prefix ) ? $prefix . $number : $number,
			'country_iso' => self::country_iso_for_prefix( $prefix ),
		);
	}

	/**
	 * Does the VAT prefix belong to the billing country?
	 *
	 * @param string $prefix          VAT prefix.
	 * @param string $billing_country Billing country ISO code.
	 * @return bool
	 */
	public static function prefix_matches_country( $prefix, $billing_country ) {
		$billing_country = strtoupper( (string) $billing_country );
		if ( 'XI' === $prefix ) {
			return 'GB' === $billing_country;
		}
		return self::prefix_for_country( $billing_country ) === $prefix;
	}

	/**
	 * Intra-EU B2B reverse charge: the buyer has a VALID VAT number of another
	 * member state than the shop's, and the shop itself is in the EU.
	 *
	 * @param string $prefix               Buyer VAT prefix.
	 * @param string $shop_country         Shop base country ISO code.
	 * @param string $billing_country      Buyer billing country ISO code.
	 * @param bool   $require_country_match Require prefix == billing country.
	 * @param string $ship_country         Shipping country ISO code when the order ships goods ('' = no shipping).
	 * @return bool
	 */
	public static function reverse_charge_eligible( $prefix, $shop_country, $billing_country, $require_country_match, $ship_country = '' ) {
		$shop_prefix = self::prefix_for_country( $shop_country );
		if ( ! self::is_eu_prefix( $prefix ) || ! self::is_eu_prefix( $shop_prefix ) || 'XI' === $shop_prefix ) {
			return false;
		}
		if ( $prefix === $shop_prefix ) {
			return false; // Domestic supply: VAT is charged.
		}
		if ( $require_country_match && ! self::prefix_matches_country( $prefix, $billing_country ) ) {
			return false;
		}
		// Goods: the intra-EU exemption needs the goods to leave the shop's
		// country for another member state.
		if ( '' !== (string) $ship_country ) {
			// Northern Ireland ships under GB; an XI buyer's goods going to GB count as XI.
			$ship_prefix = 'XI' === $prefix && 'GB' === strtoupper( (string) $ship_country ) ? 'XI' : self::prefix_for_country( $ship_country );
			if ( ! self::is_eu_prefix( $ship_prefix ) || $ship_prefix === $shop_prefix ) {
				return false;
			}
		} elseif ( 'XI' === $prefix ) {
			return false; // XI numbers cover goods only; no shipping means services.
		}
		return true;
	}

	/**
	 * The checkout decision for one verdict.
	 *
	 * @param string $status         LookupTax result.status.
	 * @param bool   $eligible       reverse_charge_eligible() for this number.
	 * @param string $on_invalid     'block' | 'charge_vat'.
	 * @param string $on_unavailable 'charge_vat' | 'reverse_charge' | 'block'.
	 * @param string $reason         result.reason (or a local reason code).
	 * @return array { allow: bool, exempt: bool, flag: string ('' = none), message: string }
	 */
	public static function decide( $status, $eligible, $on_invalid, $on_unavailable, $reason = '' ) {
		$status = in_array( $status, self::STATUSES, true ) ? $status : 'INDETERMINATE';
		switch ( $status ) {
			case 'VALID':
				return array(
					'allow'   => true,
					'exempt'  => (bool) $eligible,
					'flag'    => '',
					'message' => '',
				);
			case 'INVALID':
				if ( 'charge_vat' === $on_invalid ) {
					return array(
						'allow'   => true,
						'exempt'  => false,
						'flag'    => 'invalid',
						'message' => '',
					);
				}
				return array(
					'allow'   => false,
					'exempt'  => false,
					'flag'    => 'invalid',
					'message' => 'invalid',
				);
			case 'INDETERMINATE':
				// Never block a buyer because of our own caps, key or a refused request.
				if ( 'block' === $on_unavailable && ! self::is_local_reason( $reason ) ) {
					return array(
						'allow'   => false,
						'exempt'  => false,
						'flag'    => 'unavailable',
						'message' => 'unavailable',
					);
				}
				// Provisional reverse charge only for a registry/transport outage, never
				// for a cause a buyer can trigger (caps, used-up credits, a bad key).
				return array(
					'allow'   => true,
					'exempt'  => 'reverse_charge' === $on_unavailable && $eligible && ! self::is_local_reason( $reason ),
					'flag'    => 'unavailable',
					'message' => '',
				);
			default: // UNVERIFIED, UNSUPPORTED: no registry answer; VAT is charged.
				return array(
					'allow'   => true,
					'exempt'  => false,
					'flag'    => strtolower( $status ),
					'message' => '',
				);
		}
	}
}
