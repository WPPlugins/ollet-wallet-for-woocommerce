<?php
/**
 * WP-CLI commands.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Cli;

use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Ledger\Entry;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\LedgerService;
use OlletWalletForWooCommerce\Ledger\PostingRequest;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Ledger\Reconciler;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Money\Parser;

defined( 'ABSPATH' ) || exit;

/**
 * Inspect, adjust and reconcile Ollet wallets.
 *
 * @since 1.0.0
 */
final class Commands {

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $accounts;

	/**
	 * Ledger service.
	 *
	 * @var LedgerService
	 */
	private LedgerService $ledger;

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Reconciler.
	 *
	 * @var Reconciler
	 */
	private Reconciler $reconciler;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Fund types.
	 *
	 * @var FundTypes
	 */
	private FundTypes $fund_types;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param AccountService   $accounts   Account service.
	 * @param LedgerService    $ledger     Ledger service.
	 * @param EntryRepository  $entries    Entry repository.
	 * @param Reconciler       $reconciler Reconciler.
	 * @param CurrencyRegistry $currencies Currency registry.
	 * @param FundTypes        $fund_types Fund types.
	 */
	public function __construct( AccountService $accounts, LedgerService $ledger, EntryRepository $entries, Reconciler $reconciler, CurrencyRegistry $currencies, FundTypes $fund_types ) {
		$this->accounts   = $accounts;
		$this->ledger     = $ledger;
		$this->entries    = $entries;
		$this->reconciler = $reconciler;
		$this->currencies = $currencies;
		$this->fund_types = $fund_types;
	}

	/**
	 * Shows the wallet balance of a customer.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User id, login or email.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ollet balance 12
	 *
	 * @since 1.0.0
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function balance( array $args, array $assoc_args ): void {
		$user    = $this->user( $args[0] );
		$summary = $this->accounts->summary( (int) $user->ID );
		$code    = $summary['currency']->code();

		$rows = array(
			array(
				'item'     => 'balance',
				'amount'   => $summary['balance']->to_decimal(),
				'currency' => $code,
			),
			array(
				'item'     => 'held',
				'amount'   => $summary['held']->to_decimal(),
				'currency' => $code,
			),
			array(
				'item'     => 'available',
				'amount'   => $summary['available']->to_decimal(),
				'currency' => $code,
			),
		);
		foreach ( $summary['funds'] as $slug => $money ) {
			$rows[] = array(
				'item'     => 'fund:' . $slug,
				'amount'   => $money->to_decimal(),
				'currency' => $code,
			);
		}
		$rows[] = array(
			'item'     => 'status',
			'amount'   => $summary['account'] ? $summary['account']->status : 'none',
			'currency' => '',
		);

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'item', 'amount', 'currency' ) );
	}

	/**
	 * Lists the ledger entries of a customer, newest first.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User id, login or email.
	 *
	 * [--limit=<number>]
	 * : Number of entries (1-200).
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--before=<entry-id>]
	 * : Only entries with a smaller id (keyset pagination cursor).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ollet ledger 12 --limit=50
	 *
	 * @since 1.0.0
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function ledger( array $args, array $assoc_args ): void {
		$user    = $this->user( $args[0] );
		$account = $this->accounts->get( (int) $user->ID );
		if ( null === $account ) {
			\WP_CLI::log( 'This customer has no wallet yet.' );
			return;
		}

		$scale  = $this->currencies->get( $account->currency )->scale();
		$before = isset( $assoc_args['before'] ) ? (int) $assoc_args['before'] : null;
		$rows   = array();
		foreach ( $this->entries->for_account( $account->id, (int) ( $assoc_args['limit'] ?? 20 ), $before ) as $entry ) {
			$rows[] = array(
				'id'         => $entry->id,
				'created_at' => $entry->created_at,
				'direction'  => $entry->direction,
				'amount'     => Parser::format( $entry->amount_minor, $scale ),
				'fund_type'  => $entry->fund_type,
				'reason'     => $entry->reason,
				'balance'    => Parser::format( $entry->balance_after_minor, $scale ),
				'source'     => $entry->source_type . ( null !== $entry->source_id ? ':' . $entry->source_id : '' ),
				'note'       => (string) $entry->note,
			);
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'id', 'created_at', 'direction', 'amount', 'fund_type', 'reason', 'balance', 'source', 'note' ) );
	}

	/**
	 * Credits or debits a wallet. Always recorded with a reason; never sets a balance directly.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User id, login or email.
	 *
	 * <direction>
	 * : credit or debit.
	 *
	 * <amount>
	 * : Decimal amount in the store currency, e.g. 25.00.
	 *
	 * --reason=<text>
	 * : Why the adjustment is made (stored as the internal note).
	 *
	 * [--fund-type=<slug>]
	 * : Fund type to credit or debit.
	 * ---
	 * default: store_credit
	 * ---
	 *
	 * [--note=<text>]
	 * : Note shown to the customer.
	 *
	 * [--idempotency-key=<key>]
	 * : Makes the command safe to repeat: the same key is only ever applied once.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ollet adjust 12 credit 10.00 --reason="Goodwill for late delivery"
	 *
	 * @since 1.0.0
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function adjust( array $args, array $assoc_args ): void {
		$user      = $this->user( $args[0] );
		$direction = strtolower( $args[1] );
		$reason    = trim( (string) ( $assoc_args['reason'] ?? '' ) );
		$fund_type = (string) ( $assoc_args['fund-type'] ?? FundTypes::STORE_CREDIT );

		if ( ! in_array( $direction, array( Entry::CREDIT, Entry::DEBIT ), true ) ) {
			\WP_CLI::error( 'Direction must be "credit" or "debit".' );
		}
		if ( strlen( $reason ) < 3 ) {
			\WP_CLI::error( 'Please give a meaningful --reason.' );
		}
		if ( ! $this->fund_types->exists( $fund_type ) ) {
			\WP_CLI::error( 'Unknown fund type. Available: ' . implode( ', ', $this->fund_types->slugs() ) );
		}

		try {
			$money = Money::parse( $args[2], $this->currencies->base() );
		} catch ( MoneyException $e ) {
			\WP_CLI::error( 'Invalid amount: ' . $e->getMessage() );
			return;
		}

		if ( Entry::CREDIT === $direction ) {
			$request = PostingRequest::credit( (int) $user->ID, $money, $fund_type, Reasons::ADMIN_ADJUSTMENT );
		} else {
			$request = PostingRequest::debit( (int) $user->ID, $money, Reasons::ADMIN_ADJUSTMENT )->fund_type( $fund_type );
		}

		$request->from_source( 'cli' )->internal_note( $reason )->note( $assoc_args['note'] ?? null )->bypass_lock();
		$actor = get_current_user_id();
		if ( $actor > 0 ) {
			$request->actor( $actor );
		}
		if ( isset( $assoc_args['idempotency-key'] ) && '' !== $assoc_args['idempotency-key'] ) {
			$request->idempotency_key( 'cli:' . $assoc_args['idempotency-key'] );
		}

		$result = $this->ledger->post( $request );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() . ' [' . $result->get_error_code() . ']' );
			return;
		}

		$balance = Parser::format( $result->balance_after_minor(), $money->currency()->scale() );
		if ( $result->is_duplicate() ) {
			\WP_CLI::warning( sprintf( 'Already applied (entry %d). Nothing changed. Balance: %s %s', $result->first()->id, $balance, $money->currency()->code() ) );
			return;
		}
		\WP_CLI::success( sprintf( 'Posted entry %d. New balance: %s %s', $result->first()->id, $balance, $money->currency()->code() ) );
	}

	/**
	 * Verifies that stored balances match the ledger.
	 *
	 * Exits with code 1 when a mismatch is found, so it can be used in monitoring.
	 *
	 * ## OPTIONS
	 *
	 * [--user=<user>]
	 * : Only check one customer (id, login or email).
	 *
	 * [--fix-cache]
	 * : Rebuild the derived balance tables from the ledger. Ledger entries are never changed.
	 *
	 * [--format=<format>]
	 * : Output format for the list of issues.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp ollet reconcile
	 *     wp ollet reconcile --user=12 --fix-cache
	 *
	 * @since 1.0.0
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Named arguments.
	 */
	public function reconcile( array $args, array $assoc_args ): void {
		$user_id = isset( $assoc_args['user'] ) ? (int) $this->user( $assoc_args['user'] )->ID : null;
		$report  = $this->reconciler->run( $user_id );

		if ( ! $report->is_clean() && isset( $assoc_args['fix-cache'] ) ) {
			\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $report->issues(), array( 'check', 'account_id', 'message', 'expected', 'actual' ) );
			$fixed = $this->reconciler->rebuild( $user_id );
			\WP_CLI::log( sprintf( 'Rebuilt derived balances for %d account(s). Checking again…', $fixed ) );
			$report = $this->reconciler->run( $user_id );
		}

		if ( $report->is_clean() ) {
			\WP_CLI::success( sprintf( 'Ledger reconciles. %d entries checked.', $report->entries_checked ) );
			return;
		}

		\WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $report->issues(), array( 'check', 'account_id', 'message', 'expected', 'actual' ) );
		\WP_CLI::error( sprintf( '%d issue(s) found.', count( $report->issues() ) ) );
	}

	/**
	 * Resolves a user from an id, login or email, or stops with an error.
	 *
	 * @param string $identifier Id, login or email.
	 */
	private function user( string $identifier ): \WP_User {
		$user = false;
		if ( ctype_digit( $identifier ) ) {
			$user = get_user_by( 'id', (int) $identifier );
		}
		if ( ! $user && is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		}
		if ( ! $user ) {
			$user = get_user_by( 'login', $identifier );
		}
		if ( ! $user instanceof \WP_User ) {
			\WP_CLI::error( 'User not found: ' . $identifier );
		}
		return $user;
	}
}
