<?php
/**
 * WooCommerce System Status integration.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Compat;

use OlletWalletForWooCommerce\Install\Installer;
use OlletWalletForWooCommerce\Install\Migrator;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an "Ollet" section to WooCommerce → Status, listing database health and theme
 * template overrides with outdated versions flagged.
 *
 * @since 1.0.0
 */
final class SystemStatus implements Hookable {

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'woocommerce_system_status_report', array( $this, 'render' ) );
	}

	/**
	 * Theme overrides of Ollet templates: relative path => [theme version, core version].
	 *
	 * @since 1.0.0
	 * @return array<string, array{0:string,1:string}>
	 */
	public function overrides(): array {
		$overrides = array();
		$base      = OLLET_PATH . 'templates/';
		$files     = array( 'myaccount/wallet.php' );
		foreach ( $files as $file ) {
			$theme_file = locate_template( array( Format::template_path() . $file ) );
			if ( '' === $theme_file ) {
				continue;
			}
			$overrides[ $file ] = array( (string) \WC_Admin_Status::get_file_version( $theme_file ), (string) \WC_Admin_Status::get_file_version( $base . $file ) );
		}
		foreach ( array( 'emails/customer-wallet-credited.php', 'emails/customer-wallet-debited.php', 'emails/plain/customer-wallet-credited.php', 'emails/plain/customer-wallet-debited.php' ) as $file ) {
			$theme_file = locate_template( array( WC()->template_path() . $file ) );
			if ( '' !== $theme_file ) {
				$overrides[ $file ] = array( (string) \WC_Admin_Status::get_file_version( $theme_file ), (string) \WC_Admin_Status::get_file_version( $base . $file ) );
			}
		}
		return $overrides;
	}

	/**
	 * Renders the status table.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		if ( ! class_exists( '\WC_Admin_Status' ) ) {
			return;
		}
		$overrides = $this->overrides();
		?>
		<table class="wc_status_table widefat" cellspacing="0">
			<thead>
				<tr><th colspan="3" data-export-label="Ollet"><h2><?php esc_html_e( 'Ollet – Wallet for WooCommerce', 'ollet-wallet-for-woocommerce' ); ?></h2></th></tr>
			</thead>
			<tbody>
				<tr>
					<td data-export-label="Version"><?php esc_html_e( 'Version', 'ollet-wallet-for-woocommerce' ); ?>:</td>
					<td class="help">&nbsp;</td>
					<td><?php echo esc_html( OLLET_VERSION ); ?></td>
				</tr>
				<tr>
					<td data-export-label="Database version"><?php esc_html_e( 'Database version', 'ollet-wallet-for-woocommerce' ); ?>:</td>
					<td class="help">&nbsp;</td>
					<td><?php echo esc_html( (string) get_option( Migrator::VERSION_OPTION, 0 ) ); ?></td>
				</tr>
				<tr>
					<td data-export-label="Transactional tables"><?php esc_html_e( 'Transactional tables (InnoDB)', 'ollet-wallet-for-woocommerce' ); ?>:</td>
					<td class="help">&nbsp;</td>
					<td><?php echo Installer::is_money_safe() ? '<mark class="yes"><span class="dashicons dashicons-yes"></span></mark>' : '<mark class="error"><span class="dashicons dashicons-warning"></span> ' . esc_html__( 'No – wallet transactions are disabled', 'ollet-wallet-for-woocommerce' ) . '</mark>'; ?></td>
				</tr>
				<tr>
					<td data-export-label="Template overrides"><?php esc_html_e( 'Template overrides', 'ollet-wallet-for-woocommerce' ); ?>:</td>
					<td class="help">&nbsp;</td>
					<td>
						<?php
						if ( array() === $overrides ) {
							echo '&ndash;';
						}
						foreach ( $overrides as $file => $versions ) {
							if ( '' !== $versions[1] && version_compare( $versions[0], $versions[1], '<' ) ) {
								printf(
									/* translators: 1: file, 2: theme version, 3: core version. */
									'<mark class="error">' . esc_html__( '%1$s version %2$s is out of date. The core version is %3$s.', 'ollet-wallet-for-woocommerce' ) . '</mark><br>',
									'<code>' . esc_html( $file ) . '</code>',
									esc_html( '' !== $versions[0] ? $versions[0] : '-' ),
									esc_html( $versions[1] )
								);
							} else {
								echo '<code>' . esc_html( $file ) . '</code><br>';
							}
						}
						?>
					</td>
				</tr>
			</tbody>
		</table>
		<?php
	}
}
