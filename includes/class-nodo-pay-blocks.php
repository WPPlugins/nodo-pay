<?php
/**
 * Nodo Pay in the block checkout.
 *
 * @package NodoPay
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the payment method for the Cart & Checkout blocks. Payment itself runs
 * through Nodo_Pay_Gateway::process_payment(), which returns the redirect.
 */
final class Nodo_Pay_Blocks extends AbstractPaymentMethodType {

	/** @var string */
	protected $name = 'nodo_pay';

	/**
	 * Load settings.
	 */
	public function initialize() {
		$settings       = get_option( 'woocommerce_nodo_pay_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/**
	 * @return bool
	 */
	public function is_active() {
		return ! empty( $this->settings['enabled'] ) && 'yes' === $this->settings['enabled'];
	}

	/**
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'nodo-pay-blocks',
			NODO_PAY_URL . 'assets/js/checkout-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			NODO_PAY_VERSION,
			true
		);
		wp_enqueue_style( 'nodo-pay', NODO_PAY_URL . 'assets/css/nodo-pay.css', array(), NODO_PAY_VERSION );
		return array( 'nodo-pay-blocks' );
	}

	/**
	 * Data the script reads with getSetting( 'nodo_pay_data' ).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateways  = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$gateway   = isset( $gateways['nodo_pay'] ) ? $gateways['nodo_pay'] : null;
		$available = $gateway
			&& Nodo_Pay_API::from_settings()->is_configured()
			&& in_array( strtoupper( get_woocommerce_currency() ), Nodo_Pay_Gateway::CURRENCIES, true );

		return array(
			'title'       => isset( $this->settings['title'] ) && '' !== $this->settings['title'] ? $this->settings['title'] : 'Nodo Pay',
			'description' => isset( $this->settings['description'] ) ? $this->settings['description'] : '',
			'icon'        => NODO_PAY_URL . 'assets/img/nodo-avatar.svg',
			'available'   => (bool) $available,
			'minAmount'   => Nodo_Pay_Gateway::MIN_AMOUNT,
			'maxAmount'   => Nodo_Pay_Gateway::MAX_AMOUNT,
			'supports'    => $gateway ? array_values( $gateway->supports ) : array( 'products' ),
		);
	}
}
