<?php
/**
 * Installer.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Install;

use OlletWalletForWooCommerce\Holds\HoldSweeper;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\NoticeScreen;

defined( 'ABSPATH' ) || exit;

/**
 * Activation, upgrade and deactivation routines.
 *
 * Each site of a multisite network keeps its own tables and `ollet_db_version`, so
 * sites are installed lazily the first time the plugin runs on them.
 *
 * @since 1.0.0
 */
final class Installer implements Hookable {

	const STATE_OPTION = 'ollet_install_state';

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_install' ), 1 );
		add_action( Migrator::RESUME_ACTION, array( __CLASS__, 'install' ) );
		add_action( 'admin_notices', array( $this, 'render_engine_notice' ) );
	}

	/**
	 * Plugin activation callback. Produces no output.
	 *
	 * @since 1.0.0
	 */
	public static function activate(): void {
		self::install();
	}

	/**
	 * Plugin deactivation callback: unschedules jobs, keeps all data.
	 *
	 * @since 1.0.0
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( HoldSweeper::ACTION );
			as_unschedule_all_actions( Migrator::RESUME_ACTION );
			as_unschedule_all_actions( \OlletWalletForWooCommerce\Ledger\ScheduledReconciliation::ACTION );
		}
	}

	/**
	 * Installs or upgrades the current site when its database version is behind.
	 *
	 * @since 1.0.0
	 */
	public function maybe_install(): void {
		if ( ( new Migrator() )->needs_run() || false === get_option( self::STATE_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Runs migrations, grants capabilities and records whether the tables are transactional.
	 *
	 * @since 1.0.0
	 */
	public static function install(): void {
		$migrator = new Migrator();
		if ( ! $migrator->run() ) {
			return;
		}

		Capabilities::install();

		$state               = Schema::verify();
		$state['db_version'] = $migrator->current_version();
		$state['checked_at'] = time();
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Whether money can be posted: tables exist and are transactional, PHP is 64-bit.
	 *
	 * @since 1.0.0
	 */
	public static function is_money_safe(): bool {
		$state = get_option( self::STATE_OPTION );
		return 8 === PHP_INT_SIZE && is_array( $state ) && ! empty( $state['transactional'] );
	}

	/**
	 * Warns administrators when the tables are missing or not InnoDB.
	 *
	 * @since 1.0.0
	 */
	public function render_engine_notice(): void {
		if ( self::is_money_safe() || ! current_user_can( 'activate_plugins' ) || ! NoticeScreen::is_allowed() ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		esc_html_e( 'Ollet has disabled all wallet transactions because its database tables are missing or do not use the InnoDB storage engine, which is required to keep balances accurate. Please contact your host or convert the Ollet tables to InnoDB.', 'ollet-wallet-for-woocommerce' );
		echo '</p></div>';
	}
}
