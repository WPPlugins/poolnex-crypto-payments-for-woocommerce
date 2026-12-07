<?php
/**
 * Removing the plugin removes its settings. Orders keep their notes and the
 * Poolnex payment numbers, as a record.
 *
 * @package Poolnex_Payments
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_poolnex_settings' );
delete_option( 'poolnex_payments_account' );
delete_option( 'poolnex_payments_resume' );
delete_transient( 'poolnex_payments_account_wait' );
delete_transient( 'poolnex_payments_secret_reread' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'poolnex_payments_check_order' );
}
