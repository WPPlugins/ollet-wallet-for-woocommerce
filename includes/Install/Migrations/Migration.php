<?php
/**
 * Migration contract.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Install\Migrations;

defined( 'ABSPATH' ) || exit;

/**
 * One numbered, idempotent schema or data migration.
 *
 * @since 1.0.0
 */
interface Migration {

	/**
	 * The database version this migration upgrades to.
	 *
	 * @since 1.0.0
	 */
	public function version(): int;

	/**
	 * Performs the migration, or one batch of it.
	 *
	 * Must be safe to run more than once. Return false when more batches remain; the
	 * migrator then schedules another run and resumes at this migration.
	 *
	 * @since 1.0.0
	 * @return bool True when the migration is complete.
	 */
	public function up(): bool;
}
