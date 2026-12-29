<?php
/**
 * Plugin Name:       Nodo Pay
 * Plugin URI:        https://docs.nodoia.app
 * Description:       Accept USDT and USDC with Nodo Pay. The money reaches your bank in pesos, dollars or euros.
 * Version:           1.0.1
 * Author:            Nodo
 * Author URI:        https://nodoia.app
 * Text Domain:       nodo-pay
 * Domain Path:       /languages
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:  11.3
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package NodoPay
 */

defined( 'ABSPATH' ) || exit;

define( 'NODO_PAY_VERSION', '1.0.1' );
define( 'NODO_PAY_FILE', __FILE__ );
define( 'NODO_PAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'NODO_PAY_URL', plugin_dir_url( __FILE__ ) );

/**
 * Works with the High-Performance Order Storage and with the block checkout.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', NODO_PAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', NODO_PAY_FILE, true );
		}
	}
);

/**
 * Spanish ships with the plugin: every es_* site reads it until WordPress.org has a language pack for its locale.
 * Any other language comes from translate.wordpress.org, loaded by WordPress itself.
 */
function nodo_pay_load_spanish() {
	$locale = determine_locale();
	if ( 0 !== strpos( $locale, 'es_' ) ) {
		return;
	}
	$pack = WP_LANG_DIR . '/plugins/nodo-pay-' . $locale;
	if ( is_readable( $pack . '.l10n.php' ) || is_readable( $pack . '.mo' ) ) {
		return;
	}
	load_textdomain( 'nodo-pay', NODO_PAY_DIR . 'languages/nodo-pay-es_ES.mo', $locale );
}
add_action( 'init', 'nodo_pay_load_spanish', -10 );
add_action( 'change_locale', 'nodo_pay_load_spanish' );

add_action( 'plugins_loaded', 'nodo_pay_init', 11 );

/**
 * Loads the gateway once WooCommerce is there.
 */
function nodo_pay_init() {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action(
			'admin_notices',
			function () {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Nodo Pay needs WooCommerce to be installed and active.', 'nodo-pay' ) . '</p></div>';
			}
		);
		return;
	}

	require_once NODO_PAY_DIR . 'includes/class-nodo-pay-api.php';
	require_once NODO_PAY_DIR . 'includes/class-nodo-pay-orders.php';
	require_once NODO_PAY_DIR . 'includes/class-nodo-pay-gateway.php';
	require_once NODO_PAY_DIR . 'includes/class-nodo-pay-webhook.php';
	require_once NODO_PAY_DIR . 'includes/class-nodo-pay-connect.php';

	add_filter(
		'woocommerce_payment_gateways',
		function ( $gateways ) {
			$gateways[] = 'Nodo_Pay_Gateway';
			return $gateways;
		}
	);

	Nodo_Pay_Orders::init();
	Nodo_Pay_Webhook::init();
	Nodo_Pay_Connect::init();

	add_filter(
		'plugin_action_links_' . plugin_basename( NODO_PAY_FILE ),
		function ( $links ) {
			$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=nodo_pay' );
			array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'nodo-pay' ) . '</a>' );
			$links[] = '<a href="' . esc_url( Nodo_Pay_Gateway::SIGNUP_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open account', 'nodo-pay' ) . '</a>';
			return $links;
		}
	);

	// Guide new stores: until a key is saved, say where to open the account.
	add_action( 'admin_notices', 'nodo_pay_signup_notice' );
}

/**
 * Notice on the Plugins and WooCommerce screens while Nodo Pay has no key.
 */
function nodo_pay_signup_notice() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'woocommerce_page_wc-settings' ), true ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
	if ( 'nodo_pay' === $section ) {
		return; // The settings page shows its own guide.
	}
	$settings = get_option( 'woocommerce_nodo_pay_settings', array() );
	if ( is_array( $settings ) && ! empty( $settings['api_key'] ) ) {
		return;
	}
	$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=nodo_pay' );
	echo '<div class="notice notice-info"><p><strong>Nodo Pay</strong> · ' . esc_html__( 'To accept USDT and USDC, connect your store with your Nodo Pay account. No account yet? You open it and verify your business on the way.', 'nodo-pay' ) . '</p><p>';
	echo '<a class="button button-primary" href="' . esc_url( Nodo_Pay_Connect::start_url() ) . '">' . esc_html__( 'Connect with Nodo Pay', 'nodo-pay' ) . '</a> ';
	echo '<a class="button" href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Go to settings', 'nodo-pay' ) . '</a>';
	echo '</p></div>';
}

/**
 * Block checkout (the default checkout since WooCommerce 8.3).
 */
add_action(
	'woocommerce_blocks_payment_method_type_registration',
	function ( $registry ) {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once NODO_PAY_DIR . 'includes/class-nodo-pay-blocks.php';
		$registry->register( new Nodo_Pay_Blocks() );
	}
);
