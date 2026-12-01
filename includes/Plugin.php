<?php
/**
 * Plugin composition root.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce;

use OlletWalletForWooCommerce\Accounts\AccountRepository;
use OlletWalletForWooCommerce\Admin\Actions;
use OlletWalletForWooCommerce\Admin\AdminPage;
use OlletWalletForWooCommerce\Admin\OrderMetaBox;
use OlletWalletForWooCommerce\Admin\Screens;
use OlletWalletForWooCommerce\Admin\UserProfile;
use OlletWalletForWooCommerce\Compat\Features;
use OlletWalletForWooCommerce\Compat\SystemStatus;
use OlletWalletForWooCommerce\Emails\Notifications;
use OlletWalletForWooCommerce\Frontend\MyAccount;
use OlletWalletForWooCommerce\Gateway\GatewayModule;
use OlletWalletForWooCommerce\Ledger\ScheduledReconciliation;
use OlletWalletForWooCommerce\Orders\OrderPayments;
use OlletWalletForWooCommerce\Privacy\Privacy;
use OlletWalletForWooCommerce\Rest\RestApi;
use OlletWalletForWooCommerce\TopUp\TopUpCart;
use OlletWalletForWooCommerce\TopUp\TopUpFulfilment;
use OlletWalletForWooCommerce\TopUp\TopUpProduct;
use OlletWalletForWooCommerce\Accounts\AccountService;
use OlletWalletForWooCommerce\Cli\Commands;
use OlletWalletForWooCommerce\Extension\Registry;
use OlletWalletForWooCommerce\Holds\HoldRepository;
use OlletWalletForWooCommerce\Holds\HoldService;
use OlletWalletForWooCommerce\Holds\HoldSweeper;
use OlletWalletForWooCommerce\Install\Installer;
use OlletWalletForWooCommerce\Ledger\EntryRepository;
use OlletWalletForWooCommerce\Ledger\FundTypes;
use OlletWalletForWooCommerce\Ledger\LedgerService;
use OlletWalletForWooCommerce\Ledger\Reasons;
use OlletWalletForWooCommerce\Ledger\Reconciler;
use OlletWalletForWooCommerce\Money\CurrencyRegistry;
use OlletWalletForWooCommerce\Support\AuditLog;
use OlletWalletForWooCommerce\Support\Clock;
use OlletWalletForWooCommerce\Support\Database;
use OlletWalletForWooCommerce\Support\Hookable;
use OlletWalletForWooCommerce\Support\Logger;
use OlletWalletForWooCommerce\Support\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The main plugin class.
 *
 * Created once from the main plugin file with Plugin::create( __FILE__, $version ). The
 * constructor defines the constants, loads the global helpers and registers the hooks;
 * boot() wires the services together on `plugins_loaded` once WooCommerce is available.
 *
 * @since 1.0.0
 * @package OlletWalletForWooCommerce
 */
class Plugin {

	/**
	 * Version of the extension API offered to add-ons such as Ollet Pro.
	 *
	 * Bump the minor version when the API gains something, the major version when it breaks.
	 *
	 * @var string
	 * @since 1.0.2
	 */
	const API_VERSION = '1.0.0';

	/**
	 * Plugin file path.
	 *
	 * @var string
	 * @since 1.0.2
	 */
	protected $file;

	/**
	 * Plugin version.
	 *
	 * @var string
	 * @since 1.0.2
	 */
	protected $version = '1.0.0';

	/**
	 * The single instance of the class.
	 *
	 * @var static|null
	 * @since 1.0.0
	 */
	protected static $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Whether the plugin is fully running (requirements met).
	 *
	 * @var bool
	 */
	private bool $active = false;

	/**
	 * Gets the single instance of the class, creating it on the first call.
	 *
	 * @since 1.0.2
	 * @param string $file    The plugin file path.
	 * @param string $version The plugin version.
	 * @return static
	 */
	final public static function create( $file, $version = '1.0.0' ) {
		if ( null === self::$instance ) {
			self::$instance = new static( $file, $version );
		}

		return self::$instance;
	}

	/**
	 * Returns the plugin instance created by create().
	 *
	 * @since 1.0.0
	 * @throws \LogicException When called before Plugin::create().
	 * @return static
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			throw new \LogicException( 'Ollet has not been created yet: call Plugin::create() from the main plugin file first.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing message, never output.
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * @since 1.0.2
	 * @param string $file    The plugin file path.
	 * @param string $version The plugin version.
	 */
	protected function __construct( $file, $version ) {
		$this->file      = $file;
		$this->version   = $version;
		$this->container = new Container();
		$this->define_constants();
		$this->includes();
		$this->init_hooks();
	}

	/**
	 * Define plugin constants.
	 *
	 * @since 1.0.2
	 * @return void
	 */
	protected function define_constants() {
		// Define the plugin version.
		if ( ! defined( 'OLLET_VERSION' ) ) {
			define( 'OLLET_VERSION', $this->version );
		}

		// Define the extension API version offered to add-ons.
		if ( ! defined( 'OLLET_API_VERSION' ) ) {
			define( 'OLLET_API_VERSION', self::API_VERSION );
		}

		// Define the plugin file.
		if ( ! defined( 'OLLET_FILE' ) ) {
			define( 'OLLET_FILE', $this->file );
		}

		// Define the plugin path.
		if ( ! defined( 'OLLET_PATH' ) ) {
			define( 'OLLET_PATH', plugin_dir_path( OLLET_FILE ) );
		}

		// Define the plugin URL.
		if ( ! defined( 'OLLET_URL' ) ) {
			define( 'OLLET_URL', plugin_dir_url( OLLET_FILE ) );
		}

		// Define the plugin basename.
		if ( ! defined( 'OLLET_BASENAME' ) ) {
			define( 'OLLET_BASENAME', plugin_basename( OLLET_FILE ) );
		}
	}

	/**
	 * Include the required files.
	 *
	 * @since 1.0.2
	 * @return void
	 */
	protected function includes() {
		require_once OLLET_PATH . 'includes/functions.php';
	}

	/**
	 * Initialize the plugin hooks.
	 *
	 * @since 1.0.2
	 * @return void
	 */
	protected function init_hooks() {
		register_activation_hook( OLLET_FILE, array( Installer::class, 'activate' ) );
		register_deactivation_hook( OLLET_FILE, array( Installer::class, 'deactivate' ) );
		add_action( 'before_woocommerce_init', array( Features::class, 'declare_compatibility' ) );

		// Boot after WooCommerce, which loads on `plugins_loaded` priority 10 at the latest.
		add_action( 'plugins_loaded', array( $this, 'boot' ), 20 );
	}

	/**
	 * Plugin version.
	 *
	 * @since 1.0.2
	 * @return string
	 */
	public function get_version() {
		return $this->version;
	}

	/**
	 * Plugin file path.
	 *
	 * @since 1.0.2
	 * @return string
	 */
	public function get_file() {
		return $this->file;
	}

	/**
	 * Service container.
	 *
	 * @since 1.0.0
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Shortcut for container()->get().
	 *
	 * @since 1.0.0
	 * @param string $id Service id (class name).
	 * @return mixed
	 */
	public function get( string $id ) {
		return $this->container->get( $id );
	}

	/**
	 * Whether Ollet is running (all requirements met).
	 *
	 * @since 1.0.0
	 */
	public function is_active(): bool {
		return $this->active;
	}

	/**
	 * Boots the plugin. Runs once, on `plugins_loaded`.
	 *
	 * @since 1.0.0
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$requirements = new Requirements();
		if ( ! $requirements->is_met() ) {
			add_action( 'admin_notices', array( $requirements, 'render_notice' ) );
			return;
		}

		$this->register_services();

		$hookables = array(
			Installer::class,
			HoldSweeper::class,
			ScheduledReconciliation::class,
			TopUpProduct::class,
			TopUpCart::class,
			TopUpFulfilment::class,
			OrderPayments::class,
			GatewayModule::class,
			MyAccount::class,
			Notifications::class,
			RestApi::class,
			Privacy::class,
			SystemStatus::class,
			AdminPage::class,
			Actions::class,
			OrderMetaBox::class,
			UserProfile::class,
		);
		foreach ( $hookables as $hookable ) {
			$service = $this->container->get( $hookable );
			if ( $service instanceof Hookable ) {
				$service->register();
			}
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'ollet', $this->container->get( Commands::class ) );
		}

		$this->active = true;

		/**
		 * Fires when Ollet has booted and its services are available.
		 *
		 * @since 1.0.0
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'ollet_loaded', $this );

		$registry = $this->container->get( Registry::class );

		/**
		 * Fires so that add-ons can register themselves as Ollet extensions.
		 *
		 * @since 1.0.0
		 * @param Registry $registry Extension registry; call $registry->add( $extension ).
		 */
		do_action( 'ollet_register_extensions', $registry );

		$registry->register_all( $this->container );
		add_action( 'init', array( $registry, 'boot_all' ), 5 );
		add_action( 'admin_notices', array( $registry, 'render_notices' ) );
	}

	/**
	 * Registers the core services. Factories run lazily, on first use.
	 */
	private function register_services(): void {
		$c = $this->container;

		$c->set(
			Database::class,
			static function () {
				global $wpdb;
				return new Database( $wpdb );
			}
		);
		$c->set(
			Clock::class,
			static function () {
				return new Clock();
			}
		);
		$c->set(
			Logger::class,
			static function () {
				return new Logger();
			}
		);
		$c->set(
			Settings::class,
			static function () {
				return new Settings();
			}
		);
		$c->set(
			CurrencyRegistry::class,
			static function () {
				return new CurrencyRegistry();
			}
		);
		$c->set(
			FundTypes::class,
			static function () {
				return new FundTypes();
			}
		);
		$c->set(
			Reasons::class,
			static function () {
				return new Reasons();
			}
		);
		$c->set(
			AuditLog::class,
			static function ( Container $c ) {
				return new AuditLog( $c->get( Database::class ), $c->get( Clock::class ), $c->get( Logger::class ) );
			}
		);
		$c->set(
			AccountRepository::class,
			static function ( Container $c ) {
				return new AccountRepository( $c->get( Database::class ), $c->get( Clock::class ) );
			}
		);
		$c->set(
			EntryRepository::class,
			static function ( Container $c ) {
				return new EntryRepository( $c->get( Database::class ) );
			}
		);
		$c->set(
			HoldRepository::class,
			static function ( Container $c ) {
				return new HoldRepository( $c->get( Database::class ), $c->get( Clock::class ) );
			}
		);
		$c->set(
			AccountService::class,
			static function ( Container $c ) {
				return new AccountService( $c->get( AccountRepository::class ), $c->get( CurrencyRegistry::class ), $c->get( FundTypes::class ), $c->get( Database::class ), $c->get( AuditLog::class ) );
			}
		);
		$c->set(
			LedgerService::class,
			static function ( Container $c ) {
				return new LedgerService(
					$c->get( Database::class ),
					$c->get( AccountService::class ),
					$c->get( AccountRepository::class ),
					$c->get( EntryRepository::class ),
					$c->get( HoldRepository::class ),
					$c->get( FundTypes::class ),
					$c->get( Reasons::class ),
					$c->get( CurrencyRegistry::class ),
					$c->get( Settings::class ),
					$c->get( Clock::class ),
					$c->get( Logger::class )
				);
			}
		);
		$c->set(
			HoldService::class,
			static function ( Container $c ) {
				return new HoldService(
					$c->get( Database::class ),
					$c->get( HoldRepository::class ),
					$c->get( AccountRepository::class ),
					$c->get( AccountService::class ),
					$c->get( LedgerService::class ),
					$c->get( CurrencyRegistry::class ),
					$c->get( Settings::class ),
					$c->get( Clock::class ),
					$c->get( Logger::class )
				);
			}
		);
		$c->set(
			HoldSweeper::class,
			static function ( Container $c ) {
				return new HoldSweeper( $c->get( HoldRepository::class ), $c->get( HoldService::class ) );
			}
		);
		$c->set(
			Reconciler::class,
			static function ( Container $c ) {
				return new Reconciler( $c->get( Database::class ), $c->get( AccountRepository::class ), $c->get( HoldRepository::class ), $c->get( AuditLog::class ) );
			}
		);
		$c->set(
			Installer::class,
			static function () {
				return new Installer();
			}
		);
		$c->set(
			Registry::class,
			static function () {
				return new Registry( OLLET_API_VERSION );
			}
		);
		$c->set(
			ScheduledReconciliation::class,
			static function ( Container $c ) {
				return new ScheduledReconciliation( $c->get( Reconciler::class ), $c->get( Settings::class ) );
			}
		);
		$c->set(
			TopUpProduct::class,
			static function () {
				return new TopUpProduct();
			}
		);
		$c->set(
			TopUpCart::class,
			static function ( Container $c ) {
				return new TopUpCart( $c->get( TopUpProduct::class ), $c->get( AccountService::class ), $c->get( CurrencyRegistry::class ), $c->get( Settings::class ) );
			}
		);
		$c->set(
			TopUpFulfilment::class,
			static function ( Container $c ) {
				return new TopUpFulfilment(
					$c->get( LedgerService::class ),
					$c->get( EntryRepository::class ),
					$c->get( AccountRepository::class ),
					$c->get( CurrencyRegistry::class ),
					$c->get( TopUpProduct::class ),
					$c->get( AuditLog::class ),
					$c->get( Logger::class )
				);
			}
		);
		$c->set(
			OrderPayments::class,
			static function ( Container $c ) {
				return new OrderPayments( $c->get( LedgerService::class ), $c->get( EntryRepository::class ), $c->get( CurrencyRegistry::class ), $c->get( Settings::class ) );
			}
		);
		$c->set(
			GatewayModule::class,
			static function () {
				return new GatewayModule();
			}
		);
		$c->set(
			MyAccount::class,
			static function ( Container $c ) {
				return new MyAccount(
					$c->get( AccountService::class ),
					$c->get( EntryRepository::class ),
					$c->get( HoldRepository::class ),
					$c->get( TopUpCart::class ),
					$c->get( FundTypes::class ),
					$c->get( Reasons::class ),
					$c->get( CurrencyRegistry::class ),
					$c->get( Settings::class )
				);
			}
		);
		$c->set(
			Notifications::class,
			static function () {
				return new Notifications();
			}
		);
		$c->set(
			RestApi::class,
			static function ( Container $c ) {
				return new RestApi(
					$c->get( AccountService::class ),
					$c->get( AccountRepository::class ),
					$c->get( EntryRepository::class ),
					$c->get( HoldRepository::class ),
					$c->get( LedgerService::class ),
					$c->get( Reconciler::class ),
					$c->get( FundTypes::class ),
					$c->get( Reasons::class ),
					$c->get( CurrencyRegistry::class )
				);
			}
		);
		$c->set(
			Privacy::class,
			static function ( Container $c ) {
				return new Privacy( $c->get( AccountService::class ), $c->get( EntryRepository::class ), $c->get( Database::class ), $c->get( FundTypes::class ), $c->get( Reasons::class ) );
			}
		);
		$c->set(
			SystemStatus::class,
			static function () {
				return new SystemStatus();
			}
		);
		$c->set(
			Screens::class,
			static function ( Container $c ) {
				return new Screens(
					$c->get( AccountService::class ),
					$c->get( AccountRepository::class ),
					$c->get( EntryRepository::class ),
					$c->get( HoldRepository::class ),
					$c->get( FundTypes::class ),
					$c->get( Reasons::class ),
					$c->get( CurrencyRegistry::class ),
					$c->get( Settings::class ),
					$c->get( TopUpProduct::class )
				);
			}
		);
		$c->set(
			AdminPage::class,
			static function ( Container $c ) {
				return new AdminPage( $c->get( Screens::class ) );
			}
		);
		$c->set(
			Actions::class,
			static function ( Container $c ) {
				return new Actions(
					$c->get( LedgerService::class ),
					$c->get( AccountService::class ),
					$c->get( AccountRepository::class ),
					$c->get( EntryRepository::class ),
					$c->get( Reconciler::class ),
					$c->get( FundTypes::class ),
					$c->get( CurrencyRegistry::class ),
					$c->get( Settings::class ),
					$c->get( OrderPayments::class ),
					$c->get( AuditLog::class )
				);
			}
		);
		$c->set(
			OrderMetaBox::class,
			static function ( Container $c ) {
				return new OrderMetaBox( $c->get( EntryRepository::class ), $c->get( OrderPayments::class ), $c->get( TopUpFulfilment::class ), $c->get( CurrencyRegistry::class ), $c->get( Reasons::class ) );
			}
		);
		$c->set(
			UserProfile::class,
			static function ( Container $c ) {
				return new UserProfile( $c->get( AccountService::class ), $c->get( AuditLog::class ) );
			}
		);
		$c->set(
			Commands::class,
			static function ( Container $c ) {
				return new Commands(
					$c->get( AccountService::class ),
					$c->get( LedgerService::class ),
					$c->get( EntryRepository::class ),
					$c->get( Reconciler::class ),
					$c->get( CurrencyRegistry::class ),
					$c->get( FundTypes::class )
				);
			}
		);
	}
}
