<?php
/**
 * Receives Nodo's signed payment notices at /?wc-api=nodo_pay.
 *
 * @package NodoPay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Webhook: charge.paid → order paid; charge.completed → note that the money reached the bank; ping → 200.
 * Every request must carry a valid Nodo-Signature (HMAC-SHA256 of "<t>.<raw body>" with the whsec_ secret).
 */
class Nodo_Pay_Webhook {

	/** Signatures older than this are refused (seconds). */
	const TOLERANCE = 300;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_api_nodo_pay', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Entry point for /?wc-api=nodo_pay.
	 */
	public static function handle() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			self::reply( 405, array( 'error' => 'method_not_allowed' ) );
		}
		// The signature covers the raw body, so it must be read exactly as sent.
		$raw    = (string) file_get_contents( 'php://input' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$header = isset( $_SERVER['HTTP_NODO_SIGNATURE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_NODO_SIGNATURE'] ) ) : '';

		$result = self::process( $raw, $header );
		self::reply( $result[0], $result[1] );
	}

	/**
	 * Handles one notice and returns array( HTTP status, JSON body ). Kept apart from handle()
	 * so it can be tested without a web request.
	 *
	 * @param string $raw    Body exactly as received.
	 * @param string $header Nodo-Signature header.
	 * @return array
	 */
	public static function process( $raw, $header ) {
		$settings = get_option( 'woocommerce_nodo_pay_settings', array() );
		$secret   = ( is_array( $settings ) && ! empty( $settings['webhook_secret'] ) ) ? (string) $settings['webhook_secret'] : '';
		if ( '' === $secret ) {
			return array( 503, array( 'error' => 'webhook_secret_missing' ) );
		}

		if ( ! self::verify( $raw, $header, $secret ) ) {
			self::log( 'Rejected webhook: bad or old signature.' );
			return array( 401, array( 'error' => 'invalid_signature' ) );
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return array( 400, array( 'error' => 'invalid_body' ) );
		}

		// The raw body stays untouched only for the signature check above. Everything used from it
		// from here on is sanitized and validated first.
		$type     = ( is_string( $event['type'] ) && preg_match( '/^[a-z]+(\.[a-z_]+)*$/', $event['type'] ) ) ? $event['type'] : '';
		$event_id = isset( $event['id'] ) ? Nodo_Pay_Orders::clean_id( $event['id'] ) : '';

		self::log( 'Webhook accepted: ' . $type . ( '' !== $event_id ? ' (' . $event_id . ')' : '' ) . '.' );

		if ( 'ping' === $type ) {
			return array( 200, array( 'ok' => true ) );
		}
		if ( ! in_array( $type, array( 'charge.paid', 'charge.completed' ), true ) ) {
			return array( 200, array( 'ok' => true, 'ignored' => $type ) ); // Validated above: letters, dots and "_" only.
		}

		$sent      = ( isset( $event['data']['charge'] ) && is_array( $event['data']['charge'] ) ) ? $event['data']['charge'] : array();
		$charge_id = isset( $sent['id'] ) ? Nodo_Pay_Orders::clean_id( $sent['id'] ) : '';
		if ( '' === $charge_id ) {
			return array( 400, array( 'error' => 'invalid_body' ) );
		}

		// Second check: the signed notice is only a hint. The order is marked from what the API
		// itself says about this charge, asked with the store's own key.
		$checked = Nodo_Pay_API::from_settings()->get_charge( $charge_id );
		if ( is_wp_error( $checked ) ) {
			if ( 'nodo_charge_not_found' === $checked->get_error_code() ) {
				self::log( 'Webhook ignored: the API does not know this charge for this key.' );
				return array( 200, array( 'ok' => true, 'ignored' => 'charge_not_found' ) );
			}
			// API unreachable or busy: mark nothing yet. Nodo retries, and the scheduled check runs too.
			self::log( 'Webhook not applied yet: the API could not confirm the charge (' . sanitize_key( $checked->get_error_message() ) . ').' );
			return array( 503, array( 'error' => 'unconfirmed' ) );
		}
		$charge = ( isset( $checked['charge'] ) && is_array( $checked['charge'] ) ) ? $checked['charge'] : array();
		$status = isset( $charge['status'] ) ? (string) $charge['status'] : '';
		if ( ! isset( $charge['id'] ) || (string) $charge['id'] !== $charge_id || ! in_array( $status, array( 'paid', 'completed' ), true ) ) {
			self::log( 'Webhook ignored: the API says this charge is not paid (' . sanitize_key( $status ) . ').' );
			return array( 200, array( 'ok' => true, 'ignored' => 'not_paid' ) );
		}

		$order = Nodo_Pay_Orders::find_by_charge( $charge_id );
		if ( ! $order ) {
			$by_ref = Nodo_Pay_Orders::find_by_reference( isset( $charge['reference'] ) ? $charge['reference'] : '' );
			if ( $by_ref ) {
				$adopted = Nodo_Pay_Orders::adopt_charge( $by_ref, $charge );
				if ( null === $adopted ) {
					return array( 503, array( 'error' => 'busy' ) ); // Nodo retries later.
				}
				if ( $adopted ) {
					$order = $by_ref;
				}
			}
		}
		if ( ! $order ) {
			// Not one of this store's orders (the key may also be used elsewhere). 200 so Nodo stops retrying.
			return array( 200, array( 'ok' => true, 'ignored' => 'order_not_found' ) );
		}

		if ( '' !== $event_id && Nodo_Pay_Orders::seen( $order, $event_id ) ) {
			return array( 200, array( 'ok' => true, 'duplicate' => true ) );
		}

		if ( null === Nodo_Pay_Orders::mark_paid( $order, $charge ) ) {
			return array( 503, array( 'error' => 'busy' ) ); // Order locked by another request: Nodo retries later.
		}
		if ( 'completed' === $status ) {
			Nodo_Pay_Orders::note_completed( $order, $charge );
		}

		if ( '' !== $event_id ) {
			Nodo_Pay_Orders::locked(
				$order->get_id(),
				function ( WC_Order $fresh ) use ( $event_id ) {
					Nodo_Pay_Orders::remember( $fresh, $event_id );
					$fresh->save();
					return true;
				}
			);
		}

		return array( 200, array( 'ok' => true ) );
	}

	/**
	 * Checks "Nodo-Signature: t=<unix>,v1=<hex>".
	 *
	 * @param string   $raw    Body exactly as received.
	 * @param string   $header Header value.
	 * @param string   $secret whsec_….
	 * @param int|null $now    Current time (for tests).
	 * @return bool
	 */
	public static function verify( $raw, $header, $secret, $now = null ) {
		$parts = array();
		foreach ( explode( ',', (string) $header ) as $piece ) {
			$pair = explode( '=', trim( $piece ), 2 );
			if ( 2 === count( $pair ) ) {
				$parts[ $pair[0] ] = $pair[1];
			}
		}
		$t  = isset( $parts['t'] ) ? $parts['t'] : '';
		$v1 = isset( $parts['v1'] ) ? strtolower( $parts['v1'] ) : '';
		if ( ! ctype_digit( $t ) || ! preg_match( '/^[0-9a-f]{64}$/', $v1 ) ) {
			return false;
		}
		$now = null === $now ? time() : (int) $now;
		if ( abs( $now - (int) $t ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $raw, (string) $secret );
		return hash_equals( $expected, $v1 );
	}

	/**
	 * @param int   $status HTTP status.
	 * @param array $body   JSON body.
	 */
	private static function reply( $status, array $body ) {
		status_header( $status );
		nocache_headers();
		wp_send_json( $body, $status );
	}

	/**
	 * @param string $message Message (never contains keys or secrets).
	 */
	private static function log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info( $message, array( 'source' => 'nodo-pay' ) );
		}
	}
}
