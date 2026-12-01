<?php
/**
 * Hold service.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Holds;

use OlletWalletForWooCommerce\Accounts\Account;
use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Install\Installer;
use OlletWalletForWooCommerce\Ledger\LedgerException;
use OlletWalletForWooCommerce\Ledger\LedgerService;
use OlletWalletForWooCommerce\Ledger\PostingRequest;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Support\Clock;
use OlletWalletForWooCommerce\Support\Database;
use OlletWalletForWooCommerce\Support\DatabaseException;
use OlletWalletForWooCommerce\Support\Logger;
use OlletWalletForWooCommerce\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reserves wallet funds for pending orders: reserve → capture | release | expire.
 *
 * A hold is not a ledger entry. It lowers the *available* balance (balance − held)
 * until it is captured (becomes a debit) or released. Lock order is always the
 * account row first, then the hold row.
 *
 * @since 1.0.0
 */
class HoldService {

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Hold repository.
	 *
	 * @var HoldRepository
	 */
	private HoldRepository $holds;

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $accounts;

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $account_service;

	/**
	 * Ledger service.
	 *
	 * @var LedgerService
	 */
	private LedgerService $ledger;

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
	 * @param HoldRepository    $holds           Hold repository.
	 * @param AccountRepository $accounts        Account repository.
	 * @param AccountService    $account_service Account service.
	 * @param LedgerService     $ledger          Ledger service.
	 * @param CurrencyRegistry  $currencies      Currency registry.
	 * @param Settings          $settings        Settings.
	 * @param Clock             $clock           Clock.
	 * @param Logger            $logger          Logger.
	 */
	public function __construct( Database $db, HoldRepository $holds, AccountRepository $accounts, AccountService $account_service, LedgerService $ledger, CurrencyRegistry $currencies, Settings $settings, Clock $clock, Logger $logger ) {
		$this->db              = $db;
		$this->holds           = $holds;
		$this->accounts        = $accounts;
		$this->account_service = $account_service;
		$this->ledger          = $ledger;
		$this->currencies      = $currencies;
		$this->settings        = $settings;
		$this->clock           = $clock;
		$this->logger          = $logger;
	}

	/**
	 * Reserves funds for an order. Idempotent per order.
	 *
	 * Calling it again for the same order returns the existing hold, resizes it when the
	 * amount changed, or re-activates it when it had been released or expired.
	 *
	 * @since 1.0.0
	 * @param int         $user_id  Wallet owner.
	 * @param Money       $amount   Amount to reserve, greater than zero.
	 * @param int         $order_id Order id.
	 * @param string|null $key      Idempotency key; defaults to "hold:{order_id}".
	 * @return Hold|\WP_Error
	 */
	public function reserve( int $user_id, Money $amount, int $order_id, ?string $key = null ) {
		if ( ! Installer::is_money_safe() ) {
			return new \WP_Error( 'ollet_unavailable', __( 'Wallet transactions are currently unavailable.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( $user_id <= 0 || $amount->minor() <= 0 ) {
			return new \WP_Error( 'ollet_invalid_amount', __( 'The amount must be greater than zero.', 'ollet-wallet-for-woocommerce' ) );
		}
		if ( ! $amount->currency()->equals( $this->currencies->get( $amount->currency()->code() ) ) ) {
			return new \WP_Error( 'ollet_currency_scale', __( 'The amount does not match the wallet currency precision.', 'ollet-wallet-for-woocommerce' ) );
		}

		$key = $key ?? 'hold:' . $order_id;
		if ( '' === $key || strlen( $key ) > 191 ) {
			return new \WP_Error( 'ollet_invalid_idempotency_key', __( 'Invalid idempotency key.', 'ollet-wallet-for-woocommerce' ) );
		}

		$ttl        = max( 1, (int) $this->settings->get( 'hold_ttl_minutes' ) );
		$expires_at = $this->clock->now( $ttl * MINUTE_IN_SECONDS );

		try {
			$account = $this->account_service->get_or_create( $user_id, $amount->currency() );
			$created = false;

			$hold = $this->db->transaction(
				function () use ( $account, $amount, $order_id, $key, $expires_at, &$created ) {
					$created = false;
					$locked  = $this->accounts->lock( $account->id );
					if ( null === $locked ) {
						throw new LedgerException( 'ollet_account_missing', esc_html__( 'Wallet account not found.', 'ollet-wallet-for-woocommerce' ) );
					}
					if ( Account::STATUS_ACTIVE !== $locked->status ) {
						throw new LedgerException( 'ollet_account_locked', esc_html__( 'This wallet is locked.', 'ollet-wallet-for-woocommerce' ) );
					}

					$existing = $this->holds->find_by_key( $key, true );
					if ( null !== $existing && $existing->account_id !== $locked->id ) {
						throw new LedgerException( 'ollet_idempotency_mismatch', esc_html__( 'This idempotency key was already used for a different wallet transaction.', 'ollet-wallet-for-woocommerce' ) );
					}
					if ( null !== $existing && Hold::STATUS_CAPTURED === $existing->status ) {
						throw new LedgerException( 'ollet_hold_captured', esc_html__( 'The wallet payment for this order was already taken.', 'ollet-wallet-for-woocommerce' ) );
					}
					if ( null !== $existing && $existing->is_active() && $existing->amount_minor === $amount->minor() ) {
						return $existing;
					}

					// Funds this hold already reserves are available to itself.
					$own_held  = ( null !== $existing && $existing->is_active() ) ? $existing->amount_minor : 0;
					$available = $locked->available_minor() + $own_held;
					if ( $amount->minor() > $available ) {
						throw new LedgerException( 'ollet_insufficient_funds', esc_html__( 'Insufficient wallet balance.', 'ollet-wallet-for-woocommerce' ) );
					}

					if ( null === $existing ) {
						$hold_id = $this->holds->insert( $locked->id, $locked->user_id, $order_id, $locked->currency, $amount->minor(), $key, $expires_at );
					} else {
						$hold_id = $existing->id;
						$this->holds->activate( $hold_id, $amount->minor(), $expires_at );
					}

					$this->accounts->write_totals( $locked->id, $locked->balance_minor, $locked->held_minor - $own_held + $amount->minor() );
					$created = true;

					return $this->holds->find( $hold_id );
				}
			);
		} catch ( LedgerException $e ) {
			return $e->to_wp_error();
		} catch ( DatabaseException $e ) {
			return $this->database_error( $e, 'reserve' );
		}

		if ( $created ) {
			$this->db->after_commit(
				static function () use ( $hold ) {
					/**
					 * Fires after wallet funds were reserved (or a reservation was resized or re-activated).
					 *
					 * @since 1.0.0
					 * @param Hold $hold The active hold.
					 */
					do_action( 'ollet_hold_created', $hold );
				}
			);
		}

		return $hold;
	}

	/**
	 * Captures a hold: converts the reservation into a debit, atomically. Idempotent.
	 *
	 * @since 1.0.0
	 * @param int                                                                         $hold_id Hold id.
	 * @param array{reason?:string,actor?:int|null,note?:string|null,source_type?:string} $args    Optional details.
	 * @return \OlletWalletForWooCommerce\Ledger\PostingResult|\WP_Error
	 */
	public function capture( int $hold_id, array $args = array() ) {
		$hold = $this->holds->find( $hold_id );
		if ( null === $hold ) {
			return new \WP_Error( 'ollet_hold_missing', __( 'The reserved wallet funds were not found.', 'ollet-wallet-for-woocommerce' ) );
		}

		$request = PostingRequest::debit(
			$hold->user_id,
			Money::of_minor( $hold->amount_minor, $this->currencies->get( $hold->currency ) ),
			(string) ( $args['reason'] ?? Reasons::ORDER_PAYMENT )
		)
			->capturing_hold( $hold->id )
			->idempotency_key( 'hold_capture:' . $hold->id )
			->from_source( (string) ( $args['source_type'] ?? 'order' ), $hold->order_id > 0 ? $hold->order_id : null )
			->actor( $args['actor'] ?? null )
			->note( $args['note'] ?? null );

		$result = $this->ledger->post( $request );

		if ( ! is_wp_error( $result ) && ! $result->is_duplicate() ) {
			$captured = $this->holds->find( $hold_id );

			/**
			 * Fires after a hold was captured into a debit.
			 *
			 * @since 1.0.0
			 * @param Hold                                            $hold   The captured hold.
			 * @param \OlletWalletForWooCommerce\Ledger\PostingResult $result The debit entries.
			 */
			do_action( 'ollet_hold_captured', $captured, $result );
		}

		return $result;
	}

	/**
	 * Releases an active hold, making the funds available again. A no-op for other statuses.
	 *
	 * @since 1.0.0
	 * @param int    $hold_id Hold id.
	 * @param string $status  Final status: Hold::STATUS_RELEASED or Hold::STATUS_EXPIRED.
	 * @return Hold|\WP_Error The hold in its final state.
	 */
	public function release( int $hold_id, string $status = Hold::STATUS_RELEASED ) {
		if ( ! in_array( $status, array( Hold::STATUS_RELEASED, Hold::STATUS_EXPIRED ), true ) ) {
			return new \WP_Error( 'ollet_invalid_status', __( 'Invalid hold status.', 'ollet-wallet-for-woocommerce' ) );
		}

		$hold = $this->holds->find( $hold_id );
		if ( null === $hold ) {
			return new \WP_Error( 'ollet_hold_missing', __( 'The reserved wallet funds were not found.', 'ollet-wallet-for-woocommerce' ) );
		}

		$released = false;
		try {
			$hold = $this->db->transaction(
				function () use ( $hold, $status, &$released ) {
					$released = false;
					$account  = $this->accounts->lock( $hold->account_id );
					$current  = $this->holds->find( $hold->id, true );
					if ( null === $account || null === $current ) {
						throw new LedgerException( 'ollet_hold_missing', esc_html__( 'The reserved wallet funds were not found.', 'ollet-wallet-for-woocommerce' ) );
					}
					if ( ! $current->is_active() ) {
						return $current;
					}

					$held = $account->held_minor - $current->amount_minor;
					if ( $held < 0 ) {
						throw new LedgerException( 'ollet_integrity', esc_html__( 'The wallet could not be updated. Please try again.', 'ollet-wallet-for-woocommerce' ) );
					}

					$this->holds->set_status( $current->id, $status );
					$this->accounts->write_totals( $account->id, $account->balance_minor, $held );
					$released = true;

					return $this->holds->find( $current->id );
				}
			);
		} catch ( LedgerException $e ) {
			return $e->to_wp_error();
		} catch ( DatabaseException $e ) {
			return $this->database_error( $e, 'release' );
		}

		if ( $released ) {
			$this->db->after_commit(
				static function () use ( $hold ) {
					/**
					 * Fires after a hold was released or expired.
					 *
					 * @since 1.0.0
					 * @param Hold $hold The hold in its final state.
					 */
					do_action( 'ollet_hold_released', $hold );
				}
			);
		}

		return $hold;
	}

	/**
	 * Logs a database failure and returns a generic error.
	 *
	 * @param DatabaseException $e         Exception.
	 * @param string            $operation Operation name for the log.
	 */
	private function database_error( DatabaseException $e, string $operation ): \WP_Error {
		$this->logger->error(
			'Hold ' . $operation . ' failed: ' . $e->getMessage(),
			array( 'errno' => $e->getCode() )
		);
		return new \WP_Error( 'ollet_db_error', __( 'The wallet could not be updated. Please try again.', 'ollet-wallet-for-woocommerce' ) );
	}
}
