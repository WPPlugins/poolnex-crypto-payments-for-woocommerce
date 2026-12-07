<?php
/**
 * Plugin Name:          Poolnex Crypto Payments for WooCommerce
 * Plugin URI:           https://poolnex.com/services/merchant-payments
 * Description:          Take crypto payments through Poolnex. The customer pays on the Poolnex payment page; the order is marked paid once Poolnex confirms it.
 * Version:              1.1.0
 * Author:               Poolnex
 * Author URI:           https://poolnex.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          poolnex-crypto-payments-for-woocommerce
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.5
 * WC tested up to:      11.1
 *
 * @package Poolnex_Payments
 */

defined( 'ABSPATH' ) || exit;

define( 'POOLNEX_PAYMENTS_VERSION', '1.1.0' );
define( 'POOLNEX_PAYMENTS_FILE', __FILE__ );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}
		require_once __DIR__ . '/includes/class-poolnex-api.php';
		require_once __DIR__ . '/includes/class-poolnex-orders.php';
		require_once __DIR__ . '/includes/class-poolnex-gateway.php';
		require_once __DIR__ . '/includes/class-poolnex-webhook.php';

		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'Poolnex_Gateway';
				return $gateways;
			}
		);
		Poolnex_Webhook::init();
		Poolnex_Sync::init();
	}
);

add_action(
	'woocommerce_blocks_payment_method_type_registration',
	function ( $registry ) {
		if ( ! class_exists( 'Poolnex_Gateway' ) ) {
			return;
		}
		require_once __DIR__ . '/includes/class-poolnex-blocks.php';
		$registry->register( new Poolnex_Blocks() );
	}
);

// The coin icons' styles, on the checkout and order-pay pages only.
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			wp_enqueue_style( 'poolnex-crypto-payments-checkout', plugins_url( 'assets/checkout.css', __FILE__ ), array(), POOLNEX_PAYMENTS_VERSION );
		}
	}
);

// The settings page's guide and status, on that page only.
add_action(
	'admin_enqueue_scripts',
	function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the page to style.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( 'poolnex' === $section ) {
			wp_enqueue_style( 'poolnex-crypto-payments-admin', plugins_url( 'assets/admin.css', __FILE__ ), array( 'dashicons' ), POOLNEX_PAYMENTS_VERSION );
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=poolnex' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'poolnex-crypto-payments-for-woocommerce' ) . '</a>' );
		return $links;
	}
);

register_activation_hook(
	__FILE__,
	function () {
		// Waiting orders are followed again on the next request (Poolnex_Sync::resume).
		update_option( 'poolnex_payments_resume', time(), false );
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'poolnex_payments_check_order' );
		}
	}
);
