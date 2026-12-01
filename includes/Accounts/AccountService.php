<?php
/**
 * Account service.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Accounts;

use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Money\Currency;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Support\AuditLog;
use OlletWalletForWooCommerce\Support\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Lazy account creation, balance summaries and status changes.
 *
 * @since 1.0.0
 */
class AccountService {

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $accounts;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Fund type registry.
	 *
	 * @var FundTypes
	 */
	private FundTypes $fund_types;

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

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
	 * @param AccountRepository $accounts   Account repository.
	 * @param CurrencyRegistry  $currencies Currency registry.
	 * @param FundTypes         $fund_types Fund type registry.
	 * @param Database          $db         Database helper.
	 * @param AuditLog          $audit      Audit log.
	 */
	public function __construct( AccountRepository $accounts, CurrencyRegistry $currencies, FundTypes $fund_types, Database $db, AuditLog $audit ) {
		$this->accounts   = $accounts;
		$this->currencies = $currencies;
		$this->fund_types = $fund_types;
		$this->db         = $db;
		$this->audit      = $audit;
	}

	/**
	 * Returns the account of a user, or null when none exists yet.
	 *
	 * @since 1.0.0
	 * @param int           $user_id  User id.
	 * @param Currency|null $currency Currency; defaults to the store base currency.
	 */
	public function get( int $user_id, ?Currency $currency = null ): ?Account {
		$currency = $currency ?? $this->currencies->base();
		return $this->accounts->find_by_user( $user_id, $currency->code() );
	}

	/**
	 * Returns the account of a user, creating it on first need.
	 *
	 * @since 1.0.0
	 * @param int           $user_id  User id (must be greater than zero; guests have no wallet).
	 * @param Currency|null $currency Currency; defaults to the store base currency.
	 * @throws \InvalidArgumentException When the user id is not positive.
	 * @throws \RuntimeException         When the account row cannot be created.
	 */
	public function get_or_create( int $user_id, ?Currency $currency = null ): Account {
		if ( $user_id <= 0 ) {
			throw new \InvalidArgumentException( 'A wallet account requires a user id.' );
		}
		$currency = $currency ?? $this->currencies->base();

		$account = $this->accounts->find_by_user( $user_id, $currency->code() );
		if ( null !== $account ) {
			return $account;
		}

		$created = $this->accounts->create_if_missing( $user_id, $currency->code() );
		$account = $this->accounts->find_by_user( $user_id, $currency->code() );
		if ( null === $account ) {
			throw new \RuntimeException( 'The wallet account could not be created.' );
		}

		if ( $created ) {
			$this->db->after_commit(
				static function () use ( $account ) {
					/**
					 * Fires after a wallet account was created.
					 *
					 * @since 1.0.0
					 * @param Account $account The new account.
					 */
					do_action( 'ollet_account_created', $account );
				}
			);
		}

		return $account;
	}

	/**
	 * Balance summary of a user. Does not create an account.
	 *
	 * @since 1.0.0
	 * @param int           $user_id  User id.
	 * @param Currency|null $currency Currency; defaults to the store base currency.
	 * @return array{account:?Account,currency:Currency,balance:Money,held:Money,available:Money,funds:array<string, Money>}
	 */
	public function summary( int $user_id, ?Currency $currency = null ): array {
		$currency = $currency ?? $this->currencies->base();
		$account  = $this->accounts->find_by_user( $user_id, $currency->code() );
		$stored   = $account ? $this->accounts->fund_balances( $account->id ) : array();

		$funds = array();
		foreach ( array_unique( array_merge( $this->fund_types->slugs(), array_keys( $stored ) ) ) as $slug ) {
			$funds[ $slug ] = Money::of_minor( $stored[ $slug ] ?? 0, $currency );
		}

		return array(
			'account'   => $account,
			'currency'  => $currency,
			'balance'   => Money::of_minor( $account ? $account->balance_minor : 0, $currency ),
			'held'      => Money::of_minor( $account ? $account->held_minor : 0, $currency ),
			'available' => Money::of_minor( $account ? $account->available_minor() : 0, $currency ),
			'funds'     => $funds,
		);
	}

	/**
	 * Changes the status of an account (lock, unlock, close) and records it in the audit log.
	 *
	 * @since 1.0.0
	 * @param int    $account_id Account id.
	 * @param string $status     New status.
	 * @param string $reason     Why the status changes (audit log).
	 * @return Account|\WP_Error
	 */
	public function set_status( int $account_id, string $status, string $reason = '' ) {
		if ( ! in_array( $status, Account::statuses(), true ) ) {
			return new \WP_Error( 'ollet_invalid_status', __( 'Invalid wallet status.', 'ollet-wallet-for-woocommerce' ) );
		}

		$previous = null;
		$account  = $this->db->transaction(
			function () use ( $account_id, $status, &$previous ) {
				$locked = $this->accounts->lock( $account_id );
				if ( null === $locked ) {
					return null;
				}
				$previous = $locked->status;
				if ( $previous !== $status ) {
					$this->accounts->write_status( $account_id, $status );
				}
				return $this->accounts->find( $account_id );
			}
		);

		if ( null === $account ) {
			return new \WP_Error( 'ollet_account_missing', __( 'Wallet account not found.', 'ollet-wallet-for-woocommerce' ) );
		}

		if ( $previous !== $status ) {
			$this->audit->record(
				'account_status_changed',
				'account',
				$account_id,
				array(
					'from'   => $previous,
					'to'     => $status,
					'reason' => $reason,
				)
			);

			/**
			 * Fires after the status of a wallet account changed.
			 *
			 * @since 1.0.0
			 * @param Account $account  The account in its new state.
			 * @param string  $previous The previous status.
			 */
			do_action( 'ollet_account_status_changed', $account, (string) $previous );
		}

		return $account;
	}
}
