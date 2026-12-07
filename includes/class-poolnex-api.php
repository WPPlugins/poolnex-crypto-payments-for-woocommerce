<?php
/**
 * The Poolnex merchant API, as the shop's server calls it.
 *
 * @package Poolnex_Payments
 */

defined( 'ABSPATH' ) || exit;

/**
 * A small client: one secret key, JSON in and out, nothing cached.
 *
 * Every call returns [ 'status' => int, 'data' => mixed, 'error' => string ].
 * Status 0 means Poolnex could not be reached; error is then the reason.
 */
class Poolnex_API {

	const DEFAULT_URL = 'https://poolnex.com/api/v2/peatio/merchant';
	const TIMEOUT     = 20;

	/** @var string */
	private $base;

	/** @var string */
	private $key;

	public function __construct( $base, $key ) {
		$this->base = untrailingslashit( $base ? $base : self::DEFAULT_URL );
		$this->key  = (string) $key;
	}

	/**
	 * The key travels in a header, so it may only go over HTTPS - except to
	 * this machine, which is how a local test stack runs.
	 */
	public static function url_is_safe( $url ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' === $parts['scheme'] ) {
			return true;
		}
		return 'http' === $parts['scheme'] && in_array( $parts['host'], array( '127.0.0.1', 'localhost' ), true );
	}

	public function account() {
		return $this->request( 'GET', '/account' );
	}

	public function create_payment( array $fields, $idempotency_key ) {
		return $this->request( 'POST', '/payments', $fields, array( 'Idempotency-Key' => $idempotency_key ) );
	}

	public function payments_for( $reference ) {
		return $this->request( 'GET', '/payments?reference=' . rawurlencode( $reference ) );
	}

	public function cancel_payment( $id ) {
		return $this->request( 'POST', '/payments/' . absint( $id ) . '/cancel', array() );
	}

	public static function ok( array $response ) {
		return $response['status'] >= 200 && $response['status'] < 300 && is_array( $response['data'] );
	}

	/**
	 * The first error code of a failed call, e.g. merchant.payment.invalid_amount.
	 */
	public static function error_code( array $response ) {
		if ( is_array( $response['data'] ) && ! empty( $response['data']['errors'][0] ) ) {
			return (string) $response['data']['errors'][0];
		}
		return $response['error'] ? $response['error'] : 'http_' . $response['status'];
	}

	private function request( $method, $path, $body = null, array $headers = array() ) {
		if ( '' === $this->key ) {
			return array( 'status' => 0, 'data' => null, 'error' => 'no_key' );
		}
		if ( ! self::url_is_safe( $this->base ) ) {
			return array( 'status' => 0, 'data' => null, 'error' => 'unsafe_api_url' );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => 'PoolnexWooCommerce/' . POOLNEX_PAYMENTS_VERSION,
			'headers'     => array_merge(
				array(
					'Authorization' => 'Bearer ' . $this->key,
					'Accept'        => 'application/json',
				),
				$headers
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( (object) $body );
		}

		$response = wp_remote_request( $this->base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 0, 'data' => null, 'error' => $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		return array(
			'status' => $status,
			'data'   => json_decode( wp_remote_retrieve_body( $response ), true ),
			'error'  => ( $status >= 200 && $status < 300 ) ? '' : 'http_' . $status,
		);
	}
}
