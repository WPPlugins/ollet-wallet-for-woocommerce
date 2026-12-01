<?php
/**
 * Extension registry.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Extension;

use OlletWalletForWooCommerce\Container;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts compatible extensions and refuses incompatible ones with a notice, never a fatal.
 *
 * @since 1.0.0
 */
final class Registry {

	/**
	 * Accepted extensions keyed by id.
	 *
	 * @var array<string, ExtensionInterface>
	 */
	private array $extensions = array();

	/**
	 * Refused extensions: id => required API version.
	 *
	 * @var array<string, string>
	 */
	private array $refused = array();

	/**
	 * Extension API version provided by this plugin.
	 *
	 * @var string
	 */
	private string $api_version;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string $api_version Extension API version provided, normally OLLET_API_VERSION.
	 */
	public function __construct( string $api_version ) {
		$this->api_version = $api_version;
	}

	/**
	 * Whether an extension requiring the given API version can run on the provided one.
	 *
	 * Compatible means: same major version, and the provided version is not older.
	 *
	 * @since 1.0.0
	 * @param string $provided Version provided by Ollet.
	 * @param string $required Version required by the extension.
	 */
	public static function is_compatible( string $provided, string $required ): bool {
		if ( 1 !== preg_match( '/^\d+\.\d+\.\d+$/', $required ) ) {
			return false;
		}
		return (int) $provided === (int) $required && version_compare( $provided, $required, '>=' );
	}

	/**
	 * Adds an extension. Returns false when it is refused (duplicate id or incompatible API).
	 *
	 * @since 1.0.0
	 * @param ExtensionInterface $extension Extension.
	 */
	public function add( ExtensionInterface $extension ): bool {
		$id = $extension->id();
		if ( '' === $id || isset( $this->extensions[ $id ] ) ) {
			return false;
		}
		if ( ! self::is_compatible( $this->api_version, $extension->required_api_version() ) ) {
			$this->refused[ $id ] = $extension->required_api_version();
			return false;
		}
		$this->extensions[ $id ] = $extension;
		return true;
	}

	/**
	 * Whether an extension is active.
	 *
	 * @since 1.0.0
	 * @param string $id Extension id.
	 */
	public function has( string $id ): bool {
		return isset( $this->extensions[ $id ] );
	}

	/**
	 * Lets every accepted extension register its services.
	 *
	 * @since 1.0.0
	 * @param Container $container Service container.
	 */
	public function register_all( Container $container ): void {
		foreach ( $this->extensions as $extension ) {
			$extension->register( $container );
		}
	}

	/**
	 * Boots every accepted extension.
	 *
	 * @since 1.0.0
	 */
	public function boot_all(): void {
		foreach ( $this->extensions as $extension ) {
			$extension->boot();
		}
	}

	/**
	 * Tells administrators which extensions were refused and why.
	 *
	 * @since 1.0.0
	 */
	public function render_notices(): void {
		if ( array() === $this->refused || ! current_user_can( 'activate_plugins' ) || ! \OlletWalletForWooCommerce\Support\NoticeScreen::is_allowed() ) {
			return;
		}
		foreach ( $this->refused as $id => $required ) {
			echo '<div class="notice notice-warning"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: extension id, 2: required API version, 3: available API version. */
					__( 'The Ollet extension "%1$s" was not loaded: it requires Ollet extension API %2$s, but this version of Ollet provides %3$s. Please update both plugins.', 'ollet-wallet-for-woocommerce' ),
					$id,
					$required,
					$this->api_version
				)
			);
			echo '</p></div>';
		}
	}
}
