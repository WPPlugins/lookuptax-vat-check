<?php
/**
 * LookupTax public API client: GET /v1/validate.
 *
 * The host is fixed (https://api.lookuptax.com/v1). It can only be changed by
 * the LOOKUPTAX_VAT_CHECK_API_BASE constant in wp-config.php, and only to
 * another HTTPS host or to localhost for development — never from a request
 * or a settings field (no SSRF surface).
 *
 * @package LookupTax_VAT_Check
 */

defined( 'ABSPATH' ) || exit;

/**
 * API client.
 */
class LookupTax_VAT_Api_Client {

	const DEFAULT_BASE = 'https://api.lookuptax.com/v1';

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Request timeout in seconds.
	 *
	 * @var int
	 */
	private $timeout;

	/**
	 * Constructor.
	 *
	 * @param string $api_key API key.
	 * @param int    $timeout Seconds (clamped 3–30).
	 */
	public function __construct( $api_key, $timeout = 10 ) {
		$this->api_key = (string) $api_key;
		$this->timeout = max( 3, min( 30, (int) $timeout ) );
	}

	/**
	 * The API base URL.
	 *
	 * @return string
	 */
	public static function base() {
		if ( defined( 'LOOKUPTAX_VAT_CHECK_API_BASE' ) ) {
			$b = self::allowed_base( constant( 'LOOKUPTAX_VAT_CHECK_API_BASE' ) );
			if ( null !== $b ) {
				return $b;
			}
		}
		return self::DEFAULT_BASE;
	}

	/**
	 * An override base is accepted only as HTTPS, or plain HTTP to localhost.
	 *
	 * @param mixed $b Candidate.
	 * @return string|null
	 */
	public static function allowed_base( $b ) {
		$b = rtrim( (string) $b, '/' );
		if ( preg_match( '#^https://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9/_.-]*)?$#', $b ) || preg_match( '#^http://(localhost|127\.0\.0\.1)(:\d+)?(/[A-Za-z0-9/_.-]*)?$#', $b ) ) {
			return $b;
		}
		return null;
	}

	/**
	 * Common request args.
	 *
	 * @return array
	 */
	private function args() {
		return array(
			'timeout'     => $this->timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => 'LookupTax-WooCommerce/' . LOOKUPTAX_VAT_CHECK_VERSION,
			'headers'     => array(
				'X-API-Key' => $this->api_key,
				'Accept'    => 'application/json',
			),
		);
	}

	/**
	 * Validate one VAT number. Never throws; any failure is INDETERMINATE.
	 *
	 * @param string $country_iso Country ISO (GR for Greece, XI for Northern Ireland).
	 * @param string $vat         VAT number with prefix.
	 * @return array { status, reason, message, retryable, name, checked_at, http }
	 */
	public function validate( $country_iso, $vat ) {
		$now = gmdate( 'c' );
		if ( '' === $this->api_key ) {
			return self::indeterminate( 'NOT_CONFIGURED', $now, 0 );
		}
		$url = self::base() . '/validate?' . http_build_query(
			array(
				'country_iso' => $country_iso,
				'tin'         => $vat,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		$res = wp_remote_get( $url, $this->args() );
		if ( is_wp_error( $res ) ) {
			return self::indeterminate( 'TIMEOUT', $now, 0 );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code || 403 === $code ) {
			return self::indeterminate( 'API_KEY_REJECTED', $now, $code );
		}
		if ( 429 === $code ) {
			return self::indeterminate( 'RATE_LIMITED', $now, $code );
		}
		if ( $code >= 400 && $code < 500 ) {
			// A request LookupTax refused (400/404/422…): our side, not a registry
			// outage, so never a provisional exemption.
			return self::indeterminate( 'CLIENT_ERROR', $now, $code );
		}
		if ( 200 !== $code ) {
			return self::indeterminate( 'SERVICE_UNAVAILABLE', $now, $code );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $body ) || ! isset( $body['result'] ) || ! is_array( $body['result'] ) ) {
			return self::indeterminate( 'SERVICE_UNAVAILABLE', $now, $code );
		}
		$r      = $body['result'];
		$status = isset( $r['status'] ) && in_array( $r['status'], LookupTax_VAT_Rules::STATUSES, true ) ? $r['status'] : 'INDETERMINATE';
		return array(
			'status'     => $status,
			'reason'     => self::str( isset( $r['reason'] ) ? $r['reason'] : null, 80 ),
			'message'    => self::str( isset( $r['message'] ) ? $r['message'] : null, 300 ),
			'retryable'  => ! empty( $r['retryable'] ),
			'name'       => self::str( isset( $body['entity']['name'] ) ? $body['entity']['name'] : null, 200 ),
			'checked_at' => $now,
			'http'       => $code,
		);
	}

	/**
	 * INDETERMINATE verdict for transport / auth / outage failures.
	 *
	 * @param string $reason Reason code.
	 * @param string $now    ISO timestamp.
	 * @param int    $http   HTTP status (0 = none).
	 * @return array
	 */
	public static function indeterminate( $reason, $now, $http ) {
		return array(
			'status'     => 'INDETERMINATE',
			'reason'     => $reason,
			'message'    => null,
			'retryable'  => true,
			'name'       => null,
			'checked_at' => $now,
			'http'       => $http,
		);
	}

	/**
	 * Bounded string or null.
	 *
	 * @param mixed $v   Value.
	 * @param int   $max Max length.
	 * @return string|null
	 */
	private static function str( $v, $max ) {
		if ( ! is_string( $v ) || '' === $v ) {
			return null;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max, 'UTF-8' ) : substr( $v, 0, $max );
	}
}
