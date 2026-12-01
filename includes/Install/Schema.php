<?php
/**
 * Database schema.
 *
 * @package OlletWalletForWooCommerce
 */

declare( strict_types=1 );

namespace OlletWalletForWooCommerce\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Table definitions. Money columns are signed BIGINT minor units; all tables are InnoDB.
 *
 * @since 1.0.0
 */
final class Schema {

	const TABLES = array( 'accounts', 'balances', 'ledger', 'ledger_meta', 'holds', 'audit_log' );

	/**
	 * Full table names for the current site, keyed by short name.
	 *
	 * @since 1.0.0
	 * @return array<string, string>
	 */
	public static function table_names(): array {
		global $wpdb;
		$names = array();
		foreach ( self::TABLES as $table ) {
			$names[ $table ] = $wpdb->prefix . 'ollet_' . $table;
		}
		return $names;
	}

	/**
	 * CREATE TABLE statements in dbDelta format.
	 *
	 * @since 1.0.0
	 */
	public static function sql(): string {
		global $wpdb;

		$t       = self::table_names();
		$collate = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : '';

		return "
CREATE TABLE {$t['accounts']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL,
  currency char(3) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  balance_minor bigint(20) NOT NULL DEFAULT 0,
  held_minor bigint(20) NOT NULL DEFAULT 0,
  version bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY user_currency (user_id,currency),
  KEY status (status)
) ENGINE=InnoDB $collate;
CREATE TABLE {$t['balances']} (
  account_id bigint(20) unsigned NOT NULL,
  fund_type varchar(32) NOT NULL,
  balance_minor bigint(20) NOT NULL DEFAULT 0,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (account_id,fund_type)
) ENGINE=InnoDB $collate;
CREATE TABLE {$t['ledger']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  txn_id char(32) NOT NULL,
  account_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  currency char(3) NOT NULL,
  direction varchar(6) NOT NULL,
  amount_minor bigint(20) NOT NULL,
  fund_type varchar(32) NOT NULL,
  reason varchar(40) NOT NULL,
  balance_after_minor bigint(20) NOT NULL,
  fund_balance_after_minor bigint(20) NOT NULL,
  source_type varchar(32) NOT NULL DEFAULT 'system',
  source_id bigint(20) unsigned DEFAULT NULL,
  idempotency_key varchar(191) DEFAULT NULL,
  reverses_entry_id bigint(20) unsigned DEFAULT NULL,
  actor_user_id bigint(20) unsigned DEFAULT NULL,
  note varchar(255) DEFAULT NULL,
  internal_note text DEFAULT NULL,
  created_at datetime(6) NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  UNIQUE KEY reverses_entry_id (reverses_entry_id),
  KEY txn_id (txn_id),
  KEY account_entry (account_id,id),
  KEY user_created (user_id,created_at),
  KEY source (source_type,source_id),
  KEY reason_created (reason,created_at)
) ENGINE=InnoDB $collate;
CREATE TABLE {$t['ledger_meta']} (
  meta_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  entry_id bigint(20) unsigned NOT NULL,
  meta_key varchar(191) NOT NULL,
  meta_value longtext DEFAULT NULL,
  PRIMARY KEY  (meta_id),
  KEY entry_id (entry_id),
  KEY meta_key (meta_key(32))
) ENGINE=InnoDB $collate;
CREATE TABLE {$t['holds']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  account_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  currency char(3) NOT NULL,
  amount_minor bigint(20) NOT NULL,
  allocation longtext DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  idempotency_key varchar(191) NOT NULL,
  capture_txn_id char(32) DEFAULT NULL,
  expires_at datetime NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  KEY account_status (account_id,status),
  KEY order_id (order_id),
  KEY status_expires (status,expires_at)
) ENGINE=InnoDB $collate;
CREATE TABLE {$t['audit_log']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  actor_user_id bigint(20) unsigned DEFAULT NULL,
  action varchar(64) NOT NULL,
  object_type varchar(32) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned DEFAULT NULL,
  context longtext DEFAULT NULL,
  ip_hash varchar(64) DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY action_created (action,created_at),
  KEY object (object_type,object_id)
) ENGINE=InnoDB $collate;
";
	}

	/**
	 * Creates or updates all tables.
	 *
	 * @since 1.0.0
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::sql() );
	}

	/**
	 * Verifies that every Ollet table exists and uses a transactional engine (InnoDB).
	 *
	 * @since 1.0.0
	 * @return array{transactional:bool,missing:string[],non_innodb:string[]}
	 */
	public static function verify(): array {
		global $wpdb;

		$missing    = array();
		$non_innodb = array();
		foreach ( self::table_names() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema inspection of custom tables; must not be cached.
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );
			if ( ! is_array( $status ) ) {
				$missing[] = $table;
				continue;
			}
			$engine = isset( $status['Engine'] ) ? strtolower( (string) $status['Engine'] ) : '';
			if ( 'innodb' !== $engine ) {
				$non_innodb[] = $table;
			}
		}

		return array(
			'transactional' => array() === $missing && array() === $non_innodb,
			'missing'       => $missing,
			'non_innodb'    => $non_innodb,
		);
	}
}
