<?php
/**
 * Audit log.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Records privileged non-money actions (status changes, reconciliation, settings, exports).
 *
 * Money movements are recorded in the ledger, not here.
 *
 * @since 1.0.0
 */
class AuditLog {

	/**
	 * Database helper.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param Database $db     Database helper.
	 * @param Clock    $clock  Clock.
	 * @param Logger   $logger Logger.
	 */
	public function __construct( Database $db, Clock $clock, Logger $logger ) {
		$this->db     = $db;
		$this->clock  = $clock;
		$this->logger = $logger;
	}

	/**
	 * Writes an audit record. Never throws: auditing must not break the audited action.
	 *
	 * @since 1.0.0
	 * @param string               $action      Action slug, e.g. "account_status_changed".
	 * @param string               $object_type Object type, e.g. "account".
	 * @param int|null             $object_id   Object id.
	 * @param array<string, mixed> $context     Extra details (JSON encoded).
	 * @param int|null             $actor_id    Acting user; defaults to the current user.
	 */
	public function record( string $action, string $object_type = '', ?int $object_id = null, array $context = array(), ?int $actor_id = null ): void {
		if ( null === $actor_id ) {
			$actor_id = get_current_user_id();
		}

		try {
			$this->db->insert(
				$this->db->table( 'audit_log' ),
				array(
					'actor_user_id' => $actor_id > 0 ? $actor_id : null,
					'action'        => substr( $action, 0, 64 ),
					'object_type'   => substr( $object_type, 0, 32 ),
					'object_id'     => $object_id,
					'context'       => array() === $context ? null : (string) wp_json_encode( $context ),
					'created_at'    => $this->clock->now(),
				)
			);
		} catch ( DatabaseException $e ) {
			$this->logger->error( 'Audit log write failed.', array( 'action' => $action ) );
		}
	}
}
