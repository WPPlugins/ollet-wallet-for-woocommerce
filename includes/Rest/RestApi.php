<?php
/**
 * REST API.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Rest;

use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Holds\Hold;
use OlletWalletForWooCommerce\Holds\HoldRepository;
use OlletWalletForWooCommerce\Install\Capabilities;
use OlletWalletForWooCommerce\Ledger\Entry;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\LedgerService;
use OlletWalletForWooCommerce\Ledger\PostingRequest;
use OlletWalletForWooCommerce\Ledger\PostingResult;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Ledger\Reconciler;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\MoneyException;
use OlletWalletForWooCommerce\Money\Parser;
use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Routes of the `ollet/v1` namespace.
 *
 * Amounts are accepted as decimal strings only (never floats) and returned as a decimal
 * string, integer minor units and currency code. Authentication uses the standard
 * WordPress methods (cookie + nonce, Application Passwords); nothing is accepted in the URL.
 *
 * @since 1.0.0
 */
final class RestApi implements Hookable {

	const NAMESPACE = 'ollet/v1';

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $accounts;

	/**
	 * Account repository.
	 *
	 * @var AccountRepository
	 */
	private AccountRepository $account_repo;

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
	 * Ledger service.
	 *
	 * @var LedgerService
	 */
	private LedgerService $ledger;

	/**
	 * Reconciler.
	 *
	 * @var Reconciler
	 */
	private Reconciler $reconciler;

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
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param AccountService    $accounts     Account service.
	 * @param AccountRepository $account_repo Account repository.
	 * @param EntryRepository   $entries      Entry repository.
	 * @param HoldRepository    $holds        Hold repository.
	 * @param LedgerService     $ledger       Ledger service.
	 * @param Reconciler        $reconciler   Reconciler.
	 * @param FundTypes         $fund_types   Fund types.
	 * @param Reasons           $reasons      Reasons.
	 * @param CurrencyRegistry  $currencies   Currency registry.
	 */
	public function __construct( AccountService $accounts, AccountRepository $account_repo, EntryRepository $entries, HoldRepository $holds, LedgerService $ledger, Reconciler $reconciler, FundTypes $fund_types, Reasons $reasons, CurrencyRegistry $currencies ) {
		$this->accounts     = $accounts;
		$this->account_repo = $account_repo;
		$this->entries      = $entries;
		$this->holds        = $holds;
		$this->ledger       = $ledger;
		$this->reconciler   = $reconciler;
		$this->fund_types   = $fund_types;
		$this->reasons      = $reasons;
		$this->currencies   = $currencies;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @since 1.0.0
	 */
	public function routes(): void {
		$customer = array( $this, 'is_customer' );
		$viewer   = array( $this, 'can_view' );
		$manager  = array( $this, 'can_manage' );
		$user_id  = array(
			'type'              => 'integer',
			'minimum'           => 1,
			'required'          => true,
			'sanitize_callback' => 'absint',
		);
		$paging   = array(
			'before'    => array(
				'description'       => __( 'Return entries older than this entry id (cursor).', 'ollet-wallet-for-woocommerce' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
			'per_page'  => array(
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
				'sanitize_callback' => 'absint',
			),
			'direction' => array(
				'type' => 'string',
				'enum' => array( Entry::CREDIT, Entry::DEBIT ),
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/me/wallet',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_wallet' ),
				'permission_callback' => $customer,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/me/transactions',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_transactions' ),
				'permission_callback' => $customer,
				'args'                => $paging,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/me/holds',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_holds' ),
				'permission_callback' => $customer,
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/wallets',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_wallets' ),
				'permission_callback' => $viewer,
				'args'                => array(
					'page'     => array(
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
					'per_page' => $paging['per_page'],
					'search'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'status'   => array(
						'type' => 'string',
						'enum' => array( 'active', 'locked', 'closed' ),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/wallets/(?P<user_id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_wallet' ),
				'permission_callback' => $viewer,
				'args'                => array( 'user_id' => $user_id ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/wallets/(?P<user_id>\d+)/transactions',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_wallet_transactions' ),
				'permission_callback' => $viewer,
				'args'                => array_merge( array( 'user_id' => $user_id ), $paging ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/wallets/(?P<user_id>\d+)/adjustments',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_adjustment' ),
				'permission_callback' => $manager,
				'args'                => array(
					'user_id'   => $user_id,
					'direction' => array(
						'type'     => 'string',
						'enum'     => array( Entry::CREDIT, Entry::DEBIT ),
						'required' => true,
					),
					'amount'    => array(
						'description' => __( 'Decimal string in the store currency, e.g. "12.50".', 'ollet-wallet-for-woocommerce' ),
						'type'        => 'string',
						'pattern'     => '^\d+(\.\d+)?$',
						'required'    => true,
					),
					'fund_type' => array(
						'type'    => 'string',
						'enum'    => $this->fund_types->slugs(),
						'default' => FundTypes::STORE_CREDIT,
					),
					'reason'    => array(
						'description'       => __( 'Internal reason, kept with the entry.', 'ollet-wallet-for-woocommerce' ),
						'type'              => 'string',
						'minLength'         => 5,
						'maxLength'         => 500,
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'note'      => array(
						'description'       => __( 'Note visible to the customer.', 'ollet-wallet-for-woocommerce' ),
						'type'              => 'string',
						'maxLength'         => 255,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'notify'    => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/entries/(?P<id>\d+)/reversal',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_reversal' ),
				'permission_callback' => $manager,
				'args'                => array(
					'id'     => $user_id,
					'reason' => array(
						'type'              => 'string',
						'minLength'         => 5,
						'maxLength'         => 500,
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/reconciliation',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_reconciliation' ),
				'permission_callback' => $manager,
				'args'                => array(
					'user_id' => array(
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		/**
		 * Fires after the core Ollet routes are registered, so add-ons can add their own.
		 *
		 * @since 1.0.0
		 * @param string $namespace REST namespace.
		 */
		do_action( 'ollet_rest_routes', self::NAMESPACE );
	}

	/**
	 * Permission: logged-in user.
	 *
	 * @since 1.0.0
	 */
	public function is_customer() {
		return is_user_logged_in() ? true : new \WP_Error( 'rest_forbidden', __( 'You must be logged in.', 'ollet-wallet-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Permission: may view all wallets.
	 *
	 * @since 1.0.0
	 */
	public function can_view() {
		return current_user_can( Capabilities::VIEW_WALLETS ) ? true : new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to view wallets.', 'ollet-wallet-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Permission: may change wallets.
	 *
	 * @since 1.0.0
	 */
	public function can_manage() {
		return current_user_can( Capabilities::MANAGE_WALLETS ) ? true : new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to manage wallets.', 'ollet-wallet-for-woocommerce' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * GET /me/wallet.
	 *
	 * @since 1.0.0
	 */
	public function get_my_wallet(): \WP_REST_Response {
		return rest_ensure_response( $this->wallet_data( get_current_user_id() ) );
	}

	/**
	 * GET /me/transactions.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_my_transactions( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->transactions_response( get_current_user_id(), $request, false );
	}

	/**
	 * GET /me/holds.
	 *
	 * @since 1.0.0
	 */
	public function get_my_holds(): \WP_REST_Response {
		$account = $this->accounts->get( get_current_user_id() );
		$holds   = $account ? $this->holds->active_for_account( $account->id ) : array();
		return rest_ensure_response( array_map( array( $this, 'hold_data' ), $holds ) );
	}

	/**
	 * GET /wallets.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_wallets( \WP_REST_Request $request ): \WP_REST_Response {
		$per_page = (int) $request['per_page'];
		$result   = $this->account_repo->paginate(
			array(
				'search' => (string) $request['search'],
				'status' => (string) $request['status'],
			),
			$per_page,
			(int) $request['page']
		);

		$items = array();
		foreach ( $result['items'] as $row ) {
			$scale   = $this->currencies->get( (string) $row['currency'] )->scale();
			$items[] = array(
				'user_id'    => (int) $row['user_id'],
				'email'      => null === $row['user_email'] ? null : (string) $row['user_email'],
				'name'       => null === $row['display_name'] ? null : (string) $row['display_name'],
				'status'     => (string) $row['status'],
				'currency'   => (string) $row['currency'],
				'balance'    => $this->amount( (int) $row['balance_minor'], (string) $row['currency'], $scale ),
				'held'       => $this->amount( (int) $row['held_minor'], (string) $row['currency'], $scale ),
				'updated_at' => self::iso( (string) $row['updated_at'] ),
			);
		}

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $result['total'] / max( 1, $per_page ) ) );
		return $response;
	}

	/**
	 * GET /wallets/{user_id}.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_wallet( \WP_REST_Request $request ) {
		$user_id = (int) $request['user_id'];
		if ( ! get_user_by( 'id', $user_id ) && null === $this->accounts->get( $user_id ) ) {
			return new \WP_Error( 'ollet_not_found', __( 'Customer not found.', 'ollet-wallet-for-woocommerce' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $this->wallet_data( $user_id ) );
	}

	/**
	 * GET /wallets/{user_id}/transactions.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_wallet_transactions( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->transactions_response( (int) $request['user_id'], $request, true );
	}

	/**
	 * POST /wallets/{user_id}/adjustments. Requires an Idempotency-Key header.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_adjustment( \WP_REST_Request $request ) {
		$key = trim( (string) $request->get_header( 'idempotency_key' ) );
		if ( '' === $key || strlen( $key ) > 100 || 1 !== preg_match( '/^[A-Za-z0-9._:\-]+$/', $key ) ) {
			return new \WP_Error( 'ollet_idempotency_key_required', __( 'Send a unique Idempotency-Key header (up to 100 letters, digits, ".", "_", ":" or "-") with every adjustment.', 'ollet-wallet-for-woocommerce' ), array( 'status' => 400 ) );
		}

		$user_id = (int) $request['user_id'];
		if ( ! get_user_by( 'id', $user_id ) ) {
			return new \WP_Error( 'ollet_not_found', __( 'Customer not found.', 'ollet-wallet-for-woocommerce' ), array( 'status' => 404 ) );
		}

		$currency = $this->currencies->base();
		try {
			$money = Money::of_minor( Parser::canonical( (string) $request['amount'], $currency->scale() ), $currency );
		} catch ( MoneyException $e ) {
			return new \WP_Error(
				'ollet_invalid_amount',
				/* translators: %d: number of decimals. */
				sprintf( __( 'The amount must be a positive decimal string with at most %d decimals.', 'ollet-wallet-for-woocommerce' ), $currency->scale() ),
				array( 'status' => 400 )
			);
		}

		$fund_type = (string) $request['fund_type'];
		$posting   = Entry::CREDIT === $request['direction']
			? PostingRequest::credit( $user_id, $money, $fund_type, Reasons::ADMIN_ADJUSTMENT )
			: PostingRequest::debit( $user_id, $money, Reasons::ADMIN_ADJUSTMENT )->fund_type( $fund_type );

		$posting
			->idempotency_key( 'rest:' . get_current_user_id() . ':' . $key )
			->from_source( 'rest' )
			->actor( get_current_user_id() )
			->internal_note( (string) $request['reason'] )
			->note( '' !== (string) $request['note'] ? (string) $request['note'] : null )
			->meta( 'notify', $request['notify'] ? 'yes' : 'no' )
			->bypass_lock();

		return $this->posting_response( $this->ledger->post( $posting ) );
	}

	/**
	 * POST /entries/{id}/reversal.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_reversal( \WP_REST_Request $request ) {
		return $this->posting_response(
			$this->ledger->reverse(
				(int) $request['id'],
				array(
					'actor'         => get_current_user_id(),
					'internal_note' => (string) $request['reason'],
					'source_type'   => 'rest',
				)
			)
		);
	}

	/**
	 * GET /reconciliation.
	 *
	 * @since 1.0.0
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_reconciliation( \WP_REST_Request $request ): \WP_REST_Response {
		$user_id = (int) $request['user_id'];
		return rest_ensure_response( $this->reconciler->run( $user_id > 0 ? $user_id : null )->to_array() );
	}

	/**
	 * Wallet summary of a user.
	 *
	 * @param int $user_id User id.
	 * @return array<string, mixed>
	 */
	private function wallet_data( int $user_id ): array {
		$summary = $this->accounts->summary( $user_id );
		$funds   = array();
		foreach ( $summary['funds'] as $slug => $money ) {
			$funds[ $slug ] = array_merge( array( 'label' => $this->fund_types->label( $slug ) ), $money->to_array() );
		}
		return array(
			'user_id'   => $user_id,
			'status'    => $summary['account'] ? $summary['account']->status : null,
			'currency'  => $summary['currency']->code(),
			'balance'   => $summary['balance']->to_array(),
			'held'      => $summary['held']->to_array(),
			'available' => $summary['available']->to_array(),
			'funds'     => $funds,
		);
	}

	/**
	 * Paginated transactions response.
	 *
	 * @param int              $user_id  User id.
	 * @param \WP_REST_Request $request  Request.
	 * @param bool             $internal Whether to include admin-only fields.
	 */
	private function transactions_response( int $user_id, \WP_REST_Request $request, bool $internal ): \WP_REST_Response {
		$account  = $this->accounts->get( $user_id );
		$per_page = (int) $request['per_page'];
		$before   = (int) $request['before'];
		$rows     = $account ? $this->entries->for_account( $account->id, $per_page + 1, $before > 0 ? $before : null, $request['direction'] ? (string) $request['direction'] : null ) : array();
		$more     = count( $rows ) > $per_page;
		$rows     = array_slice( $rows, 0, $per_page );

		$data = array();
		foreach ( $rows as $entry ) {
			$data[] = $this->entry_data( $entry, $internal );
		}

		$response = rest_ensure_response( $data );
		if ( $more ) {
			$response->header( 'X-Ollet-Next-Cursor', (string) end( $rows )->id );
		}
		return $response;
	}

	/**
	 * Converts a posting result to a response.
	 *
	 * @param PostingResult|\WP_Error $result Result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function posting_response( $result ) {
		if ( is_wp_error( $result ) ) {
			$status = in_array( $result->get_error_code(), array( 'ollet_insufficient_funds', 'ollet_account_locked', 'ollet_account_closed', 'ollet_already_reversed', 'ollet_idempotency_mismatch', 'ollet_cannot_reverse_reversal' ), true ) ? 409 : 400;
			if ( 'ollet_entry_missing' === $result->get_error_code() ) {
				$status = 404;
			}
			if ( in_array( $result->get_error_code(), array( 'ollet_db_error', 'ollet_unavailable' ), true ) ) {
				$status = 503;
			}
			$result->add_data( array( 'status' => $status ) );
			return $result;
		}

		$response = rest_ensure_response(
			array(
				'duplicate'      => $result->is_duplicate(),
				'transaction_id' => $result->txn_id(),
				'entries'        => array_map(
					function ( Entry $entry ): array {
						return $this->entry_data( $entry, true );
					},
					$result->entries()
				),
			)
		);
		$response->set_status( $result->is_duplicate() ? 200 : 201 );
		return $response;
	}

	/**
	 * Entry as an array.
	 *
	 * @param Entry $entry    Entry.
	 * @param bool  $internal Whether to include admin-only fields.
	 * @return array<string, mixed>
	 */
	private function entry_data( Entry $entry, bool $internal ): array {
		$scale = $this->currencies->get( $entry->currency )->scale();
		$data  = array(
			'id'            => $entry->id,
			'date'          => self::iso( $entry->created_at ),
			'direction'     => $entry->direction,
			'amount'        => $this->amount( $entry->amount_minor, $entry->currency, $scale ),
			'balance_after' => $this->amount( $entry->balance_after_minor, $entry->currency, $scale ),
			'fund_type'     => $entry->fund_type,
			'reason'        => $entry->reason,
			'reason_label'  => $this->reasons->label( $entry->reason ),
			'note'          => $entry->note,
			'order_id'      => 'order' === $entry->source_type ? $entry->source_id : null,
		);
		if ( $internal ) {
			$data['transaction_id']    = $entry->txn_id;
			$data['user_id']           = $entry->user_id;
			$data['source_type']       = $entry->source_type;
			$data['source_id']         = $entry->source_id;
			$data['reverses_entry_id'] = $entry->reverses_entry_id;
			$data['actor_user_id']     = $entry->actor_user_id;
			$data['internal_note']     = $entry->internal_note;
		}
		return $data;
	}

	/**
	 * Hold as an array.
	 *
	 * @param Hold $hold Hold.
	 * @return array<string, mixed>
	 */
	public function hold_data( Hold $hold ): array {
		return array(
			'id'         => $hold->id,
			'order_id'   => $hold->order_id > 0 ? $hold->order_id : null,
			'amount'     => $this->amount( $hold->amount_minor, $hold->currency, $this->currencies->get( $hold->currency )->scale() ),
			'status'     => $hold->status,
			'expires_at' => self::iso( $hold->expires_at ),
		);
	}

	/**
	 * Amount triple.
	 *
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency code.
	 * @param int    $scale    Decimals.
	 * @return array{amount:string,amount_minor:int,currency:string}
	 */
	private function amount( int $minor, string $currency, int $scale ): array {
		return array(
			'amount'       => Parser::format( $minor, $scale ),
			'amount_minor' => $minor,
			'currency'     => $currency,
		);
	}

	/**
	 * ISO 8601 date in UTC from a database datetime.
	 *
	 * @param string $utc UTC datetime (Y-m-d H:i:s[.u]).
	 */
	private static function iso( string $utc ): string {
		$timestamp = strtotime( substr( $utc, 0, 19 ) . ' UTC' );
		return false === $timestamp ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}
}
