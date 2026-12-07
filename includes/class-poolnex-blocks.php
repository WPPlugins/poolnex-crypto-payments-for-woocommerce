<?php
/**
 * The payment method in the block checkout.
 *
 * @package Poolnex_Payments
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Shows the same method as the classic checkout; paying goes through
 * Poolnex_Gateway::process_payment either way.
 */
final class Poolnex_Blocks extends AbstractPaymentMethodType {

	protected $name = Poolnex_Gateway::ID;

	public function initialize() {
		$this->settings = Poolnex_Gateway::settings();
	}

	public function is_active() {
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways[ Poolnex_Gateway::ID ] ) && $gateways[ Poolnex_Gateway::ID ]->is_available();
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'poolnex-crypto-payments-blocks',
			plugins_url( 'assets/blocks.js', POOLNEX_PAYMENTS_FILE ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			POOLNEX_PAYMENTS_VERSION,
			true
		);
		return array( 'poolnex-crypto-payments-blocks' );
	}

	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'icons'       => Poolnex_Gateway::show_icons() ? Poolnex_Gateway::coin_icons() : array(),
			'supports'    => array( 'products' ),
		);
	}
}
