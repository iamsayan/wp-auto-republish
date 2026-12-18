<?php
/**
 * Self-heal for the plugin's own durable tables.
 *
 * The host class defines the constants SCHEMA (int) and SCHEMA_OPTION, the
 * static property `$table_ok` (bool[] keyed by table name, so
 * switch_to_blog() loops get a per-site answer) and the static methods
 * table() and install() (dbDelta; it must unset `$table_ok[ table() ]`).
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * TableSelfHeal trait.
 */
trait TableSelfHeal {

	/**
	 * Create or upgrade the table when it is missing or its schema is old.
	 *
	 * Self-heal for upgrades that never fire the activation hook (WP
	 * auto-updates, WP-CLI and FTP upgrades) and for a table dropped by a
	 * host-level cleanup: without the table every write fails silently.
	 *
	 * Runs on every `init` (Coordinator::boot()). Front-end and REST
	 * requests trust the autoloaded SCHEMA_OPTION marker instead of a SHOW
	 * TABLES query each time; admin, WP-Cron and WP-CLI requests (where the
	 * engine actually runs) still verify the table, so a dropped table is
	 * recreated there. A SCHEMA bump re-runs install() (dbDelta) once, so
	 * new columns and indexes reach existing tables.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		$verify  = \is_admin() || \wp_doing_cron() || ( \defined( 'WP_CLI' ) && WP_CLI );
		$current = self::SCHEMA === (int) \get_option( self::SCHEMA_OPTION );

		if ( ! $verify && $current ) {
			self::$table_ok[ self::table() ] = true;

			return;
		}

		if ( ! $current || ! self::table_exists() ) {
			self::install();
		}

		if ( ! $current && self::table_exists() ) {
			\update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
		}
	}

	/**
	 * Whether the table exists (checked once per request).
	 *
	 * @return bool
	 */
	public static function table_exists() {
		$table = self::table();

		if ( ! isset( self::$table_ok[ $table ] ) ) {
			global $wpdb;

			self::$table_ok[ $table ] = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
		}

		return self::$table_ok[ $table ];
	}
}
