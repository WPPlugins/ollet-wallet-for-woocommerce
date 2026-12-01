<?php
/**
 * Money exception.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown for invalid amounts, currency mismatches and integer overflow.
 *
 * The message is a stable, developer-facing reason; user-facing text is produced by callers.
 *
 * @since 1.0.0
 */
final class MoneyException extends \InvalidArgumentException {
}
