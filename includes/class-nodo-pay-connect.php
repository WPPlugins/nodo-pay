<?php
/**
 * "Connect with Nodo Pay": one button instead of copying a key, the notice
 * address and a secret by hand.
 *
 * 1. The store owner taps the button: the store opens Nodo's connect page
 *    (login.nodoia.app/conectar-tienda) with its name, its notice address, where
 *    to come back, a random `state` and a PKCE challenge (S256).
 * 2. On Nodo, the business signs in and confirms with Face ID or a passkey.
 * 3. Nodo sends the browser back here with a one-time code. This store trades
 *    it, server to server and with its PKCE verifier, for its key and notice
 *    secret, and saves them. The key never travels in a URL.
 *
 * @package Nodo_Pay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connect flow.
 */
class Nodo_Pay_Connect {

	const CONNECT_URL = 'https://login.nodoia.app/conectar-tienda';
	const TRANSIENT   = 'nodo_pay_connect_';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_nodo_pay_connect_start', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_nodo_pay_connect', array( __CLASS__, 'back' ) );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allowed_hosts' ) );
		add_action( 'admin_notices', array( __CLASS__, 'result_notice' ) );
	}

	/**
	 * The button's address (an admin action, with its nonce).
	 *
	 * @return string
	 */
	public static function start_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=nodo_pay_connect_start' ), 'nodo_pay_connect_start' );
	}

	/**
	 * Nodo's connect page. A test site may point elsewhere with
	 * define( 'NODO_PAY_CONNECT_URL', '…' ) in wp-config.php.
	 *
	 * @return string
	 */
	public static function connect_url() {
		if ( defined( 'NODO_PAY_CONNECT_URL' ) ) {
			$url   = trim( (string) NODO_PAY_CONNECT_URL );
			$parts = wp_parse_url( $url );
			$local = isset( $parts['host'] ) && in_array( $parts['host'], array( 'localhost', '127.0.0.1' ), true );
			if ( isset( $parts['scheme'], $parts['host'] ) && ( 'https' === $parts['scheme'] || ( 'http' === $parts['scheme'] && $local ) ) ) {
				return $url;
			}
		}
		return self::CONNECT_URL;
	}

	/**
	 * Lets wp_safe_redirect() open Nodo's connect page.
	 *
	 * @param array $hosts Allowed hosts.
	 * @return array
	 */
	public static function allowed_hosts( $hosts ) {
		$host = wp_parse_url( self::connect_url(), PHP_URL_HOST );
		if ( $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/**
	 * Random URL-safe text.
	 *
	 * @param int $bytes Random bytes.
	 * @return string
	 */
	private static function random( $bytes ) {
		return rtrim( strtr( base64_encode( random_bytes( $bytes ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * The settings page, with an optional result.
	 *
	 * @param string $result ok | denied | error.
	 * @return string
	 */
	private static function settings_url( $result = '' ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=nodo_pay' );
		return $result ? add_query_arg( 'nodo_pay_connect', $result, $url ) : $url;
	}

	/**
	 * Button tapped: off to Nodo's connect page.
	 */
	public static function start() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nodo-pay' ), 403 );
		}
		check_admin_referer( 'nodo_pay_connect_start' );

		$verifier = self::random( 48 );
		$state    = self::random( 24 );
		set_transient(
			self::TRANSIENT . get_current_user_id(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			15 * MINUTE_IN_SECONDS
		);
		$challenge = rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		$home = wp_parse_url( home_url( '/' ) );
		$site = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$name = wp_strip_all_tags( get_bloginfo( 'name' ) );

		$url = add_query_arg(
			array_map(
				'rawurlencode',
				array(
					'platform'              => 'woocommerce',
					'site_url'              => $site,
					'site_name'             => '' !== $name ? $name : $home['host'],
					'webhook_url'           => WC()->api_request_url( 'nodo_pay' ),
					'redirect_uri'          => admin_url( 'admin-post.php?action=nodo_pay_connect' ),
					'state'                 => $state,
					'code_challenge'        => $challenge,
					'code_challenge_method' => 'S256',
				)
			),
			self::connect_url()
		);
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Back from Nodo: trade the code for the key and secret, and save them.
	 */
	public static function back() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'nodo-pay' ), 403 );
		}
		$key     = self::TRANSIENT . get_current_user_id();
		$pending = get_transient( $key );
		delete_transient( $key );

		// The `state` stands for the nonce: it was made for this user and is checked below.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! is_array( $pending ) || '' === $state || ! hash_equals( (string) $pending['state'], $state ) ) {
			wp_safe_redirect( self::settings_url( 'error' ) );
			exit;
		}
		if ( 'access_denied' === $error ) {
			wp_safe_redirect( self::settings_url( 'denied' ) );
			exit;
		}
		if ( '' !== $error || '' === $code ) {
			wp_safe_redirect( self::settings_url( 'error' ) );
			exit;
		}

		$got = self::exchange( $code, (string) $pending['verifier'] );
		if ( is_wp_error( $got ) ) {
			wp_safe_redirect( self::settings_url( 'error' ) );
			exit;
		}

		$settings                   = get_option( 'woocommerce_nodo_pay_settings', array() );
		$settings                   = is_array( $settings ) ? $settings : array();
		$settings['api_key']        = $got['api_key'];
		$settings['webhook_secret'] = $got['webhook_secret'];
		$settings['enabled']        = 'yes';
		update_option( 'woocommerce_nodo_pay_settings', $settings, 'yes' );

		$result = Nodo_Pay_API::from_settings()->list_charges( array( 'limit' => 1 ) );
		update_option(
			'nodo_pay_connection',
			array(
				'ok'    => ! is_wp_error( $result ),
				'error' => is_wp_error( $result ) ? $result->get_error_message() : '',
				'mode'  => Nodo_Pay_API::key_mode( $got['api_key'] ),
				'at'    => time(),
			),
			false
		);
		wp_safe_redirect( self::settings_url( 'ok' ) );
		exit;
	}

	/**
	 * POST {base}/connect/token { code, code_verifier }.
	 *
	 * @param string $code     One-time code.
	 * @param string $verifier PKCE verifier.
	 * @return array|WP_Error { api_key, webhook_secret }
	 */
	private static function exchange( $code, $verifier ) {
		$response = wp_remote_post(
			Nodo_Pay_API::connect_base() . '/connect/token',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'code'          => $code,
						'code_verifier' => $verifier,
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$key  = is_array( $data ) && isset( $data['api_key'] ) ? (string) $data['api_key'] : '';
		$hook = is_array( $data ) && isset( $data['webhook_secret'] ) ? (string) $data['webhook_secret'] : '';
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response )
			|| ! preg_match( '/^nodo_(live|test)_[A-Za-z0-9_-]{32}$/', $key )
			|| ! preg_match( '/^whsec_[A-Za-z0-9_-]{8,}$/', $hook ) ) {
			return new WP_Error( 'nodo_connect_failed', 'connect_failed' );
		}
		return array(
			'api_key'        => $key,
			'webhook_secret' => $hook,
		);
	}

	/**
	 * The result, once, on the settings page.
	 */
	public static function result_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = isset( $_GET['nodo_pay_connect'] ) ? sanitize_key( wp_unslash( $_GET['nodo_pay_connect'] ) ) : '';
		if ( '' === $result || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( 'ok' === $result ) {
			echo '<div class="notice notice-success"><p><strong>Nodo Pay</strong> · ' . esc_html__( 'Connected. Your store can take payments with Nodo Pay now.', 'nodo-pay' ) . '</p></div>';
		} elseif ( 'denied' === $result ) {
			echo '<div class="notice notice-warning"><p><strong>Nodo Pay</strong> · ' . esc_html__( 'The connection was not approved. Nothing changed.', 'nodo-pay' ) . '</p></div>';
		} else {
			echo '<div class="notice notice-error"><p><strong>Nodo Pay</strong> · ' . esc_html__( 'The connection could not be completed. Tap "Connect with Nodo Pay" to try again.', 'nodo-pay' ) . '</p></div>';
		}
	}
}
