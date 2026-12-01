<?php
/**
 * Posting request.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

use OlletWalletForWooCommerce\Money\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Describes one intended money movement. Build it fluently, then pass it to LedgerService::post().
 *
 * Example:
 *     PostingRequest::credit( $user_id, $amount, FundTypes::STORE_CREDIT, Reasons::ORDER_REFUND )
 *         ->from_source( 'refund', $refund_id )
 *         ->idempotency_key( "refund:{$refund_id}" );
 *
 * @since 1.0.0
 */
final class PostingRequest {

	/**
	 * Wallet owner.
	 *
	 * @var int
	 */
	public int $user_id;

	/**
	 * Amount to move (greater than zero).
	 *
	 * @var Money
	 */
	public Money $money;

	/**
	 * Direction: Entry::CREDIT or Entry::DEBIT.
	 *
	 * @var string
	 */
	public string $direction;

	/**
	 * Reason slug.
	 *
	 * @var string
	 */
	public string $reason;

	/**
	 * Fund type. Required for credits; optional for debits (null = follow the spend order).
	 *
	 * @var string|null
	 */
	public ?string $fund_type = null;

	/**
	 * Explicit split: fund type => minor units, summing to the amount.
	 *
	 * @var array<string, int>|null
	 */
	public ?array $allocation = null;

	/**
	 * Source type.
	 *
	 * @var string
	 */
	public string $source_type = 'system';

	/**
	 * Source object id.
	 *
	 * @var int|null
	 */
	public ?int $source_id = null;

	/**
	 * Idempotency key.
	 *
	 * @var string|null
	 */
	public ?string $idempotency_key = null;

	/**
	 * Acting user.
	 *
	 * @var int|null
	 */
	public ?int $actor_user_id = null;

	/**
	 * Customer-visible note.
	 *
	 * @var string|null
	 */
	public ?string $note = null;

	/**
	 * Admin-only note.
	 *
	 * @var string|null
	 */
	public ?string $internal_note = null;

	/**
	 * Meta stored with the first entry: key => string value.
	 *
	 * @var array<string, string>
	 */
	public array $meta = array();

	/**
	 * Whether a locked account may still be posted to (admin, refunds, system corrections).
	 *
	 * @var bool
	 */
	public bool $bypass_lock = false;

	/**
	 * Hold being captured by this debit (set by HoldService).
	 *
	 * @var int|null
	 */
	public ?int $hold_id = null;

	/**
	 * Entry being reversed (set by LedgerService::reverse()).
	 *
	 * @var int|null
	 */
	public ?int $reverses_entry_id = null;

	/**
	 * Constructor. Use credit() or debit().
	 *
	 * @param int    $user_id   Wallet owner.
	 * @param Money  $money     Amount.
	 * @param string $direction Direction.
	 * @param string $reason    Reason slug.
	 */
	private function __construct( int $user_id, Money $money, string $direction, string $reason ) {
		$this->user_id   = $user_id;
		$this->money     = $money;
		$this->direction = $direction;
		$this->reason    = $reason;
	}

	/**
	 * Starts a credit.
	 *
	 * @since 1.0.0
	 * @param int    $user_id   Wallet owner.
	 * @param Money  $money     Amount, greater than zero.
	 * @param string $fund_type Fund type to credit.
	 * @param string $reason    Reason slug.
	 */
	public static function credit( int $user_id, Money $money, string $fund_type, string $reason ): self {
		$request            = new self( $user_id, $money, Entry::CREDIT, $reason );
		$request->fund_type = $fund_type;
		return $request;
	}

	/**
	 * Starts a debit. Without a fund type the configured spend order decides which funds are used.
	 *
	 * @since 1.0.0
	 * @param int    $user_id Wallet owner.
	 * @param Money  $money   Amount, greater than zero.
	 * @param string $reason  Reason slug.
	 */
	public static function debit( int $user_id, Money $money, string $reason ): self {
		return new self( $user_id, $money, Entry::DEBIT, $reason );
	}

	/**
	 * Restricts the posting to a single fund type.
	 *
	 * @since 1.0.0
	 * @param string $fund_type Fund type slug.
	 * @return $this
	 */
	public function fund_type( string $fund_type ): self {
		$this->fund_type  = $fund_type;
		$this->allocation = null;
		return $this;
	}

	/**
	 * Sets an explicit split across fund types (e.g. to restore the funds of a refunded payment).
	 *
	 * @since 1.0.0
	 * @param array<string, int> $allocation Fund type => minor units; must sum to the amount.
	 * @return $this
	 */
	public function allocation( array $allocation ): self {
		$this->allocation = $allocation;
		$this->fund_type  = null;
		return $this;
	}

	/**
	 * Sets what caused the posting.
	 *
	 * @since 1.0.0
	 * @param string   $type Source type (order, refund, admin, rest, cli, system, …).
	 * @param int|null $id   Source object id.
	 * @return $this
	 */
	public function from_source( string $type, ?int $id = null ): self {
		$this->source_type = $type;
		$this->source_id   = $id;
		return $this;
	}

	/**
	 * Sets the idempotency key. Posting the same key again returns the original entries.
	 *
	 * @since 1.0.0
	 * @param string $key Key, up to 191 characters.
	 * @return $this
	 */
	public function idempotency_key( string $key ): self {
		$this->idempotency_key = $key;
		return $this;
	}

	/**
	 * Sets the acting user.
	 *
	 * @since 1.0.0
	 * @param int|null $user_id Actor user id.
	 * @return $this
	 */
	public function actor( ?int $user_id ): self {
		$this->actor_user_id = $user_id;
		return $this;
	}

	/**
	 * Sets the customer-visible note.
	 *
	 * @since 1.0.0
	 * @param string|null $note Note (truncated to 255 characters).
	 * @return $this
	 */
	public function note( ?string $note ): self {
		$this->note = $note;
		return $this;
	}

	/**
	 * Sets the admin-only note.
	 *
	 * @since 1.0.0
	 * @param string|null $note Note.
	 * @return $this
	 */
	public function internal_note( ?string $note ): self {
		$this->internal_note = $note;
		return $this;
	}

	/**
	 * Adds a meta value stored with the first entry.
	 *
	 * @since 1.0.0
	 * @param string $key   Meta key.
	 * @param string $value Meta value.
	 * @return $this
	 */
	public function meta( string $key, string $value ): self {
		$this->meta[ $key ] = $value;
		return $this;
	}

	/**
	 * Allows posting to a locked account.
	 *
	 * @since 1.0.0
	 * @return $this
	 */
	public function bypass_lock(): self {
		$this->bypass_lock = true;
		return $this;
	}

	/**
	 * Marks this debit as the capture of a hold. Used by HoldService.
	 *
	 * @since 1.0.0
	 * @param int $hold_id Hold id.
	 * @return $this
	 */
	public function capturing_hold( int $hold_id ): self {
		$this->hold_id = $hold_id;
		return $this;
	}

	/**
	 * Marks this posting as the reversal of an entry. Used by LedgerService::reverse().
	 *
	 * @since 1.0.0
	 * @param int $entry_id Entry id.
	 * @return $this
	 */
	public function reversing( int $entry_id ): self {
		$this->reverses_entry_id = $entry_id;
		return $this;
	}

	/**
	 * Whether this is a credit.
	 *
	 * @since 1.0.0
	 */
	public function is_credit(): bool {
		return Entry::CREDIT === $this->direction;
	}
}
