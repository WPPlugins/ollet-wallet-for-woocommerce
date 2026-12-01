<?php
/**
 * Customer email: funds removed from the wallet.
 *
 * Override by copying it to yourtheme/woocommerce/emails/customer-wallet-debited.php.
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

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
?>

<p>
	<?php
	/* translators: %s: customer first name or display name. */
	printf( esc_html__( 'Hi %s,', 'ollet-wallet-for-woocommerce' ), esc_html( $user->first_name ? $user->first_name : $user->display_name ) );
	?>
</p>
<p>
	<?php
	/* translators: %s: amount. */
	printf( esc_html__( '%s was removed from your wallet.', 'ollet-wallet-for-woocommerce' ), wp_kses_post( Format::price( $amount ) ) );
	?>
</p>

<table class="td" cellspacing="0" cellpadding="6" border="1" style="width: 100%; margin-bottom: 24px;">
	<tbody>
		<tr>
			<th class="td" scope="row" style="text-align: left;"><?php esc_html_e( 'Type', 'ollet-wallet-for-woocommerce' ); ?></th>
			<td class="td" style="text-align: left;"><?php echo esc_html( $reason_label ); ?></td>
		</tr>
		<?php if ( '' !== $note ) : ?>
			<tr>
				<th class="td" scope="row" style="text-align: left;"><?php esc_html_e( 'Details', 'ollet-wallet-for-woocommerce' ); ?></th>
				<td class="td" style="text-align: left;"><?php echo esc_html( $note ); ?></td>
			</tr>
		<?php endif; ?>
		<tr>
			<th class="td" scope="row" style="text-align: left;"><?php esc_html_e( 'Available balance', 'ollet-wallet-for-woocommerce' ); ?></th>
			<td class="td" style="text-align: left;"><strong><?php echo wp_kses_post( Format::price( $balance ) ); ?></strong></td>
		</tr>
	</tbody>
</table>

<p><a href="<?php echo esc_url( $wallet_url ); ?>"><?php esc_html_e( 'View your wallet', 'ollet-wallet-for-woocommerce' ); ?></a></p>

<?php
if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core email hook.
