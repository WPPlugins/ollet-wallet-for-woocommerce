<?php
/**
 * Display helpers.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

use OlletWalletForWooCommerce\Ledger\Entry;
use OlletWalletForWooCommerce\Money\Money;
use OlletWalletForWooCommerce\Money\Parser;

defined( 'ABSPATH' ) || exit;

/**
 * Formats amounts and entries for output. Display only: never feed the results back into math.
 *
 * @since 1.0.0
 */
final class Format {

	/**
	 * Formats an amount with the store's price format. Returns HTML (from wc_price()).
	 *
	 * @since 1.0.0
	 * @param Money $money Amount.
	 */
	public static function price( Money $money ): string {
		return (string) wc_price(
			$money->to_decimal(),
			array(
				'currency' => $money->currency()->code(),
				'decimals' => $money->currency()->scale(),
			)
		);
	}

	/**
	 * Formats minor units of a currency. Returns HTML.
	 *
	 * @since 1.0.0
	 * @param int    $minor    Minor units.
	 * @param string $currency Currency code.
	 * @param int    $scale    Decimal places.
	 */
	public static function minor( int $minor, string $currency, int $scale ): string {
		return (string) wc_price(
			Parser::format( $minor, $scale ),
			array(
				'currency' => $currency,
				'decimals' => $scale,
			)
		);
	}

	/**
	 * Formats an amount as plain text (for plain-text emails and notes).
	 *
	 * @since 1.0.0
	 * @param Money $money Amount.
	 */
	public static function plain( Money $money ): string {
		return html_entity_decode( wp_strip_all_tags( self::price( $money ) ), ENT_QUOTES, get_bloginfo( 'charset' ) );
	}

	/**
	 * Signed amount of an entry with a +/− prefix. Returns HTML.
	 *
	 * @since 1.0.0
	 * @param Entry $entry Entry.
	 * @param int   $scale Currency scale.
	 */
	public static function entry_amount( Entry $entry, int $scale ): string {
		$sign = $entry->is_credit() ? '+' : '&minus;';
		return '<span class="ollet-amount ollet-amount--' . esc_attr( $entry->direction ) . '">' . $sign . self::minor( $entry->amount_minor, $entry->currency, $scale ) . '</span>';
	}

	/**
	 * Local date and time of a UTC database datetime.
	 *
	 * @since 1.0.0
	 * @param string $utc    UTC datetime (Y-m-d H:i:s[.u]).
	 * @param string $format Optional PHP date format; defaults to the site's date and time formats.
	 */
	public static function datetime( string $utc, string $format = '' ): string {
		$timestamp = strtotime( substr( $utc, 0, 19 ) . ' UTC' );
		if ( false === $timestamp ) {
			return '';
		}
		if ( '' === $format ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		}
		return wp_date( $format, $timestamp );
	}

	/**
	 * Human description of what caused an entry, e.g. "Order #123". Returns plain text.
	 *
	 * @since 1.0.0
	 * @param Entry $entry Entry.
	 */
	public static function source( Entry $entry ): string {
		if ( 'order' === $entry->source_type && $entry->source_id ) {
			/* translators: %s: order number. */
			return sprintf( __( 'Order #%s', 'ollet-wallet-for-woocommerce' ), self::order_number( $entry->source_id ) );
		}
		$labels = array(
			'admin'  => __( 'Store team', 'ollet-wallet-for-woocommerce' ),
			'rest'   => __( 'API', 'ollet-wallet-for-woocommerce' ),
			'cli'    => __( 'Command line', 'ollet-wallet-for-woocommerce' ),
			'system' => __( 'System', 'ollet-wallet-for-woocommerce' ),
		);
		return $labels[ $entry->source_type ] ?? $entry->source_type;
	}

	/**
	 * Order number for display (respects sequential order number plugins).
	 *
	 * @since 1.0.0
	 * @param int $order_id Order id.
	 */
	public static function order_number( int $order_id ): string {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
		return $order ? (string) $order->get_order_number() : (string) $order_id;
	}

	/**
	 * Loads a template, allowing themes to override it in `woocommerce/ollet/`.
	 *
	 * @since 1.0.0
	 * @param string               $name Template path relative to the templates directory.
	 * @param array<string, mixed> $args Variables for the template.
	 */
	public static function template( string $name, array $args = array() ): void {
		wc_get_template( $name, $args, self::template_path(), OLLET_PATH . 'templates/' );
	}

	/**
	 * Theme folder for template overrides.
	 *
	 * @since 1.0.0
	 */
	public static function template_path(): string {
		/**
		 * Filters the theme folder that holds Ollet template overrides.
		 *
		 * @since 1.0.0
		 * @param string $path Path inside the theme, with trailing slash.
		 */
		return (string) apply_filters( 'ollet_template_path', 'woocommerce/ollet/' );
	}
}
