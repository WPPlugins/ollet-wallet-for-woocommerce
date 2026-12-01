<?php
/**
 * Initial schema migration.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Install\Migrations;

use OlletWalletForWooCommerce\Install\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the accounts, balances, ledger, ledger meta, holds and audit log tables.
 *
 * Rollback note: none needed; a fresh install has no data. Restore from a database backup.
 *
 * @since 1.0.0
 */
final class M0001_Initial implements Migration {

	/**
	 * {@inheritDoc}
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * {@inheritDoc}
	 */
	public function up(): bool {
		Schema::install();
		return true;
	}
}
