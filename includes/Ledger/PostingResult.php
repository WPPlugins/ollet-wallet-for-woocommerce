<?php
/**
 * Posting result.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * The ledger entries written (or found, for a repeated idempotency key) by one posting.
 *
 * @since 1.0.0
 */
final class PostingResult {

	/**
	 * Entries of the posting, one per fund type.
	 *
	 * @var Entry[]
	 */
	private array $entries;

	/**
	 * Whether the entries already existed (idempotent replay).
	 *
	 * @var bool
	 */
	private bool $duplicate;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Entry[] $entries   Entries (at least one).
	 * @param bool    $duplicate Whether this is an idempotent replay.
	 */
	public function __construct( array $entries, bool $duplicate ) {
		$this->entries   = array_values( $entries );
		$this->duplicate = $duplicate;
	}

	/**
	 * Entries of the posting.
	 *
	 * @since 1.0.0
	 * @return Entry[]
	 */
	public function entries(): array {
		return $this->entries;
	}

	/**
	 * First entry (carries the idempotency key and meta).
	 *
	 * @since 1.0.0
	 */
	public function first(): Entry {
		return $this->entries[0];
	}

	/**
	 * Whether nothing new was written because the idempotency key was already used.
	 *
	 * @since 1.0.0
	 */
	public function is_duplicate(): bool {
		return $this->duplicate;
	}

	/**
	 * Transaction id shared by the entries.
	 *
	 * @since 1.0.0
	 */
	public function txn_id(): string {
		return $this->first()->txn_id;
	}

	/**
	 * Total amount moved, in minor units.
	 *
	 * @since 1.0.0
	 */
	public function total_minor(): int {
		$total = 0;
		foreach ( $this->entries as $entry ) {
			$total += $entry->amount_minor;
		}
		return $total;
	}

	/**
	 * Split of the posting: fund type => minor units.
	 *
	 * @since 1.0.0
	 * @return array<string, int>
	 */
	public function allocation(): array {
		$allocation = array();
		foreach ( $this->entries as $entry ) {
			$allocation[ $entry->fund_type ] = ( $allocation[ $entry->fund_type ] ?? 0 ) + $entry->amount_minor;
		}
		return $allocation;
	}

	/**
	 * Account balance after the posting.
	 *
	 * @since 1.0.0
	 */
	public function balance_after_minor(): int {
		return $this->entries[ count( $this->entries ) - 1 ]->balance_after_minor;
	}
}
