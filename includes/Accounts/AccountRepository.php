<?php
/**
 * Account repository.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Accounts;

use OlletWalletForWooCommerce\Support\Clock;
use OlletWalletForWooCommerce\Support\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Persistence for accounts and per fund type balances.
 *
 * The write methods must only be called by LedgerService, HoldService and Reconciler,
 * always while holding the account row lock.
 *
 * @since 1.0.0
 */
class AccountRepository {

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Database $db    Database helper.
	 * @param Clock    $clock Clock.
	 */
	public function __construct( Database $db, Clock $clock ) {
		$this->db    = $db;
		$this->clock = $clock;
	}

	/**
	 * Finds an account by id.
	 *
	 * @since 1.0.0
	 * @param int $id Account id.
	 */
	public function find( int $id ): ?Account {
		$row = $this->db->row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->db->table( 'accounts' ), $id ) );
		return $row ? Account::from_row( $row ) : null;
	}

	/**
	 * Finds the account of a user in a currency.
	 *
	 * @since 1.0.0
	 * @param int    $user_id  User id.
	 * @param string $currency Currency code.
	 */
	public function find_by_user( int $user_id, string $currency ): ?Account {
		$row = $this->db->row( $this->db->prepare( 'SELECT * FROM %i WHERE user_id = %d AND currency = %s', $this->db->table( 'accounts' ), $user_id, $currency ) );
		return $row ? Account::from_row( $row ) : null;
	}

	/**
	 * Creates the account when it does not exist. Safe under concurrency (UNIQUE user+currency).
	 *
	 * @since 1.0.0
	 * @param int    $user_id  User id.
	 * @param string $currency Currency code.
	 * @return bool True when a new row was created by this call.
	 */
	public function create_if_missing( int $user_id, string $currency ): bool {
		$now      = $this->clock->now();
		$affected = $this->db->exec(
			$this->db->prepare(
				'INSERT INTO %i (user_id, currency, status, balance_minor, held_minor, version, created_at, updated_at) VALUES (%d, %s, %s, 0, 0, 0, %s, %s) ON DUPLICATE KEY UPDATE id = id',
				$this->db->table( 'accounts' ),
				$user_id,
				$currency,
				Account::STATUS_ACTIVE,
				$now,
				$now
			)
		);
		return 1 === $affected;
	}

	/**
	 * Locks the account row for the rest of the transaction and returns its current state.
	 *
	 * @since 1.0.0
	 * @param int $id Account id.
	 */
	public function lock( int $id ): ?Account {
		$row = $this->db->row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $this->db->table( 'accounts' ), $id ) );
		return $row ? Account::from_row( $row ) : null;
	}

	/**
	 * Balances per fund type.
	 *
	 * @since 1.0.0
	 * @param int  $account_id Account id.
	 * @param bool $for_update Whether to lock the rows (inside a transaction).
	 * @return array<string, int>
	 */
	public function fund_balances( int $account_id, bool $for_update = false ): array {
		$sql = $this->db->prepare( 'SELECT fund_type, balance_minor FROM %i WHERE account_id = %d', $this->db->table( 'balances' ), $account_id );
		if ( $for_update ) {
			$sql .= ' FOR UPDATE';
		}
		$balances = array();
		foreach ( $this->db->rows( $sql ) as $row ) {
			$balances[ (string) $row['fund_type'] ] = (int) $row['balance_minor'];
		}
		return $balances;
	}

	/**
	 * Writes the balance of one fund type. Caller holds the account lock.
	 *
	 * @since 1.0.0
	 * @param int    $account_id    Account id.
	 * @param string $fund_type     Fund type slug.
	 * @param int    $balance_minor New balance.
	 */
	public function write_fund_balance( int $account_id, string $fund_type, int $balance_minor ): void {
		$now = $this->clock->now();
		$this->db->exec(
			$this->db->prepare(
				'INSERT INTO %i (account_id, fund_type, balance_minor, updated_at) VALUES (%d, %s, %d, %s) ON DUPLICATE KEY UPDATE balance_minor = VALUES(balance_minor), updated_at = VALUES(updated_at)',
				$this->db->table( 'balances' ),
				$account_id,
				$fund_type,
				$balance_minor,
				$now
			)
		);
	}

	/**
	 * Writes the account totals and bumps the version. Caller holds the account lock.
	 *
	 * @since 1.0.0
	 * @param int $account_id    Account id.
	 * @param int $balance_minor New posted balance.
	 * @param int $held_minor    New held amount.
	 */
	public function write_totals( int $account_id, int $balance_minor, int $held_minor ): void {
		$this->db->exec(
			$this->db->prepare(
				'UPDATE %i SET balance_minor = %d, held_minor = %d, version = version + 1, updated_at = %s WHERE id = %d',
				$this->db->table( 'accounts' ),
				$balance_minor,
				$held_minor,
				$this->clock->now(),
				$account_id
			)
		);
	}

	/**
	 * Changes the account status.
	 *
	 * @since 1.0.0
	 * @param int    $account_id Account id.
	 * @param string $status     New status.
	 */
	public function write_status( int $account_id, string $status ): void {
		$this->db->exec(
			$this->db->prepare(
				'UPDATE %i SET status = %s, version = version + 1, updated_at = %s WHERE id = %d',
				$this->db->table( 'accounts' ),
				$status,
				$this->clock->now(),
				$account_id
			)
		);
	}

	/**
	 * Paginated accounts with their owner's details, for the admin list and REST.
	 *
	 * @since 1.0.0
	 * @param array{search?:string,status?:string,currency?:string,orderby?:string,order?:string} $args     Filters and sorting.
	 * @param int                                                                                 $per_page Page size.
	 * @param int                                                                                 $page     Page number, from 1.
	 * @return array{items:array<int, array<string, mixed>>,total:int}
	 */
	public function paginate( array $args, int $per_page, int $page ): array {
		global $wpdb;

		$per_page = max( 1, min( 200, $per_page ) );
		$page     = max( 1, $page );
		$where    = array( '1 = 1' );
		$values   = array();

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'a.status = %s';
			$values[] = (string) $args['status'];
		}
		if ( ! empty( $args['currency'] ) ) {
			$where[]  = 'a.currency = %s';
			$values[] = (string) $args['currency'];
		}
		if ( isset( $args['search'] ) && '' !== trim( (string) $args['search'] ) ) {
			$search = trim( (string) $args['search'] );
			if ( ctype_digit( $search ) ) {
				$where[]  = 'a.user_id = %d';
				$values[] = (int) $search;
			} else {
				$like     = '%' . $wpdb->esc_like( $search ) . '%';
				$where[]  = '( u.user_login LIKE %s OR u.user_email LIKE %s OR u.display_name LIKE %s )';
				$values[] = $like;
				$values[] = $like;
				$values[] = $like;
			}
		}

		$sortable = array(
			'balance' => 'a.balance_minor',
			'held'    => 'a.held_minor',
			'updated' => 'a.updated_at',
			'created' => 'a.created_at',
			'user'    => 'u.display_name',
		);
		$orderby  = $sortable[ $args['orderby'] ?? 'updated' ] ?? 'a.updated_at';
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';
		$from     = 'FROM %i a LEFT JOIN %i u ON u.ID = a.user_id WHERE ' . implode( ' AND ', $where );
		$tables   = array( $this->db->table( 'accounts' ), $wpdb->users );

		$total = (int) $this->db->value( $this->db->prepare( 'SELECT COUNT(*) ' . $from, ...array_merge( $tables, $values ) ) );
		$rows  = $this->db->rows(
			$this->db->prepare(
				// Sort column and direction come from the allow-list above.
				'SELECT a.*, u.user_login, u.user_email, u.display_name ' . $from . " ORDER BY {$orderby} {$order}, a.id DESC LIMIT %d OFFSET %d",
				...array_merge( $tables, $values, array( $per_page, ( $page - 1 ) * $per_page ) )
			)
		);

		return array(
			'items' => $rows,
			'total' => $total,
		);
	}

	/**
	 * Outstanding liability in one currency: totals per fund type, held amount and wallet counts.
	 *
	 * @since 1.0.0
	 * @param string $currency Currency code.
	 * @return array{funds:array<string, int>,balance:int,held:int,wallets:int,funded_wallets:int}
	 */
	public function liability( string $currency ): array {
		$funds = array();
		$rows  = $this->db->rows(
			$this->db->prepare(
				'SELECT b.fund_type, SUM(b.balance_minor) AS total FROM %i b INNER JOIN %i a ON a.id = b.account_id WHERE a.currency = %s GROUP BY b.fund_type',
				$this->db->table( 'balances' ),
				$this->db->table( 'accounts' ),
				$currency
			)
		);
		foreach ( $rows as $row ) {
			$funds[ (string) $row['fund_type'] ] = (int) $row['total'];
		}

		$totals = $this->db->row(
			$this->db->prepare(
				'SELECT COALESCE(SUM(balance_minor), 0) AS balance, COALESCE(SUM(held_minor), 0) AS held, COUNT(*) AS wallets, COALESCE(SUM(CASE WHEN balance_minor > 0 THEN 1 ELSE 0 END), 0) AS funded FROM %i WHERE currency = %s',
				$this->db->table( 'accounts' ),
				$currency
			)
		);

		return array(
			'funds'          => $funds,
			'balance'        => (int) ( $totals['balance'] ?? 0 ),
			'held'           => (int) ( $totals['held'] ?? 0 ),
			'wallets'        => (int) ( $totals['wallets'] ?? 0 ),
			'funded_wallets' => (int) ( $totals['funded'] ?? 0 ),
		);
	}

	/**
	 * Non-zero balances held in currencies other than the given one (e.g. after the store currency changed).
	 *
	 * @since 1.0.0
	 * @param string $currency The current store currency.
	 * @return array<int, array{currency:string,wallets:int,balance:int}>
	 */
	public function other_currencies( string $currency ): array {
		$rows = $this->db->rows(
			$this->db->prepare(
				'SELECT currency, COUNT(*) AS wallets, SUM(balance_minor) AS balance FROM %i WHERE currency <> %s AND balance_minor <> 0 GROUP BY currency',
				$this->db->table( 'accounts' ),
				$currency
			)
		);
		return array_map(
			static function ( array $row ): array {
				return array(
					'currency' => (string) $row['currency'],
					'wallets'  => (int) $row['wallets'],
					'balance'  => (int) $row['balance'],
				);
			},
			$rows
		);
	}

	/**
	 * Account ids after a cursor, for batch processing.
	 *
	 * @since 1.0.0
	 * @param int      $after_id Return ids greater than this.
	 * @param int      $limit    Batch size.
	 * @param int|null $user_id  Restrict to one user.
	 * @return int[]
	 */
	public function ids_after( int $after_id, int $limit, ?int $user_id = null ): array {
		if ( null !== $user_id ) {
			$sql = $this->db->prepare( 'SELECT id FROM %i WHERE id > %d AND user_id = %d ORDER BY id ASC LIMIT %d', $this->db->table( 'accounts' ), $after_id, $user_id, $limit );
		} else {
			$sql = $this->db->prepare( 'SELECT id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $this->db->table( 'accounts' ), $after_id, $limit );
		}
		return array_map( 'intval', array_column( $this->db->rows( $sql ), 'id' ) );
	}
}
