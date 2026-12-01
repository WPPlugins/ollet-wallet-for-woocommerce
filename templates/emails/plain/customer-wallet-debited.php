<?php
/**
 * Customer email (plain text): funds removed from the wallet.
 *
 * Override by copying it to yourtheme/woocommerce/emails/plain/customer-wallet-debited.php.
 *
 * @package OlletWalletForWooCommerce\Templates
 * @version 1.0.0
 *
 * @var string                                  $email_heading      Heading.
 * @var string                                  $additional_content Additional content.
 * @var \WP_User                                $user               Customer.
 * @var \OlletWalletForWooCommerce\Money\Money  $amount             Amount removed.
 * @var \OlletWalletForWooCommerce\Money\Money  $balance            Available balance now.
 * @var string                                  $reason_label       Why the money was removed.
 * @var string                                  $note               Note for the customer.
 * @var string                                  $wallet_url         Wallet page URL.
 * @var \WC_Email                               $email              Email object.
 */

use OlletWalletForWooCommerce\Support\Format;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text email: content is stripped of tags, not HTML-escaped.

echo '= ' . wp_strip_all_tags( $email_heading ) . " =\n\n";

/* translators: %s: customer first name or display name. */
echo sprintf( esc_html__( 'Hi %s,', 'ollet-wallet-for-woocommerce' ), wp_strip_all_tags( $user->first_name ? $user->first_name : $user->display_name ) ) . "\n\n";
/* translators: %s: amount. */
echo sprintf( esc_html__( '%s was removed from your wallet.', 'ollet-wallet-for-woocommerce' ), Format::plain( $amount ) ) . "\n\n";

echo esc_html__( 'Type', 'ollet-wallet-for-woocommerce' ) . ': ' . wp_strip_all_tags( $reason_label ) . "\n";
if ( '' !== $note ) {
	echo esc_html__( 'Details', 'ollet-wallet-for-woocommerce' ) . ': ' . wp_strip_all_tags( $note ) . "\n";
}
echo esc_html__( 'Available balance', 'ollet-wallet-for-woocommerce' ) . ': ' . Format::plain( $balance ) . "\n\n";

echo esc_html__( 'View your wallet', 'ollet-wallet-for-woocommerce' ) . ': ' . esc_url_raw( $wallet_url ) . "\n\n";

if ( $additional_content ) {
	echo wp_strip_all_tags( wptexturize( $additional_content ) ) . "\n\n";
}

echo wp_strip_all_tags( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email filter.
