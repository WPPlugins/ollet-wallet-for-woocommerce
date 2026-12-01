<?php
/**
 * Weekly ledger check.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

use OlletWalletForWooCommerce\Admin\Actions;
use OlletWalletForWooCommerce\Admin\AdminPage;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Opt-in weekly reconciliation that emails the site administrator about mismatches.
 *
 * @since 1.0.0
 */
final class ScheduledReconciliation implements Hookable {

	const ACTION = 'ollet_weekly_reconciliation';
	const GROUP  = 'ollet';

	/**
	 * Reconciler.
	 *
	 * @var Reconciler
	 */
	private Reconciler $reconciler;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Reconciler $reconciler Reconciler.
	 * @param Settings   $settings   Settings.
	 */
	public function __construct( Reconciler $reconciler, Settings $settings ) {
		$this->reconciler = $reconciler;
		$this->settings   = $settings;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'schedule' ), 20 );
		add_action( self::ACTION, array( $this, 'run' ) );
	}

	/**
	 * Keeps the schedule in line with the setting.
	 *
	 * @since 1.0.0
	 */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$scheduled = as_has_scheduled_action( self::ACTION, array(), self::GROUP );
		if ( $this->settings->enabled( 'scheduled_reconciliation' ) && ! $scheduled ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, WEEK_IN_SECONDS, self::ACTION, array(), self::GROUP, true );
		} elseif ( ! $this->settings->enabled( 'scheduled_reconciliation' ) && $scheduled ) {
			as_unschedule_all_actions( self::ACTION, array(), self::GROUP );
		}
	}

	/**
	 * Runs the check and emails the administrator when issues are found.
	 *
	 * @since 1.0.0
	 */
	public function run(): void {
		$report = $this->reconciler->run();
		Actions::store_report( $report->to_array() );
		if ( $report->is_clean() ) {
			return;
		}

		$count = count( $report->issues() );
		wp_mail(
			(string) get_option( 'admin_email' ),
			/* translators: 1: site name, 2: number of issues. */
			sprintf( _n( '[%1$s] Wallet ledger check found %2$d issue', '[%1$s] Wallet ledger check found %2$d issues', $count, 'ollet-wallet-for-woocommerce' ), wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ), $count ),
			sprintf(
				/* translators: %s: URL of the Tools tab. */
				__( "The weekly wallet ledger check found stored balances that do not match the ledger.\n\nReview the details and rebuild the balances here:\n%s\n\nThis email was sent by Ollet – Wallet for WooCommerce because the weekly ledger check is enabled.", 'ollet-wallet-for-woocommerce' ),
				AdminPage::url( 'tools' )
			)
		);
	}
}
