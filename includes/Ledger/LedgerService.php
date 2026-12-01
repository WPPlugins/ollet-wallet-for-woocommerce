<?php
/**
 * Ledger service.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Holds\Hold;
use OlletWalletForWooCommerce\Holds\HoldRepository;
use OlletWalletForWooCommerce\Install\Installer;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Math;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Support\Clock;
use OlletWalletForWooCommerce\Support\Database;
use OlletWalletForWooCommerce\Support\DatabaseException;
use OlletWalletForWooCommerce\Support\Logger;
use OlletWalletForWooCommerce\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The only code path that changes wallet money.
 *
 * Posting runs: validate → BEGIN → lock account row → idempotency check → status and
 * funds checks → allocate across fund types → append ledger row(s) → update balances
 * and account totals → COMMIT → fire hooks. Any failure rolls everything back.
 *
 * @since 1.0.0
 */
class LedgerService {

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $account_service;

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $accounts;

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Hold repository.
	 *
	 * @var HoldRepository
	 */
	private HoldRepository $holds;

	/**
	 * Fund types.
	 *
	 * @var FundTypes
	 */
	private FundTypes $fund_types;

	/**
	 * Reasons.
	 *
	 * @var Reasons
	 */
	private Reasons $reasons;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Database          $db              Database helper.
	 * @param AccountService    $account_service Account service.
	 * @param AccountRepository $accounts        Account repository.
	 * @param EntryRepository   $entries         Entry repository.
	 * @param HoldRepository    $holds           Hold repository.
	 * @param FundTypes         $fund_types      Fund types.
	 * @param Reasons           $reasons         Reasons.
	 * @param CurrencyRegistry  $currencies      Currency registry.
	 * @param Settings          $settings        Settings.
	 * @param Clock             $clock           Clock.
	 * @param Logger            $logger          Logger.
	 */
	public function __construct( Database $db, AccountService $account_service, AccountRepository $accounts, EntryRepository $entries, HoldRepository $holds, FundTypes $fund_types, Reasons $reasons, CurrencyRegistry $currencies, Settings $settings, Clock $clock, Logger $logger ) {
		$this->db              = $db;
		$this->account_service = $account_service;
		$this->accounts        = $accounts;
		$this->entries         = $entries;
		$this->holds           = $holds;
		$this->fund_types      = $fund_types;
		$this->reasons         = $reasons;
		$this->currencies      = $currencies;
		$this->settings        = $settings;
		$this->clock           = $clock;
		$this->logger          = $logger;
	}

	/**
	 * Posts a money movement.
	 *
	 * Repeating a request with the same idempotency key returns the original entries
	 * (PostingResult::is_duplicate() is true) without writing anything.
	 *
	 * @since 1.0.0
	 * @param PostingRequest $request The movement to post.
	 * @return PostingResult|\WP_Error
	 * @throws DatabaseException Only when called inside an outer transaction that InnoDB rolled back (deadlock), so its owner can retry.
	 */
	public function post( PostingRequest $request ) {
		$invalid = $this->validate( $request );
		if ( null !== $invalid ) {
			return $invalid;
		}

		/**
		 * Filters whether a posting may proceed. Return a WP_Error to reject it.
		 *
		 * This filter is for validation and eligibility rules only. It cannot change
		 * the amount, and it runs before the account is locked.
		 *
		 * @since 1.0.0
		 * @param true|\WP_Error $result  True to allow.
		 * @param PostingRequest $request The posting request.
		 */
		$allowed = apply_filters( 'ollet_validate_posting', true, $request );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( true !== $allowed ) {
			return new \WP_Error( 'ollet_posting_rejected', __( 'This wallet transaction is not allowed.', 'ollet-wallet-for-woocommerce' ) );
		}

		$nested = $this->db->in_transaction();

		try {
			$account = $this->account_service->get_or_create( $request->user_id, $request->money->currency() );

			return $this->db->transaction(
				function () use ( $request, $account ) {
					$result = $this->post_locked( $request, $account->id );
					if ( ! $result->is_duplicate() ) {
						$this->db->after_commit(
							function () use ( $result, $request ) {
								$this->announce( $result, $request );
							}
						);
					}
					return $result;
				}
			);
		} catch ( LedgerException $e ) {
			return $e->to_wp_error();
		} catch ( MoneyException $e ) {
			return new \WP_Error( 'ollet_invalid_amount', __( 'The amount is not valid.', 'ollet-wallet-for-woocommerce' ) );
		} catch ( DatabaseException $e ) {
			if ( $nested && $e->is_retryable() ) {
				// The whole outer transaction was rolled back by InnoDB: let its owner retry it.
				throw $e;
			}
			if ( $e->is_duplicate_key() ) {
				return new \WP_Error( 'ollet_idempotency_conflict', __( 'This wallet transaction was already processed.', 'ollet-wallet-for-woocommerce' ) );
			}
			$this->logger->error(
				'Ledger posting failed: ' . $e->getMessage(),
				array(
					'user_id' => $request->user_id,
					'reason'  => $request->reason,
					'errno'   => $e->getCode(),
				)
			);
			return new \WP_Error( 'ollet_db_error', __( 'The wallet could not be updated. Please try again.', 'ollet-wallet-for-woocommerce' ) );
		}
	}

	/**
	 * Runs work while holding the row lock of a user's account, inside one transaction.
	 *
	 * Use it when the amount to post depends on earlier ledger state (refund caps,
	 * top-up reversals), so that two concurrent requests cannot both pass the cap.
	 * Postings made inside the callback join the transaction.
	 *
	 * @since 1.0.0
	 * @param int      $user_id  Wallet owner.
	 * @param callable $callback Receives the locked Account; its return value is returned.
	 * @return mixed|\WP_Error
	 */
	public function with_account_lock( int $user_id, callable $callback ) {
		if ( ! Installer::is_money_safe() ) {
			return new \WP_Error( 'ollet_unavailable', __( 'Wallet transactions are currently unavailable.', 'ollet-wallet-for-woocommerce' ) );
		}
		try {
			$account = $this->account_service->get_or_create( $user_id );
			return $this->db->transaction(
				function () use ( $account, $callback ) {
					$locked = $this->accounts->lock( $account->id );
					if ( null === $locked ) {
						throw new LedgerException( 'ollet_account_missing', esc_html__( 'Wallet account not found.', 'ollet-wallet-for-woocommerce' ) );
					}
					return $callback( $locked );
				}
			);
		} catch ( LedgerException $e ) {
			return $e->to_wp_error();
		} catch ( DatabaseException $e ) {
			$this->logger->error( 'Locked wallet operation failed: ' . $e->getMessage(), array( 'errno' => $e->getCode() ) );
			return new \WP_Error( 'ollet_db_error', __( 'The wallet could not be updated. Please try again.', 'ollet-wallet-for-woocommerce' ) );
		}
	}

	/**
	 * Reverses an entry by posting its mirror image. An entry can be reversed only once.
	 *
	 * Reversing a credit debits the same fund type and fails when the funds were already spent.
	 *
	 * @since 1.0.0
	 * @param int                                                                                     $entry_id Entry to reverse.
	 * @param array{actor?:int|null,note?:string|null,internal_note?:string|null,source_type?:string} $args     Optional details.
	 * @return PostingResult|\WP_Error
	 */
	public function reverse( int $entry_id, array $args = array() ) {
		$original = $this->entries->find( $entry_id );
		if ( null === $original ) {
			return new \WP_Error( 'ollet_entry_missing', __( 'Ledger entry not found.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( null !== $original->reverses_entry_id ) {
			return new \WP_Error( 'ollet_cannot_reverse_reversal', __( 'A reversal entry cannot be reversed. Post a new adjustment instead.', 'ollet-wallet-for-woocommerce' ) );
		}

		$money = Money::of_minor( $original->amount_minor, $this->currencies->get( $original->currency ) );
		if ( $original->is_credit() ) {
			$request = PostingRequest::debit( $original->user_id, $money, Reasons::REVERSAL )->fund_type( $original->fund_type );
		} else {
			$request = PostingRequest::credit( $original->user_id, $money, $original->fund_type, Reasons::REVERSAL );
		}

		$request
			->reversing( $original->id )
			->idempotency_key( 'reversal:' . $original->id )
			->from_source( (string) ( $args['source_type'] ?? 'admin' ), $original->id )
			->actor( $args['actor'] ?? null )
			->note( $args['note'] ?? null )
			->internal_note( $args['internal_note'] ?? null )
			->bypass_lock();

		$result = $this->post( $request );

		if ( ! is_wp_error( $result ) && ! $result->is_duplicate() ) {
			/**
			 * Fires after an entry was reversed.
			 *
			 * @since 1.0.0
			 * @param Entry $reversal The new reversal entry.
			 * @param Entry $original The reversed entry.
			 */
			do_action( 'ollet_ledger_entry_reversed', $result->first(), $original );
		}

		return $result;
	}

	/**
	 * Validates a request before any database work.
	 *
	 * @param PostingRequest $request Request.
	 * @return \WP_Error|null Null when valid.
	 */
	private function validate( PostingRequest $request ): ?\WP_Error {
		if ( ! Installer::is_money_safe() ) {
			return new \WP_Error( 'ollet_unavailable', __( 'Wallet transactions are currently unavailable.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( $request->user_id <= 0 ) {
			return new \WP_Error( 'ollet_invalid_user', __( 'A wallet requires a registered customer.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( ! in_array( $request->direction, array( Entry::CREDIT, Entry::DEBIT ), true ) ) {
			return new \WP_Error( 'ollet_invalid_direction', __( 'Invalid transaction type.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( $request->money->minor() <= 0 ) {
			return new \WP_Error( 'ollet_invalid_amount', __( 'The amount must be greater than zero.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( ! $request->money->currency()->equals( $this->currencies->get( $request->money->currency()->code() ) ) ) {
			return new \WP_Error( 'ollet_currency_scale', __( 'The amount does not match the wallet currency precision.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( ! $this->reasons->exists( $request->reason ) ) {
			return new \WP_Error( 'ollet_invalid_reason', __( 'Unknown transaction reason.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( $request->is_credit() && null === $request->fund_type && null === $request->allocation ) {
			return new \WP_Error( 'ollet_fund_type_required', __( 'A fund type is required for credits.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( null !== $request->fund_type && ! $this->fund_types->exists( $request->fund_type ) ) {
			return new \WP_Error( 'ollet_invalid_fund_type', __( 'Unknown fund type.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( null !== $request->allocation ) {
			$sum = 0;
			foreach ( $request->allocation as $fund_type => $minor ) {
				if ( ! is_string( $fund_type ) || ! $this->fund_types->exists( $fund_type ) || ! is_int( $minor ) || $minor <= 0 ) {
					return new \WP_Error( 'ollet_invalid_allocation', __( 'Invalid fund allocation.', 'ollet-wallet-for-woocommerce' ) );
				}
				$sum += $minor;
			}
			if ( $sum !== $request->money->minor() ) {
				return new \WP_Error( 'ollet_invalid_allocation', __( 'Invalid fund allocation.', 'ollet-wallet-for-woocommerce' ) );
			}
		}
		if ( null !== $request->idempotency_key && ( '' === $request->idempotency_key || strlen( $request->idempotency_key ) > 191 ) ) {
			return new \WP_Error( 'ollet_invalid_idempotency_key', __( 'Invalid idempotency key.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( '' === $request->source_type || strlen( $request->source_type ) > 32 ) {
			return new \WP_Error( 'ollet_invalid_source', __( 'Invalid transaction source.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( null !== $request->hold_id && $request->is_credit() ) {
			return new \WP_Error( 'ollet_invalid_hold', __( 'A hold can only be captured by a debit.', 'ollet-wallet-for-woocommerce' ) );
		}
		return null;
	}

	/**
	 * Performs the posting. Runs inside the transaction.
	 *
	 * @param PostingRequest $request    Request.
	 * @param int            $account_id Account id.
	 * @throws LedgerException When a business rule rejects the posting.
	 */
	private function post_locked( PostingRequest $request, int $account_id ): PostingResult {
		$account = $this->accounts->lock( $account_id );
		if ( null === $account ) {
			throw new LedgerException( 'ollet_account_missing', esc_html__( 'Wallet account not found.', 'ollet-wallet-for-woocommerce' ) );
		}

		if ( null !== $request->idempotency_key ) {
			$existing = $this->entries->find_by_idempotency_key( $request->idempotency_key );
			if ( null !== $existing ) {
				return $this->replay( $existing, $request, $account );
			}
		}

		if ( null !== $request->reverses_entry_id && null !== $this->entries->find_reversal_of( $request->reverses_entry_id ) ) {
			throw new LedgerException( 'ollet_already_reversed', esc_html__( 'This entry was already reversed.', 'ollet-wallet-for-woocommerce' ) );
		}

		$this->assert_status( $account, $request );

		$amount = $request->money->minor();
		$funds  = $this->accounts->fund_balances( $account->id, true );
		$hold   = null;

		if ( null !== $request->hold_id ) {
			$hold = $this->holds->find( $request->hold_id, true );
			if ( null === $hold || $hold->account_id !== $account->id || ! $hold->is_active() || $hold->amount_minor !== $amount ) {
				throw new LedgerException( 'ollet_invalid_hold', esc_html__( 'The reserved wallet funds are no longer available.', 'ollet-wallet-for-woocommerce' ) );
			}
		}

		if ( $request->is_credit() ) {
			$allocation = $request->allocation ?? array( (string) $request->fund_type => $amount );
		} else {
			$allocation = $this->allocate_debit( $request, $account, $funds, null !== $hold );
		}

		$txn_id  = bin2hex( random_bytes( 16 ) );
		$now     = $this->clock->now_micro();
		$running = $account->balance_minor;
		$ids     = array();
		$first   = true;

		foreach ( $allocation as $fund_type => $part ) {
			$delta               = $request->is_credit() ? $part : -$part;
			$running             = Math::add( $running, $delta );
			$funds[ $fund_type ] = Math::add( $funds[ $fund_type ] ?? 0, $delta );

			if ( $running < 0 || $funds[ $fund_type ] < 0 ) {
				throw new LedgerException( 'ollet_insufficient_funds', esc_html__( 'Insufficient wallet balance.', 'ollet-wallet-for-woocommerce' ) );
			}

			$ids[] = $this->entries->append(
				array(
					'txn_id'                   => $txn_id,
					'account_id'               => $account->id,
					'user_id'                  => $account->user_id,
					'currency'                 => $account->currency,
					'direction'                => $request->direction,
					'amount_minor'             => $part,
					'fund_type'                => $fund_type,
					'reason'                   => $request->reason,
					'balance_after_minor'      => $running,
					'fund_balance_after_minor' => $funds[ $fund_type ],
					'source_type'              => $request->source_type,
					'source_id'                => $request->source_id,
					'idempotency_key'          => $first ? $request->idempotency_key : null,
					'reverses_entry_id'        => $first ? $request->reverses_entry_id : null,
					'actor_user_id'            => $request->actor_user_id,
					'note'                     => $this->truncate( $request->note, 255 ),
					'internal_note'            => $request->internal_note,
					'created_at'               => $now,
				)
			);

			$this->accounts->write_fund_balance( $account->id, $fund_type, $funds[ $fund_type ] );
			$first = false;
		}

		$held = $account->held_minor - ( $hold ? $hold->amount_minor : 0 );
		if ( $held < 0 || $running < $held ) {
			// Posted balance may never drop below what active holds have reserved.
			throw new LedgerException( 'ollet_insufficient_funds', esc_html__( 'Insufficient wallet balance.', 'ollet-wallet-for-woocommerce' ) );
		}

		$this->accounts->write_totals( $account->id, $running, $held );

		if ( null !== $hold ) {
			$this->holds->mark_captured( $hold->id, $txn_id, $allocation );
		}

		foreach ( $request->meta as $key => $value ) {
			$this->entries->add_meta( $ids[0], (string) $key, (string) $value );
		}

		return new PostingResult( $this->entries->find_by_txn( $txn_id ), false );
	}

	/**
	 * Returns the original entries for a repeated idempotency key, after checking that
	 * the repeated request describes the same movement.
	 *
	 * @param Entry          $existing First entry of the original posting.
	 * @param PostingRequest $request  Repeated request.
	 * @param Account        $account  Locked account.
	 * @throws LedgerException When the key was used for a different movement.
	 */
	private function replay( Entry $existing, PostingRequest $request, Account $account ): PostingResult {
		$result = new PostingResult( $this->entries->find_by_txn( $existing->txn_id ), true );

		if ( $existing->account_id !== $account->id || $existing->direction !== $request->direction || $result->total_minor() !== $request->money->minor() ) {
			throw new LedgerException( 'ollet_idempotency_mismatch', esc_html__( 'This idempotency key was already used for a different wallet transaction.', 'ollet-wallet-for-woocommerce' ) );
		}

		return $result;
	}

	/**
	 * Enforces the account status rules.
	 *
	 * @param Account        $account Locked account.
	 * @param PostingRequest $request Request.
	 * @throws LedgerException When the status forbids the posting.
	 */
	private function assert_status( Account $account, PostingRequest $request ): void {
		if ( Account::STATUS_CLOSED === $account->status && null === $request->reverses_entry_id ) {
			throw new LedgerException( 'ollet_account_closed', esc_html__( 'This wallet is closed.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( Account::STATUS_LOCKED === $account->status && ! $request->bypass_lock ) {
			throw new LedgerException( 'ollet_account_locked', esc_html__( 'This wallet is locked.', 'ollet-wallet-for-woocommerce' ) );
		}
	}

	/**
	 * Decides which fund types a debit consumes.
	 *
	 * @param PostingRequest     $request        Request.
	 * @param Account            $account        Locked account.
	 * @param array<string, int> $funds          Locked fund balances.
	 * @param bool               $capturing_hold Whether the debit captures a hold (its amount is already reserved).
	 * @return array<string, int> Fund type => minor units.
	 * @throws LedgerException When funds are insufficient.
	 */
	private function allocate_debit( PostingRequest $request, Account $account, array $funds, bool $capturing_hold ): array {
		$amount    = $request->money->minor();
		$spendable = $capturing_hold ? $account->balance_minor : $account->available_minor();

		if ( $amount > $spendable ) {
			throw new LedgerException( 'ollet_insufficient_funds', esc_html__( 'Insufficient wallet balance.', 'ollet-wallet-for-woocommerce' ) );
		}

		if ( null !== $request->allocation ) {
			$allocation = $request->allocation;
		} elseif ( null !== $request->fund_type ) {
			$allocation = array( $request->fund_type => $amount );
		} else {
			$allocation = array();
			$remaining  = $amount;
			foreach ( $this->spend_order( $account, array_keys( $funds ) ) as $fund_type ) {
				if ( $remaining <= 0 ) {
					break;
				}
				$take = min( $remaining, max( 0, $funds[ $fund_type ] ?? 0 ) );
				if ( $take > 0 ) {
					$allocation[ $fund_type ] = $take;
					$remaining               -= $take;
				}
			}
			if ( $remaining > 0 ) {
				// Fund balances do not add up to the account balance: refuse and let reconciliation report it.
				$this->logger->error( 'Fund balances are lower than the account balance.', array( 'account_id' => $account->id ) );
				throw new LedgerException( 'ollet_insufficient_funds', esc_html__( 'Insufficient wallet balance.', 'ollet-wallet-for-woocommerce' ) );
			}
		}

		foreach ( $allocation as $fund_type => $part ) {
			if ( $part > ( $funds[ $fund_type ] ?? 0 ) ) {
				throw new LedgerException( 'ollet_insufficient_funds', esc_html__( 'Insufficient wallet balance.', 'ollet-wallet-for-woocommerce' ) );
			}
		}

		return $allocation;
	}

	/**
	 * Fund types in the order they are spent.
	 *
	 * @param Account  $account Account.
	 * @param string[] $present Fund types that currently hold a balance row.
	 * @return string[]
	 */
	private function spend_order( Account $account, array $present ): array {
		$configured = $this->settings->get( 'spend_order' );

		/**
		 * Filters the order in which fund types are consumed by a debit.
		 *
		 * @since 1.0.0
		 * @param string[] $fund_types Fund type slugs, first is spent first.
		 * @param Account  $account    The account being debited.
		 */
		$order = apply_filters( 'ollet_spend_order', is_array( $configured ) ? $configured : array(), $account );

		$known = array_merge( $this->fund_types->slugs(), $present );
		$order = array_values( array_intersect( array_map( 'strval', is_array( $order ) ? $order : array() ), $known ) );

		// Every fund type must be reachable, whatever the setting or filter returned.
		return array_values( array_unique( array_merge( $order, $known ) ) );
	}

	/**
	 * Fires the post-commit hooks.
	 *
	 * @param PostingResult  $result  Result.
	 * @param PostingRequest $request Request.
	 */
	private function announce( PostingResult $result, PostingRequest $request ): void {
		foreach ( $result->entries() as $entry ) {
			/**
			 * Fires after a ledger entry was posted and committed.
			 *
			 * @since 1.0.0
			 * @param Entry $entry The new entry.
			 */
			do_action( 'ollet_ledger_entry_posted', $entry );
		}

		/**
		 * Fires once per committed posting (which may consist of several entries).
		 *
		 * @since 1.0.0
		 * @param PostingResult  $result  The entries written.
		 * @param PostingRequest $request The original request.
		 */
		do_action( 'ollet_ledger_transaction_posted', $result, $request );
	}

	/**
	 * Truncates a string to a maximum number of characters.
	 *
	 * @param string|null $value  Value.
	 * @param int         $length Maximum length.
	 */
	private function truncate( ?string $value, int $length ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}
}
