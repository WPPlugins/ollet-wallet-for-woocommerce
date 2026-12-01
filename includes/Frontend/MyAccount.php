<?php
/**
 * My Account wallet page.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Frontend;

use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Holds\HoldRepository;
use OlletWalletForWooCommerce\Ledger\Entry;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Support\Format;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\Settings;
use OlletWalletForWooCommerce\TopUp\TopUpCart;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the "Wallet" section to My Account: balance, top-up form and history.
 *
 * @since 1.0.0
 */
final class MyAccount implements Hookable {

	const PER_PAGE     = 15;
	const FLUSH_OPTION = 'ollet_flush_rewrite_rules';

	/**
	 * Account service.
	 *
	 * @var AccountService
	 */
	private AccountService $accounts;

	/**
	 * Entry repository.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Hold repository.
	 *
	 * @var HoldRepository
	 */
	private HoldRepository $holds;

	/**
	 * Top-up cart.
	 *
	 * @var TopUpCart
	 */
	private TopUpCart $topups;

	/**
	 * Fund types.
	 *
	 * @var FundTypes
	 */
	private FundTypes $fund_types;

	/**
	 * Reasons.
	 *
	 * @var Reasons
	 */
	private Reasons $reasons;

	/**
	 * Currency registry.
	 *
	 * @var CurrencyRegistry
	 */
	private CurrencyRegistry $currencies;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param AccountService   $accounts   Account service.
	 * @param EntryRepository  $entries    Entry repository.
	 * @param HoldRepository   $holds      Hold repository.
	 * @param TopUpCart        $topups     Top-up cart.
	 * @param FundTypes        $fund_types Fund types.
	 * @param Reasons          $reasons    Reasons.
	 * @param CurrencyRegistry $currencies Currency registry.
	 * @param Settings         $settings   Settings.
	 */
	public function __construct( AccountService $accounts, EntryRepository $entries, HoldRepository $holds, TopUpCart $topups, FundTypes $fund_types, Reasons $reasons, CurrencyRegistry $currencies, Settings $settings ) {
		$this->accounts   = $accounts;
		$this->entries    = $entries;
		$this->holds      = $holds;
		$this->topups     = $topups;
		$this->fund_types = $fund_types;
		$this->reasons    = $reasons;
		$this->currencies = $currencies;
		$this->settings   = $settings;
	}

	/**
	 * Endpoint slug of the wallet page.
	 *
	 * @since 1.0.0
	 */
	public static function slug(): string {
		/**
		 * Filters the My Account endpoint slug of the wallet page.
		 *
		 * Visit Settings → Permalinks after changing it.
		 *
		 * @since 1.0.0
		 * @param string $slug Endpoint slug.
		 */
		$slug = sanitize_title( (string) apply_filters( 'ollet_my_account_endpoint', 'wallet' ) );
		return '' !== $slug ? $slug : 'wallet';
	}

	/**
	 * URL of the wallet page.
	 *
	 * @since 1.0.0
	 * @param array<string, string|int> $args Extra query args.
	 */
	public static function url( array $args = array() ): string {
		$url = (string) wc_get_account_endpoint_url( self::slug() );
		return array() === $args ? $url : add_query_arg( $args, $url );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_item' ) );
		add_filter( 'woocommerce_endpoint_' . self::slug() . '_title', array( $this, 'title' ) );
		add_action( 'woocommerce_account_' . self::slug() . '_endpoint', array( $this, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Registers the rewrite endpoint.
	 *
	 * @since 1.0.0
	 */
	public function add_endpoint(): void {
		add_rewrite_endpoint( self::slug(), EP_ROOT | EP_PAGES );
	}

	/**
	 * Flushes rewrite rules once after activation or a slug change (never on every load).
	 *
	 * @since 1.0.0
	 */
	public function maybe_flush(): void {
		if ( get_option( self::FLUSH_OPTION ) !== self::slug() ) {
			flush_rewrite_rules( false );
			update_option( self::FLUSH_OPTION, self::slug(), false );
		}
	}

	/**
	 * Adds the endpoint to WooCommerce's query vars.
	 *
	 * @since 1.0.0
	 * @param array<string, string> $vars Query vars.
	 * @return array<string, string>
	 */
	public function query_vars( $vars ) {
		$vars[ self::slug() ] = self::slug();
		return $vars;
	}

	/**
	 * Adds "Wallet" to the account menu, before "Account details" or "Log out".
	 *
	 * @since 1.0.0
	 * @param array<string, string> $items Menu items.
	 * @return array<string, string>
	 */
	public function menu_item( $items ) {
		$label = __( 'Wallet', 'ollet-wallet-for-woocommerce' );
		$new   = array();
		$added = false;
		foreach ( $items as $key => $item ) {
			if ( ! $added && in_array( $key, array( 'edit-account', 'customer-logout' ), true ) ) {
				$new[ self::slug() ] = $label;
				$added               = true;
			}
			$new[ $key ] = $item;
		}
		if ( ! $added ) {
			$new[ self::slug() ] = $label;
		}
		return $new;
	}

	/**
	 * Page title.
	 *
	 * @since 1.0.0
	 */
	public function title(): string {
		return __( 'Wallet', 'ollet-wallet-for-woocommerce' );
	}

	/**
	 * Loads the front-end assets on the wallet page only.
	 *
	 * @since 1.0.0
	 */
	public function enqueue(): void {
		if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( self::slug() ) ) {
			return;
		}
		$version = file_exists( OLLET_PATH . 'assets/css/frontend.css' ) ? (string) filemtime( OLLET_PATH . 'assets/css/frontend.css' ) : OLLET_VERSION;
		wp_enqueue_style( 'ollet-frontend', OLLET_URL . 'assets/css/frontend.css', array(), $version );
		wp_style_add_data( 'ollet-frontend', 'rtl', 'replace' );

		$asset_file = OLLET_PATH . 'assets/js/frontend.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array(
			'dependencies' => array(),
			'version'      => OLLET_VERSION,
		);
		wp_enqueue_script( 'ollet-frontend', OLLET_URL . 'assets/js/frontend.js', (array) $asset['dependencies'], (string) $asset['version'], true );
	}

	/**
	 * Renders the wallet page.
	 *
	 * @since 1.0.0
	 */
	public function render(): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}

		$summary = $this->accounts->summary( $user_id );
		$account = $summary['account'];
		$scale   = $summary['currency']->scale();

		// Read-only view parameters; no state is changed by this request.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$filter = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$before = isset( $_GET['before'] ) ? absint( $_GET['before'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$direction = in_array( $filter, array( Entry::CREDIT, Entry::DEBIT ), true ) ? $filter : null;

		$entries = array();
		$more    = false;
		if ( $account ) {
			$entries = $this->entries->for_account( $account->id, self::PER_PAGE + 1, $before > 0 ? $before : null, $direction );
			$more    = count( $entries ) > self::PER_PAGE;
			$entries = array_slice( $entries, 0, self::PER_PAGE );
		}

		$can_top_up = $this->topups->can_top_up( $user_id );
		$limits     = $this->topups->limits( $user_id );

		Format::template(
			'myaccount/wallet.php',
			array(
				'summary'     => $summary,
				'account'     => $account,
				'scale'       => $scale,
				'fund_labels' => $this->fund_types->all(),
				'reasons'     => $this->reasons,
				'entries'     => $entries,
				'holds'       => $account ? $this->holds->active_for_account( $account->id ) : array(),
				'filter'      => (string) $direction,
				'before'      => $before,
				'next_cursor' => $more ? end( $entries )->id : 0,
				'can_top_up'  => true === $can_top_up,
				'topup_error' => is_wp_error( $can_top_up ) ? $can_top_up->get_error_message() : '',
				'presets'     => $this->settings->presets( $summary['currency'] ),
				'limits'      => $limits,
				'topup_url'   => self::url(),
			)
		);
	}
}
