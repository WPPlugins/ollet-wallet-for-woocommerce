<?php
/**
 * Hold.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Holds;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only snapshot of a reservation of wallet funds for a pending order.
 *
 * Lifecycle: active → captured | released | expired. A released or expired hold can be
 * re-activated for the same order (pay-for-order retry).
 *
 * @since 1.0.0
 */
final class Hold {

	const STATUS_ACTIVE   = 'active';
	const STATUS_CAPTURED = 'captured';
	const STATUS_RELEASED = 'released';
	const STATUS_EXPIRED  = 'expired';

	/**
	 * Hold id.
	 *
	 * @var int
	 */
	public int $id;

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
	 * Order id (0 when not tied to an order).
	 *
	 * @var int
	 */
	public int $order_id;

	/**
	 * Currency code.
	 *
	 * @var string
	 */
	public string $currency;

	/**
	 * Reserved amount in minor units.
	 *
	 * @var int
	 */
	public int $amount_minor;

	/**
	 * Fund type split recorded at capture: fund type => minor units.
	 *
	 * @var array<string, int>
	 */
	public array $allocation;

	/**
	 * Status.
	 *
	 * @var string
	 */
	public string $status;

	/**
	 * Idempotency key.
	 *
	 * @var string
	 */
	public string $idempotency_key;

	/**
	 * Ledger transaction id of the capture.
	 *
	 * @var string|null
	 */
	public ?string $capture_txn_id;

	/**
	 * Expiry time (UTC).
	 *
	 * @var string
	 */
	public string $expires_at;

	/**
	 * Creation time (UTC).
	 *
	 * @var string
	 */
	public string $created_at;

	/**
	 * Last update time (UTC).
	 *
	 * @var string
	 */
	public string $updated_at;

	/**
	 * Builds a hold from a database row.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$allocation = array();
		if ( ! empty( $row['allocation'] ) ) {
			$decoded = json_decode( (string) $row['allocation'], true );
			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $fund_type => $minor ) {
					$allocation[ (string) $fund_type ] = (int) $minor;
				}
			}
		}

		$hold                  = new self();
		$hold->id              = (int) $row['id'];
		$hold->account_id      = (int) $row['account_id'];
		$hold->user_id         = (int) $row['user_id'];
		$hold->order_id        = (int) $row['order_id'];
		$hold->currency        = (string) $row['currency'];
		$hold->amount_minor    = (int) $row['amount_minor'];
		$hold->allocation      = $allocation;
		$hold->status          = (string) $row['status'];
		$hold->idempotency_key = (string) $row['idempotency_key'];
		$hold->capture_txn_id  = null === $row['capture_txn_id'] ? null : (string) $row['capture_txn_id'];
		$hold->expires_at      = (string) $row['expires_at'];
		$hold->created_at      = (string) $row['created_at'];
		$hold->updated_at      = (string) $row['updated_at'];
		return $hold;
	}

	/**
	 * Whether the hold currently reserves funds.
	 *
	 * @since 1.0.0
	 */
	public function is_active(): bool {
		return self::STATUS_ACTIVE === $this->status;
	}
}
