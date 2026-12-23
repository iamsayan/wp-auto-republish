<?php
/**
 * Durable schedule state — the single source of truth.
 *
 * One row per schedulable object (post or rule) in the dedicated
 * `rvp_schedules` table. Action Scheduler actions are derived
 * notifications: if an action is lost, duplicated, or AS is unavailable,
 * the row survives and the reconciler restores consistency.
 *
 * States:
 *   active  — armed in persistent storage; an AS action may or may not exist.
 *   queued  — an AS action has been created and recorded (action_id > 0).
 *   running — claimed by a worker under a lease.
 *   idle    — one-shot finished or object never armed.
 *   paused  — user-paused; never reconciled into an action.
 *   failed  — retry attempts exhausted.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Engine
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * ScheduleStore class.
 */
final class ScheduleStore {

	use TableSelfHeal;

	const TABLE = 'rvp_schedules';

	/**
	 * Autoloaded "table verified" marker read by maybe_upgrade().
	 */
	const SCHEMA_OPTION = 'rvp_schedules_schema';

	/**
	 * Marker value. Earlier versions stored '2' with autoload off and never
	 * read it; 3 is the first value maybe_upgrade() trusts (writing it also
	 * turns autoload on, so reading it costs no query).
	 */
	const SCHEMA = 3;

	const STATE_META = 'wpar_schedule_state';

	const ACTIVE  = 'active';
	const QUEUED  = 'queued';
	const RUNNING = 'running';
	const IDLE    = 'idle';
	const PAUSED  = 'paused';
	const FAILED  = 'failed';

	/**
	 * Cache for table existence within the current request.
	 *
	 * Keyed by table name so switch_to_blog() loops get a per-site answer.
	 *
	 * @var bool[]
	 */
	private static $table_ok = array();

	/**
	 * Rows batch-loaded by prime() for list screens, keyed by "table|type"
	 * then ID (null = no row). Read by row(); emptied by every write in this class.
	 *
	 * @var array
	 */
	private static $primed = array();

	/**
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create (or update) the table schema.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			schedule_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			object_type VARCHAR(20) NOT NULL DEFAULT 'post',
			object_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			state VARCHAR(20) NOT NULL DEFAULT 'active',
			mode VARCHAR(20) NOT NULL DEFAULT 'once',
			run_at_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,
			action_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			attempt TINYINT UNSIGNED NOT NULL DEFAULT 0,
			lease_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,
			source VARCHAR(32) NOT NULL DEFAULT '',
			occurrences INT UNSIGNED NOT NULL DEFAULT 0,
			last_run_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,
			updated_gmt BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (schedule_id),
			UNIQUE KEY object (object_type, object_id),
			KEY state_run (state, run_at_gmt),
			KEY action_id (action_id)
		) {$charset};";

		dbDelta( $sql );

		unset( self::$table_ok[ self::table() ] );
	}

	/**
	 * Get the schedule row for a post (legacy single-arg form).
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return array|null
	 */
	public static function get( $post_id ) {
		return self::row( 'post', (int) $post_id );
	}

	/**
	 * Get the schedule row for an object.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Post or rule ID.
	 *
	 * @return array|null Null when no row exists.
	 */
	public static function row( $object_type, $object_id ) {
		global $wpdb;

		$primed_key = self::table() . '|' . (string) $object_type;
		if ( isset( self::$primed[ $primed_key ] ) && array_key_exists( (int) $object_id, self::$primed[ $primed_key ] ) ) {
			return self::$primed[ $primed_key ][ (int) $object_id ];
		}

		return self::fetch_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE object_type = %s AND object_id = %d LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(string) $object_type,
				(int) $object_id
			)
		);
	}

	/**
	 * Load the rows of many objects with one query, so a list screen's later
	 * row() calls for them (one per list item) cost no query. Only for read
	 * paths that render lists; any write in this class drops the batch.
	 *
	 * @param string $object_type post|rule.
	 * @param int[]  $object_ids  Object IDs.
	 *
	 * @return void
	 */
	public static function prime( $object_type, array $object_ids ) {
		global $wpdb;

		$object_type = self::sanitize_type( $object_type );
		$object_ids  = array_values( array_unique( array_filter( array_map( 'intval', $object_ids ) ) ) );

		if ( empty( $object_ids ) || ! self::table_exists() ) {
			return;
		}

		$found = array();
		foreach ( array_chunk( $object_ids, 500 ) as $chunk ) {
			$rows = self::fetch_rows(
				$wpdb->prepare(
					'SELECT * FROM ' . self::table() . ' WHERE object_type = %s AND object_id IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders
					array_merge( array( $object_type ), $chunk )
				)
			);

			foreach ( $rows as $row ) {
				$found[ (int) $row['object_id'] ] = $row;
			}
		}

		foreach ( $object_ids as $id ) {
			self::$primed[ self::table() . '|' . $object_type ][ $id ] = isset( $found[ $id ] ) ? $found[ $id ] : null;
		}
	}

	/**
	 * Insert the row if absent and merge the provided fields into it.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param array  $fields      Column values to set.
	 *
	 * @return array The resulting row.
	 */
	public static function upsert( $object_type, $object_id, array $fields ) {
		global $wpdb;

		self::$primed = array();

		$object_type = self::sanitize_type( $object_type );
		$object_id   = (int) $object_id;
		$now         = Clock::now();

		// Only the columns the caller actually supplied are merged into an
		// existing row; everything else keeps its stored value (occurrences and
		// last_run_gmt in particular must survive a re-arm).
		$supplied = array_intersect_key( $fields, array_flip( self::columns() ) );

		$row = array_merge(
			array(
				'state'        => self::ACTIVE,
				'mode'         => 'once',
				'run_at_gmt'   => 0,
				'action_id'    => 0,
				'attempt'      => 0,
				'lease_gmt'    => 0,
				'source'       => '',
				'occurrences'  => 0,
				'last_run_gmt' => 0,
			),
			$supplied
		);

		// Single round trip: insert the row, or merge the supplied columns into
		// the existing one. The unique key makes concurrent creation safe and
		// `created_gmt` is preserved on update.
		$updates = array( 'updated_gmt = VALUES(updated_gmt)' );
		foreach ( array_keys( $supplied ) as $column ) {
			$updates[] = "{$column} = VALUES({$column})";
		}

		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::table() . '
					(object_type, object_id, state, mode, run_at_gmt, action_id, attempt, lease_gmt, source, occurrences, last_run_gmt, created_gmt, updated_gmt)
					VALUES (%s, %d, %s, %s, %d, %d, %d, %d, %s, %d, %d, %d, %d)
					ON DUPLICATE KEY UPDATE ' . implode( ', ', $updates ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$object_type,
				$object_id,
				(string) $row['state'],
				(string) $row['mode'],
				(int) $row['run_at_gmt'],
				(int) $row['action_id'],
				(int) $row['attempt'],
				(int) $row['lease_gmt'],
				(string) $row['source'],
				(int) $row['occurrences'],
				(int) $row['last_run_gmt'],
				$now,
				$now
			)
		);

		$saved = self::row( $object_type, $object_id );

		if ( null === $saved ) {
			return array();
		}

		self::sync_state_meta( $object_type, $object_id, $saved['state'] );

		return $saved;
	}

	/**
	 * Writable column names (shared by upsert/update).
	 *
	 * @return string[]
	 */
	private static function columns() {
		return array( 'state', 'mode', 'run_at_gmt', 'action_id', 'attempt', 'lease_gmt', 'source', 'occurrences', 'last_run_gmt' );
	}

	/**
	 * Update specific columns of a row.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param array  $fields      Column values to set.
	 * @param string|array $expect_state Optional: only update when the current
	 *                                   state matches; or (since 2.1.2) an
	 *                                   array of column => value the row must
	 *                                   still hold (compare-and-set). With an
	 *                                   array, an empty array is returned when
	 *                                   the row changed meanwhile.
	 *
	 * @return array The resulting row (empty array when no row matched).
	 */
	public static function update( $object_type, $object_id, array $fields, $expect_state = null ) {
		global $wpdb;

		self::$primed = array();

		$object_type = self::sanitize_type( $object_type );
		$object_id   = (int) $object_id;

		$allowed = self::columns();
		$strings = array( 'state', 'mode', 'source' );
		$sets    = array( 'updated_gmt = %d' );
		$values  = array( Clock::now() );

		foreach ( $fields as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				continue;
			}

			$is_string = in_array( $column, $strings, true );
			$sets[]    = "{$column} = " . ( $is_string ? '%s' : '%d' );
			$values[]  = $is_string ? (string) $value : (int) $value;
		}

		$where    = 'object_type = %s AND object_id = %d';
		$values[] = $object_type;
		$values[] = $object_id;

		$expect = is_array( $expect_state ) ? $expect_state : ( null !== $expect_state ? array( 'state' => $expect_state ) : array() );

		foreach ( $expect as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				continue;
			}

			$is_string = in_array( $column, $strings, true );
			$where    .= " AND {$column} = " . ( $is_string ? '%s' : '%d' );
			$values[]  = $is_string ? (string) $value : (int) $value;
		}

		$affected = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . ' SET ' . implode( ', ', $sets ) . ' WHERE ' . $where, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$values
			)
		);

		$row = self::row( $object_type, $object_id );

		if ( is_array( $expect_state ) && ! $affected ) {
			// Nothing changed: either the row moved on (lost the race) or it
			// already held these values. Only the latter is a success.
			foreach ( $fields as $column => $value ) {
				if ( ! $row || ( isset( $row[ $column ] ) && (string) $row[ $column ] !== (string) $value ) ) {
					return array();
				}
			}

			// A true no-op also means the row matched the expectation: an
			// expected value that differs from the new one cannot have been
			// there (another writer set these values), and an expected
			// column left unchanged must still hold it.
			foreach ( $expect as $column => $value ) {
				if ( array_key_exists( $column, $fields ) ? (string) $fields[ $column ] !== (string) $value : ( isset( $row[ $column ] ) && (string) $row[ $column ] !== (string) $value ) ) {
					return array();
				}
			}
		}

		if ( $row && isset( $fields['state'] ) ) {
			self::sync_state_meta( $object_type, $object_id, $row['state'] );
		}

		return $row ? $row : array();
	}

	/**
	 * Atomically claim a due row for execution.
	 *
	 * The conditional UPDATE is the concurrency boundary: exactly one worker
	 * can flip an armed row into running, so duplicate Action Scheduler
	 * deliveries and concurrent workers cannot double-execute.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 * @param int    $now         Current UTC epoch.
	 * @param int    $lease       Lease duration in seconds.
	 *
	 * @return array|null The claimed row, or null when the claim failed.
	 */
	public static function claim( $object_type, $object_id, $now, $lease ) {
		global $wpdb;

		self::$primed = array();

		$object_type = self::sanitize_type( $object_type );
		$object_id   = (int) $object_id;
		$now         = (int) $now;
		$lease_until = $now + (int) $lease;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . self::table() . '
					SET state = %s, lease_gmt = %d, updated_gmt = %d
					WHERE object_type = %s AND object_id = %d
						AND state IN (%s, %s)
						AND run_at_gmt > 0 AND run_at_gmt <= %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::RUNNING,
				$lease_until,
				$now,
				$object_type,
				$object_id,
				self::ACTIVE,
				self::QUEUED,
				$now
			)
		);

		if ( 0 >= (int) $wpdb->rows_affected ) {
			return null;
		}

		$row = self::row( $object_type, $object_id );

		if ( $row ) {
			self::sync_state_meta( $object_type, $object_id, self::RUNNING );
		}

		return $row;
	}

	/**
	 * Failed rows last written before a time.
	 *
	 * @since 2.1.2
	 *
	 * @param int $before UTC epoch.
	 * @param int $limit  Maximum rows.
	 *
	 * @return array[]
	 */
	public static function failed_before( $before, $limit = 100 ) {
		global $wpdb;

		return self::fetch_rows(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE state = %s AND updated_gmt < %d LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::FAILED,
				(int) $before,
				max( 1, (int) $limit )
			)
		);
	}

	/**
	 * Rows marked pending (active/queued) that have no run time: left by an
	 * interrupted write, they would never run and their post would stay
	 * excluded from every rule.
	 *
	 * @since 2.1.2
	 *
	 * @param int $limit Maximum rows.
	 *
	 * @return array[]
	 */
	public static function unscheduled( $limit = 100 ) {
		global $wpdb;

		return self::fetch_rows(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE state IN (%s, %s) AND run_at_gmt = 0 LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::ACTIVE,
				self::QUEUED,
				max( 1, (int) $limit )
			)
		);
	}

	/**
	 * Rows that are armed (active/queued) and due — candidates for an
	 * action to exist for them.
	 *
	 * @param int $now   Current UTC epoch.
	 * @param int $limit Maximum rows.
	 *
	 * @return array[] Due rows, oldest first.
	 */
	public static function due( $now, $limit = 100 ) {
		global $wpdb;

		// Note: needs_recovery() repeats this WHERE clause; keep them in step.
		return self::fetch_rows(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . '
					WHERE state IN (%s, %s) AND run_at_gmt > 0 AND run_at_gmt <= %d
					ORDER BY run_at_gmt ASC, schedule_id ASC
					LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::ACTIVE,
				self::QUEUED,
				(int) $now,
				max( 1, (int) $limit )
			)
		);
	}

	/**
	 * Queued rows whose recorded action may no longer exist. The caller
	 * verifies actual existence against Action Scheduler.
	 *
	 * @param int $limit Maximum rows.
	 *
	 * @return array[] Rows with state=queued and action_id > 0.
	 */
	public static function queued( $limit = 200 ) {
		global $wpdb;

		return self::fetch_rows(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . '
					WHERE state = %s AND action_id > 0
					ORDER BY schedule_id ASC
					LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::QUEUED,
				max( 1, (int) $limit )
			)
		);
	}

	/**
	 * Running rows whose lease has expired (crash recovery).
	 *
	 * @param int $lease_expired_before Rows whose lease ended before this epoch.
	 * @param int $limit                Maximum rows.
	 *
	 * @return array[]
	 */
	public static function stale_running( $lease_expired_before, $limit = 100 ) {
		// Note: needs_recovery() repeats this WHERE clause; keep them in step.
		global $wpdb;

		return self::fetch_rows(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . '
					WHERE state = %s AND run_at_gmt > 0 AND lease_gmt > 0 AND lease_gmt <= %d
					ORDER BY schedule_id ASC
					LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::RUNNING,
				(int) $lease_expired_before,
				max( 1, (int) $limit )
			)
		);
	}

	/**
	 * Whether any row is due (see due()) or running on an expired lease (see
	 * stale_running()) — the same test as `due( $now, 1 ) ||
	 * stale_running( $now, 1 )` in one indexed query instead of two. Used by
	 * the per-request recovery pre-check.
	 *
	 * @param int $now Current UTC timestamp.
	 *
	 * @return bool
	 */
	public static function needs_recovery( $now ) {
		global $wpdb;

		return null !== $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT schedule_id FROM ' . self::table() . '
					WHERE ( state IN (%s, %s) AND run_at_gmt > 0 AND run_at_gmt <= %d )
						OR ( state = %s AND run_at_gmt > 0 AND lease_gmt > 0 AND lease_gmt <= %d )
					LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::ACTIVE,
				self::QUEUED,
				(int) $now,
				self::RUNNING,
				(int) $now
			)
		);
	}

	/**
	 * Find the row that references an AS action ID.
	 *
	 * @param int $action_id Action ID.
	 *
	 * @return array|null
	 */
	public static function find_by_action( $action_id ) {
		global $wpdb;

		return self::fetch_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE action_id = %d LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(int) $action_id
			)
		);
	}

	/**
	 * Count the rows a source has scheduled (or executed) since a UTC epoch.
	 *
	 * Backs the per-rule daily cap. `created_gmt` alone is wrong here: upsert()
	 * deliberately preserves it across re-arms, so a post the rule picked on
	 * day 1 kept a day-1 stamp forever and silently stopped counting against
	 * every later day's cap — letting a capped rule exceed its limit. Every
	 * arm and every state transition bumps `updated_gmt`, so "created today OR
	 * touched today" is the row-level answer to "did this rule consume a slot
	 * today", without a schema change or any rewrite of existing records.
	 *
	 * @param string $source    Source tag, e.g. "rule:12".
	 * @param int    $since_gmt UTC epoch (inclusive).
	 *
	 * @return int
	 */
	public static function count_scheduled_since( $source, $since_gmt ) {
		global $wpdb;

		$since_gmt = (int) $since_gmt;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . self::table() . ' WHERE source = %s AND ( created_gmt >= %d OR updated_gmt >= %d )', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(string) $source,
				$since_gmt,
				$since_gmt
			)
		);
	}

	/**
	 * Rows for a given object type and state.
	 *
	 * @param string $object_type post|rule.
	 * @param array  $states      States to include.
	 * @param int    $limit       Maximum rows.
	 *
	 * @return array[]
	 */
	public static function rows( $object_type, array $states, $limit = 100 ) {
		global $wpdb;

		$object_type = self::sanitize_type( $object_type );
		$states      = array_values( array_filter( array_map( 'strval', $states ) ) );

		if ( empty( $states ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $states ), '%s' ) );
		$values       = array_merge( array( $object_type ), $states, array( max( 1, (int) $limit ) ) );

		return self::fetch_rows(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE object_type = %s AND state IN (' . $placeholders . ') ORDER BY schedule_id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$values
			)
		);
	}

	/**
	 * Rows for an object type and states, soonest run first, filtered in SQL.
	 *
	 * Unlike rows() (oldest row first, for sweeps), the LIMIT applies after
	 * the source filter and the run-time ordering, so a busy table cannot push
	 * the rows asked for past the limit. Rows without a run time come last.
	 *
	 * @since 2.1.1
	 *
	 * @param string $object_type post|rule.
	 * @param array  $states      States to include.
	 * @param int    $limit       Maximum rows.
	 * @param string $source      Only this source, e.g. "rule:12" ('' = any).
	 * @param int    $since_gmt   Only rows created or updated at or after this
	 *                            UTC epoch (0 = any).
	 *
	 * @return array[]
	 */
	public static function list_rows( $object_type, array $states, $limit = 100, $source = '', $since_gmt = 0 ) {
		global $wpdb;

		$object_type = self::sanitize_type( $object_type );
		$states      = array_values( array_filter( array_map( 'strval', $states ) ) );

		if ( empty( $states ) ) {
			return array();
		}

		$where  = 'object_type = %s AND state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')';
		$values = array_merge( array( $object_type ), $states );

		if ( '' !== (string) $source ) {
			$where   .= ' AND source = %s';
			$values[] = (string) $source;
		}

		if ( (int) $since_gmt > 0 ) {
			$where   .= ' AND ( created_gmt >= %d OR updated_gmt >= %d )';
			$values[] = (int) $since_gmt;
			$values[] = (int) $since_gmt;
		}

		$values[] = max( 1, (int) $limit );

		return self::fetch_rows(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE ' . $where . ' ORDER BY ( run_at_gmt = 0 ) ASC, run_at_gmt ASC, schedule_id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$values
			)
		);
	}

	/**
	 * Post IDs of one post type that have an upcoming republish.
	 *
	 * Filters in SQL (JOIN on wp_posts.post_type) instead of reading a fixed
	 * page of rows and discarding the other types, so a busy site cannot
	 * silently undercount a post type's pending list.
	 *
	 * @param string $post_type Post type name.
	 * @param array  $states    States to include.
	 * @param int    $limit     Maximum rows.
	 *
	 * @return int[]
	 */
	public static function pending_post_ids( $post_type, array $states, $limit = 500 ) {
		global $wpdb;

		$post_type = \sanitize_key( (string) $post_type );
		$states    = array_values( array_filter( array_map( 'strval', $states ) ) );

		if ( '' === $post_type || empty( $states ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $states ), '%s' ) );
		$values       = array_merge( array( 'post', $post_type ), $states, array( max( 1, (int) $limit ) ) );

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT s.object_id FROM ' . self::table() . ' AS s INNER JOIN ' . $wpdb->posts . ' AS p ON p.ID = s.object_id WHERE s.object_type = %s AND p.post_type = %s AND s.state IN (' . $placeholders . ') ORDER BY s.schedule_id ASC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$values
			)
		);

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Delete rows whose object no longer exists (bounded sweep).
	 *
	 * @param int $limit Maximum rows to delete.
	 *
	 * @return int Number of rows deleted.
	 */
	public static function prune( $limit = 200 ) {
		global $wpdb;

		// Finds the orphans in one query, wherever they are in the table.
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT s.object_id FROM ' . self::table() . ' AS s LEFT JOIN ' . $wpdb->posts . ' AS p ON p.ID = s.object_id WHERE s.object_type = %s AND s.state IN ( %s, %s, %s, %s, %s ) AND p.ID IS NULL LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				'post',
				self::ACTIVE,
				self::QUEUED,
				self::RUNNING,
				self::PAUSED,
				self::FAILED,
				(int) $limit
			)
		);

		foreach ( (array) $ids as $post_id ) {
			self::delete_row( 'post', (int) $post_id );
			\delete_post_meta( (int) $post_id, self::STATE_META );
		}

		return \count( (array) $ids );
	}

	/**
	 * Remove the row for an object.
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 *
	 * @return void
	 */
	public static function delete( $object_type, $object_id ) {
		self::delete_row( $object_type, (int) $object_id );

		if ( 'post' === self::sanitize_type( $object_type ) ) {
			\delete_post_meta( (int) $object_id, self::STATE_META );
		}
	}

	/**
	 * Delete the table row only (no postmeta cleanup).
	 *
	 * @param string $object_type post|rule.
	 * @param int    $object_id   Object ID.
	 *
	 * @return void
	 */
	private static function delete_row( $object_type, $object_id ) {
		global $wpdb;

		self::$primed = array();

		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . self::table() . ' WHERE object_type = %s AND object_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				self::sanitize_type( $object_type ),
				(int) $object_id
			)
		);
	}

	/**
	 * Rule ID behind a `rule:{id}` scheduling source.
	 *
	 * @since 2.1.1
	 *
	 * @param string $source Scheduling source (rule:{id}|single|manual|global|…).
	 *
	 * @return int Rule ID; 0 when the source is not a rule.
	 */
	public static function rule_id_from_source( $source ) {
		$source = (string) $source;

		return 0 === strpos( $source, 'rule:' ) ? max( 0, (int) substr( $source, 5 ) ) : 0;
	}

	/**
	 * Normalize an object type: anything but "rule" is a post.
	 *
	 * @param string $object_type Raw type.
	 *
	 * @return string post|rule
	 */
	public static function sanitize_type( $object_type ) {
		return ( 'rule' === $object_type ) ? 'rule' : 'post';
	}

	/**
	 * Mirror a post's schedule state into postmeta.
	 *
	 * The meta copy lets the Selector's WP_Query exclude posts that already
	 * have a pending run without joining the custom table. Rules have no
	 * postmeta.
	 *
	 * @param string $object_type post|rule (already sanitized).
	 * @param int    $object_id   Object ID.
	 * @param string $state       Row state.
	 *
	 * @return void
	 */
	private static function sync_state_meta( $object_type, $object_id, $state ) {
		if ( 'post' === $object_type ) {
			\update_post_meta( $object_id, self::STATE_META, (string) $state );
		}
	}

	/**
	 * Run a single-row SELECT and cast the result.
	 *
	 * @param string $sql Prepared query.
	 *
	 * @return array|null Null when no row matched.
	 */
	private static function fetch_row( $sql ) {
		global $wpdb;

		$row = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return ( is_array( $row ) && ! empty( $row ) ) ? self::cast( $row ) : null;
	}

	/**
	 * Run a multi-row SELECT and cast every result.
	 *
	 * @param string $sql Prepared query.
	 *
	 * @return array[]
	 */
	private static function fetch_rows( $sql ) {
		global $wpdb;

		$rows = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $rows ) ? array_map( array( __CLASS__, 'cast' ), $rows ) : array();
	}

	/**
	 * Cast a raw DB row to typed values.
	 *
	 * @param array $row Raw row.
	 *
	 * @return array
	 */
	private static function cast( array $row ) {
		foreach ( array( 'schedule_id', 'object_id', 'run_at_gmt', 'action_id', 'attempt', 'lease_gmt', 'occurrences', 'last_run_gmt', 'created_gmt', 'updated_gmt' ) as $key ) {
			$row[ $key ] = (int) ( isset( $row[ $key ] ) ? $row[ $key ] : 0 );
		}

		return $row;
	}
}
