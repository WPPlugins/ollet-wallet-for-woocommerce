<?php
/**
 * Wallet account.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Accounts;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only snapshot of one wallet account row (one per user and currency).
 *
 * @since 1.0.0
 */
final class Account {

	const STATUS_ACTIVE = 'active';
	const STATUS_LOCKED = 'locked';
	const STATUS_CLOSED = 'closed';

	/**
	 * Account id.
	 *
	 * @var int
	 */
	public int $id;

	/**
	 * Owner user id.
	 *
	 * @var int
	 */
	public int $user_id;

	/**
	 * Currency code.
	 *
	 * @var string
	 */
	public string $currency;

	/**
	 * Status: active, locked or closed.
	 *
	 * @var string
	 */
	public string $status;

	/**
	 * Posted balance across all fund types, in minor units.
	 *
	 * @var int
	 */
	public int $balance_minor;

	/**
	 * Amount reserved by active holds, in minor units.
	 *
	 * @var int
	 */
	public int $held_minor;

	/**
	 * Incremented on every change of balance or holds.
	 *
	 * @var int
	 */
	public int $version;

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
	 * Builds an account from a database row.
	 *
	 * @since 1.0.0
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$account                = new self();
		$account->id            = (int) $row['id'];
		$account->user_id       = (int) $row['user_id'];
		$account->currency      = (string) $row['currency'];
		$account->status        = (string) $row['status'];
		$account->balance_minor = (int) $row['balance_minor'];
		$account->held_minor    = (int) $row['held_minor'];
		$account->version       = (int) $row['version'];
		$account->created_at    = (string) $row['created_at'];
		$account->updated_at    = (string) $row['updated_at'];
		return $account;
	}

	/**
	 * Spendable amount: balance minus active holds.
	 *
	 * @since 1.0.0
	 */
	public function available_minor(): int {
		return $this->balance_minor - $this->held_minor;
	}

	/**
	 * All valid statuses.
	 *
	 * @since 1.0.0
	 * @return string[]
	 */
	public static function statuses(): array {
		return array( self::STATUS_ACTIVE, self::STATUS_LOCKED, self::STATUS_CLOSED );
	}
}
