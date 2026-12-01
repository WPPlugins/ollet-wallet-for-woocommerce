<?php
/**
 * Ledger entry repository.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Ledger;

use OlletWalletForWooCommerce\Support\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only persistence for ledger entries.
 *
 * This class intentionally has no method that changes or removes an existing entry.
 * Corrections are made by posting a reversal entry through LedgerService.
 *
 * @since 1.0.0
 */
class EntryRepository {

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Database $db Database helper.
	 */
	public function __construct( Database $db ) {
		$this->db = $db;
	}

	/**
	 * Appends an entry. Only LedgerService may call this, inside its transaction.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $data Column => value.
	 * @return int New entry id.
	 */
	public function append( array $data ): int {
		return $this->db->insert( $this->db->table( 'ledger' ), $data );
	}

	/**
	 * Attaches a meta value to an entry.
	 *
	 * @since 1.0.0
	 * @param int    $entry_id Entry id.
	 * @param string $key      Meta key.
	 * @param string $value    Meta value.
	 */
	public function add_meta( int $entry_id, string $key, string $value ): void {
		$this->db->insert(
			$this->db->table( 'ledger_meta' ),
			array(
				'entry_id'   => $entry_id,
				'meta_key'   => substr( $key, 0, 191 ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Column name of a custom table, not a meta query.
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Column name of a custom table, not a meta query.
			)
		);
	}

	/**
	 * Meta values of an entry: key => value (last value wins for repeated keys).
	 *
	 * @since 1.0.0
	 * @param int $entry_id Entry id.
	 * @return array<string, string>
	 */
	public function meta( int $entry_id ): array {
		$meta = array();
		$rows = $this->db->rows( $this->db->prepare( 'SELECT meta_key, meta_value FROM %i WHERE entry_id = %d ORDER BY meta_id ASC', $this->db->table( 'ledger_meta' ), $entry_id ) );
		foreach ( $rows as $row ) {
			$meta[ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		return $meta;
	}

	/**
	 * Finds an entry by id.
	 *
	 * @since 1.0.0
	 * @param int $id Entry id.
	 */
	public function find( int $id ): ?Entry {
		$row = $this->db->row( $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->db->table( 'ledger' ), $id ) );
		return $row ? Entry::from_row( $row ) : null;
	}

	/**
	 * Finds the first entry of the posting that used an idempotency key.
	 *
	 * @since 1.0.0
	 * @param string $key Idempotency key.
	 */
	public function find_by_idempotency_key( string $key ): ?Entry {
		$row = $this->db->row( $this->db->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s', $this->db->table( 'ledger' ), $key ) );
		return $row ? Entry::from_row( $row ) : null;
	}

	/**
	 * All entries of one posting, in insertion order.
	 *
	 * @since 1.0.0
	 * @param string $txn_id Transaction id.
	 * @return Entry[]
	 */
	public function find_by_txn( string $txn_id ): array {
		$rows = $this->db->rows( $this->db->prepare( 'SELECT * FROM %i WHERE txn_id = %s ORDER BY id ASC', $this->db->table( 'ledger' ), $txn_id ) );
		return array_map( array( Entry::class, 'from_row' ), $rows );
	}

	/**
	 * Finds the entry that reverses the given entry, if any.
	 *
	 * @since 1.0.0
	 * @param int $entry_id Id of the original entry.
	 */
	public function find_reversal_of( int $entry_id ): ?Entry {
		$row = $this->db->row( $this->db->prepare( 'SELECT * FROM %i WHERE reverses_entry_id = %d', $this->db->table( 'ledger' ), $entry_id ) );
		return $row ? Entry::from_row( $row ) : null;
	}

	/**
	 * Entries linked to a source object (e.g. all entries of an order).
	 *
	 * @since 1.0.0
	 * @param string $source_type Source type.
	 * @param int    $source_id   Source id.
	 * @return Entry[]
	 */
	public function find_by_source( string $source_type, int $source_id ): array {
		$rows = $this->db->rows( $this->db->prepare( 'SELECT * FROM %i WHERE source_type = %s AND source_id = %d ORDER BY id ASC', $this->db->table( 'ledger' ), $source_type, $source_id ) );
		return array_map( array( Entry::class, 'from_row' ), $rows );
	}

	/**
	 * Newest-first entries of an account using keyset pagination.
	 *
	 * @since 1.0.0
	 * @param int         $account_id Account id.
	 * @param int         $limit      Page size (1–200).
	 * @param int|null    $before_id  Cursor: return entries with a smaller id.
	 * @param string|null $direction  Optional filter: Entry::CREDIT or Entry::DEBIT.
	 * @return Entry[]
	 */
	public function for_account( int $account_id, int $limit = 20, ?int $before_id = null, ?string $direction = null ): array {
		return $this->search(
			array(
				'account_id' => $account_id,
				'direction'  => $direction,
			),
			$limit,
			$before_id
		);
	}

	/**
	 * Newest-first entries matching filters, using keyset pagination.
	 *
	 * Supported filters: account_id, user_id, direction, reason, fund_type, source_type, source_id.
	 * Empty values are ignored.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $filters   Filters.
	 * @param int                  $limit     Page size (1–200).
	 * @param int|null             $before_id Cursor: return entries with a smaller id.
	 * @return Entry[]
	 */
	public function search( array $filters, int $limit = 20, ?int $before_id = null ): array {
		$limit = max( 1, min( 200, $limit ) );
		$where = array( '1 = 1' );
		$args  = array( $this->db->table( 'ledger' ) );

		foreach ( array( 'account_id', 'user_id', 'source_id' ) as $int_column ) {
			if ( ! empty( $filters[ $int_column ] ) ) {
				$where[] = $int_column . ' = %d';
				$args[]  = (int) $filters[ $int_column ];
			}
		}
		foreach ( array( 'direction', 'reason', 'fund_type', 'source_type' ) as $string_column ) {
			if ( isset( $filters[ $string_column ] ) && '' !== (string) $filters[ $string_column ] ) {
				$where[] = $string_column . ' = %s';
				$args[]  = (string) $filters[ $string_column ];
			}
		}
		if ( null !== $before_id ) {
			$where[] = 'id < %d';
			$args[]  = $before_id;
		}
		$args[] = $limit;

		// Column names come from the fixed lists above; every value is a placeholder.
		$sql = $this->db->prepare( 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d', ...$args );
		return array_map( array( Entry::class, 'from_row' ), $this->db->rows( $sql ) );
	}

	/**
	 * Net amount per fund type of the entries with a reason linked to a source.
	 *
	 * Credits count positive, debits negative.
	 *
	 * @since 1.0.0
	 * @param string $source_type Source type.
	 * @param int    $source_id   Source id.
	 * @param string $reason      Reason slug.
	 * @return array<string, int> Fund type => signed minor units.
	 */
	public function net_by_source( string $source_type, int $source_id, string $reason ): array {
		$rows = $this->db->rows(
			$this->db->prepare(
				"SELECT fund_type, SUM(CASE WHEN direction = 'credit' THEN amount_minor ELSE -amount_minor END) AS net FROM %i WHERE source_type = %s AND source_id = %d AND reason = %s GROUP BY fund_type",
				$this->db->table( 'ledger' ),
				$source_type,
				$source_id,
				$reason
			)
		);
		$net  = array();
		foreach ( $rows as $row ) {
			$net[ (string) $row['fund_type'] ] = (int) $row['net'];
		}
		return $net;
	}

	/**
	 * Totals per reason and direction since a point in time (UTC), for reports.
	 *
	 * @since 1.0.0
	 * @param string $since    UTC datetime.
	 * @param string $currency Currency code.
	 * @return array<int, array{reason:string,direction:string,total:int,entries:int}>
	 */
	public function totals_since( string $since, string $currency ): array {
		$rows = $this->db->rows(
			$this->db->prepare(
				'SELECT reason, direction, SUM(amount_minor) AS total, COUNT(DISTINCT txn_id) AS entries FROM %i WHERE created_at >= %s AND currency = %s GROUP BY reason, direction',
				$this->db->table( 'ledger' ),
				$since,
				$currency
			)
		);
		return array_map(
			static function ( array $row ): array {
				return array(
					'reason'    => (string) $row['reason'],
					'direction' => (string) $row['direction'],
					'total'     => (int) $row['total'],
					'entries'   => (int) $row['entries'],
				);
			},
			$rows
		);
	}
}
