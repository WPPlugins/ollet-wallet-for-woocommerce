<?php
/**
 * Migration runner.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Install;

use OlletWalletForWooCommerce\Install\Migrations\M0001_Initial;
use OlletWalletForWooCommerce\Install\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Runs numbered migrations in order, one process at a time, resumable.
 *
 * @since 1.0.0
 */
final class Migrator {

	const VERSION_OPTION = 'ollet_db_version';
	const LOCK_OPTION    = 'ollet_migration_lock';
	const LOCK_TTL       = 600;
	const RESUME_ACTION  = 'ollet_run_migrations';

	/**
	 * All migrations, in order.
	 *
	 * @since 1.0.0
	 * @return Migration[]
	 */
	public function migrations(): array {
		return array(
			new M0001_Initial(),
		);
	}

	/**
	 * The version the database should be at.
	 *
	 * @since 1.0.0
	 */
	public function target_version(): int {
		$version = 0;
		foreach ( $this->migrations() as $migration ) {
			$version = max( $version, $migration->version() );
		}
		return $version;
	}

	/**
	 * The version the database is at.
	 *
	 * @since 1.0.0
	 */
	public function current_version(): int {
		return (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * Whether migrations are pending.
	 *
	 * @since 1.0.0
	 */
	public function needs_run(): bool {
		return $this->current_version() < $this->target_version();
	}

	/**
	 * Runs pending migrations.
	 *
	 * @since 1.0.0
	 * @return bool True when the database is fully migrated.
	 */
	public function run(): bool {
		if ( ! $this->needs_run() ) {
			return true;
		}
		if ( ! $this->acquire_lock() ) {
			return false;
		}

		try {
			foreach ( $this->migrations() as $migration ) {
				if ( $migration->version() <= $this->current_version() ) {
					continue;
				}
				if ( ! $migration->up() ) {
					$this->schedule_resume();
					return false;
				}
				update_option( self::VERSION_OPTION, $migration->version(), false );
			}
		} finally {
			delete_option( self::LOCK_OPTION );
		}

		return true;
	}

	/**
	 * Takes the option based lock; a stale lock (crashed run) is replaced after LOCK_TTL.
	 */
	private function acquire_lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$locked_at = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $locked_at > 0 && time() - $locked_at < self::LOCK_TTL ) {
			return false;
		}
		delete_option( self::LOCK_OPTION );
		return (bool) add_option( self::LOCK_OPTION, time(), '', false );
	}

	/**
	 * Queues the next batch through Action Scheduler when available.
	 */
	private function schedule_resume(): void {
		if ( function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::RESUME_ACTION ) ) {
			as_schedule_single_action( time() + 10, self::RESUME_ACTION, array(), 'ollet' );
		}
	}
}
