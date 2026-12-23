<?php
/**
 * Content Health screen.
 *
 * Shows how much of the published content has gone stale, in three age
 * bands, and lists it oldest first so it can be excluded from republishing
 * or picked up by a rule. A second tab lists recent republishes with Undo,
 * a third the posts kept out of republishing. Reads only this site's
 * database: no AI, no outgoing request.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages;

use RevivePress\Core\Restore;
use RevivePress\Core\Rules\RulesPage;
use RevivePress\Helpers\Docs;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;

defined( 'ABSPATH' ) || exit;

/**
 * Content Health page class.
 */
class ContentHealth {

	use Hooker;
	use HelperFunctions;

	/**
	 * Menu slug.
	 *
	 * @var string
	 */
	const SLUG = 'revivepress-health';

	/**
	 * Ages (days) the screen offers as "not updated for".
	 *
	 * @var int[]
	 */
	const AGES = array( 90, 180, 365 );

	/**
	 * Exclusion meta, shared with the rule engine and the post metabox.
	 *
	 * @var string
	 */
	const EXCLUDE_META = '_wpar_exclude_auto_republish';

	/**
	 * Required capability.
	 *
	 * @var string
	 */
	private $capability = 'manage_options';

	/**
	 * Per-request cache of the view counts.
	 *
	 * @var array|null
	 */
	private $view_counts = null;

	/**
	 * Per-request cache of the added tabs.
	 *
	 * @var array|null
	 */
	private $extra_views = null;

	/**
	 * Hook suffix returned by add_submenu_page().
	 *
	 * @since 2.1.1
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Filters given in code (view, age, band, post_type_filter) instead of
	 * the query string; null reads the screen's query string.
	 *
	 * @since 2.1.1
	 *
	 * @var array|null
	 */
	private $filters = null;

	/**
	 * A Content Health instance that reads its filters from `$filters`
	 * instead of the query string (WP-CLI, other code). Same keys as the
	 * screen's query string: `view`, `age`, `band`, `post_type_filter`;
	 * missing ones take the screen's defaults. Read only: it registers no
	 * hook.
	 *
	 * @since 2.1.1
	 *
	 * @param array $filters Filters.
	 *
	 * @return self
	 */
	public static function with_filters( array $filters ) {
		$health          = new self();
		$health->filters = array();

		foreach ( array( 'view', 'age', 'band', 'post_type_filter' ) as $key ) {
			if ( isset( $filters[ $key ] ) && \is_scalar( $filters[ $key ] ) ) {
				$health->filters[ $key ] = (string) $filters[ $key ];
			}
		}

		return $health;
	}

	/**
	 * One display filter: from `with_filters()` or else the query string.
	 *
	 * @since 2.1.1
	 *
	 * @param string $key Key.
	 *
	 * @return string Raw (unsanitized) value, '' when missing.
	 */
	private function input( $key ) {
		if ( null !== $this->filters ) {
			return isset( $this->filters[ $key ] ) ? $this->filters[ $key ] : '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display filter.
		return isset( $_GET[ $key ] ) && \is_scalar( $_GET[ $key ] ) ? (string) \wp_unslash( $_GET[ $key ] ) : '';
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		// On init, not now: the theme, which may filter it, loads later.
		$this->action( 'init', 'set_capability', 1 );

		$this->action( 'admin_menu', 'add_page', 15 );
	}
	/**
	 * Read the filterable capability of this screen.
	 *
	 * @since 2.1.3
	 *
	 * @return void
	 */
	public function set_capability() {
		$this->capability = $this->do_filter( 'manage_options_capability', 'manage_options' );
	}


	/**
	 * Add the submenu page, right after the rules, and wire the screen's
	 * own hooks on its `load-{$hook}` (fires before any output, after core
	 * checked the menu capability).
	 */
	public function add_page() {
		$this->hook_suffix = (string) \add_submenu_page(
			'revivepress',
			\__( 'Content Health', 'wp-auto-republish' ),
			\__( 'Content Health', 'wp-auto-republish' ),
			$this->capability,
			self::SLUG,
			array( $this, 'render' )
		);

		if ( '' !== $this->hook_suffix ) {
			$this->action( 'load-' . $this->hook_suffix, 'load_screen' );
		}
	}

	/**
	 * This screen is loading: run its actions (PRG redirects) and add its
	 * body class and assets.
	 *
	 * @since 2.1.1
	 */
	public function load_screen() {
		$this->handle_actions();
		$this->filter( 'admin_body_class', 'body_class' );
		$this->action( 'admin_enqueue_scripts', 'assets', 20 );
	}

	/**
	 * Screen background.
	 *
	 * @param string $classes Body classes.
	 *
	 * @return string
	 */
	public function body_class( $classes ) {
		return $classes . ' rvp-health-page';
	}

	/**
	 * Shared stylesheet.
	 */
	public function assets() {
		\wp_enqueue_style( 'revivepress-styles' );
		// Shows the result toasts printed after a redirect.
		\wp_enqueue_script( 'revivepress-dialog' );
	}

	/* ------------------------------------------------------------------
	 * Request state
	 * ------------------------------------------------------------------ */

	/**
	 * Current tab: stale, overlap, republished or excluded.
	 *
	 * @return string
	 */
	public function view() {
		$view = \sanitize_key( $this->input( 'view' ) );

		return \in_array( $view, \array_merge( array( 'overlap', 'republished', 'excluded' ), \array_keys( $this->extra_views() ) ), true ) ? $view : 'stale';
	}

	/**
	 * Tabs added by other components (Premium adds "Losing traffic").
	 *
	 * @since 2.1.1
	 *
	 * @return array view => label with a %s placeholder for the count.
	 */
	public function extra_views() {
		if ( null === $this->extra_views ) {
			/**
			 * Filters the extra tabs of the Content Health screen. Each tab
			 * lists the posts that `revivepress/health/query_args` returns,
			 * with the Exclude actions of the Stale tab.
			 *
			 * @since 2.1.1
			 *
			 * @param array $views view key => label with a %s placeholder
			 *                     for the count.
			 */
			$views             = (array) $this->do_filter( 'health/views', array() );
			$this->extra_views = array();
			foreach ( $views as $key => $label ) {
				$key = \sanitize_key( (string) $key );
				if ( '' !== $key && ! \in_array( $key, array( 'stale', 'overlap', 'republished', 'excluded' ), true ) && \is_string( $label ) ) {
					$this->extra_views[ $key ] = $label;
				}
			}
		}

		return $this->extra_views;
	}

	/**
	 * Whether a tab was added through `revivepress/health/views`.
	 *
	 * @since 2.1.1
	 *
	 * @param string $view View key.
	 *
	 * @return bool
	 */
	public function is_extra_view( $view ) {
		return isset( $this->extra_views()[ $view ] );
	}

	/**
	 * "Not updated for" age in days.
	 *
	 * @return int
	 */
	public function age() {
		$age = \absint( $this->input( 'age' ) );

		if ( \in_array( $age, self::AGES, true ) ) {
			return $age;
		}

		$default = (int) $this->do_filter( 'health/default_age', 180 );

		return \in_array( $default, self::AGES, true ) ? $default : 180;
	}

	/**
	 * Band filter of the stale tab ('' = all bands).
	 *
	 * @return string
	 */
	public function band() {
		$band = \sanitize_key( $this->input( 'band' ) );

		return isset( $this->bands()[ $band ] ) ? $band : '';
	}

	/**
	 * Post types the screen lists: every type RevivePress handles, or the
	 * one picked in the filter.
	 *
	 * @return string[]
	 */
	public function post_types() {
		$types = $this->get_post_types( true );
		$type  = \sanitize_key( $this->input( 'post_type_filter' ) );

		return '' !== $type && \in_array( $type, $types, true ) ? array( $type ) : $types;
	}

	/**
	 * Screen URL keeping the current filters.
	 *
	 * @param array $args Args to add; false removes one.
	 *
	 * @return string
	 */
	public function url( array $args = array() ) {
		$base = array(
			'page' => self::SLUG,
			'view' => $this->view(),
			'age'  => $this->age(),
			'band' => $this->band(),
		);

		$type = \sanitize_key( $this->input( 'post_type_filter' ) );
		if ( '' !== $type ) {
			$base['post_type_filter'] = $type;
		}

		$args = \array_merge( $base, $args );
		$args = \array_filter( $args, function ( $value ) {
			return false !== $value && '' !== $value;
		} );

		return \add_query_arg( $args, \admin_url( 'admin.php' ) );
	}

	/**
	 * Nonced link for a one-post action.
	 *
	 * @param string $action  exclude|include.
	 * @param int    $post_id Post ID.
	 *
	 * @return string
	 */
	public function action_url( $action, $post_id ) {
		return \wp_nonce_url(
			$this->url( array( 'rvp_health_action' => $action, 'post' => (int) $post_id ) ),
			'rvp_health_' . $action . '_' . (int) $post_id
		);
	}

	/* ------------------------------------------------------------------
	 * Bands and queries
	 * ------------------------------------------------------------------ */

	/**
	 * The three age bands for the current age.
	 *
	 * Each band is [min, max) days since the last update; the last one has
	 * no upper bound.
	 *
	 * @return array band => {label, range, min, max}
	 */
	public function bands() {
		$age = $this->age();

		return array(
			'aging' => array(
				'label' => \__( 'Aging', 'wp-auto-republish' ),
				'range' => $this->range_label( $age, 2 * $age ),
				'min'   => $age,
				'max'   => 2 * $age,
			),
			'stale' => array(
				'label' => \__( 'Stale', 'wp-auto-republish' ),
				'range' => $this->range_label( 2 * $age, 4 * $age ),
				'min'   => 2 * $age,
				'max'   => 4 * $age,
			),
			'old'   => array(
				'label' => \__( 'Very stale', 'wp-auto-republish' ),
				'range' => $this->range_label( 4 * $age, 0 ),
				'min'   => 4 * $age,
				'max'   => 0,
			),
		);
	}

	/**
	 * Band of a post by its last update time ('' = not stale).
	 *
	 * @param int $modified_utc Last update, UTC epoch.
	 *
	 * @return string
	 */
	public function band_of( $modified_utc ) {
		$days = ( \time() - (int) $modified_utc ) / DAY_IN_SECONDS;

		foreach ( $this->bands() as $band => $def ) {
			if ( $days >= $def['min'] && ( 0 === $def['max'] || $days < $def['max'] ) ) {
				return $band;
			}
		}

		return '';
	}

	/**
	 * "6–12 months", "1–2 years", "Over 2 years".
	 *
	 * @param int $from_days Lower bound in days.
	 * @param int $to_days   Upper bound in days (0 = none).
	 *
	 * @return string
	 */
	private function range_label( $from_days, $to_days ) {
		if ( 0 === $to_days ) {
			/* translators: %s: duration, such as "2 years". Read after "Not updated for". */
			return \sprintf( \__( 'over %s', 'wp-auto-republish' ), $this->duration( $from_days ) );
		}

		// "6–12 months" rather than "6 months–1 year"; years once the
		// lower bound is a year or more.
		if ( $from_days >= 360 ) {
			/* translators: 1: lower number of years, 2: upper number of years. */
			return \sprintf( \__( '%1$s–%2$s years', 'wp-auto-republish' ), \number_format_i18n( (int) \round( $from_days / 365 ) ), \number_format_i18n( (int) \round( $to_days / 365 ) ) );
		}

		/* translators: 1: lower number of months, 2: upper number of months. */
		return \sprintf( \__( '%1$s–%2$s months', 'wp-auto-republish' ), \number_format_i18n( (int) \round( $from_days / 30 ) ), \number_format_i18n( (int) \round( $to_days / 30 ) ) );
	}

	/**
	 * A day count as months or years.
	 *
	 * @param int $days Days.
	 *
	 * @return string
	 */
	public function duration( $days ) {
		if ( $days >= 360 ) {
			$years = (int) \round( $days / 365 );
			/* translators: %s: number of years. */
			return \sprintf( \_n( '%s year', '%s years', $years, 'wp-auto-republish' ), \number_format_i18n( $years ) );
		}

		$months = (int) \round( $days / 30 );
		/* translators: %s: number of months. */
		return \sprintf( \_n( '%s month', '%s months', $months, 'wp-auto-republish' ), \number_format_i18n( $months ) );
	}

	/**
	 * GMT "Y-m-d H:i:s" of a number of days ago.
	 *
	 * @param int $days Days.
	 *
	 * @return string
	 */
	private static function days_ago( $days ) {
		return \gmdate( 'Y-m-d H:i:s', \time() - (int) $days * DAY_IN_SECONDS );
	}

	/**
	 * WP_Query args of a tab (without paging).
	 *
	 * @param string $view stale|republished|excluded.
	 *
	 * @return array
	 */
	public function query_args( $view ) {
		$args = array(
			'post_type'           => $this->post_types(),
			'post_status'         => 'publish',
			'ignore_sticky_posts' => true,
		);

		if ( $this->is_extra_view( $view ) ) {
			/**
			 * Filters the WP_Query arguments of an extra Content Health tab
			 * (without paging). Excluded posts are left out already.
			 *
			 * @since 2.1.1
			 *
			 * @param array  $args WP_Query arguments.
			 * @param string $view View key.
			 */
			return (array) $this->do_filter( 'health/query_args', \array_merge( $args, array(
				'meta_query' => array( array( 'key' => self::EXCLUDE_META, 'compare' => 'NOT EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'post__in'   => array( 0 ),
			) ), $view );
		}

		if ( 'republished' === $view ) {
			return \array_merge( $args, array(
				'meta_query' => array( array( 'key' => Restore::META, 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'orderby'    => 'date',
				'order'      => 'DESC',
			) );
		}

		if ( 'excluded' === $view ) {
			return \array_merge( $args, array(
				'meta_query' => array( array( 'key' => self::EXCLUDE_META, 'compare' => 'EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'orderby'    => 'modified',
				'order'      => 'ASC',
			) );
		}

		$bands = $this->bands();
		$band  = $this->band();
		$range = array(
			'column'    => 'post_modified_gmt',
			'before'    => self::days_ago( '' !== $band ? $bands[ $band ]['min'] : $this->age() ),
			'inclusive' => true,
		);

		if ( '' !== $band && $bands[ $band ]['max'] > 0 ) {
			$range['after'] = self::days_ago( $bands[ $band ]['max'] );
		}

		return \array_merge( $args, array(
			'date_query' => array( $range ),
			'meta_query' => array( array( 'key' => self::EXCLUDE_META, 'compare' => 'NOT EXISTS' ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'orderby'    => 'modified',
			'order'      => 'ASC',
		) );
	}

	/**
	 * Post counts per band, plus every published item not excluded.
	 *
	 * One query, read only.
	 *
	 * @return array band => count, plus 'all'.
	 */
	public function band_counts() {
		global $wpdb;

		$types = $this->post_types();
		if ( empty( $types ) ) {
			return array( 'aging' => 0, 'stale' => 0, 'old' => 0, 'all' => 0 );
		}

		$bands = $this->bands();
		$in    = \implode( ', ', \array_fill( 0, \count( $types ), '%s' ) );
		$args  = \array_merge(
			array(
				self::days_ago( $bands['aging']['min'] ),
				self::days_ago( $bands['aging']['max'] ),
				self::days_ago( $bands['stale']['min'] ),
				self::days_ago( $bands['stale']['max'] ),
				self::days_ago( $bands['old']['min'] ),
				self::EXCLUDE_META,
			),
			$types
		);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds only placeholders.
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT
				SUM( p.post_modified_gmt <= %s AND p.post_modified_gmt > %s ) AS aging,
				SUM( p.post_modified_gmt <= %s AND p.post_modified_gmt > %s ) AS stale,
				SUM( p.post_modified_gmt <= %s ) AS old,
				COUNT(*) AS total
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} ex ON ( ex.post_id = p.ID AND ex.meta_key = %s )
			WHERE p.post_status = 'publish' AND ex.meta_id IS NULL AND p.post_type IN ( {$in} )",
			$args
		), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// phpcs:enable

		return array(
			'aging' => (int) ( isset( $row['aging'] ) ? $row['aging'] : 0 ),
			'stale' => (int) ( isset( $row['stale'] ) ? $row['stale'] : 0 ),
			'old'   => (int) ( isset( $row['old'] ) ? $row['old'] : 0 ),
			'all'   => (int) ( isset( $row['total'] ) ? $row['total'] : 0 ),
		);
	}

	/**
	 * Posts that turned stale (crossed the "Aging" age) in the last
	 * `$days` days and are not excluded.
	 *
	 * @since 2.1.1
	 *
	 * @param int $days Window in days.
	 *
	 * @return int
	 */
	public function newly_stale( $days = 7 ) {
		global $wpdb;

		$types = $this->post_types();
		if ( empty( $types ) ) {
			return 0;
		}

		$age = $this->age();
		$in  = \implode( ', ', \array_fill( 0, \count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds only placeholders.
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} ex ON ( ex.post_id = p.ID AND ex.meta_key = %s )
			WHERE p.post_status = 'publish' AND ex.meta_id IS NULL
			AND p.post_modified_gmt <= %s AND p.post_modified_gmt > %s AND p.post_type IN ( {$in} )",
			\array_merge( array( self::EXCLUDE_META, self::days_ago( $age ), self::days_ago( $age + (int) $days ) ), $types )
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// phpcs:enable
	}

	/**
	 * Item count of each tab.
	 *
	 * @return array
	 */
	public function view_counts() {
		if ( null !== $this->view_counts ) {
			return $this->view_counts;
		}

		$counts = array();
		foreach ( \array_merge( array( 'republished', 'excluded' ), \array_keys( $this->extra_views() ) ) as $view ) {
			$query            = new \WP_Query( \array_merge( $this->query_args( $view ), array( 'fields' => 'ids', 'posts_per_page' => 1, 'no_found_rows' => false ) ) );
			$counts[ $view ] = (int) $query->found_posts;
		}

		// The other tabs show the count of the last scan; only the Overlap
		// tab scans again after posts change.
		$overlap           = Overlap::groups( $this->post_types(), false, 'overlap' !== $this->view() );
		$counts['overlap'] = \count( $overlap['groups'] );

		$bands           = $this->band_counts();
		$counts['stale'] = $bands['aging'] + $bands['stale'] + $bands['old'];
		$counts['bands'] = $bands;

		$this->view_counts = $counts;

		return $counts;
	}

	/* ------------------------------------------------------------------
	 * Actions
	 * ------------------------------------------------------------------ */

	/**
	 * Exclude / include, one post or a selection, then redirect (PRG).
	 */
	public function handle_actions() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified per action below.
		$single = isset( $_GET['rvp_health_action'] ) ? \sanitize_key( \wp_unslash( $_GET['rvp_health_action'] ) ) : '';
		$bulk   = '';
		foreach ( array( 'action', 'action2' ) as $key ) {
			if ( isset( $_REQUEST[ $key ] ) && \in_array( $_REQUEST[ $key ], array( 'rvp_exclude', 'rvp_include' ), true ) ) {
				$bulk = \substr( (string) $_REQUEST[ $key ], 4 );
				break;
			}
		}
		// phpcs:enable

		if ( 'rescan' === $single ) {
			\check_admin_referer( 'rvp_health_rescan' );
			Overlap::groups( $this->post_types(), true );
			\wp_safe_redirect( $this->url( array( 'view' => 'overlap', 'rvp_done' => 'rescan', 'rvp_count' => 0 ) ) );
			exit;
		}

		if ( \in_array( $single, array( 'exclude', 'include' ), true ) ) {
			$post_id = isset( $_GET['post'] ) ? \absint( $_GET['post'] ) : 0;
			\check_admin_referer( 'rvp_health_' . $single . '_' . $post_id );
			$this->redirect_done( $single, $this->set_excluded( array( $post_id ), 'exclude' === $single ) );
		}

		if ( '' !== $bulk ) {
			\check_admin_referer( 'bulk-rvp_health_items' );
			$ids = isset( $_REQUEST['post'] ) ? \array_map( 'absint', \array_filter( (array) \wp_unslash( $_REQUEST['post'] ), 'is_scalar' ) ) : array();
			$this->redirect_done( $bulk, $this->set_excluded( \array_filter( $ids ), 'exclude' === $bulk ) );
		}
	}

	/**
	 * Exclude or include posts the user may edit.
	 *
	 * @param int[] $ids     Post IDs.
	 * @param bool  $exclude True to exclude, false to include again.
	 *
	 * @return int Posts changed.
	 */
	private function set_excluded( array $ids, $exclude ) {
		$done = 0;

		foreach ( \array_unique( $ids ) as $post_id ) {
			if ( ! $post_id || ! \get_post( $post_id ) || ! \current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}

			$changed = $exclude ? \update_post_meta( $post_id, self::EXCLUDE_META, 'yes' ) : \delete_post_meta( $post_id, self::EXCLUDE_META );

			if ( $changed ) {
				++$done;
			}
		}

		return $done;
	}

	/**
	 * Redirect back with a result notice.
	 *
	 * @param string $action exclude|include.
	 * @param int    $count  Posts changed.
	 *
	 * @return void
	 */
	private function redirect_done( $action, $count ) {
		\wp_safe_redirect( $this->url( array( 'rvp_done' => $action, 'rvp_count' => (int) $count, 'paged' => false ) ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Rendering
	 * ------------------------------------------------------------------ */

	/**
	 * Render the screen.
	 */
	public function render() {
		if ( ! \current_user_can( $this->capability ) ) {
			return;
		}

		$restore = isset( $_GET['restore'] ) ? \absint( $_GET['restore'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only shows a form.
		?>
		<div class="wrap rvp-wrap rvp-settings rvp-health">
			<header class="rvp-page-head">
				<div class="rvp-page-head__id">
					<span class="rvp-page-head__icon" aria-hidden="true">
						<img src="<?php echo \esc_attr( RulesPage::MENU_ICON ); ?>" alt="" />
					</span>
					<div class="rvp-page-head__titles">
						<div class="rvp-page-head__row">
							<h1 class="rvp-page-head__title"><?php \esc_html_e( 'Content Health', 'wp-auto-republish' ); ?></h1>
						</div>
						<p class="rvp-page-head__sub"><?php \esc_html_e( 'Published content that has not been updated in a while, oldest first. Republish it with a rule, keep it out of republishing, or undo a recent republish.', 'wp-auto-republish' ); ?></p>
					</div>
				</div>
				<div class="rvp-page-head__actions">
					<a class="button rvp-btn" href="<?php echo \esc_url( \admin_url( 'admin.php?page=revivepress&add=1' ) ); ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span><?php \esc_html_e( 'Add Rule', 'wp-auto-republish' ); ?></a>
					<?php Docs::button( 'tools/content-health/', 'health', true ); ?>
				</div>
			</header>
			<hr class="wp-header-end" />
			<?php
			$this->notices();

			if ( $restore ) {
				$this->render_restore( $restore );
			} else {
				$this->render_list();
			}
			?>
		</div>
		<?php
	}

	/**
	 * Result notices after a redirect.
	 *
	 * @return void
	 */
	private function notices() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['rvp_done'] ) && 'rescan' === $_GET['rvp_done'] ) {
			\printf( '<div class="notice notice-success is-dismissible rvp-toast" role="status"><p>%s</p></div>', \esc_html__( 'Overlap scan finished.', 'wp-auto-republish' ) );
		} elseif ( isset( $_GET['rvp_done'], $_GET['rvp_count'] ) ) {
			$count    = \absint( $_GET['rvp_count'] );
			$excluded = 'exclude' === $_GET['rvp_done'];
			$message  = $excluded
				/* translators: %s: number of posts. */
				? \_n( '%s post excluded from republishing.', '%s posts excluded from republishing.', $count, 'wp-auto-republish' )
				/* translators: %s: number of posts. */
				: \_n( '%s post included in republishing again.', '%s posts included in republishing again.', $count, 'wp-auto-republish' );

			\printf( '<div class="notice notice-success is-dismissible rvp-toast" role="status"><p>%s</p></div>', \esc_html( \sprintf( $message, \number_format_i18n( $count ) ) ) );
		}

		if ( isset( $_GET['rvp_restored'] ) ) {
			if ( 'error' === $_GET['rvp_restored'] ) {
				$reason  = isset( $_GET['rvp_reason'] ) ? \sanitize_key( \wp_unslash( $_GET['rvp_reason'] ) ) : '';
				$message = 'revivepress_restore_changed' === $reason
					? \__( 'The republish was not undone: the publish date was changed after it.', 'wp-auto-republish' )
					: \__( 'The republish could not be undone. Nothing was changed.', 'wp-auto-republish' );

				\printf( '<div class="notice notice-error is-dismissible rvp-toast" role="alert"><p>%s</p></div>', \esc_html( $message ) );
			} else {
				$post = \get_post( \absint( $_GET['rvp_restored'] ) );
				\printf(
					'<div class="notice notice-success is-dismissible rvp-toast" role="status"><p>%s</p></div>',
					\esc_html( \sprintf(
						/* translators: %s: post title. */
						\__( 'Republish undone for “%s”. Its publish date is back.', 'wp-auto-republish' ),
						$post ? \_draft_or_post_title( $post ) : ''
					) )
				);
			}
		}
		// phpcs:enable
	}

	/**
	 * Band tiles, filters and the list.
	 *
	 * @return void
	 */
	private function render_list() {
		if ( ! \class_exists( '\WP_List_Table' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		}

		$table = new ContentHealthTable( $this, array( 'screen' => $this->hook_suffix ) );
		$table->prepare_items();

		$counts  = $this->view_counts();
		$bands   = $this->bands();
		$current = $this->band();
		$view    = $this->view();
		$all     = \max( 1, $counts['bands']['all'] );
		?>
		<?php if ( 'stale' === $view ) : ?>
			<div class="rvp-health-bands" role="list">
				<?php
				foreach ( $bands as $band => $def ) :
					$count = $counts['bands'][ $band ];
					?>
					<a role="listitem" class="rvp-card rvp-health-band rvp-health-band--<?php echo \esc_attr( $band ); ?><?php echo $current === $band ? ' is-current' : ''; ?>" href="<?php echo \esc_url( $this->url( array( 'band' => $current === $band ? false : $band, 'paged' => false ) ) ); ?>"<?php echo $current === $band ? ' aria-current="true"' : ''; ?>>
						<span class="rvp-health-band__label"><?php echo \esc_html( $def['label'] ); ?></span>
						<span class="rvp-health-band__count"><?php echo \esc_html( \number_format_i18n( $count ) ); ?></span>
						<span class="rvp-health-band__range">
							<?php
							echo \esc_html( \sprintf(
								/* translators: 1: age range such as "6–12 months", 2: share of published content, such as "12%". */
								\__( 'Not updated for %1$s · %2$s of your content', 'wp-auto-republish' ),
								$def['range'],
								\number_format_i18n( 100 * $count / $all ) . '%'
							) );
							?>
						</span>
					</a>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<form method="get" action="<?php echo \esc_url( \admin_url( 'admin.php' ) ); ?>" id="rvp-health-form">
			<input type="hidden" name="page" value="<?php echo \esc_attr( self::SLUG ); ?>" />
			<input type="hidden" name="view" value="<?php echo \esc_attr( $view ); ?>" />
			<input type="hidden" name="age" value="<?php echo \esc_attr( (string) $this->age() ); ?>" />
			<?php if ( '' !== $current ) : ?>
				<input type="hidden" name="band" value="<?php echo \esc_attr( $current ); ?>" />
			<?php endif; ?>

			<div class="rvp-card rvp-health-filters">
				<?php if ( 'stale' === $view ) : ?>
					<div class="rvp-health-filters__group" role="group" aria-labelledby="rvp-health-age-label">
						<span id="rvp-health-age-label" class="rvp-health-filters__label"><?php \esc_html_e( 'Stale after', 'wp-auto-republish' ); ?></span>
						<div class="rvp-segment rvp-segment--inline">
							<?php foreach ( self::AGES as $age ) : ?>
								<a class="rvp-segment__item" href="<?php echo \esc_url( $this->url( array( 'age' => $age, 'band' => false, 'paged' => false ) ) ); ?>"<?php echo $age === $this->age() ? ' aria-current="true"' : ''; ?>><?php echo \esc_html( $this->duration( $age ) ); ?></a>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
				<div class="rvp-health-filters__group">
					<label class="rvp-health-filters__label" for="rvp-health-type"><?php \esc_html_e( 'Post type', 'wp-auto-republish' ); ?></label>
					<select name="post_type_filter" id="rvp-health-type" onchange="if(this.form.paged){this.form.paged.value=1;}this.form.submit()">
						<option value=""><?php \esc_html_e( 'All types', 'wp-auto-republish' ); ?></option>
						<?php
						$picked = \sanitize_key( $this->input( 'post_type_filter' ) );
						foreach ( $this->get_post_types() as $type => $label ) :
							?>
							<option value="<?php echo \esc_attr( $type ); ?>" <?php \selected( $picked, $type ); ?>><?php echo \esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<noscript><button type="submit" class="button rvp-btn"><?php \esc_html_e( 'Filter', 'wp-auto-republish' ); ?></button></noscript>
				</div>
			</div>

			<div class="rvp-card rvp-list-card">
				<?php
				$table->views();

				/**
				 * Fires above the list of a Content Health tab (Premium prints
				 * the Search Console status of "Losing traffic").
				 *
				 * @since 2.1.1
				 *
				 * @param string $view Current tab.
				 */
				$this->do_action( 'health/before_list', $view );

				if ( 'overlap' === $view ) {
					$this->render_overlap();
				} else {
					$table->display();
				}
				?>
			</div>
		</form>
		<?php
	}

	/**
	 * Overlap tab: groups of posts that compete for the same search.
	 *
	 * @since 2.1.1
	 *
	 * @return void
	 */
	private function render_overlap() {
		$scan   = Overlap::groups( $this->post_types() );
		$groups = $scan['groups'];
		$rescan = \wp_nonce_url( $this->url( array( 'view' => 'overlap', 'rvp_health_action' => 'rescan' ) ), 'rvp_health_rescan' );
		$ids    = array();
		foreach ( $groups as $group ) {
			$ids = \array_merge( $ids, $group['ids'] );
		}
		if ( $ids ) {
			// One query for every post and its meta instead of one per row.
			\_prime_post_caches( $ids, false, true );
		}
		?>
		<div class="rvp-health-overlap">
			<div class="rvp-health-overlap__intro">
				<p>
					<?php \esc_html_e( 'Posts that compete for the same search: the same focus keyphrase in your SEO plugin, or titles that share most of their words. Search engines usually rank one of them and ignore the others. Merge them, make each one cover something different, or keep the strongest and exclude the rest from republishing.', 'wp-auto-republish' ); ?>
				</p>
				<p class="rvp-health__muted">
					<?php
					echo \esc_html( \sprintf(
						/* translators: %s: time since the scan, such as "2 hours". */
						\__( 'Scanned %s ago.', 'wp-auto-republish' ),
						\human_time_diff( (int) $scan['time'] )
					) );
					?>
					<a href="<?php echo \esc_url( $rescan ); ?>"><?php \esc_html_e( 'Scan again', 'wp-auto-republish' ); ?></a>
				</p>
			</div>

			<?php if ( empty( $groups ) ) : ?>
				<p class="rvp-health-overlap__empty"><?php \esc_html_e( 'No overlapping posts found. Each post covers its own topic.', 'wp-auto-republish' ); ?></p>
			<?php endif; ?>

			<?php foreach ( $groups as $group ) : ?>
				<section class="rvp-health-overlap__group">
					<h3 class="rvp-health-overlap__reason">
						<?php
						if ( 'keyphrase' === $group['reason'] ) {
							/* translators: %s: focus keyphrase. */
							echo \esc_html( \sprintf( \__( 'Same focus keyphrase: “%s”', 'wp-auto-republish' ), $group['term'] ) );
						} elseif ( '' !== $group['term'] ) {
							/* translators: %s: words the titles share. */
							echo \esc_html( \sprintf( \__( 'Similar titles: “%s”', 'wp-auto-republish' ), $group['term'] ) );
						} else {
							\esc_html_e( 'Similar titles', 'wp-auto-republish' );
						}
						?>
						<span class="rvp-health__muted">
							<?php
							/* translators: %s: number of posts. */
							echo \esc_html( \sprintf( \_n( '%s post', '%s posts', \count( $group['ids'] ), 'wp-auto-republish' ), \number_format_i18n( \count( $group['ids'] ) ) ) );
							?>
						</span>
					</h3>
					<ul class="rvp-health-overlap__posts">
						<?php
						foreach ( $group['ids'] as $post_id ) :
							$post = \get_post( $post_id );
							if ( ! $post || 'publish' !== $post->post_status ) {
								continue;
							}
							$excluded = 'yes' === \get_post_meta( $post->ID, self::EXCLUDE_META, true );
							$edit     = \get_edit_post_link( $post->ID );
							?>
							<li>
								<span class="rvp-health-overlap__title">
									<?php if ( $edit ) : ?>
										<a href="<?php echo \esc_url( $edit ); ?>"><?php echo \esc_html( \_draft_or_post_title( $post ) ); ?></a>
									<?php else : ?>
										<?php echo \esc_html( \_draft_or_post_title( $post ) ); ?>
									<?php endif; ?>
								</span>
								<span class="rvp-health__muted">
									<?php
									echo \esc_html( \sprintf(
										/* translators: 1: publish date, 2: last update date. */
										\__( 'Published %1$s · updated %2$s', 'wp-auto-republish' ),
										\get_the_date( '', $post ),
										\get_the_modified_date( '', $post )
									) );
									?>
								</span>
								<span class="rvp-health-overlap__actions">
									<a href="<?php echo \esc_url( (string) \get_permalink( $post ) ); ?>"><?php \esc_html_e( 'View', 'wp-auto-republish' ); ?></a>
									<?php if ( $excluded ) : ?>
										<span class="rvp-health__muted"><?php \esc_html_e( 'Excluded', 'wp-auto-republish' ); ?></span>
									<?php elseif ( \current_user_can( 'edit_post', $post->ID ) ) : ?>
										<a href="<?php echo \esc_url( $this->action_url( 'exclude', $post->ID ) ); ?>" aria-label="<?php echo \esc_attr( \sprintf( /* translators: %s: post title. */ \__( 'Exclude “%s” from republishing', 'wp-auto-republish' ), \_draft_or_post_title( $post ) ) ); ?>"><?php \esc_html_e( 'Exclude', 'wp-auto-republish' ); ?></a>
									<?php endif; ?>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Confirmation screen of an undo.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return void
	 */
	private function render_restore( $post_id ) {
		$post  = \get_post( $post_id );
		$check = Restore::check( $post );
		$back  = $this->url( array( 'view' => 'republished', 'restore' => false ) );
		?>
		<div class="rvp-card rvp-health-restore">
			<div class="rvp-card__head">
				<h2>
					<?php
					echo \esc_html( $post ? \sprintf(
						/* translators: %s: post title. */
						\__( 'Undo the last republish of “%s”', 'wp-auto-republish' ),
						\_draft_or_post_title( $post )
					) : \__( 'Undo a republish', 'wp-auto-republish' ) );
					?>
				</h2>
			</div>
			<div class="rvp-card__body">
				<?php if ( \is_wp_error( $check ) || ! Restore::user_can( $post_id ) ) : ?>
					<p><?php echo \esc_html( \is_wp_error( $check ) ? $check->get_error_message() : \__( 'Sorry, you are not allowed to undo this republish.', 'wp-auto-republish' ) ); ?></p>
					<p><a class="button rvp-btn" href="<?php echo \esc_url( $back ); ?>"><?php \esc_html_e( 'Back to the list', 'wp-auto-republish' ); ?></a></p>
				<?php else : ?>
					<ul class="rvp-health-restore__list">
						<?php foreach ( Restore::preview( $post_id ) as $line ) : ?>
							<li><?php echo \esc_html( $line ); ?></li>
						<?php endforeach; ?>
						<li><?php \esc_html_e( 'The post stays published. If your permalinks contain the date, its address goes back to the old one too.', 'wp-auto-republish' ); ?></li>
					</ul>
					<form method="post" action="<?php echo \esc_url( \admin_url( 'admin-post.php' ) ); ?>" class="rvp-actions">
						<input type="hidden" name="action" value="<?php echo \esc_attr( Restore::ACTION ); ?>" />
						<input type="hidden" name="post_id" value="<?php echo \esc_attr( (string) $post_id ); ?>" />
						<?php \wp_nonce_field( 'rvp_restore_' . $post_id ); ?>
						<button type="submit" class="button button-primary rvp-btn rvp-btn--primary"><?php \esc_html_e( 'Undo Republish', 'wp-auto-republish' ); ?></button>
						<a class="button rvp-btn" href="<?php echo \esc_url( $back ); ?>"><?php \esc_html_e( 'Cancel', 'wp-auto-republish' ); ?></a>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
