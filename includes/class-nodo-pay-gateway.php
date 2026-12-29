<?php
/**
 * The WooCommerce payment method.
 *
 * @package NodoPay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Nodo Pay payment method: creates a charge and sends the customer to its payment page.
 */
class Nodo_Pay_Gateway extends WC_Payment_Gateway {

	const CURRENCIES = array( 'USD', 'EUR', 'DOP' );

	/** Where a store without a Nodo account opens one and verifies the business (once). */
	const SIGNUP_URL = 'https://login.nodoia.app/profile?entry=landing&origen=woocommerce';
	const MIN_AMOUNT = 1;
	const MAX_AMOUNT = 250000;

	/**
	 * Set up.
	 */
	public function __construct() {
		$this->id                 = 'nodo_pay';
		$this->method_title       = 'Nodo Pay';
		$this->method_description = __( 'Accept USDT and USDC. The money reaches your bank in pesos, dollars or euros.', 'nodo-pay' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->icon               = NODO_PAY_URL . 'assets/img/nodo-avatar.svg';

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title', 'Nodo Pay' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled', 'no' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
	}

	/**
	 * Settings.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable', 'nodo-pay' ),
				'type'    => 'checkbox',
				'label'   => __( 'Show Nodo Pay at checkout', 'nodo-pay' ),
				'default' => 'no',
			),
			'api_key'        => array(
				'title'       => __( 'API key', 'nodo-pay' ),
				'type'        => 'password',
				'description' => __( 'In the Nodo app: Perfil → Ajustes → Integración API → Crear llave. It starts with nodo_live_ (or nodo_test_ for tests).', 'nodo-pay' ),
				'default'     => '',
				'placeholder' => 'nodo_live_…',
			),
			'webhook_url'    => array(
				'title'       => __( 'Payment notice (webhook)', 'nodo-pay' ),
				'type'        => 'nodo_readonly',
				'description' => __( 'Paste this address in the app, on the API screen, so paid orders update by themselves.', 'nodo-pay' ),
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook secret', 'nodo-pay' ),
				'type'        => 'password',
				'description' => __( 'The app shows it (whsec_…) the first time you save the address above.', 'nodo-pay' ),
				'default'     => '',
				'placeholder' => 'whsec_…',
			),
			'title'          => array(
				'title'   => __( 'Name customers see', 'nodo-pay' ),
				'type'    => 'text',
				'default' => 'Nodo Pay',
			),
			'description'    => array(
				'title'   => __( 'Text customers see', 'nodo-pay' ),
				'type'    => 'textarea',
				'default' => __( 'Pay with USDT or USDC from your wallet or exchange. We take you to the payment page with the exact amount.', 'nodo-pay' ),
			),
			'asset'          => array(
				'title'   => __( 'Network shown first', 'nodo-pay' ),
				'type'    => 'select',
				'default' => 'usdt_tron',
				'options' => array(
					'usdt_tron' => 'USDT · Tron (TRC-20)',
					'usdc_base' => 'USDC · Base',
				),
				'description' => __( 'Customers can always pay with either one.', 'nodo-pay' ),
			),
			'after_checkout' => array(
				'title'   => __( 'After checkout', 'nodo-pay' ),
				'type'    => 'select',
				'default' => 'pay_page',
				'options' => array(
					'pay_page' => __( 'Open the Nodo Pay payment page', 'nodo-pay' ),
					'store'    => __( 'Stay in the store, with a "Pay now" button and live status', 'nodo-pay' ),
				),
			),
		);
	}

	/**
	 * Read-only row with the webhook address.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_nodo_readonly_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$value     = WC()->api_request_url( 'nodo_pay' );
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo esc_html( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<input id="<?php echo esc_attr( $field_key ); ?>" class="input-text regular-input nodo-pay-copy" type="text" readonly value="<?php echo esc_attr( $value ); ?>" onclick="this.select();" />
				<p class="description"><?php echo esc_html( $data['description'] ); ?></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Nothing to save for the read-only row.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Value.
	 * @return string
	 */
	public function validate_nodo_readonly_field( $key, $value ) {
		return '';
	}

	/**
	 * @param string $key   Field key.
	 * @param string $value Value.
	 * @return string
	 */
	public function validate_api_key_field( $key, $value ) {
		$value = trim( (string) $value );
		if ( '' !== $value && ! Nodo_Pay_API::valid_key( $value ) ) {
			WC_Admin_Settings::add_error( __( 'Nodo Pay: the API key should start with nodo_live_ or nodo_test_. It was not saved.', 'nodo-pay' ) );
			return $this->get_option( 'api_key' );
		}
		return $value;
	}

	/**
	 * @param string $key   Field key.
	 * @param string $value Value.
	 * @return string
	 */
	public function validate_webhook_secret_field( $key, $value ) {
		$value = trim( (string) $value );
		if ( '' !== $value && 0 !== strpos( $value, 'whsec_' ) ) {
			WC_Admin_Settings::add_error( __( 'Nodo Pay: the webhook secret starts with whsec_. It was not saved.', 'nodo-pay' ) );
			return $this->get_option( 'webhook_secret' );
		}
		return $value;
	}

	/**
	 * Save, then check the key against the API.
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$saved = parent::process_admin_options();

		// Older versions stored an API address; it is no longer used.
		if ( isset( $this->settings['base_url'] ) ) {
			unset( $this->settings['base_url'] );
			update_option( $this->get_option_key(), $this->settings, 'yes' );
		}

		$key = (string) $this->get_option( 'api_key' );
		$api = Nodo_Pay_API::from_settings();
		if ( ! $api->is_configured() ) {
			delete_option( 'nodo_pay_connection' );
			if ( '' !== $key && 'test' === Nodo_Pay_API::key_mode( $key ) ) {
				WC_Admin_Settings::add_error( __( 'Nodo Pay: this is a test key (nodo_test_). Test keys only work on a test site prepared by Nodo. Use your nodo_live_ key.', 'nodo-pay' ) );
			}
			return $saved;
		}

		$result = $api->list_charges( array( 'limit' => 1 ) );
		$status = array(
			'ok'    => ! is_wp_error( $result ),
			'error' => is_wp_error( $result ) ? $result->get_error_message() : '',
			'mode'  => Nodo_Pay_API::key_mode( $this->get_option( 'api_key' ) ),
			'at'    => time(),
		);
		update_option( 'nodo_pay_connection', $status, false );

		if ( $status['ok'] ) {
			WC_Admin_Settings::add_message( __( 'Nodo Pay is connected.', 'nodo-pay' ) );
		} else {
			WC_Admin_Settings::add_error( self::admin_error_text( $status['error'] ) );
		}
		return $saved;
	}

	/**
	 * Header with the logo and the connection state, above the settings.
	 */
	public function admin_options() {
		$status = get_option( 'nodo_pay_connection' );
		echo '<div class="nodo-pay-admin">';
		echo '<div class="nodo-pay-admin__head"><h2 class="nodo-pay-admin__title">Nodo Pay</h2>';
		if ( is_array( $status ) && ! empty( $status['ok'] ) ) {
			$label = 'test' === $status['mode'] ? __( 'Connected · test mode', 'nodo-pay' ) : __( 'Connected', 'nodo-pay' );
			echo '<span class="nodo-pay-admin__chip">' . esc_html( $label ) . '</span>';
		} elseif ( is_array( $status ) ) {
			echo '<span class="nodo-pay-admin__chip nodo-pay-admin__chip--off">' . esc_html__( 'Not connected', 'nodo-pay' ) . '</span>';
		}
		echo '<img class="nodo-pay-admin__logo" src="' . esc_url( NODO_PAY_URL . 'assets/img/nodo-avatar.svg' ) . '" alt="" width="40" height="40" /></div>';
		echo '<p class="nodo-pay-admin__lead">' . esc_html( $this->method_description ) . '</p>';
		if ( '' === (string) $this->get_option( 'api_key' ) ) {
			echo '<div class="nodo-pay-admin__signup">';
			echo '<p class="nodo-pay-admin__signup-title">' . esc_html__( 'Connect your store in one step', 'nodo-pay' ) . '</p>';
			echo '<ol class="nodo-pay-admin__steps">';
			echo '<li>' . esc_html__( 'Tap "Connect with Nodo Pay" and sign in to your Nodo account.', 'nodo-pay' ) . '</li>';
			echo '<li>' . esc_html__( 'No account yet? Open it there and verify your business (only once), then save your bank account.', 'nodo-pay' ) . '</li>';
			echo '<li>' . esc_html__( 'Confirm with Face ID. You come back here connected, with nothing to copy.', 'nodo-pay' ) . '</li>';
			echo '</ol>';
			echo '<a class="nodo-pay-admin__button" href="' . esc_url( Nodo_Pay_Connect::start_url() ) . '">' . esc_html__( 'Connect with Nodo Pay', 'nodo-pay' ) . '</a>';
			echo '<p class="nodo-pay-admin__manual">' . esc_html__( 'Prefer to do it by hand? Create a key in the Nodo app and paste it below.', 'nodo-pay' ) . '</p>';
			echo '</div>';
		} else {
			echo '<p class="nodo-pay-admin__manual"><a href="' . esc_url( Nodo_Pay_Connect::start_url() ) . '">' . esc_html__( 'Connect again with Nodo Pay', 'nodo-pay' ) . '</a></p>';
		}
		if ( ! in_array( get_woocommerce_currency(), self::CURRENCIES, true ) ) {
			echo '<p class="nodo-pay-admin__warn">' . esc_html(
				sprintf(
					/* translators: %s: currency code */
					__( 'Your store uses %s. Nodo Pay shows up at checkout when the store currency is USD, EUR or DOP.', 'nodo-pay' ),
					get_woocommerce_currency()
				)
			) . '</p>';
		}
		echo '<table class="form-table">' . $this->generate_settings_html( $this->get_form_fields(), false ) . '</table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
	}

	/**
	 * @param string $hook Admin page.
	 */
	public function admin_assets( $hook ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( 'woocommerce_page_wc-settings' === $hook && 'nodo_pay' === $section ) {
			wp_enqueue_style( 'nodo-pay-admin', NODO_PAY_URL . 'assets/css/nodo-pay.css', array(), NODO_PAY_VERSION );
		}
	}

	/**
	 * Shown when the store currency is supported, the key is set and the total fits.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( ! Nodo_Pay_API::from_settings()->is_configured() ) {
			return false;
		}
		if ( ! in_array( strtoupper( get_woocommerce_currency() ), self::CURRENCIES, true ) ) {
			return false;
		}
		$total = $this->get_order_total();
		if ( $total > 0 && ( $total < self::MIN_AMOUNT || $total > self::MAX_AMOUNT ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Logo on the right side of the label, never stuck to the name.
	 *
	 * @return string
	 */
	public function get_icon() {
		$html = '<img class="nodo-pay-logo" src="' . esc_url( $this->icon ) . '" alt="" width="32" height="32" />';
		// WooCommerce's own filter for gateway icons, which every gateway applies.
		return apply_filters( 'woocommerce_gateway_icon', $html, $this->id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	/**
	 * Checkout: create (or reuse) the charge and send the customer to pay.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'We could not find your order. Please try again.', 'nodo-pay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$charge = Nodo_Pay_Orders::get_or_create_charge( $order, $this->get_option( 'asset', 'usdt_tron' ) );
		if ( is_wp_error( $charge ) ) {
			$code = $charge->get_error_message();
			$order->add_order_note(
				sprintf(
					/* translators: %s: error code from the API */
					__( 'Nodo Pay: the charge could not be created (%s).', 'nodo-pay' ),
					$code
				)
			);
			wc_get_logger()->warning( 'Charge not created for order ' . $order->get_id() . ': ' . $code, array( 'source' => 'nodo-pay' ) );
			wc_add_notice( self::customer_error_text( $code ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( ! empty( $charge['paid'] ) || ! empty( $charge['review'] ) ) {
			if ( WC()->cart ) {
				WC()->cart->empty_cart();
			}
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		if ( ! $order->has_status( 'pending' ) && $order->needs_payment() ) {
			$order->update_status( 'pending', __( 'Nodo Pay: waiting for payment.', 'nodo-pay' ) );
		}
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		$redirect = 'store' === $this->get_option( 'after_checkout', 'pay_page' ) ? $this->get_return_url( $order ) : $charge['pay_url'];
		return array(
			'result'   => 'success',
			'redirect' => $redirect,
		);
	}

	/**
	 * What the shopper reads when the charge could not be made.
	 *
	 * @param string $code API error code.
	 * @return string
	 */
	private static function customer_error_text( $code ) {
		switch ( $code ) {
			case 'amount_below_minimum':
				return __( 'This amount is below the minimum for paying with USDT or USDC. Please choose another payment method.', 'nodo-pay' );
			case 'rate_limited':
			case 'rate_unavailable':
			case 'service_unavailable':
			case 'network':
				return __( 'Nodo Pay is busy right now. Please try again in a few seconds.', 'nodo-pay' );
			default:
				return __( 'We could not start the payment with Nodo Pay. Please try again or choose another payment method.', 'nodo-pay' );
		}
	}

	/**
	 * What the store owner reads when the connection check fails.
	 *
	 * @param string $code API error code.
	 * @return string
	 */
	private static function admin_error_text( $code ) {
		switch ( $code ) {
			case 'invalid_api_key':
			case 'api_key_required':
				return __( 'Nodo Pay: the key was not accepted. Check that you copied it whole and that it was not revoked.', 'nodo-pay' );
			case 'wrong_mode_api_key':
				return __( 'Nodo Pay: this key is not valid here. Use the nodo_live_ key from the app.', 'nodo-pay' );
			case 'account_not_active':
				return __( 'Nodo Pay: your business is not enabled to collect yet (verification pending). Write to us from the app.', 'nodo-pay' );
			case 'coming_soon':
				return __( 'Nodo Pay: the API is not open yet for your account.', 'nodo-pay' );
			case 'network':
				return __( 'Nodo Pay: we could not reach Nodo. Try again in a few minutes.', 'nodo-pay' );
			default:
				/* translators: %s: error code */
				return sprintf( __( 'Nodo Pay: the connection check failed (%s).', 'nodo-pay' ), $code );
		}
	}
}
