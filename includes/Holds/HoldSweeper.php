<?php
/**
 * Hold sweeper.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Holds;

use OlletWalletForWooCommerce\Support\Hookable;

defined( 'ABSPATH' ) || exit;

/**
 * Expires stale holds on a schedule (Action Scheduler) so reserved funds are never stuck.
 *
 * @since 1.0.0
 */
final class HoldSweeper implements Hookable {

	const ACTION   = 'ollet_sweep_holds';
	const GROUP    = 'ollet';
	const INTERVAL = 900;
	const BATCH    = 100;

	/**
	 * Hold repository.
	 *
	 * @var HoldRepository
	 */
	private HoldRepository $holds;

	/**
	 * Hold service.
	 *
	 * @var HoldService
	 */
	private HoldService $service;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param HoldRepository $holds   Hold repository.
	 * @param HoldService    $service Hold service.
	 */
	public function __construct( HoldRepository $holds, HoldService $service ) {
		$this->holds   = $holds;
		$this->service = $service;
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'schedule' ), 20 );
		add_action( self::ACTION, array( $this, 'sweep' ) );
	}

	/**
	 * Ensures the recurring sweep is scheduled.
	 *
	 * @since 1.0.0
	 */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::ACTION, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::ACTION, array(), self::GROUP, true );
		}
	}

	/**
	 * Expires one batch of holds whose expiry time has passed.
	 *
	 * @since 1.0.0
	 * @return int Number of holds expired.
	 */
	public function sweep(): int {
		$expired = 0;
		foreach ( $this->holds->expired_ids( self::BATCH ) as $hold_id ) {
			$hold = $this->holds->find( $hold_id );
			if ( null === $hold ) {
				continue;
			}

			/**
			 * Filters whether an overdue hold should be expired now.
			 *
			 * Return false to keep the funds reserved, e.g. while the order is still awaiting payment.
			 *
			 * @since 1.0.0
			 * @param bool $expire Whether to expire the hold.
			 * @param Hold $hold   The overdue hold.
			 */
			if ( ! apply_filters( 'ollet_hold_should_expire', true, $hold ) ) {
				continue;
			}

			$result = $this->service->release( $hold_id, Hold::STATUS_EXPIRED );
			if ( ! is_wp_error( $result ) && Hold::STATUS_EXPIRED === $result->status ) {
				++$expired;
			}
		}
		return $expired;
	}
}
