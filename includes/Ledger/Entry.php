<?php
/**
 * Ledger entry.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only snapshot of one immutable ledger row.
 *
 * @since 1.0.0
 */
final class Entry {

	const CREDIT = 'credit';
	const DEBIT  = 'debit';

	/**
	 * Entry id.
	 *
	 * @var int
	 */
	public int $id;

	/**
	 * Transaction id shared by all rows of one posting.
	 *
	 * @var string
	 */
	public string $txn_id;

	/**
	 * Account id.
	 *
	 * @var int
	 */
	public int $account_id;

	/**
	 * Owner user id.
	 *
	 * @var int
	 */
	public int $user_id;

	/**
	 * Currency code.
	 *
	 * @var string
	 */
	public string $currency;

	/**
	 * Direction: credit or debit.
	 *
	 * @var string
	 */
	public string $direction;

	/**
	 * Amount in minor units, always greater than zero.
	 *
	 * @var int
	 */
	public int $amount_minor;

	/**
	 * Fund type slug.
	 *
	 * @var string
	 */
	public string $fund_type;

	/**
	 * Reason slug.
	 *
	 * @var string
	 */
	public string $reason;

	/**
	 * Account balance after this entry.
	 *
	 * @var int
	 */
	public int $balance_after_minor;

	/**
	 * Fund type balance after this entry.
	 *
	 * @var int
	 */
	public int $fund_balance_after_minor;

	/**
	 * Source type (order, refund, admin, rest, cli, system, …).
	 *
	 * @var string
	 */
	public string $source_type;

	/**
	 * Source object id.
	 *
	 * @var int|null
	 */
	public ?int $source_id;

	/**
	 * Idempotency key (set on the first row of a posting).
	 *
	 * @var string|null
	 */
	public ?string $idempotency_key;

	/**
	 * Id of the entry this one reverses.
	 *
	 * @var int|null
	 */
	public ?int $reverses_entry_id;

	/**
	 * User who caused the entry.
	 *
	 * @var int|null
	 */
	public ?int $actor_user_id;

	/**
	 * Customer-visible note.
	 *
	 * @var string|null
	 */
	public ?string $note;

	/**
	 * Admin-only note.
	 *
	 * @var string|null
	 */
	public ?string $internal_note;

	/**
	 * Creation time (UTC, microseconds).
	 *
	 * @var string
	 */
	public string $created_at;

	/**
	 * Builds an entry from a database row.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$entry                           = new self();
		$entry->id                       = (int) $row['id'];
		$entry->txn_id                   = (string) $row['txn_id'];
		$entry->account_id               = (int) $row['account_id'];
		$entry->user_id                  = (int) $row['user_id'];
		$entry->currency                 = (string) $row['currency'];
		$entry->direction                = (string) $row['direction'];
		$entry->amount_minor             = (int) $row['amount_minor'];
		$entry->fund_type                = (string) $row['fund_type'];
		$entry->reason                   = (string) $row['reason'];
		$entry->balance_after_minor      = (int) $row['balance_after_minor'];
		$entry->fund_balance_after_minor = (int) $row['fund_balance_after_minor'];
		$entry->source_type              = (string) $row['source_type'];
		$entry->source_id                = null === $row['source_id'] ? null : (int) $row['source_id'];
		$entry->idempotency_key          = null === $row['idempotency_key'] ? null : (string) $row['idempotency_key'];
		$entry->reverses_entry_id        = null === $row['reverses_entry_id'] ? null : (int) $row['reverses_entry_id'];
		$entry->actor_user_id            = null === $row['actor_user_id'] ? null : (int) $row['actor_user_id'];
		$entry->note                     = null === $row['note'] ? null : (string) $row['note'];
		$entry->internal_note            = null === $row['internal_note'] ? null : (string) $row['internal_note'];
		$entry->created_at               = (string) $row['created_at'];
		return $entry;
	}

	/**
	 * Whether the entry adds money.
	 *
	 * @since 1.0.0
	 */
	public function is_credit(): bool {
		return self::CREDIT === $this->direction;
	}

	/**
	 * Amount with sign: positive for credits, negative for debits.
	 *
	 * @since 1.0.0
	 */
	public function signed_minor(): int {
		return $this->is_credit() ? $this->amount_minor : -$this->amount_minor;
	}
}
