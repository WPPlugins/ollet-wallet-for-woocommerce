<?php
/**
 * Reconciler.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Holds\Hold;
use OlletWalletForWooCommerce\Holds\HoldRepository;
use OlletWalletForWooCommerce\Support\AuditLog;
use OlletWalletForWooCommerce\Support\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Proves that the stored balances equal what the immutable ledger says.
 *
 * The ledger is the source of truth. rebuild() may only rewrite the *derived* tables
 * (balances, account totals, held amounts); it never touches ledger rows.
 *
 * @since 1.0.0
 */
class Reconciler {

	const CHUNK = 5000;

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $accounts;

	/**
	 * Hold repository.
	 *
	 * @var HoldRepository
	 */
	private HoldRepository $holds;

	/**
	 * Audit log.
	 *
	 * @var AuditLog
	 */
	private AuditLog $audit;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Database          $db       Database helper.
	 * @param AccountRepository $accounts Account repository.
	 * @param HoldRepository    $holds    Hold repository.
	 * @param AuditLog          $audit    Audit log.
	 */
	public function __construct( Database $db, AccountRepository $accounts, HoldRepository $holds, AuditLog $audit ) {
		$this->db       = $db;
		$this->accounts = $accounts;
		$this->holds    = $holds;
		$this->audit    = $audit;
	}

	/**
	 * Runs every check.
	 *
	 * @since 1.0.0
	 * @param int|null $user_id Restrict to the accounts of one user.
	 */
	public function run( ?int $user_id = null ): ReconciliationReport {
		$report = new ReconciliationReport();
		$ids    = null;

		if ( null !== $user_id ) {
			$ids = $this->accounts->ids_after( 0, 1000, $user_id );
			if ( array() === $ids ) {
				return $report;
			}
		}

		$this->check_fund_balances( $report, $ids );
		$this->check_account_totals( $report, $ids );
		$this->check_holds( $report, $ids );
		$this->check_continuity( $report, $ids );
		$this->check_captures( $report, $ids );

		/**
		 * Fires so that integrations can add reconciliation checks (e.g. orders versus ledger).
		 *
		 * Add findings with $report->add_issue() and name the check with $report->ran().
		 *
		 * @since 1.0.0
		 * @param ReconciliationReport $report      The report being built.
		 * @param int[]|null           $account_ids Accounts in scope, or null for all.
		 */
		do_action( 'ollet_reconciliation_checks', $report, $ids );

		$this->audit->record(
			'reconciliation_run',
			'',
			null,
			array(
				'user_id' => $user_id,
				'clean'   => $report->is_clean(),
				'issues'  => count( $report->issues() ),
			)
		);

		/**
		 * Fires after a reconciliation run completed.
		 *
		 * @since 1.0.0
		 * @param array $report Report as an array, see ReconciliationReport::to_array().
		 */
		do_action( 'ollet_reconciliation_completed', $report->to_array() );

		return $report;
	}

	/**
	 * Rebuilds the derived balance tables from the ledger and the active holds.
	 *
	 * @since 1.0.0
	 * @param int|null $user_id Restrict to the accounts of one user.
	 * @return int Number of accounts whose stored values were corrected.
	 */
	public function rebuild( ?int $user_id = null ): int {
		$fixed = 0;
		$after = 0;

		do {
			$batch = $this->accounts->ids_after( $after, 200, $user_id );
			foreach ( $batch as $account_id ) {
				$after = $account_id;
				if ( $this->rebuild_account( $account_id ) ) {
					++$fixed;
				}
			}
		} while ( array() !== $batch );

		$this->audit->record(
			'balances_rebuilt',
			'',
			null,
			array(
				'user_id' => $user_id,
				'fixed'   => $fixed,
			)
		);

		return $fixed;
	}

	/**
	 * Rebuilds one account under its row lock.
	 *
	 * @param int $account_id Account id.
	 * @return bool Whether anything changed.
	 */
	private function rebuild_account( int $account_id ): bool {
		return (bool) $this->db->transaction(
			function () use ( $account_id ) {
				$account = $this->accounts->lock( $account_id );
				if ( null === $account ) {
					return false;
				}

				$stored = $this->accounts->fund_balances( $account_id, true );
				$actual = array();
				$rows   = $this->db->rows(
					$this->db->prepare(
						"SELECT fund_type, SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE -amount_minor END) AS ledger_sum FROM %i WHERE account_id = %d GROUP BY fund_type",
						$this->db->table( 'ledger' ),
						$account_id
					)
				);
				foreach ( $rows as $row ) {
					$actual[ (string) $row['fund_type'] ] = (int) $row['ledger_sum'];
				}

				$changed = false;
				$total   = 0;
				foreach ( array_unique( array_merge( array_keys( $stored ), array_keys( $actual ) ) ) as $fund_type ) {
					$value  = $actual[ $fund_type ] ?? 0;
					$total += $value;
					if ( ( $stored[ $fund_type ] ?? null ) !== $value ) {
						$this->accounts->write_fund_balance( $account_id, (string) $fund_type, $value );
						$changed = true;
					}
				}

				$held = $this->holds->sum_active( $account_id );
				if ( $account->balance_minor !== $total || $account->held_minor !== $held ) {
					$this->accounts->write_totals( $account_id, $total, $held );
					$changed = true;
				}

				return $changed;
			}
		);
	}

	/**
	 * Check 1: per fund type, SUM(ledger) equals the stored fund balance; no negative funds.
	 *
	 * @param ReconciliationReport $report Report.
	 * @param int[]|null           $ids    Account scope.
	 */
	private function check_fund_balances( ReconciliationReport $report, ?array $ids ): void {
		$report->ran( 'fund_balances' );
		$ledger   = $this->db->table( 'ledger' );
		$balances = $this->db->table( 'balances' );

		list( $scope, $args ) = $this->scope( 'account_id', $ids );
		$rows                 = $this->db->rows(
			$this->db->prepare(
				"SELECT l.account_id, l.fund_type, l.ledger_sum, COALESCE(b.balance_minor, 0) AS stored_minor
				FROM ( SELECT account_id, fund_type, SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE -amount_minor END) AS ledger_sum FROM %i WHERE 1 = 1 {$scope} GROUP BY account_id, fund_type ) l
				LEFT JOIN %i b ON b.account_id = l.account_id AND b.fund_type = l.fund_type
				WHERE COALESCE(b.balance_minor, 0) <> l.ledger_sum",
				...array_merge( array( $ledger ), $args, array( $balances ) )
			)
		);
		foreach ( $rows as $row ) {
			$report->add_issue( 'fund_balances', (int) $row['account_id'], sprintf( 'Fund "%s" balance differs from the ledger.', $row['fund_type'] ), (int) $row['ledger_sum'], (int) $row['stored_minor'] );
		}

		list( $scope, $args ) = $this->scope( 'b.account_id', $ids );
		$rows                 = $this->db->rows(
			$this->db->prepare(
				"SELECT b.account_id, b.fund_type, b.balance_minor FROM %i b
				WHERE b.balance_minor <> 0 {$scope}
				AND NOT EXISTS ( SELECT 1 FROM %i l WHERE l.account_id = b.account_id AND l.fund_type = b.fund_type )",
				...array_merge( array( $balances ), $args, array( $ledger ) )
			)
		);
		foreach ( $rows as $row ) {
			$report->add_issue( 'fund_balances', (int) $row['account_id'], sprintf( 'Fund "%s" has a balance but no ledger entries.', $row['fund_type'] ), 0, (int) $row['balance_minor'] );
		}

		list( $scope, $args ) = $this->scope( 'account_id', $ids );
		$rows                 = $this->db->rows(
			$this->db->prepare(
				"SELECT account_id, fund_type, balance_minor FROM %i WHERE balance_minor < 0 {$scope}",
				...array_merge( array( $balances ), $args )
			)
		);
		foreach ( $rows as $row ) {
			$report->add_issue( 'fund_balances', (int) $row['account_id'], sprintf( 'Fund "%s" balance is negative.', $row['fund_type'] ), null, (int) $row['balance_minor'] );
		}
	}

	/**
	 * Check 2: SUM(ledger) equals the stored account balance.
	 *
	 * @param ReconciliationReport $report Report.
	 * @param int[]|null           $ids    Account scope.
	 */
	private function check_account_totals( ReconciliationReport $report, ?array $ids ): void {
		$report->ran( 'account_totals' );

		list( $scope, $args ) = $this->scope( 'a.id', $ids );
		$rows                 = $this->db->rows(
			$this->db->prepare(
				"SELECT a.id, a.balance_minor, COALESCE(l.ledger_sum, 0) AS ledger_sum FROM %i a
				LEFT JOIN ( SELECT account_id, SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE -amount_minor END) AS ledger_sum FROM %i GROUP BY account_id ) l ON l.account_id = a.id
				WHERE a.balance_minor <> COALESCE(l.ledger_sum, 0) {$scope}",
				...array_merge( array( $this->db->table( 'accounts' ), $this->db->table( 'ledger' ) ), $args )
			)
		);
		foreach ( $rows as $row ) {
			$report->add_issue( 'account_totals', (int) $row['id'], 'Account balance differs from the ledger.', (int) $row['ledger_sum'], (int) $row['balance_minor'] );
		}
	}

	/**
	 * Check 3: held amount equals the sum of active holds and never exceeds the balance.
	 *
	 * @param ReconciliationReport $report Report.
	 * @param int[]|null           $ids    Account scope.
	 */
	private function check_holds( ReconciliationReport $report, ?array $ids ): void {
		$report->ran( 'holds' );

		list( $scope, $args ) = $this->scope( 'a.id', $ids );
		$rows                 = $this->db->rows(
			$this->db->prepare(
				"SELECT a.id, a.held_minor, a.balance_minor, COALESCE(h.held_sum, 0) AS held_sum FROM %i a
				LEFT JOIN ( SELECT account_id, SUM(amount_minor) AS held_sum FROM %i WHERE status = %s GROUP BY account_id ) h ON h.account_id = a.id
				WHERE ( a.held_minor <> COALESCE(h.held_sum, 0) OR a.held_minor < 0 OR a.held_minor > a.balance_minor ) {$scope}",
				...array_merge( array( $this->db->table( 'accounts' ), $this->db->table( 'holds' ), Hold::STATUS_ACTIVE ), $args )
			)
		);
		foreach ( $rows as $row ) {
			if ( (int) $row['held_minor'] !== (int) $row['held_sum'] ) {
				$report->add_issue( 'holds', (int) $row['id'], 'Held amount differs from the sum of active holds.', (int) $row['held_sum'], (int) $row['held_minor'] );
			} else {
				$report->add_issue( 'holds', (int) $row['id'], 'Held amount is outside the range 0..balance.', (int) $row['balance_minor'], (int) $row['held_minor'] );
			}
		}
	}

	/**
	 * Check 4: every entry's balance_after continues from the previous entry of its account.
	 *
	 * Walks the ledger in id order in chunks, so memory stays flat for large ledgers.
	 *
	 * @param ReconciliationReport $report Report.
	 * @param int[]|null           $ids    Account scope.
	 */
	private function check_continuity( ReconciliationReport $report, ?array $ids ): void {
		$report->ran( 'continuity' );

		$running = array();
		$broken  = array();
		$after   = 0;

		do {
			list( $scope, $args ) = $this->scope( 'account_id', $ids );
			$rows                 = $this->db->rows(
				$this->db->prepare(
					"SELECT id, account_id, direction, amount_minor, balance_after_minor FROM %i WHERE id > %d {$scope} ORDER BY id ASC LIMIT %d",
					...array_merge( array( $this->db->table( 'ledger' ), $after ), $args, array( self::CHUNK ) )
				)
			);

			foreach ( $rows as $row ) {
				$after      = (int) $row['id'];
				$account_id = (int) $row['account_id'];
				$amount     = (int) $row['amount_minor'];
				$expected   = ( $running[ $account_id ] ?? 0 ) + ( Entry::CREDIT === $row['direction'] ? $amount : -$amount );
				$actual     = (int) $row['balance_after_minor'];

				if ( $amount <= 0 && ! isset( $broken[ $account_id ] ) ) {
					$broken[ $account_id ] = true;
					$report->add_issue( 'continuity', $account_id, sprintf( 'Entry %d has a non-positive amount.', $after ), null, $amount );
				} elseif ( $expected !== $actual && ! isset( $broken[ $account_id ] ) ) {
					// Report the first break per account only; later rows would all be off.
					$broken[ $account_id ] = true;
					$report->add_issue( 'continuity', $account_id, sprintf( 'Running balance breaks at entry %d.', $after ), $expected, $actual );
				}

				$running[ $account_id ] = $actual;
				++$report->entries_checked;
			}
			$fetched = count( $rows );
		} while ( self::CHUNK === $fetched );
	}

	/**
	 * Check 5: every captured hold points at existing ledger entries.
	 *
	 * @param ReconciliationReport $report Report.
	 * @param int[]|null           $ids    Account scope.
	 */
	private function check_captures( ReconciliationReport $report, ?array $ids ): void {
		$report->ran( 'captures' );

		list( $scope, $args ) = $this->scope( 'h.account_id', $ids );
		$rows                 = $this->db->rows(
			$this->db->prepare(
				"SELECT h.id, h.account_id FROM %i h
				WHERE h.status = %s {$scope}
				AND ( h.capture_txn_id IS NULL OR NOT EXISTS ( SELECT 1 FROM %i l WHERE l.txn_id = h.capture_txn_id ) )",
				...array_merge( array( $this->db->table( 'holds' ), Hold::STATUS_CAPTURED ), $args, array( $this->db->table( 'ledger' ) ) )
			)
		);
		foreach ( $rows as $row ) {
			$report->add_issue( 'captures', (int) $row['account_id'], sprintf( 'Captured hold %d has no ledger entry.', (int) $row['id'] ) );
		}
	}

	/**
	 * Builds an optional "AND column IN (…)" fragment made only of %d placeholders.
	 *
	 * @param string     $column Trusted column reference (never user input).
	 * @param int[]|null $ids    Account ids, or null for no restriction.
	 * @return array{0:string,1:int[]} SQL fragment and its values.
	 */
	private function scope( string $column, ?array $ids ): array {
		if ( null === $ids ) {
			return array( '', array() );
		}
		$ids = array_map( 'intval', $ids );
		return array( ' AND ' . $column . ' IN (' . $this->db->int_placeholders( count( $ids ) ) . ')', $ids );
	}
}
