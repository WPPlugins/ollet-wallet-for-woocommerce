<?php
/**
 * Tiny service container.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Lazily builds and shares services. Extensions (Ollet Pro) register their own services here.
 *
 * @since 1.0.0
 */
final class Container {

	/**
	 * Service factories keyed by id.
	 *
	 * @var array<string, callable>
	 */
	private array $factories = array();

	/**
	 * Built services keyed by id.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Ids currently being resolved, used to detect circular dependencies.
	 *
	 * @var array<string, bool>
	 */
	private array $resolving = array();

	/**
	 * Registers a shared service factory. The factory receives the container.
	 *
	 * @since 1.0.0
	 * @param string   $id      Service id (usually the class name).
	 * @param callable $factory Factory returning the service.
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Whether a service is registered.
	 *
	 * @since 1.0.0
	 * @param string $id Service id.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Returns a service, building it on first use.
	 *
	 * @since 1.0.0
	 * @param string $id Service id.
	 * @return mixed
	 * @throws \RuntimeException When the service is unknown or has a circular dependency.
	 */
	public function get( string $id ) {
		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}
		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \RuntimeException( sprintf( 'Ollet service "%s" is not registered.', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing message, never output.
		}
		if ( isset( $this->resolving[ $id ] ) ) {
			throw new \RuntimeException( sprintf( 'Circular dependency while resolving Ollet service "%s".', $id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing message, never output.
		}

		$this->resolving[ $id ] = true;
		try {
			$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
		} finally {
			unset( $this->resolving[ $id ] );
		}

		return $this->instances[ $id ];
	}
}
