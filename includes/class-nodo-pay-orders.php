<?php
/**
 * Everything that ties a WooCommerce order to a Nodo charge.
 *
 * @package NodoPay
 */

defined( 'ABSPATH' ) || exit;

/**
 * Charge lifecycle on the order:
 *   checkout → charge created (order "Pending payment")
 *   charge.paid (webhook, or the status check) → payment_complete() ("Processing")
 *   no payment by expiry + 30 min → order "Failed", with a note; the customer can pay again.
 */
class Nodo_Pay_Orders {

	const META_CHARGE   = '_nodo_pay_charge_id';   // Current charge.
	const META_CHARGES  = '_nodo_pay_charge_ids';  // Every charge made for this order (one row each).
	const META_URL      = '_nodo_pay_url';
	const META_CODE     = '_nodo_pay_code';
	const META_EXPIRES  = '_nodo_pay_expires_at';  // Unix time.
	const META_AMOUNT   = '_nodo_pay_amount';
	const META_CURRENCY = '_nodo_pay_currency';
	const META_STATUS   = '_nodo_pay_status';      // open | paid | completed | expired.
	const META_ATTEMPT  = '_nodo_pay_attempt';
	const META_EVENTS   = '_nodo_pay_events';      // Webhook event ids already handled.
	const META_CHECKS   = '_nodo_pay_checks';
	const META_REFERENCE = '_nodo_pay_reference';  // Reference sent to the API (WC-<store>-<order number>).

	/** A payment of the exact amount up to 30 min after expiry still belongs to the charge (backend LATE_GRACE_MS). */
	const GRACE = 1800;

	/** Past expiry + grace + this, the charge can no longer be paid: expire the order even if the API is unreachable. */
	const HARD_STOP = 7200;

	const CHECK_HOOK = 'nodo_pay_check_order';

	/**
	 * Seconds after expiry during which a payment still counts. Filter "nodo_pay_grace_seconds"
	 * lets a test site shorten it; production keeps the API's 30 minutes.
	 *
	 * @return int
	 */
	public static function grace() {
		return max( 0, (int) apply_filters( 'nodo_pay_grace_seconds', self::GRACE ) );
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::CHECK_HOOK, array( __CLASS__, 'scheduled_check' ), 10, 1 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'keep_open_while_payable' ), 10, 2 );
		add_action( 'woocommerce_thankyou_nodo_pay', array( __CLASS__, 'render_status_box' ), 5 );
		add_action( 'woocommerce_view_order', array( __CLASS__, 'render_status_box' ), 5 );
		add_action( 'wp_ajax_nodo_pay_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_nopriv_nodo_pay_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_style' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Creating the charge                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Reuses the order's open charge when it still has time and the same amount,
	 * otherwise creates a new one.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $asset usdt_tron | usdc_base (network shown first).
	 * @return array|WP_Error { id, pay_url }
	 */
	public static function get_or_create_charge( WC_Order $order, $asset ) {
		$current = (string) $order->get_meta( self::META_CHARGE );
		if ( '' !== $current ) {
			$url     = (string) $order->get_meta( self::META_URL );
			$expires = (int) $order->get_meta( self::META_EXPIRES );
			$same    = self::same_amount( $order->get_meta( self::META_AMOUNT ), $order->get_total() )
				&& strtoupper( (string) $order->get_meta( self::META_CURRENCY ) ) === strtoupper( $order->get_currency() );
			if ( 'open' === $order->get_meta( self::META_STATUS ) && $same && '' !== $url && $expires > time() + 300 ) {
				return array(
					'id'      => $current,
					'pay_url' => $url,
				);
			}
		}

		$api     = Nodo_Pay_API::from_settings();
		$attempt = (int) $order->get_meta( self::META_ATTEMPT );
		$body    = array(
			'amount'    => wc_format_decimal( $order->get_total(), 2 ),
			'currency'  => strtoupper( $order->get_currency() ),
			'reference' => self::reference( $order ),
			'note'      => self::note( $order ),
			'asset'     => in_array( $asset, array( 'usdt_tron', 'usdc_base' ), true ) ? $asset : 'usdt_tron',
		);
		// After paying, the Nodo page takes the customer back to this order's "received" page by itself.
		$return = $order->get_checkout_order_received_url();
		$where  = wp_parse_url( $return );
		$https  = isset( $where['scheme'], $where['host'] ) && 'https' === $where['scheme'];
		$local  = isset( $where['scheme'], $where['host'] ) && 'http' === $where['scheme'] && in_array( $where['host'], array( 'localhost', '127.0.0.1' ), true );
		if ( $https || $local ) {
			$body['return_url'] = $return;
		}

		// The attempt is saved before each call, so a retry after a lost response never reuses
		// a charge whose link the customer never saw. The reference lets the webhook find the
		// order even if the charge id was never stored.
		$result = null;
		$charge = array();
		for ( $try = 0; $try < 3; $try++ ) {
			$attempt++;
			$order->update_meta_data( self::META_ATTEMPT, $attempt );
			$order->update_meta_data( self::META_REFERENCE, $body['reference'] );
			$order->save();

			$result = $api->create_charge( $body, self::idempotency_key( $order, $attempt ) );
			if ( is_wp_error( $result ) ) {
				if ( 'nodo_idempotency_key_reused' === $result->get_error_code() ) {
					continue; // Key already used for another amount: next attempt.
				}
				return $result;
			}
			$charge = ( isset( $result['charge'] ) && is_array( $result['charge'] ) ) ? $result['charge'] : array();
			if ( isset( $charge['status'] ) && 'expired' === $charge['status'] ) {
				continue; // An old charge came back expired: make a new one.
			}
			break;
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( empty( $charge['id'] ) || empty( $charge['pay_url'] ) || ! self::safe_url( $charge['pay_url'] ) || ( isset( $charge['status'] ) && 'expired' === $charge['status'] ) ) {
			return new WP_Error( 'nodo_bad_response', 'bad_response' );
		}

		$id      = self::clean_id( $charge['id'] );
		if ( '' === $id ) {
			return new WP_Error( 'nodo_bad_response', 'bad_response' );
		}
		$expires = ! empty( $charge['expires_at'] ) ? strtotime( (string) $charge['expires_at'] ) : false;
		$expires = $expires ? $expires : time() + HOUR_IN_SECONDS;

		$order->update_meta_data( self::META_CHARGE, $id );
		if ( ! in_array( $id, self::charge_ids( $order ), true ) ) {
			$order->add_meta_data( self::META_CHARGES, $id, false );
		}
		$order->update_meta_data( self::META_URL, esc_url_raw( (string) $charge['pay_url'] ) );
		$order->update_meta_data( self::META_CODE, isset( $charge['code'] ) ? sanitize_text_field( (string) $charge['code'] ) : '' );
		$order->update_meta_data( self::META_EXPIRES, $expires );
		$order->update_meta_data( self::META_AMOUNT, $body['amount'] );
		$order->update_meta_data( self::META_CURRENCY, $body['currency'] );
		$status = isset( $charge['status'] ) ? sanitize_key( (string) $charge['status'] ) : 'open';
		$order->update_meta_data( self::META_STATUS, $status );
		$order->update_meta_data( self::META_CHECKS, 0 );
		$order->add_order_note(
			sprintf(
				/* translators: 1: charge code, 2: date and time */
				__( 'Nodo Pay: charge %1$s created. It can be paid until %2$s.', 'nodo-pay' ),
				self::label( $order, $id ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $expires )
			)
		);
		$order->save();

		// The same idempotency key can hand back a charge that was already paid.
		if ( 'paid' === $status || 'completed' === $status ) {
			$paid = self::mark_paid( $order, $charge );
			return array(
				'id'      => $id,
				'pay_url' => (string) $charge['pay_url'],
				'paid'    => true === $paid,
				'review'  => true !== $paid, // Paid, but the amount did not match (order on hold) or the order was busy.
			);
		}

		self::schedule_check( $order->get_id(), $expires + self::grace() + 60 );

		return array(
			'id'      => $id,
			'pay_url' => (string) $charge['pay_url'],
		);
	}

	/* ------------------------------------------------------------------ */
	/* Charge results                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Marks the order paid by this charge. Runs under a per-order lock on a fresh copy of the
	 * order, so the webhook and a status check arriving together cannot complete it twice.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge from the API or the webhook.
	 * @return bool|null True when the order is (now) paid by this charge; null when the order was busy.
	 */
	public static function mark_paid( WC_Order $order, array $charge ) {
		return self::locked(
			$order->get_id(),
			function ( WC_Order $fresh ) use ( $charge ) {
				return self::apply_paid( $fresh, $charge );
			}
		);
	}

	/**
	 * Notes that the money of a paid charge reached the bank (once).
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge.
	 */
	public static function note_completed( WC_Order $order, array $charge ) {
		self::locked(
			$order->get_id(),
			function ( WC_Order $fresh ) use ( $charge ) {
				self::apply_completed( $fresh, $charge );
				return true;
			}
		);
	}

	/**
	 * The current charge can no longer be paid: order to "Failed".
	 *
	 * @param WC_Order $order Order.
	 * @param string   $id    Charge id.
	 */
	public static function mark_expired( WC_Order $order, $id ) {
		self::locked(
			$order->get_id(),
			function ( WC_Order $fresh ) use ( $id ) {
				self::apply_expired( $fresh, $id );
				return true;
			}
		);
	}

	/**
	 * Runs $work( fresh order ) while holding a MySQL named lock for this order.
	 * If the database has no real GET_LOCK (e.g. SQLite on a test site) it runs without one.
	 * If another request holds the lock for 10 s, it gives up (that request is doing the work).
	 *
	 * @param int      $order_id Order id.
	 * @param callable $work     Receives the freshly loaded WC_Order.
	 * @return mixed|null Null when the lock was busy or the order is gone.
	 */
	public static function locked( $order_id, $work ) {
		global $wpdb;
		$name     = 'nodo_pay_' . md5( $wpdb->prefix . '|' . (int) $order_id );
		$suppress = $wpdb->suppress_errors( true );
		// A named lock is not data: there is nothing to cache and no WordPress API for it.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 10 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->suppress_errors( $suppress );

		// MySQL/MariaDB: 1 = locked, 0 = timed out (another request holds it), NULL = error.
		// Other database layers (e.g. SQLite) may answer anything else: then run without a lock.
		if ( null !== $got && '0' === (string) $got ) {
			return null; // Busy.
		}
		try {
			$fresh = wc_get_order( (int) $order_id );
			return $fresh ? call_user_func( $work, $fresh ) : null;
		} finally {
			if ( '1' === (string) $got ) {
				$suppress = $wpdb->suppress_errors( true );
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->suppress_errors( $suppress );
			}
		}
	}

	/**
	 * A charge of this order is paid (or completed): the order is paid.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge from the API or the webhook.
	 * @return bool True when the order is (now) paid by this charge.
	 */
	private static function apply_paid( WC_Order $order, array $charge ) {
		$id     = isset( $charge['id'] ) ? self::clean_id( $charge['id'] ) : '';
		$status = isset( $charge['status'] ) && is_string( $charge['status'] ) ? sanitize_key( $charge['status'] ) : '';
		if ( '' === $id || ! in_array( $id, self::charge_ids( $order ), true ) || ! in_array( $status, array( 'paid', 'completed' ), true ) ) {
			return false;
		}

		if ( (string) $order->get_meta( self::META_CHARGE ) === $id ) {
			$order->update_meta_data( self::META_STATUS, $status );
		}

		$currency = isset( $charge['currency'] ) && is_string( $charge['currency'] ) ? strtoupper( sanitize_key( $charge['currency'] ) ) : '';
		$amount   = isset( $charge['amount'] ) && is_numeric( $charge['amount'] ) ? (float) $charge['amount'] : null;
		if ( ! self::same_amount( $amount, $order->get_total() ) || strtoupper( $order->get_currency() ) !== $currency ) {
			if ( ! $order->is_paid() && ! $order->has_status( 'on-hold' ) ) {
				$order->update_status(
					'on-hold',
					sprintf(
						/* translators: 1: charge code, 2: amount, 3: currency */
						__( 'Nodo Pay: charge %1$s was paid, but its amount (%2$s %3$s) does not match this order. Check it before shipping.', 'nodo-pay' ),
						self::label( $order, $id ),
						null !== $amount ? number_format( $amount, 2, '.', '' ) : '?',
						$currency
					)
				);
			}
			$order->save();
			return false;
		}

		if ( $order->is_paid() ) {
			$paid_with = (string) $order->get_transaction_id();
			if ( '' !== $paid_with && $paid_with !== $id && ! self::seen( $order, 'dup:' . $id ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: charge code, 2: charge code */
						__( 'Nodo Pay: charge %1$s was also paid, but this order was already paid with charge %2$s. Check whether the customer paid twice.', 'nodo-pay' ),
						self::label( $order, $id ),
						self::label( $order, $paid_with )
					)
				);
				self::remember( $order, 'dup:' . $id );
			}
			$order->save();
			return true;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: charge code */
				__( 'Nodo Pay: payment received for charge %s.', 'nodo-pay' ),
				self::label( $order, $id )
			)
		);
		// The customer sent a little less and the rest was too small for any network to carry.
		$received = isset( $charge['amount_received'] ) && is_numeric( $charge['amount_received'] ) ? (float) $charge['amount_received'] : null;
		$usd      = isset( $charge['usd_amount'] ) && is_numeric( $charge['usd_amount'] ) ? (float) $charge['usd_amount'] : null;
		if ( null !== $received && null !== $usd && $usd - $received >= 0.01 ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: amount received, 2: amount asked (both in US dollars) */
					__( 'Nodo Pay: the customer sent %1$s of %2$s USD. The rest was too small to send on any network, so the charge counts as paid.', 'nodo-pay' ),
					number_format( $received, 2, '.', '' ),
					number_format( $usd, 2, '.', '' )
				)
			);
		}
		$order->payment_complete( $id ); // Saves the order.
		return true;
	}

	/**
	 * The money of a paid charge reached the business's bank.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge.
	 */
	private static function apply_completed( WC_Order $order, array $charge ) {
		$id = isset( $charge['id'] ) ? self::clean_id( $charge['id'] ) : '';
		if ( '' === $id || self::seen( $order, 'done:' . $id ) ) {
			return;
		}
		$order->add_order_note(
			sprintf(
				/* translators: %s: charge code */
				__( 'Nodo Pay: the money for charge %s reached your bank.', 'nodo-pay' ),
				self::label( $order, $id )
			)
		);
		self::remember( $order, 'done:' . $id );
		$order->save();
	}

	/**
	 * The current charge expired with no payment: the order goes to "Failed" so it is clear,
	 * and the customer can still pay it again from the order link (a new charge is made).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $id    Charge id.
	 */
	private static function apply_expired( WC_Order $order, $id ) {
		if ( $order->is_paid() || (string) $order->get_meta( self::META_CHARGE ) !== (string) $id ) {
			return;
		}
		$order->update_meta_data( self::META_STATUS, 'expired' );
		if ( $order->has_status( 'pending' ) ) {
			$order->update_status(
				'failed',
				sprintf(
					/* translators: %s: charge code */
					__( 'Nodo Pay: charge %s expired without payment. The customer can pay again from the order link.', 'nodo-pay' ),
					self::label( $order, $id )
				)
			);
		}
		$order->save();
	}

	/**
	 * Asks the API for the current charge and applies the result.
	 * Without $force it runs at most once every 45 s per order (the API allows 60 requests a minute per key).
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $force Skip the throttle.
	 */
	public static function refresh( WC_Order $order, $force = false ) {
		$id = (string) $order->get_meta( self::META_CHARGE );
		if ( '' === $id || $order->is_paid() ) {
			return;
		}
		$lock = 'nodo_pay_refresh_' . $order->get_id();
		if ( ! $force ) {
			if ( get_transient( $lock ) ) {
				return;
			}
			set_transient( $lock, 1, 45 );
		}

		$result = Nodo_Pay_API::from_settings()->get_charge( $id );

		// The webhook may have paid the order while we waited for the API.
		$order = wc_get_order( $order->get_id() );
		if ( ! $order || $order->is_paid() ) {
			return;
		}

		$charge  = ( ! is_wp_error( $result ) && isset( $result['charge'] ) && is_array( $result['charge'] ) ) ? $result['charge'] : array();
		$status  = isset( $charge['status'] ) ? (string) $charge['status'] : '';
		$expires = (int) $order->get_meta( self::META_EXPIRES );

		if ( 'paid' === $status || 'completed' === $status ) {
			self::mark_paid( $order, $charge );
			if ( 'completed' === $status ) {
				self::note_completed( $order, $charge );
			}
			return;
		}

		if ( 'expired' === $status && time() >= $expires + self::grace() ) {
			self::mark_expired( $order, $id );
			return;
		}

		// No answer (or still "open") long after the charge stopped accepting payments.
		if ( $expires && time() >= $expires + self::grace() + self::HARD_STOP ) {
			self::mark_expired( $order, $id );
		}
	}

	/**
	 * Runs after expiry + 30 min (Action Scheduler), then every 15 min 6 times, then hourly
	 * (up to a day) until the order is paid or expired.
	 *
	 * @param int $order_id Order id.
	 */
	public static function scheduled_check( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order || 'nodo_pay' !== $order->get_payment_method() || $order->is_paid() ) {
			return;
		}
		self::refresh( $order, true );

		$order = wc_get_order( $order->get_id() );
		if ( ! $order || $order->is_paid() || 'expired' === $order->get_meta( self::META_STATUS ) ) {
			return;
		}
		$checks = (int) $order->get_meta( self::META_CHECKS ) + 1;
		$order->update_meta_data( self::META_CHECKS, $checks );
		$order->save();
		if ( $checks < 6 ) {
			self::schedule_check( $order->get_id(), time() + 15 * MINUTE_IN_SECONDS );
		} elseif ( $checks < 30 ) {
			self::schedule_check( $order->get_id(), time() + HOUR_IN_SECONDS );
		}
	}

	/**
	 * @param int $order_id  Order id.
	 * @param int $timestamp When.
	 */
	private static function schedule_check( $order_id, $timestamp ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $timestamp, self::CHECK_HOOK, array( (int) $order_id ), 'nodo-pay' );
		} else {
			wp_schedule_single_event( $timestamp, self::CHECK_HOOK, array( (int) $order_id ) );
		}
	}

	/**
	 * WooCommerce cancels unpaid orders after "Hold stock (minutes)". Not while the charge can still be paid.
	 *
	 * @param bool     $cancel Cancel it.
	 * @param WC_Order $order  Order.
	 * @return bool
	 */
	public static function keep_open_while_payable( $cancel, $order ) {
		if ( $order instanceof WC_Order && 'nodo_pay' === $order->get_payment_method() && ! $order->is_paid() ) {
			$expires = (int) $order->get_meta( self::META_EXPIRES );
			if ( $expires && time() < $expires + self::grace() + 300 ) {
				return false;
			}
		}
		return $cancel;
	}

	/* ------------------------------------------------------------------ */
	/* What the customer sees after checkout                              */
	/* ------------------------------------------------------------------ */

	/**
	 * paid | open | expired.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function customer_state( WC_Order $order ) {
		if ( $order->is_paid() ) {
			return 'paid';
		}
		$expires = (int) $order->get_meta( self::META_EXPIRES );
		$status  = (string) $order->get_meta( self::META_STATUS );
		if ( 'open' === $status && '' !== (string) $order->get_meta( self::META_URL ) && time() < $expires + self::grace() ) {
			return 'open';
		}
		if ( $order->has_status( 'on-hold' ) ) {
			return 'review';
		}
		return 'expired';
	}

	/**
	 * Box on the "Order received" and "View order" pages.
	 *
	 * @param int $order_id Order id.
	 */
	public static function render_status_box( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'nodo_pay' !== $order->get_payment_method() || '' === (string) $order->get_meta( self::META_CHARGE ) ) {
			return;
		}
		if ( ! $order->is_paid() ) {
			self::refresh( $order );
			$order = wc_get_order( $order->get_id() );
		}

		$state = self::customer_state( $order );
		wp_enqueue_style( 'nodo-pay' );

		if ( 'open' === $state ) {
			wp_enqueue_script( 'nodo-pay-status', NODO_PAY_URL . 'assets/js/order-status.js', array(), NODO_PAY_VERSION, true );
			wp_add_inline_script(
				'nodo-pay-status',
				'window.nodoPayStatus = ' . wp_json_encode(
					array(
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
						'every'   => 10000,
						'maxMs'   => 45 * 60 * 1000,
					)
				) . ';',
				'before'
			);
		}

		$messages = array(
			'paid'    => __( 'Payment received. Thank you!', 'nodo-pay' ),
			'open'    => __( 'Your order is waiting for payment. Send the exact amount shown on the payment page.', 'nodo-pay' ),
			'review'  => __( 'We received a payment and the store is checking it.', 'nodo-pay' ),
			'expired' => __( 'The time to pay this order ran out.', 'nodo-pay' ),
		);
		?>
		<section class="nodo-pay-box" data-state="<?php echo esc_attr( $state ); ?>" data-order="<?php echo esc_attr( $order->get_id() ); ?>" data-key="<?php echo esc_attr( $order->get_order_key() ); ?>" aria-live="polite">
			<div class="nodo-pay-box__head">
				<span class="nodo-pay-box__name">Nodo Pay</span>
				<img class="nodo-pay-box__logo" src="<?php echo esc_url( NODO_PAY_URL . 'assets/img/nodo-avatar.svg' ); ?>" alt="" width="32" height="32" />
			</div>
			<p class="nodo-pay-box__msg"><?php echo esc_html( $messages[ $state ] ); ?></p>
			<?php if ( 'open' === $state ) : ?>
				<a class="nodo-pay-box__btn" href="<?php echo esc_url( (string) $order->get_meta( self::META_URL ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Pay now', 'nodo-pay' ); ?></a>
				<p class="nodo-pay-box__hint"><?php esc_html_e( 'This page updates by itself when the payment arrives.', 'nodo-pay' ); ?></p>
			<?php elseif ( 'expired' === $state && $order->needs_payment() ) : ?>
				<a class="nodo-pay-box__btn" href="<?php echo esc_url( $order->get_checkout_payment_url() ); ?>"><?php esc_html_e( 'Pay again', 'nodo-pay' ); ?></a>
				<p class="nodo-pay-box__hint"><?php esc_html_e( 'If you already sent the payment, contact the store before paying again.', 'nodo-pay' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Polled by the status box. Needs the order key, like WooCommerce's own order pages.
	 */
	public static function ajax_status() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guarded by the order key.
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0;
		$key      = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		// phpcs:enable
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) || 'nodo_pay' !== $order->get_payment_method() ) {
			wp_send_json_error( null, 403 );
		}
		if ( ! $order->is_paid() ) {
			self::refresh( $order );
			$order = wc_get_order( $order_id );
		}
		wp_send_json_success( array( 'state' => self::customer_state( $order ) ) );
	}

	/**
	 * Style for the checkout label and the status box.
	 */
	public static function enqueue_style() {
		wp_register_style( 'nodo-pay', NODO_PAY_URL . 'assets/css/nodo-pay.css', array(), NODO_PAY_VERSION );
		if ( function_exists( 'is_checkout' ) && ( is_checkout() || is_account_page() ) ) {
			wp_enqueue_style( 'nodo-pay' );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Finds the order that owns a charge id.
	 *
	 * @param string $charge_id Charge id.
	 * @return WC_Order|null
	 */
	public static function find_by_charge( $charge_id ) {
		$charge_id = self::clean_id( $charge_id );
		if ( '' === $charge_id ) {
			return null;
		}
		$order = self::find_one_by_meta( self::META_CHARGES, $charge_id );
		return ( $order && in_array( $charge_id, self::charge_ids( $order ), true ) ) ? $order : null;
	}

	/**
	 * One Nodo Pay order whose meta $key equals $value. Works with both order storages:
	 * the classic posts storage only honours meta_key/meta_value, HPOS honours both.
	 * Callers re-check the match, so a store that ignores the filter can never get the wrong order.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 * @return WC_Order|null
	 */
	private static function find_one_by_meta( $key, $value ) {
		$orders = wc_get_orders(
			array(
				'limit'          => 1,
				'payment_method' => 'nodo_pay',
				'status'         => array_keys( wc_get_order_statuses() ),
				'meta_key'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare'   => '=',
			)
		);
		return ( ! empty( $orders ) && $orders[0] instanceof WC_Order ) ? $orders[0] : null;
	}

	/**
	 * Finds an order by the reference sent to the API (fallback when the charge id was never stored,
	 * e.g. the "create charge" response was lost).
	 *
	 * @param string $reference WC-<store>-<order number>.
	 * @return WC_Order|null
	 */
	public static function find_by_reference( $reference ) {
		$reference = is_string( $reference ) ? sanitize_text_field( $reference ) : '';
		if ( '' === $reference || 0 !== strpos( $reference, 'WC-' ) ) {
			return null;
		}
		$order = self::find_one_by_meta( self::META_REFERENCE, $reference );
		return ( $order && (string) $order->get_meta( self::META_REFERENCE ) === $reference ) ? $order : null;
	}

	/**
	 * Links a charge found by reference to the order, only if reference, amount and currency match.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Charge (from a signed webhook).
	 * @return bool|null Null when the order was busy.
	 */
	public static function adopt_charge( WC_Order $order, array $charge ) {
		return self::locked(
			$order->get_id(),
			function ( WC_Order $fresh ) use ( $charge ) {
				$id = isset( $charge['id'] ) ? self::clean_id( $charge['id'] ) : '';
				if ( '' === $id ) {
					return false;
				}
				if ( in_array( $id, self::charge_ids( $fresh ), true ) ) {
					return true;
				}
				$reference = isset( $charge['reference'] ) && is_string( $charge['reference'] ) ? sanitize_text_field( $charge['reference'] ) : '';
				$currency  = isset( $charge['currency'] ) && is_string( $charge['currency'] ) ? strtoupper( sanitize_key( $charge['currency'] ) ) : '';
				$amount    = isset( $charge['amount'] ) && is_numeric( $charge['amount'] ) ? (float) $charge['amount'] : null;
				if ( $reference !== (string) $fresh->get_meta( self::META_REFERENCE )
					|| strtoupper( $fresh->get_currency() ) !== $currency
					|| ! self::same_amount( $amount, $fresh->get_total() ) ) {
					return false;
				}
				$fresh->add_meta_data( self::META_CHARGES, $id, false );
				if ( '' === (string) $fresh->get_meta( self::META_CHARGE ) ) {
					$fresh->update_meta_data( self::META_CHARGE, $id );
				}
				$fresh->add_order_note(
					sprintf(
						/* translators: %s: charge id */
						__( 'Nodo Pay: charge %s was linked to this order by its reference.', 'nodo-pay' ),
						$id
					)
				);
				$fresh->save();
				return true;
			}
		);
	}

	/**
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public static function charge_ids( WC_Order $order ) {
		$ids = array();
		foreach ( $order->get_meta( self::META_CHARGES, false ) as $meta ) {
			$ids[] = (string) $meta->value;
		}
		return $ids;
	}

	/**
	 * Has this marker (webhook event id or note marker) been handled already?
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $marker Marker.
	 * @return bool
	 */
	public static function seen( WC_Order $order, $marker ) {
		$list = $order->get_meta( self::META_EVENTS );
		return is_array( $list ) && in_array( (string) $marker, $list, true );
	}

	/**
	 * Remembers a marker (last 50). The caller saves the order.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $marker Marker.
	 */
	public static function remember( WC_Order $order, $marker ) {
		$marker = sanitize_text_field( (string) $marker );
		if ( '' === $marker ) {
			return;
		}
		$list   = $order->get_meta( self::META_EVENTS );
		$list   = is_array( $list ) ? $list : array();
		$list[] = $marker;
		$order->update_meta_data( self::META_EVENTS, array_slice( array_values( array_unique( $list ) ), -50 ) );
	}

	/**
	 * A Nodo id (charge or webhook event: letters, digits, "_" and "-", at most 100), or '' when the
	 * value is anything else. Every id read from the API or a webhook goes through here before use.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function clean_id( $value ) {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return '';
		}
		$value = (string) $value;
		// Validated whole, never cleaned into shape: an id with anything else in it is refused.
		return preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $value ) ? $value : '';
	}

	/**
	 * @param mixed $a Amount.
	 * @param mixed $b Amount.
	 * @return bool
	 */
	private static function same_amount( $a, $b ) {
		return is_numeric( $a ) && is_numeric( $b ) && abs( (float) $a - (float) $b ) < 0.005;
	}

	/**
	 * Order number for the API: printable ASCII, up to 64 characters. Includes a short code of
	 * this store, so a key shared by two stores never mixes their orders: WC-<store>-<number>.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function reference( WC_Order $order ) {
		$store = substr( md5( home_url() ), 0, 6 );
		$ref   = 'WC-' . $store . '-' . preg_replace( '/[^\x20-\x7E]/', '', (string) $order->get_order_number() );
		return substr( $ref, 0, 64 );
	}

	/**
	 * Text the payer sees: up to 140 characters.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function note( WC_Order $order ) {
		/* translators: %s: order number */
		$note = sprintf( __( 'Order %s', 'nodo-pay' ), $order->get_order_number() );
		$shop = trim( wp_strip_all_tags( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) ) );
		if ( '' !== $shop ) {
			$note .= ' - ' . $shop;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $note, 0, 140 ) : substr( $note, 0, 140 );
	}

	/**
	 * 8–64 characters of [A-Za-z0-9_-], stable for an order and attempt.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $attempt Attempt.
	 * @return string
	 */
	private static function idempotency_key( WC_Order $order, $attempt ) {
		$salt = substr( md5( $order->get_order_key() . '|' . home_url() ), 0, 12 );
		return 'wc-' . $order->get_id() . '-' . (int) $attempt . '-' . $salt;
	}

	/**
	 * The payment page must be https (http only on this machine, for the simulator).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function safe_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		return 'http' === $parts['scheme'] && in_array( $parts['host'], array( 'localhost', '127.0.0.1', 'host.docker.internal' ), true );
	}

	/**
	 * Short name of a charge for notes: its code when it is the current one, else the id.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $id    Charge id.
	 * @return string
	 */
	private static function label( WC_Order $order, $id ) {
		$code = (string) $order->get_meta( self::META_CODE );
		if ( '' !== $code && (string) $order->get_meta( self::META_CHARGE ) === (string) $id ) {
			return $code;
		}
		return (string) $id;
	}
}
