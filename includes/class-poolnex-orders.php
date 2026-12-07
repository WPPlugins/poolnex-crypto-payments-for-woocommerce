<?php
/**
 * An order and its Poolnex payments: opening one, and bringing the order in
 * line with what the API says.
 *
 * @package Poolnex_Payments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rules (docs/business-crypto-payments-plan.md, WooCommerce path):
 *  - The order follows only what the API answers, never a webhook body or the
 *    shopper coming back.
 *  - One payment at a time per order. A new one is opened only when the last
 *    ended with nothing in it, or asked for another amount and could still be
 *    cancelled. Idempotency-Key = the order plus the attempt number, so a
 *    retried call after a timeout finds the same payment.
 *  - Order states: paid -> processing; money in but not paid (received, part
 *    paid, reversed, ended with money) -> on hold; open with nothing in ->
 *    pending; ended with nothing in -> cancelled (30 minutes after an expiry,
 *    and followed 10 days more, since Poolnex still matches late money). A
 *    paid order is never moved back by this plugin.
 */
class Poolnex_Orders {

	const META_PAYMENT   = '_poolnex_payment_id';   // One row per payment opened for the order.
	const META_CURRENT   = '_poolnex_current_payment';
	const META_ATTEMPT   = '_poolnex_attempt';
	const META_REFERENCE = '_poolnex_reference';
	const META_EXPIRES   = '_poolnex_expires_at';
	const META_SEEN      = '_poolnex_seen';         // Payment id => what the last note said.
	const META_CANCELLED = '_poolnex_cancelled_at'; // Cancelled by this plugin (and still so): followed for late money.
	const META_ADDRESS_MODE = '_poolnex_address_mode'; // shared or own: how long late money can still match.

	const CANCEL_GRACE = 30 * MINUTE_IN_SECONDS;
	// How long Poolnex still matches money to an expired payment (own addresses).
	const FOLLOW_CANCELLED = 10 * DAY_IN_SECONDS;

	const ENDED_STATES = array( 'expired', 'cancelled' );

	/**
	 * Open (or reuse) the payment for an order. Returns the URL to send the
	 * customer to; throws Poolnex_Customer_Error with a message for them.
	 */
	public static function start_payment( WC_Order $order, Poolnex_API $api ) {
		$lock = self::lock( $order->get_id(), 10 );
		if ( ! $lock ) {
			throw new Poolnex_Customer_Error( esc_html( self::message( 'busy' ) ) );
		}

		try {
			$order     = self::fresh( $order );
			$reference = self::reference( $order );
			$fields    = self::payment_fields( $order, $reference );
			$current   = (int) $order->get_meta( self::META_CURRENT );
			$attempt   = max( 1, (int) $order->get_meta( self::META_ATTEMPT ) );

			if ( $current ) {
				$payment = self::find_payment( $api, $reference, $current );
				if ( false === $payment ) {
					throw new Poolnex_Customer_Error( esc_html( self::message( 'unreachable' ) ) );
				}
				if ( $payment ) {
					// Still payable for the same figure: back to it, also to pay the rest of a part payment.
					if ( 'open' === $payment['state'] && self::same_ask( $payment, $fields ) && self::time_left( $payment ) > 120 ) {
						return $payment['pay_url'];
					}
					if ( self::has_money( $payment ) ) {
						self::sync_locked( $order, $api );
						if ( 'paid' === $payment['state'] ) {
							return $order->get_checkout_order_received_url();
						}
						throw new Poolnex_Customer_Error( esc_html( self::message( 'money_in' ) ) );
					}
					if ( 'open' === $payment['state'] ) {
						$cancel = $api->cancel_payment( $current );
						if ( ! Poolnex_API::ok( $cancel ) ) {
							// Not cancellable means something reached it meanwhile.
							if ( 0 !== $cancel['status'] ) {
								self::sync_locked( $order, $api );
							}
							throw new Poolnex_Customer_Error( esc_html( self::message( 0 === $cancel['status'] ? 'unreachable' : 'money_in' ) ) );
						}
						/* translators: %d: Poolnex payment number */
						$order->add_order_note( sprintf( __( 'Poolnex payment #%d cancelled: a new one is opened for this order.', 'poolnex-crypto-payments-for-woocommerce' ), $current ) );
					}
				}
				// The last one is over with nothing in it (or unknown to this key): a new attempt.
				++$attempt;
				$order->update_meta_data( self::META_ATTEMPT, $attempt );
				$order->delete_meta_data( self::META_CURRENT );
				$order->save();
			}

			// A create is retried with the same key after a lost answer, so the
			// answer may be an older payment: use it only if it can still be paid.
			for ( $try = 0; $try < 3; $try++ ) {
				$response = $api->create_payment( $fields, self::idempotency_key( $order, $attempt ) );
				if ( 409 === $response['status'] ) {
					// Same attempt asked with other figures (the total changed
					// after a call whose answer never arrived): the next attempt.
					$attempt = self::next_attempt( $order, $attempt );
					continue;
				}
				if ( ! Poolnex_API::ok( $response ) || empty( $response['data']['id'] ) || ! self::is_web_url( $response['data']['pay_url'] ?? '' ) ) {
					$code = Poolnex_API::error_code( $response );
					Poolnex_Gateway::log( sprintf( 'Order %d: opening a payment failed: %s', $order->get_id(), $code ), 'error' );
					throw new Poolnex_Customer_Error( esc_html( self::message_for_code( $response['status'], $code ) ) );
				}

				$payment = $response['data'];
				if ( self::has_money( $payment ) ) {
					self::remember( $order, $payment, $attempt );
					self::sync_locked( $order, $api );
					if ( 'paid' === $payment['state'] ) {
						return $order->get_checkout_order_received_url();
					}
					throw new Poolnex_Customer_Error( esc_html( self::message( 'money_in' ) ) );
				}
				if ( 'open' === $payment['state'] && self::same_ask( $payment, $fields ) && self::time_left( $payment ) > 120 ) {
					self::remember( $order, $payment, $attempt );
					return $payment['pay_url'];
				}
				// A replay of one that is over (or about to be): the next attempt.
				$attempt = self::next_attempt( $order, $attempt );
			}
			Poolnex_Gateway::log( sprintf( 'Order %d: no payable payment after retries', $order->get_id() ), 'error' );
			throw new Poolnex_Customer_Error( esc_html( self::message( 'unavailable' ) ) );
		} finally {
			self::unlock( $lock );
		}
	}

	private static function next_attempt( WC_Order $order, $attempt ) {
		++$attempt;
		$order->update_meta_data( self::META_ATTEMPT, $attempt );
		$order->save();
		return $attempt;
	}

	/**
	 * Make a payment the order's current one.
	 */
	private static function remember( WC_Order $order, array $payment, $attempt ) {
		$id = (int) $payment['id'];
		if ( ! in_array( $id, self::payment_ids( $order ), true ) ) {
			$order->add_meta_data( self::META_PAYMENT, $id );
			/* translators: 1: Poolnex payment number, 2: amount, 3: currency code */
			$order->add_order_note( sprintf( __( 'Poolnex payment #%1$d opened for %2$s %3$s.', 'poolnex-crypto-payments-for-woocommerce' ), $id, self::money( $payment['fiat_amount'], '' ), strtoupper( $payment['fiat_currency'] ) ) );
		}
		$order->update_meta_data( self::META_CURRENT, $id );
		$order->update_meta_data( self::META_ATTEMPT, $attempt );
		$order->update_meta_data( self::META_EXPIRES, (int) strtotime( (string) ( $payment['expires_at'] ?? '' ) ) );
		if ( 'own' !== $order->get_meta( self::META_ADDRESS_MODE ) ) {
			$order->update_meta_data( self::META_ADDRESS_MODE, (string) ( $payment['address_mode'] ?? '' ) );
		}
		$order->save();
		Poolnex_Sync::follow( $order->get_id() );
	}

	/**
	 * Read the order's payments from the API and move the order to match.
	 * False when the API could not be read or another request holds the
	 * order; nothing is changed then.
	 */
	public static function sync( WC_Order $order, Poolnex_API $api ) {
		$lock = self::lock( $order->get_id(), 5 );
		if ( ! $lock ) {
			return false;
		}

		try {
			return self::sync_locked( self::fresh( $order ), $api );
		} finally {
			self::unlock( $lock );
		}
	}

	private static function sync_locked( WC_Order $order, Poolnex_API $api ) {
		$ids = self::payment_ids( $order );
		if ( ! $ids ) {
			return true;
		}
		$response = $api->payments_for( self::reference( $order ) );
		if ( ! Poolnex_API::ok( $response ) ) {
			Poolnex_Gateway::log( sprintf( 'Order %d: reading its payments failed: %s', $order->get_id(), Poolnex_API::error_code( $response ) ), 'warning' );
			return false;
		}

		// Only the payments this order opened: another shop on the same
		// account may use the same order numbers.
		$payments = array();
		foreach ( $response['data'] as $payment ) {
			if ( isset( $payment['id'] ) && in_array( (int) $payment['id'], $ids, true ) ) {
				$payments[ (int) $payment['id'] ] = $payment;
			}
		}
		if ( ! $payments ) {
			return true;
		}

		self::apply( $order, $payments );
		return true;
	}

	/**
	 * The order state from its payments (newest first, keyed by id).
	 */
	private static function apply( WC_Order $order, array $payments ) {
		$seen    = (array) $order->get_meta( self::META_SEEN );
		$changed = false;
		$paid    = array();
		$money   = array();
		foreach ( $payments as $id => $payment ) {
			if ( 'paid' === $payment['state'] ) {
				$paid[ $id ] = $payment;
			} elseif ( self::has_money( $payment ) ) {
				$money[ $id ] = $payment;
			}

			// One note per change of a payment, however often it is read.
			$mark = $payment['state'] . '|' . $payment['received_fiat'];
			if ( ( $seen[ $id ] ?? '' ) !== $mark ) {
				$seen[ $id ] = $mark;
				$changed     = true;
				$note        = self::note_for( $id, $payment );
				if ( $note ) {
					$order->add_order_note( $note );
				}
			}
		}
		// How long late money can match: "own" if any of the order's payments
		// has its own address (each is matched for days), and it stays so.
		$mode = $order->get_meta( self::META_ADDRESS_MODE );
		foreach ( $payments as $payment ) {
			if ( 'own' === ( $payment['address_mode'] ?? '' ) ) {
				$mode = 'own';
			} elseif ( 'own' !== $mode && ! empty( $payment['address_mode'] ) ) {
				$mode = (string) $payment['address_mode'];
			}
		}
		if ( $mode !== $order->get_meta( self::META_ADDRESS_MODE ) ) {
			$order->update_meta_data( self::META_ADDRESS_MODE, $mode );
			$changed = true;
		}
		if ( $changed ) {
			$order->update_meta_data( self::META_SEEN, $seen );
			$order->save();
		}

		if ( $paid ) {
			if ( count( $paid ) > 1 && $changed ) {
				$order->add_order_note( __( 'More than one Poolnex payment was paid for this order. Refund the extra one from your Poolnex account.', 'poolnex-crypto-payments-for-woocommerce' ) );
			}
			$may_move = $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) || self::cancelled_by_us( $order );
			// Paid, but for what the order cost then: the order may have been
			// edited since (an item added, a coupon removed).
			$covering = null;
			foreach ( $paid as $id => $payment ) {
				if ( self::covers( $payment, $order ) ) {
					$covering = $id;
					break;
				}
			}
			if ( null === $covering ) {
				$payment = reset( $paid );
				$short   = sprintf(
					/* translators: 1: payment number, 2: amount paid, 3: order total */
					__( 'Poolnex payment #%1$d is paid for %2$s, but the order total is now %3$s: check it before shipping.', 'poolnex-crypto-payments-for-woocommerce' ),
					key( $paid ),
					$payment['fiat_amount'] . ' ' . strtoupper( $payment['fiat_currency'] ),
					$order->get_total() . ' ' . $order->get_currency()
				);
				if ( $may_move && ! $order->has_status( 'on-hold' ) ) {
					$order->delete_meta_data( self::META_CANCELLED );
					$order->update_status( 'on-hold', $short );
				} elseif ( $changed && $order->has_status( 'on-hold' ) ) {
					$order->add_order_note( $short );
				}
				return;
			}
			if ( $may_move ) {
				$payment = $paid[ $covering ];
				$order->delete_meta_data( self::META_CANCELLED );
				$order->payment_complete( $payment['txid'] ? $payment['txid'] : 'poolnex-' . $covering );
			}
			return;
		}

		if ( $money ) {
			if ( $order->has_status( array( 'pending', 'failed' ) ) || self::cancelled_by_us( $order ) ) {
				$order->delete_meta_data( self::META_CANCELLED );
				$order->update_status( 'on-hold', __( 'Money has reached Poolnex for this order but it is not paid in full yet: check it before shipping.', 'poolnex-crypto-payments-for-woocommerce' ) );
			}
			return;
		}

		$current = (int) $order->get_meta( self::META_CURRENT );
		$latest  = $payments[ $current ] ?? null;
		if ( ! $latest || ! in_array( $latest['state'], self::ENDED_STATES, true ) || ! $order->has_status( 'pending' )
			|| Poolnex_Gateway::ID !== $order->get_payment_method() ) {
			return;
		}
		// Coins sent just before the end may still be on their way, and Poolnex
		// still matches them: wait a little before cancelling.
		if ( 'expired' === $latest['state'] && time() < (int) strtotime( (string) ( $latest['expires_at'] ?? '' ) ) + self::CANCEL_GRACE ) {
			return;
		}
		$order->update_meta_data( self::META_CANCELLED, time() );
		$order->update_status( 'cancelled', __( 'The Poolnex payment ended unpaid.', 'poolnex-crypto-payments-for-woocommerce' ) );
	}

	private static function note_for( $id, array $payment ) {
		$received = $payment['received_fiat'];
		// A payment matched by its amount (shared address) carries no running
		// total: paid means the whole amount arrived.
		if ( 'paid' === $payment['state'] && (float) $received <= 0 ) {
			$received = $payment['fiat_amount'];
		}
		$amount = self::money( $received, $payment['fiat_currency'] );
		switch ( $payment['state'] ) {
			case 'paid':
				/* translators: 1: Poolnex payment number, 2: amount received with its currency */
				$note = sprintf( __( 'Poolnex payment #%1$d paid (%2$s received).', 'poolnex-crypto-payments-for-woocommerce' ), $id, $amount );
				if ( ! empty( $payment['overpaid'] ) ) {
					$note .= ' ' . __( 'More than the order total arrived.', 'poolnex-crypto-payments-for-woocommerce' );
				}
				return $note;
			case 'received':
				/* translators: %d: Poolnex payment number */
				return sprintf( __( 'Poolnex payment #%d: the money is on its way, waiting for confirmations.', 'poolnex-crypto-payments-for-woocommerce' ), $id );
			case 'reversed':
				/* translators: %d: Poolnex payment number */
				return sprintf( __( 'Poolnex payment #%d was reversed: the money did not arrive after all.', 'poolnex-crypto-payments-for-woocommerce' ), $id );
			case 'open':
				if ( ! self::has_money( $payment ) ) {
					return '';
				}
				/* translators: 1: Poolnex payment number, 2: amount received so far, 3: amount still to pay (both with currency) */
				return sprintf( __( 'Poolnex payment #%1$d: %2$s received so far, %3$s still to pay.', 'poolnex-crypto-payments-for-woocommerce' ), $id, $amount, self::money( $payment['remaining_fiat'], $payment['fiat_currency'] ) );
			default:
				if ( self::has_money( $payment ) ) {
					/* translators: 1: Poolnex payment number, 2: payment state (expired, cancelled), 3: amount received with its currency */
					return sprintf( __( 'Poolnex payment #%1$d is %2$s with %3$s received: check it before shipping.', 'poolnex-crypto-payments-for-woocommerce' ), $id, $payment['state'], $amount );
				}
				/* translators: 1: Poolnex payment number, 2: payment state (expired, cancelled) */
				return sprintf( __( 'Poolnex payment #%1$d is %2$s, nothing received.', 'poolnex-crypto-payments-for-woocommerce' ), $id, $payment['state'] );
		}
	}

	/**
	 * Only a cancel this plugin made is undone by late money, never the
	 * merchant's own.
	 */
	private static function cancelled_by_us( WC_Order $order ) {
		return $order->has_status( 'cancelled' ) && (int) $order->get_meta( self::META_CANCELLED ) > 0;
	}

	/**
	 * An amount for a note: the shop's decimals (24.00, not 24.0), then the currency code.
	 */
	private static function money( $value, $currency ) {
		$text = number_format( (float) $value, wc_get_price_decimals(), '.', '' );
		return '' === $currency ? $text : $text . ' ' . strtoupper( $currency );
	}

	public static function has_money( array $payment ) {
		return in_array( $payment['state'], array( 'received', 'paid', 'reversed' ), true ) || (float) $payment['received_fiat'] > 0;
	}

	/**
	 * The order's payment ids, as numbers.
	 */
	public static function payment_ids( WC_Order $order ) {
		$ids = array();
		foreach ( $order->get_meta( self::META_PAYMENT, false ) as $meta ) {
			$ids[] = (int) $meta->value;
		}
		return $ids;
	}

	/**
	 * The current payment, false if the API could not be read, null if this
	 * key does not know it.
	 */
	private static function find_payment( Poolnex_API $api, $reference, $id ) {
		$response = $api->payments_for( $reference );
		if ( ! Poolnex_API::ok( $response ) ) {
			return false;
		}
		foreach ( $response['data'] as $payment ) {
			if ( (int) ( $payment['id'] ?? 0 ) === $id ) {
				return $payment;
			}
		}
		return null;
	}

	private static function payment_fields( WC_Order $order, $reference ) {
		$fields = array(
			'amount'      => wc_format_decimal( $order->get_total(), wc_get_price_decimals() ),
			'currency'    => strtolower( $order->get_currency() ),
			'reference'   => $reference,
			'description' => self::cut(
				sprintf(
					/* translators: 1: order number, 2: shop name */
					__( 'Order %1$s at %2$s', 'poolnex-crypto-payments-for-woocommerce' ),
					$order->get_order_number(),
					wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
				),
				255
			),
			'success_url' => $order->get_checkout_order_received_url(),
			'cancel_url'  => $order->get_checkout_payment_url(),
			'notify_url'  => Poolnex_Webhook::url(),
		);
		$email = $order->get_billing_email();
		if ( $email && is_email( $email ) && strlen( $email ) <= 255 ) {
			$fields['customer_email'] = $email;
		}
		return $fields;
	}

	/**
	 * Fixed at the first payment, so a later change of the order number
	 * (a numbering plugin) does not lose the payments.
	 */
	private static function reference( WC_Order $order ) {
		$reference = (string) $order->get_meta( self::META_REFERENCE );
		if ( '' === $reference ) {
			$reference = self::cut( (string) $order->get_order_number(), 64 );
			if ( '' === trim( $reference ) ) {
				$reference = (string) $order->get_id();
			}
			$order->update_meta_data( self::META_REFERENCE, $reference );
			$order->save();
		}
		return $reference;
	}

	/**
	 * Printable, under 64 characters, unique to this site's order and attempt.
	 */
	private static function idempotency_key( WC_Order $order, $attempt ) {
		return 'wc-' . substr( hash( 'sha256', home_url() . '|' . $order->get_id() . '|' . $order->get_order_key() ), 0, 40 ) . '-' . $attempt;
	}

	private static function same_ask( array $payment, array $fields ) {
		return self::same_decimal( $payment['fiat_amount'], $fields['amount'] )
			&& strtolower( $payment['fiat_currency'] ) === $fields['currency'];
	}

	/**
	 * A paid payment asked for at least the order's total, in its currency.
	 */
	private static function covers( array $payment, WC_Order $order ) {
		if ( strtolower( (string) ( $payment['fiat_currency'] ?? '' ) ) !== strtolower( $order->get_currency() ) ) {
			return false;
		}
		$paid  = wc_format_decimal( $payment['fiat_amount'] ?? '0', 8 );
		$total = wc_format_decimal( $order->get_total(), 8 );
		if ( function_exists( 'bccomp' ) ) {
			return bccomp( $paid, $total, 8 ) >= 0;
		}
		return (int) round( (float) $paid * 1e8 ) >= (int) round( (float) $total * 1e8 );
	}

	private static function same_decimal( $a, $b ) {
		$a = wc_format_decimal( $a, 8 );
		$b = wc_format_decimal( $b, 8 );
		if ( function_exists( 'bccomp' ) ) {
			return 0 === bccomp( $a, $b, 8 );
		}
		return (int) round( (float) $a * 1e8 ) === (int) round( (float) $b * 1e8 );
	}

	private static function time_left( array $payment ) {
		$ends = strtotime( $payment['expires_at'] ?? '' );
		return $ends ? $ends - time() : 0;
	}

	private static function is_web_url( $url ) {
		return is_string( $url ) && preg_match( '#^https?://[^\s]+$#', $url );
	}

	private static function cut( $text, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
	}

	private static function fresh( WC_Order $order ) {
		$fresh = wc_get_order( $order->get_id() );
		return $fresh ? $fresh : $order;
	}

	private static function message_for_code( $status, $code ) {
		if ( 0 === $status || $status >= 500 || 429 === $status ) {
			return self::message( 'unreachable' );
		}
		if ( false !== strpos( $code, 'amount' ) ) {
			return self::message( 'amount' );
		}
		return self::message( 'unavailable' );
	}

	private static function message( $what ) {
		switch ( $what ) {
			case 'busy':
				return __( 'This order is being updated. Please try again in a moment.', 'poolnex-crypto-payments-for-woocommerce' );
			case 'unreachable':
				return __( 'We could not reach the crypto payment service just now. Please try again in a moment.', 'poolnex-crypto-payments-for-woocommerce' );
			case 'money_in':
				return __( 'A payment for this order has already arrived and is being checked. Please do not pay again; the shop will be in touch.', 'poolnex-crypto-payments-for-woocommerce' );
			case 'amount':
				return __( 'This amount cannot be paid in crypto. Please choose another payment method.', 'poolnex-crypto-payments-for-woocommerce' );
			default:
				return __( 'Paying in crypto is not available right now. Please choose another payment method.', 'poolnex-crypto-payments-for-woocommerce' );
		}
	}

	/**
	 * A MySQL named lock per order, so the webhook, the follow-up job, the
	 * thank-you page and a second checkout click never act on it at once.
	 */
	private static function lock( $order_id, $wait ) {
		global $wpdb;
		$name = substr( 'poolnex_' . md5( DB_NAME . $wpdb->prefix ) . '_' . $order_id, 0, 64 );
		// A lock, not data: nothing to cache, and no WordPress API takes one.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return '1' === (string) $got ? $name : false;
	}

	private static function unlock( $name ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}

/**
 * A failure the customer may read.
 */
class Poolnex_Customer_Error extends Exception {
}
