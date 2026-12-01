<?php
/**
 * Uninstall routine.
 *
 * Wallet data is financial record keeping. Nothing is deleted unless the store owner
 * explicitly enabled "delete data on uninstall" in the Ollet settings of that site.
 *
 * @package OlletWalletForWooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes Ollet data from the current site when the owner opted in.
 *
 * @since 1.0.0
 */
function ollet_uninstall_site() {
	global $wpdb;

	$settings = get_option( 'ollet_settings', array() );
	if ( ! is_array( $settings ) || 'yes' !== ( $settings['delete_data_on_uninstall'] ?? 'no' ) ) {
		return;
	}

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'ollet_sweep_holds' );
		as_unschedule_all_actions( 'ollet_run_migrations' );
		as_unschedule_all_actions( 'ollet_weekly_reconciliation' );
	}

	$ollet_product_id = (int) get_option( 'ollet_topup_product_id', 0 );
	if ( $ollet_product_id > 0 && 'yes' === get_post_meta( $ollet_product_id, '_ollet_topup_product', true ) ) {
		wp_delete_post( $ollet_product_id, true );
	}

	foreach ( array( 'accounts', 'balances', 'ledger', 'ledger_meta', 'holds', 'audit_log' ) as $ollet_table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Removing the plugin's own tables on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'ollet_' . $ollet_table ) );
	}

	foreach ( array_keys( wp_roles()->roles ) as $ollet_role_slug ) {
		$ollet_role = get_role( $ollet_role_slug );
		if ( $ollet_role ) {
			foreach ( array( 'ollet_view_wallets', 'ollet_manage_wallets', 'ollet_manage_settings' ) as $ollet_capability ) {
				$ollet_role->remove_cap( $ollet_capability );
			}
		}
	}

	foreach ( array( 'ollet_settings', 'ollet_db_version', 'ollet_install_state', 'ollet_migration_lock', 'ollet_currency_scales', 'ollet_topup_product_id', 'ollet_topup_product_lock', 'ollet_flush_rewrite_rules', 'ollet_last_reconciliation', 'woocommerce_ollet_wallet_settings' ) as $ollet_option ) {
		delete_option( $ollet_option );
	}
}

if ( is_multisite() ) {
	$ollet_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $ollet_site_ids as $ollet_site_id ) {
		switch_to_blog( (int) $ollet_site_id );
		ollet_uninstall_site();
		restore_current_blog();
	}
} else {
	ollet_uninstall_site();
}
