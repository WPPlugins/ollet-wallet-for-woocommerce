<?php
/**
 * Admin page shell.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Admin;

use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Install\Capabilities;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Money\Parser;
use OlletWalletForWooCommerce\Plugin;
use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Wallets: menu, tabs, assets and notices.
 *
 * @since 1.0.0
 */
final class AdminPage implements Hookable {

	const SLUG = 'ollet';

	/**
	 * Screen renderers.
	 *
	 * @var Screens
	 */
	private Screens $screens;

	/**
	 * Hook suffix of the page.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Screens $screens Screen renderers.
	 */
	public function __construct( Screens $screens ) {
		$this->screens = $screens;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_filter( 'plugin_action_links_' . OLLET_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Tabs: slug => [label, capability].
	 *
	 * @since 1.0.0
	 * @return array<string, array{0:string,1:string}>
	 */
	public static function tabs(): array {
		$tabs = array(
			'overview'     => array( __( 'Overview', 'ollet-wallet-for-woocommerce' ), Capabilities::VIEW_WALLETS ),
			'customers'    => array( __( 'Customers', 'ollet-wallet-for-woocommerce' ), Capabilities::VIEW_WALLETS ),
			'transactions' => array( __( 'Transactions', 'ollet-wallet-for-woocommerce' ), Capabilities::VIEW_WALLETS ),
			'tools'        => array( __( 'Tools', 'ollet-wallet-for-woocommerce' ), Capabilities::MANAGE_WALLETS ),
			'settings'     => array( __( 'Settings', 'ollet-wallet-for-woocommerce' ), Capabilities::MANAGE_SETTINGS ),
		);

		/**
		 * Filters the tabs of the Wallets admin page. Add-ons render their tab on
		 * `ollet_admin_screen_{slug}`.
		 *
		 * @since 1.0.0
		 * @param array<string, array{0:string,1:string}> $tabs Slug => [label, capability].
		 */
		return (array) apply_filters( 'ollet_admin_screens', $tabs );
	}

	/**
	 * URL of a tab.
	 *
	 * @since 1.0.0
	 * @param string                    $tab  Tab slug.
	 * @param array<string, string|int> $args Extra query args.
	 */
	public static function url( string $tab = 'overview', array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * URL of a customer's wallet screen.
	 *
	 * @since 1.0.0
	 * @param int $user_id User id.
	 */
	public static function customer_url( int $user_id ): string {
		return self::url( 'customers', array( 'user_id' => $user_id ) );
	}

	/**
	 * Adds the submenu page.
	 *
	 * @since 1.0.0
	 */
	public function menu(): void {
		$hook       = add_submenu_page(
			'woocommerce',
			__( 'Wallets', 'ollet-wallet-for-woocommerce' ),
			__( 'Wallets', 'ollet-wallet-for-woocommerce' ),
			Capabilities::VIEW_WALLETS,
			self::SLUG,
			array( $this, 'render' )
		);
		$this->hook = is_string( $hook ) ? $hook : '';
		if ( '' !== $this->hook ) {
			add_action( 'load-' . $this->hook, array( $this->screens, 'load' ) );
		}
	}

	/**
	 * Renders the current tab.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		$tabs = self::tabs();
		$tab  = self::current_tab();

		if ( ! current_user_can( $tabs[ $tab ][1] ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'ollet-wallet-for-woocommerce' ), 403 );
		}

		echo '<div class="wrap ollet-admin">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Wallets', 'ollet-wallet-for-woocommerce' ) . '</h1>';
		echo '<hr class="wp-header-end">';

		echo '<nav class="nav-tab-wrapper ollet-admin__tabs" aria-label="' . esc_attr__( 'Wallet sections', 'ollet-wallet-for-woocommerce' ) . '">';
		foreach ( $tabs as $slug => $tab_info ) {
			if ( ! current_user_can( $tab_info[1] ) ) {
				continue;
			}
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( (string) $slug ) ),
				$slug === $tab ? ' nav-tab-active' : '',
				$slug === $tab ? ' aria-current="page"' : '',
				esc_html( $tab_info[0] )
			);
		}
		echo '</nav>';

		$this->screens->render( $tab );
		echo '</div>';
	}

	/**
	 * Current tab slug (falls back to the overview).
	 *
	 * @since 1.0.0
	 */
	public static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		return array_key_exists( $tab, self::tabs() ) ? $tab : 'overview';
	}

	/**
	 * Whether the current admin screen is the Wallets page.
	 *
	 * @since 1.0.0
	 */
	public function is_own_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && '' !== $this->hook && $screen->id === $this->hook;
	}

	/**
	 * Enqueues admin assets on the Wallets page, order screens and user profiles.
	 *
	 * @since 1.0.0
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ): void {
		$screen       = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$order_screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		$targets      = array( $this->hook, 'profile.php', 'user-edit.php' );
		if ( ! in_array( $hook_suffix, $targets, true ) && ! ( $screen && in_array( $screen->id, array( $order_screen, 'shop_order' ), true ) ) ) {
			return;
		}

		$css = OLLET_PATH . 'assets/css/admin.css';
		wp_enqueue_style( 'ollet-admin', OLLET_URL . 'assets/css/admin.css', array(), file_exists( $css ) ? (string) filemtime( $css ) : OLLET_VERSION );
		wp_style_add_data( 'ollet-admin', 'rtl', 'replace' );

		$asset_file = OLLET_PATH . 'assets/js/admin.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array(
			'dependencies' => array( 'wp-i18n' ),
			'version'      => OLLET_VERSION,
		);
		wp_enqueue_script( 'ollet-admin', OLLET_URL . 'assets/js/admin.js', (array) $asset['dependencies'], (string) $asset['version'], true );
		wp_set_script_translations( 'ollet-admin', 'ollet-wallet-for-woocommerce', OLLET_PATH . 'languages' );
	}

	/**
	 * Shows the result of the last admin action and environment warnings, on Ollet screens only.
	 *
	 * @since 1.0.0
	 */
	public function notices(): void {
		if ( ! $this->is_own_screen() ) {
			return;
		}

		$notice = get_transient( 'ollet_admin_notice_' . get_current_user_id() );
		if ( is_array( $notice ) && isset( $notice['message'] ) ) {
			delete_transient( 'ollet_admin_notice_' . get_current_user_id() );
			$type = in_array( $notice['type'] ?? '', array( 'success', 'error', 'warning', 'info' ), true ) ? $notice['type'] : 'info';
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( (string) $notice['message'] ) );
		}

		$currencies = Plugin::instance()->get( CurrencyRegistry::class );
		$base       = $currencies->base();

		foreach ( Plugin::instance()->get( AccountRepository::class )->other_currencies( $base->code() ) as $other ) {
			$scale = $currencies->get( $other['currency'] )->scale();
			echo '<div class="notice notice-warning"><p>';
			printf(
				/* translators: 1: number of wallets, 2: currency code, 3: total amount, 4: store currency code. */
				esc_html( _n( '%1$d wallet holds a balance in %2$s (total %3$s), but the store currency is now %4$s. These balances cannot be spent until the store currency is changed back or the balances are settled manually.', '%1$d wallets hold balances in %2$s (total %3$s), but the store currency is now %4$s. These balances cannot be spent until the store currency is changed back or the balances are settled manually.', $other['wallets'], 'ollet-wallet-for-woocommerce' ) ),
				(int) $other['wallets'],
				esc_html( $other['currency'] ),
				esc_html( Parser::format( $other['balance'], $scale ) ),
				esc_html( $base->code() )
			);
			echo '</p></div>';
		}

		if ( $currencies->has_scale_mismatch() ) {
			echo '<div class="notice notice-warning"><p>';
			printf(
				/* translators: 1: currency code, 2: number of decimals used by wallets. */
				esc_html__( 'The number of decimals in your WooCommerce currency settings has changed. Wallets in %1$s keep using %2$d decimals so that existing balances stay correct; amounts with more decimals are rejected.', 'ollet-wallet-for-woocommerce' ),
				esc_html( $base->code() ),
				(int) $base->scale()
			);
			echo '</p></div>';
		}
	}

	/**
	 * Adds a "Wallets" link on the Plugins screen.
	 *
	 * @since 1.0.0
	 * @param array<string, string> $links Links.
	 * @return array<string, string>
	 */
	public function action_links( $links ) {
		if ( current_user_can( Capabilities::VIEW_WALLETS ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Wallets', 'ollet-wallet-for-woocommerce' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Stores a one-time notice for the current user and redirects.
	 *
	 * @since 1.0.0
	 * @param string $url     Redirect target.
	 * @param string $type    success, error, warning or info.
	 * @param string $message Message (plain text).
	 * @return never
	 */
	public static function redirect_with_notice( string $url, string $type, string $message ): void {
		set_transient(
			'ollet_admin_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS * 5
		);
		wp_safe_redirect( $url );
		exit;
	}
}
