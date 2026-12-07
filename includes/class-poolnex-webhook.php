<?php
/**
 * Webhooks from Poolnex, and the per-order follow-up job that does not need them.
 *
 * @package Poolnex_Payments
 */

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/poolnex/v1/webhook. A webhook only says "look again": the
 * signature keeps strangers from making the shop call the API, and the order
 * then follows what the API answers, never the body.
 */
class Poolnex_Webhook {

	const TOLERANCE = 300;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function url() {
		return rest_url( 'poolnex/v1/webhook' );
	}

	public static function routes() {
		register_rest_route(
			'poolnex/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function handle( WP_REST_Request $request ) {
		$body = $request->get_body();
		if ( ! self::signed( $body, (string) $request->get_header( 'poolnex_signature' ) ) ) {
			return new WP_REST_Response( array( 'error' => 'bad_signature' ), 401 );
		}

		$event = json_decode( $body, true );
		$id    = (int) ( $event['data']['id'] ?? 0 );
		if ( $id <= 0 ) {
			return new WP_REST_Response( array( 'error' => 'no_payment' ), 400 );
		}

		$order = self::order_for( $id );
		if ( ! $order ) {
			// Not one of this shop's: nothing to do, and no point in retrying.
			return new WP_REST_Response( array( 'ok' => true, 'order' => null ), 200 );
		}
		if ( ! Poolnex_Orders::sync( $order, Poolnex_Gateway::api() ) ) {
			// Poolnex sends it again later.
			return new WP_REST_Response( array( 'error' => 'try_again' ), 503 );
		}
		return new WP_REST_Response( array( 'ok' => true, 'order' => $order->get_id() ), 200 );
	}

	/**
	 * The order that opened a payment. Order meta is queried per storage:
	 * the old (posts) one ignores meta_query and would return any order.
	 */
	public static function order_for( $payment_id ) {
		$payment_id = (string) absint( $payment_id );
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 1,
					'type'       => 'shop_order',
					'status'     => array_keys( wc_get_order_statuses() ),
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						array(
							'key'   => Poolnex_Orders::META_PAYMENT,
							'value' => $payment_id,
						),
					),
				)
			);
			return $orders ? $orders[0] : null;
		}

		global $wpdb;
		$id = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_type = 'shop_order' LIMIT 1",
				Poolnex_Orders::META_PAYMENT,
				$payment_id
			)
		);
		$order = $id ? wc_get_order( (int) $id ) : null;
		return $order ? $order : null;
	}

	/**
	 * Poolnex-Signature: t=<unix time>, v1=HMAC-SHA256(webhook secret, "<t>.<body>").
	 */
	public static function signed( $body, $header ) {
		if ( ! preg_match( '/(?:^|,)\s*t=(\d+)/', $header, $t ) || ! preg_match( '/(?:^|,)\s*v1=([0-9a-f]{64})/', $header, $v1 ) ) {
			return false;
		}
		if ( abs( time() - (int) $t[1] ) > self::TOLERANCE ) {
			return false;
		}

		$account = Poolnex_Gateway::account();
		if ( self::matches( $account, $t[1], $body, $v1[1] ) ) {
			return true;
		}
		// The secret may have been rolled in Online shop: read it again, at most once a minute.
		if ( get_transient( 'poolnex_payments_secret_reread' ) ) {
			return false;
		}
		set_transient( 'poolnex_payments_secret_reread', 1, MINUTE_IN_SECONDS );
		return self::matches( Poolnex_Gateway::account( true ), $t[1], $body, $v1[1] );
	}

	private static function matches( $account, $t, $body, $signature ) {
		if ( ! $account || empty( $account['webhook_secret'] ) ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $t . '.' . $body, $account['webhook_secret'] ), $signature );
	}
}

/**
 * Each order with a payment is followed by its own job in WooCommerce's
 * Action Scheduler: every 5 minutes while its payment can move, then less
 * often, and for a while after the plugin cancelled it (Poolnex still
 * matches late money).
 * This is what keeps orders right when the shop never gets the webhooks (a
 * firewall, a security plugin). One job per order, so no order waits behind
 * others, and no order-meta query (the old posts storage cannot do them).
 */
class Poolnex_Sync {

	const HOOK  = 'poolnex_payments_check_order';
	const GROUP = 'poolnex-crypto-payments-for-woocommerce';

	const EVERY        = 5 * MINUTE_IN_SECONDS;
	const WAITING_DAYS = 7;

	// Set by activation, taken by the next request's init: a flag cleared on
	// deactivation could be set again by a request still in flight from before it.
	const RESUME = 'poolnex_payments_resume';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'check_order' ) );
		add_action( 'init', array( __CLASS__, 'resume' ) );
		add_filter( 'woocommerce_cancel_unpaid_order', array( __CLASS__, 'keep_while_followed' ), 10, 2 );
	}

	/**
	 * Make sure the order is followed (a no-op if its job is already queued).
	 */
	public static function follow( $order_id ) {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::HOOK, array( (int) $order_id ), self::GROUP ) ) {
			as_schedule_single_action( time() + self::EVERY, self::HOOK, array( (int) $order_id ), self::GROUP );
		}
	}

	/**
	 * Once after the plugin is (re)activated: jobs queued before a
	 * deactivation were dropped, so the orders still waiting are followed again.
	 */
	public static function resume() {
		if ( ! get_option( self::RESUME ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		delete_option( self::RESUME );
		$orders = wc_get_orders(
			array(
				'limit'          => 500,
				'type'           => 'shop_order',
				'status'         => array( 'wc-pending', 'wc-on-hold', 'wc-cancelled' ),
				'payment_method' => Poolnex_Gateway::ID,
				'date_created'   => '>' . ( time() - self::WAITING_DAYS * DAY_IN_SECONDS - Poolnex_Orders::FOLLOW_CANCELLED ),
			)
		);
		foreach ( $orders as $order ) {
			if ( $order->get_meta( Poolnex_Orders::META_CURRENT ) && null !== self::next_check( $order ) ) {
				self::follow( $order->get_id() );
			}
		}
	}

	/**
	 * The job: read the order's payments, then decide when to look again.
	 */
	public static function check_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_meta( Poolnex_Orders::META_CURRENT ) ) {
			return;
		}
		if ( null === self::next_check( $order ) ) {
			self::queue( $order_id, null );
			return;
		}
		if ( ! Poolnex_Gateway::account() ) {
			// No working key now: look again later rather than lose the order.
			self::queue( $order_id, HOUR_IN_SECONDS );
			return;
		}

		// The next look is queued whatever happens, so a hook that throws
		// while the order changes (stock, mailers) cannot end the chain.
		$next = self::EVERY;
		try {
			if ( Poolnex_Orders::sync( $order, Poolnex_Gateway::api() ) ) {
				$next = self::next_check( wc_get_order( $order_id ) );
			}
		} finally {
			self::queue( $order_id, $next );
		}
	}

	/**
	 * Exactly one pending job per order (none once it needs no more): the
	 * check may also run outside the queue, next to a job already waiting.
	 */
	private static function queue( $order_id, $delay ) {
		as_unschedule_all_actions( self::HOOK, array( (int) $order_id ), self::GROUP );
		if ( null !== $delay ) {
			as_schedule_single_action( time() + $delay, self::HOOK, array( (int) $order_id ), self::GROUP );
		}
	}

	/**
	 * Seconds until the next look, or null when the order needs no more.
	 * Often while the payment can still move, then less often, so a shop's
	 * Action Scheduler is not filled with checks of orders that are settled.
	 */
	public static function next_check( $order ) {
		if ( ! $order instanceof WC_Order || ! $order->get_meta( Poolnex_Orders::META_CURRENT ) ) {
			return null;
		}
		$now = time();
		if ( $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			$created = $order->get_date_created();
			if ( $created && $created->getTimestamp() < $now - self::WAITING_DAYS * DAY_IN_SECONDS ) {
				return null;
			}
			// Payable, the cancel grace, then confirmations: about 2 hours after the end.
			$expires = (int) $order->get_meta( Poolnex_Orders::META_EXPIRES );
			return $now < $expires + 2 * HOUR_IN_SECONDS ? self::EVERY : HOUR_IN_SECONDS;
		}
		$cancelled = (int) $order->get_meta( Poolnex_Orders::META_CANCELLED );
		if ( ! $order->has_status( 'cancelled' ) || ! $cancelled ) {
			return null;
		}
		// How long Poolnex still matches late money: 2 hours after the end on
		// a shared address, 10 days on an own address.
		$since = $now - $cancelled;
		if ( 'shared' === $order->get_meta( Poolnex_Orders::META_ADDRESS_MODE ) ) {
			return $since < 2 * HOUR_IN_SECONDS ? self::EVERY : null;
		}
		if ( $since > Poolnex_Orders::FOLLOW_CANCELLED ) {
			return null;
		}
		if ( $since < 2 * HOUR_IN_SECONDS ) {
			return self::EVERY;
		}
		return $since < DAY_IN_SECONDS ? HOUR_IN_SECONDS : 6 * HOUR_IN_SECONDS;
	}

	/**
	 * WooCommerce cancels unpaid orders after its stock hold time. Orders this
	 * plugin follows are left to it: it cancels them once the payment has
	 * really ended, and keeps watching for late money then.
	 */
	public static function keep_while_followed( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof WC_Order || Poolnex_Gateway::ID !== $order->get_payment_method() ) {
			return $cancel;
		}
		// Only while a job really follows it: otherwise WooCommerce's cancel
		// is the one that frees the stock.
		if ( null !== self::next_check( $order ) && function_exists( 'as_has_scheduled_action' )
			&& as_has_scheduled_action( self::HOOK, array( $order->get_id() ), self::GROUP ) ) {
			return false;
		}
		return $cancel;
	}
}
