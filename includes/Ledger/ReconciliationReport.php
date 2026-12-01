<?php
/**
 * Reconciliation report.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * Result of a reconciliation run.
 *
 * @since 1.0.0
 */
final class ReconciliationReport {

	/**
	 * Issues found.
	 *
	 * @var array<int, array{check:string,account_id:int,message:string,expected:int|null,actual:int|null}>
	 */
	private array $issues = array();

	/**
	 * Names of the checks that ran.
	 *
	 * @var string[]
	 */
	private array $checks = array();

	/**
	 * Number of ledger entries walked by the continuity check.
	 *
	 * @var int
	 */
	public int $entries_checked = 0;

	/**
	 * Records that a check ran.
	 *
	 * @since 1.0.0
	 * @param string $check Check name.
	 */
	public function ran( string $check ): void {
		$this->checks[] = $check;
	}

	/**
	 * Adds an issue.
	 *
	 * @since 1.0.0
	 * @param string   $check      Check name.
	 * @param int      $account_id Affected account (0 when not account specific).
	 * @param string   $message    Developer-facing description (not translated).
	 * @param int|null $expected   Expected minor units, when applicable.
	 * @param int|null $actual     Actual minor units, when applicable.
	 */
	public function add_issue( string $check, int $account_id, string $message, ?int $expected = null, ?int $actual = null ): void {
		$this->issues[] = array(
			'check'      => $check,
			'account_id' => $account_id,
			'message'    => $message,
			'expected'   => $expected,
			'actual'     => $actual,
		);
	}

	/**
	 * Whether no issue was found.
	 *
	 * @since 1.0.0
	 */
	public function is_clean(): bool {
		return array() === $this->issues;
	}

	/**
	 * Issues found.
	 *
	 * @since 1.0.0
	 * @return array<int, array{check:string,account_id:int,message:string,expected:int|null,actual:int|null}>
	 */
	public function issues(): array {
		return $this->issues;
	}

	/**
	 * Ids of the accounts that have at least one issue.
	 *
	 * @since 1.0.0
	 * @return int[]
	 */
	public function affected_account_ids(): array {
		return array_values( array_unique( array_filter( array_column( $this->issues, 'account_id' ) ) ) );
	}

	/**
	 * Array form for REST, CLI and hooks.
	 *
	 * @since 1.0.0
	 * @return array{clean:bool,checks:string[],entries_checked:int,issues:array<int, array<string, mixed>>}
	 */
	public function to_array(): array {
		return array(
			'clean'           => $this->is_clean(),
			'checks'          => $this->checks,
			'entries_checked' => $this->entries_checked,
			'issues'          => $this->issues,
		);
	}
}
