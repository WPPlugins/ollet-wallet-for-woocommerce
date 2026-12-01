<?php
/**
 * Hold repository.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Holds;

use OlletWalletForWooCommerce\Support\Clock;
use OlletWalletForWooCommerce\Support\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Persistence for holds. Write methods require the owning account row lock.
 *
 * @since 1.0.0
 */
class HoldRepository {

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
	 * Finds a hold by id.
	 *
	 * @since 1.0.0
	 * @param int  $id         Hold id.
	 * @param bool $for_update Whether to lock the row (inside a transaction).
	 */
	public function find( int $id, bool $for_update = false ): ?Hold {
		$sql = $this->db->prepare( 'SELECT * FROM %i WHERE id = %d', $this->db->table( 'holds' ), $id );
		if ( $for_update ) {
			$sql .= ' FOR UPDATE';
		}
		$row = $this->db->row( $sql );
		return $row ? Hold::from_row( $row ) : null;
	}

	/**
	 * Finds a hold by idempotency key.
	 *
	 * @since 1.0.0
	 * @param string $key        Idempotency key.
	 * @param bool   $for_update Whether to lock the row (inside a transaction).
	 */
	public function find_by_key( string $key, bool $for_update = false ): ?Hold {
		$sql = $this->db->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s', $this->db->table( 'holds' ), $key );
		if ( $for_update ) {
			$sql .= ' FOR UPDATE';
		}
		$row = $this->db->row( $sql );
		return $row ? Hold::from_row( $row ) : null;
	}

	/**
	 * Holds of an order, newest first.
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 * @return Hold[]
	 */
	public function find_by_order( int $order_id ): array {
		$rows = $this->db->rows( $this->db->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC', $this->db->table( 'holds' ), $order_id ) );
		return array_map( array( Hold::class, 'from_row' ), $rows );
	}

	/**
	 * Active holds of an account, oldest first.
	 *
	 * @since 1.0.0
	 * @param int $account_id Account id.
	 * @return Hold[]
	 */
	public function active_for_account( int $account_id ): array {
		$rows = $this->db->rows( $this->db->prepare( 'SELECT * FROM %i WHERE account_id = %d AND status = %s ORDER BY id ASC', $this->db->table( 'holds' ), $account_id, Hold::STATUS_ACTIVE ) );
		return array_map( array( Hold::class, 'from_row' ), $rows );
	}

	/**
	 * Sum of the active holds of an account.
	 *
	 * @since 1.0.0
	 * @param int $account_id Account id.
	 */
	public function sum_active( int $account_id ): int {
		return (int) $this->db->value( $this->db->prepare( 'SELECT COALESCE(SUM(amount_minor), 0) FROM %i WHERE account_id = %d AND status = %s', $this->db->table( 'holds' ), $account_id, Hold::STATUS_ACTIVE ) );
	}

	/**
	 * Ids of active holds whose expiry time has passed.
	 *
	 * @since 1.0.0
	 * @param int $limit Maximum number of ids.
	 * @return int[]
	 */
	public function expired_ids( int $limit = 100 ): array {
		$rows = $this->db->rows( $this->db->prepare( 'SELECT id FROM %i WHERE status = %s AND expires_at < %s ORDER BY expires_at ASC LIMIT %d', $this->db->table( 'holds' ), Hold::STATUS_ACTIVE, $this->clock->now(), $limit ) );
		return array_map( 'intval', array_column( $rows, 'id' ) );
	}

	/**
	 * Inserts a new active hold.
	 *
	 * @since 1.0.0
	 * @param int    $account_id   Account id.
	 * @param int    $user_id      User id.
	 * @param int    $order_id     Order id.
	 * @param string $currency     Currency code.
	 * @param int    $amount_minor Amount.
	 * @param string $key          Idempotency key.
	 * @param string $expires_at   Expiry time (UTC).
	 * @return int New hold id.
	 */
	public function insert( int $account_id, int $user_id, int $order_id, string $currency, int $amount_minor, string $key, string $expires_at ): int {
		$now = $this->clock->now();
		return $this->db->insert(
			$this->db->table( 'holds' ),
			array(
				'account_id'      => $account_id,
				'user_id'         => $user_id,
				'order_id'        => $order_id,
				'currency'        => $currency,
				'amount_minor'    => $amount_minor,
				'status'          => Hold::STATUS_ACTIVE,
				'idempotency_key' => $key,
				'expires_at'      => $expires_at,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
	}

	/**
	 * (Re)activates a hold with a new amount and expiry.
	 *
	 * @since 1.0.0
	 * @param int    $id           Hold id.
	 * @param int    $amount_minor Amount.
	 * @param string $expires_at   Expiry time (UTC).
	 */
	public function activate( int $id, int $amount_minor, string $expires_at ): void {
		$this->db->exec(
			$this->db->prepare(
				'UPDATE %i SET status = %s, amount_minor = %d, expires_at = %s, updated_at = %s WHERE id = %d',
				$this->db->table( 'holds' ),
				Hold::STATUS_ACTIVE,
				$amount_minor,
				$expires_at,
				$this->clock->now(),
				$id
			)
		);
	}

	/**
	 * Sets the status of a hold (released or expired).
	 *
	 * @since 1.0.0
	 * @param int    $id     Hold id.
	 * @param string $status New status.
	 */
	public function set_status( int $id, string $status ): void {
		$this->db->exec( $this->db->prepare( 'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d', $this->db->table( 'holds' ), $status, $this->clock->now(), $id ) );
	}

	/**
	 * Marks a hold as captured by a ledger transaction.
	 *
	 * @since 1.0.0
	 * @param int                $id         Hold id.
	 * @param string             $txn_id     Ledger transaction id.
	 * @param array<string, int> $allocation Fund type split of the capture.
	 */
	public function mark_captured( int $id, string $txn_id, array $allocation ): void {
		$this->db->exec(
			$this->db->prepare(
				'UPDATE %i SET status = %s, capture_txn_id = %s, allocation = %s, updated_at = %s WHERE id = %d',
				$this->db->table( 'holds' ),
				Hold::STATUS_CAPTURED,
				$txn_id,
				(string) wp_json_encode( $allocation ),
				$this->clock->now(),
				$id
			)
		);
	}
}
