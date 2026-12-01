<?php
/**
 * Database access helper.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps wpdb with failing-loud query helpers and a retrying transaction runner.
 *
 * Every helper throws a DatabaseException on failure so that money code can never
 * continue after a silently failed query.
 *
 * @since 1.0.0
 */
class Database {

	/**
	 * WordPress database object.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Current transaction nesting depth.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Callbacks to run once the outermost transaction commits, with the depth they were added at.
	 *
	 * @var array<int, array{0:int,1:callable}>
	 */
	private array $after_commit = array();

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param \wpdb $wpdb WordPress database object.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Full name of an Ollet table for the current site.
	 *
	 * @since 1.0.0
	 * @param string $name Short name, e.g. "ledger".
	 */
	public function table( string $name ): string {
		return $this->wpdb->prefix . 'ollet_' . $name;
	}

	/**
	 * Prepares a query. See wpdb::prepare().
	 *
	 * @since 1.0.0
	 * @param string $sql     Query with placeholders.
	 * @param mixed  ...$args Values.
	 */
	public function prepare( string $sql, ...$args ): string {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- This is the prepare call itself; callers pass literal SQL.
		return (string) $this->wpdb->prepare( $sql, ...$args );
	}

	/**
	 * Builds a "%d,%d,…" placeholder list for an IN() clause.
	 *
	 * @since 1.0.0
	 * @param int $count Number of values.
	 */
	public function int_placeholders( int $count ): string {
		return implode( ',', array_fill( 0, max( 1, $count ), '%d' ) );
	}

	/**
	 * Executes a write query and returns the affected row count.
	 *
	 * @since 1.0.0
	 * @param string $prepared_sql SQL already passed through prepare().
	 * @throws DatabaseException On failure.
	 */
	public function exec( string $prepared_sql ): int {
		$result = $this->quietly(
			function () use ( $prepared_sql ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the caller via self::prepare(); custom tables.
				return $this->wpdb->query( $prepared_sql );
			}
		);
		if ( false === $result ) {
			throw $this->exception();
		}
		return (int) $result;
	}

	/**
	 * Fetches one row as an associative array.
	 *
	 * @since 1.0.0
	 * @param string $prepared_sql SQL already passed through prepare().
	 * @return array<string, mixed>|null
	 * @throws DatabaseException On failure.
	 */
	public function row( string $prepared_sql ): ?array {
		$rows = $this->rows( $prepared_sql );
		return $rows[0] ?? null;
	}

	/**
	 * Fetches all rows as associative arrays.
	 *
	 * @since 1.0.0
	 * @param string $prepared_sql SQL already passed through prepare().
	 * @return array<int, array<string, mixed>>
	 * @throws DatabaseException On failure.
	 */
	public function rows( string $prepared_sql ): array {
		$result = $this->quietly(
			function () use ( $prepared_sql ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared by the caller via self::prepare(); custom tables.
				return $this->wpdb->get_results( $prepared_sql, ARRAY_A );
			}
		);
		if ( '' !== (string) $this->wpdb->last_error ) {
			throw $this->exception();
		}
		return is_array( $result ) ? $result : array();
	}

	/**
	 * Fetches a single value.
	 *
	 * @since 1.0.0
	 * @param string $prepared_sql SQL already passed through prepare().
	 * @return string|null
	 * @throws DatabaseException On failure.
	 */
	public function value( string $prepared_sql ): ?string {
		$row = $this->row( $prepared_sql );
		if ( null === $row ) {
			return null;
		}
		$value = reset( $row );
		return null === $value ? null : (string) $value;
	}

	/**
	 * Inserts a row and returns its auto-increment id.
	 *
	 * Integers are written with %d, everything else with %s; null becomes NULL.
	 *
	 * @since 1.0.0
	 * @param string               $table Full table name.
	 * @param array<string, mixed> $data  Column => value.
	 * @throws DatabaseException On failure.
	 */
	public function insert( string $table, array $data ): int {
		$formats = array();
		foreach ( $data as $value ) {
			$formats[] = is_int( $value ) ? '%d' : '%s';
		}
		$result = $this->quietly(
			function () use ( $table, $data, $formats ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
				return $this->wpdb->insert( $table, $data, $formats );
			}
		);
		if ( false === $result ) {
			throw $this->exception();
		}
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Runs a callback inside a database transaction.
	 *
	 * Nested calls run inside a SAVEPOINT of the outer transaction: an exception in a
	 * nested call undoes only that call's writes (and drops its after-commit callbacks)
	 * before the exception propagates. Deadlocks and lock wait timeouts of the outermost
	 * transaction are retried with a jittered back-off.
	 *
	 * @since 1.0.0
	 * @param callable $callback     Work to perform. Its return value is returned.
	 * @param int      $max_attempts Maximum attempts for retryable failures.
	 * @return mixed
	 * @throws \Throwable Whatever the callback throws, after rollback.
	 */
	public function transaction( callable $callback, int $max_attempts = 3 ) {
		if ( $this->depth > 0 ) {
			$level     = $this->depth;
			$savepoint = 'ollet_sp_' . $level;
			$this->exec( 'SAVEPOINT ' . $savepoint );
			++$this->depth;
			try {
				$result = $callback();
				$this->exec( 'RELEASE SAVEPOINT ' . $savepoint );
				return $result;
			} catch ( \Throwable $e ) {
				$this->after_commit = array_values(
					array_filter(
						$this->after_commit,
						static function ( array $item ) use ( $level ): bool {
							return $item[0] <= $level;
						}
					)
				);
				if ( ! ( $e instanceof DatabaseException && $e->is_retryable() ) ) {
					// After a deadlock InnoDB has already rolled back the whole transaction.
					$this->quietly(
						function () use ( $savepoint ) {
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Transaction control; the savepoint name is built from an integer.
							return $this->wpdb->query( 'ROLLBACK TO SAVEPOINT ' . $savepoint );
						}
					);
				}
				throw $e;
			} finally {
				$this->depth = $level;
			}
		}

		$attempt = 0;
		while ( true ) {
			++$attempt;
			try {
				$this->exec( 'START TRANSACTION' );
				$this->depth = 1;
				$result      = $callback();
				$this->depth = 0;
				$this->exec( 'COMMIT' );
			} catch ( \Throwable $e ) {
				$this->depth        = 0;
				$this->after_commit = array();
				$this->quietly(
					function () {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control.
						return $this->wpdb->query( 'ROLLBACK' );
					}
				);
				if ( $e instanceof DatabaseException && $e->is_retryable() && $attempt < $max_attempts ) {
					usleep( random_int( 20000, 120000 ) * $attempt );
					continue;
				}
				throw $e;
			}

			$callbacks          = $this->after_commit;
			$this->after_commit = array();
			foreach ( $callbacks as $item ) {
				( $item[1] )();
			}
			return $result;
		}
	}

	/**
	 * Runs a callback after the outermost transaction commits (immediately when none is open).
	 *
	 * Use this for every side effect: hooks, emails, cache invalidation, order notes.
	 *
	 * @since 1.0.0
	 * @param callable $callback Side effect.
	 */
	public function after_commit( callable $callback ): void {
		if ( 0 === $this->depth ) {
			$callback();
			return;
		}
		$this->after_commit[] = array( $this->depth, $callback );
	}

	/**
	 * Whether a transaction opened by this helper is active.
	 *
	 * @since 1.0.0
	 */
	public function in_transaction(): bool {
		return $this->depth > 0;
	}

	/**
	 * Runs a wpdb call with error display suppressed; failures are surfaced as exceptions instead.
	 *
	 * @param callable $call The wpdb call.
	 * @return mixed
	 */
	private function quietly( callable $call ) {
		$previous = $this->wpdb->suppress_errors( true );
		try {
			return $call();
		} finally {
			$this->wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Builds an exception from the last wpdb error.
	 */
	private function exception(): DatabaseException {
		$errno = 0;
		$dbh   = $this->wpdb->dbh;
		if ( $dbh instanceof \mysqli ) {
			$errno = (int) $dbh->errno;
		}
		$message = (string) $this->wpdb->last_error;
		if ( 0 === $errno ) {
			if ( false !== stripos( $message, 'deadlock' ) ) {
				$errno = DatabaseException::DEADLOCK;
			} elseif ( false !== stripos( $message, 'lock wait timeout' ) ) {
				$errno = DatabaseException::LOCK_WAIT_TIMEOUT;
			} elseif ( false !== stripos( $message, 'duplicate entry' ) ) {
				$errno = DatabaseException::DUPLICATE_KEY;
			}
		}
		return new DatabaseException( '' !== $message ? $message : 'Database query failed.', $errno );
	}
}
