<?php
/**
 * Small client for the public Nodo Pay API (BASE/charges).
 *
 * @package NodoPay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the Nodo Pay API. Every method returns the decoded JSON array or a WP_Error
 * whose code is "nodo_<error>" (the API's own error code, e.g. nodo_invalid_api_key).
 */
class Nodo_Pay_API {

	/** Production API. Live keys (nodo_live_) always go here. */
	const LIVE_BASE = 'https://api.nodoia.app/api/v1';

	/** @var string */
	private $base;

	/** @var string */
	private $key;

	/**
	 * @param string $base The BASE shown in the app (ends in /api/v1).
	 * @param string $key  nodo_live_… or nodo_test_….
	 */
	public function __construct( $base, $key ) {
		$this->base = untrailingslashit( trim( (string) $base ) );
		$this->key  = trim( (string) $key );
	}

	/**
	 * Builds a client from the saved gateway settings.
	 *
	 * @return Nodo_Pay_API
	 */
	public static function from_settings() {
		$settings = get_option( 'woocommerce_nodo_pay_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		$key      = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';
		return new self( self::base_for_key( $key ), $key );
	}

	/**
	 * The store never types an address: a live key goes to the production API.
	 * Only a test site may point elsewhere, with define( 'NODO_PAY_API_BASE', '…/api/v1' )
	 * in wp-config.php (that is also how test keys reach the test API).
	 *
	 * @param string $key API key.
	 * @return string Empty when there is no address for this key.
	 */
	public static function base_for_key( $key ) {
		if ( defined( 'NODO_PAY_API_BASE' ) && self::valid_base( (string) NODO_PAY_API_BASE ) ) {
			return untrailingslashit( trim( (string) NODO_PAY_API_BASE ) );
		}
		return 'live' === self::key_mode( $key ) ? self::LIVE_BASE : '';
	}

	/**
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->key && self::valid_base( $this->base );
	}

	/**
	 * "test" or "live", from the key's prefix.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	public static function key_mode( $key ) {
		return 0 === strpos( (string) $key, 'nodo_test_' ) ? 'test' : 'live';
	}

	/**
	 * The key looks like one the app hands out.
	 *
	 * @param string $key API key.
	 * @return bool
	 */
	public static function valid_key( $key ) {
		return (bool) preg_match( '/^nodo_(live|test)_[A-Za-z0-9_\-]{8,}$/', (string) $key );
	}

	/**
	 * Where "Connect with Nodo Pay" trades its code: the production API, or a test
	 * site's NODO_PAY_API_BASE (there is no key yet to choose by).
	 *
	 * @return string
	 */
	/**
	 * BASE must be https and end in /api/v1. Plain http is accepted only on this
	 * machine (localhost, 127.0.0.1, host.docker.internal), for the local test simulator.
	 *
	 * @param string $url BASE.
	 * @return bool
	 */
	public static function connect_base() {
		if ( defined( 'NODO_PAY_API_BASE' ) && self::valid_base( (string) NODO_PAY_API_BASE ) ) {
			return untrailingslashit( trim( (string) NODO_PAY_API_BASE ) );
		}
		return self::LIVE_BASE;
	}

	/**
	 * Is this a usable API address? https, or http on this computer (tests).
	 *
	 * @param string $url BASE.
	 * @return bool
	 */
	public static function valid_base( $url ) {
		$url   = untrailingslashit( trim( (string) $url ) );
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return false;
		}
		if ( ! preg_match( '#/api/v1$#', $parts['path'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		return 'http' === $parts['scheme'] && in_array( $parts['host'], array( 'localhost', '127.0.0.1', 'host.docker.internal' ), true );
	}

	/**
	 * POST /charges.
	 *
	 * @param array  $body            amount, currency, reference, note, asset.
	 * @param string $idempotency_key 8–64 chars of [A-Za-z0-9_-].
	 * @return array|WP_Error
	 */
	public function create_charge( array $body, $idempotency_key ) {
		return $this->request( 'POST', '/charges', $body, array( 'Idempotency-Key' => $idempotency_key ) );
	}

	/**
	 * GET /charges/:id.
	 *
	 * @param string $id Charge id.
	 * @return array|WP_Error
	 */
	public function get_charge( $id ) {
		return $this->request( 'GET', '/charges/' . rawurlencode( (string) $id ) );
	}

	/**
	 * GET /charges?limit=… (used to check the connection).
	 *
	 * @param array $query Filters.
	 * @return array|WP_Error
	 */
	public function list_charges( array $query = array() ) {
		$path = '/charges';
		if ( $query ) {
			$path .= '?' . http_build_query( $query );
		}
		return $this->request( 'GET', $path );
	}

	/**
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path after BASE.
	 * @param array|null $body    JSON body.
	 * @param array      $headers Extra headers.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null, array $headers = array() ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'nodo_not_configured', 'not_configured' );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 20,
			'redirection' => 0,
			'headers'     => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->key,
					'Accept'        => 'application/json',
					'User-Agent'    => 'NodoPay-WooCommerce/' . NODO_PAY_VERSION,
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'nodo_network', 'network', array( 'detail' => $response->get_error_message() ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $status >= 200 && $status < 300 && is_array( $data ) ) {
			return $data;
		}

		$code = ( is_array( $data ) && ! empty( $data['error'] ) ) ? preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $data['error'] ) ) : 'http_' . $status;
		return new WP_Error(
			'nodo_' . $code,
			$code,
			array(
				'status' => $status,
				'body'   => is_array( $data ) ? $data : null,
			)
		);
	}
}
