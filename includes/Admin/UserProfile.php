<?php
/**
 * User profile panel and user deletion handling.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Admin;

use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Install\Capabilities;
use OlletWalletForWooCommerce\Support\AuditLog;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the wallet balance on user profiles (read-only) and records deletions of users
 * who still have a balance. Wallet records are kept as financial records.
 *
 * @since 1.0.0
 */
final class UserProfile implements Hookable {

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $accounts;

	/**
	 * Audit log.
	 *
	 * @var AuditLog
	 */
	private AuditLog $audit;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param AccountService $accounts Account service.
	 * @param AuditLog       $audit    Audit log.
	 */
	public function __construct( AccountService $accounts, AuditLog $audit ) {
		$this->accounts = $accounts;
		$this->audit    = $audit;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'show_user_profile', array( $this, 'render' ), 30 );
		add_action( 'edit_user_profile', array( $this, 'render' ), 30 );
		add_action( 'delete_user', array( $this, 'on_delete' ) );
	}

	/**
	 * Renders the read-only wallet panel.
	 *
	 * @since 1.0.0
	 * @param \WP_User $user User being edited.
	 */
	public function render( $user ): void {
		if ( ! $user instanceof \WP_User || ! current_user_can( Capabilities::VIEW_WALLETS ) ) {
			return;
		}
		$summary = $this->accounts->summary( (int) $user->ID );
		?>
		<h2 id="ollet-wallet"><?php esc_html_e( 'Wallet', 'ollet-wallet-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Available balance', 'ollet-wallet-for-woocommerce' ); ?></th>
				<td>
					<strong><?php echo wp_kses_post( Format::price( $summary['available'] ) ); ?></strong>
					<?php if ( $summary['held']->is_positive() ) : ?>
						<span class="description">
							<?php
							/* translators: %s: reserved amount. */
							printf( esc_html__( '(%s reserved)', 'ollet-wallet-for-woocommerce' ), wp_kses_post( Format::price( $summary['held'] ) ) );
							?>
						</span>
					<?php endif; ?>
					<p><a href="<?php echo esc_url( AdminPage::customer_url( (int) $user->ID ) ); ?>"><?php esc_html_e( 'Open wallet', 'ollet-wallet-for-woocommerce' ); ?></a></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Records the deletion of a user who still has wallet funds. The ledger is kept.
	 *
	 * @since 1.0.0
	 * @param int $user_id User id.
	 */
	public function on_delete( $user_id ): void {
		$account = $this->accounts->get( (int) $user_id );
		if ( null === $account || 0 === $account->balance_minor ) {
			return;
		}
		$this->audit->record(
			'user_deleted_with_balance',
			'account',
			$account->id,
			array(
				'user_id'       => (int) $user_id,
				'balance_minor' => $account->balance_minor,
				'currency'      => $account->currency,
			)
		);
	}
}
