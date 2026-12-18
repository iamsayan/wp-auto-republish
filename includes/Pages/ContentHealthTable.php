<?php
/**
 * Content Health list table.
 *
 * Three views of the published content RevivePress handles: stale posts
 * (not updated for longer than the chosen age, oldest first), recently
 * republished posts (with Undo) and posts kept out of republishing.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages;

use WP_Post;
use WP_Query;
use RevivePress\Core\Restore;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Content Health table class.
 */
class ContentHealthTable extends \WP_List_Table {

	use Hooker;

	/**
	 * Rows per page.
	 *
	 * @var int
	 */
	const PER_PAGE = 20;

	/**
	 * Page controller (filters, bands, URLs).
	 *
	 * @var ContentHealth
	 */
	private $page;

	/**
	 * Date and time format for the date columns.
	 *
	 * @var string
	 */
	private $date_format;

	/**
	 * Constructor.
	 *
	 * @param ContentHealth $page Page controller.
	 * @param array         $args Table args.
	 */
	public function __construct( ContentHealth $page, $args = array() ) {
		$this->page        = $page;
		$this->date_format = (string) \get_option( 'date_format' );

		parent::__construct(
			\wp_parse_args(
				$args,
				array(
					'singular' => 'rvp_health_item',
					'plural'   => 'rvp_health_items',
					'ajax'     => false,
				)
			)
		);
	}

	/**
	 * Columns of the current view.
	 *
	 * @return array
	 */
	public function get_columns() {
		$view = $this->page->view();

		if ( 'republished' === $view ) {
			return array(
				'title'       => \__( 'Title', 'wp-auto-republish' ),
				'type'        => \__( 'Type', 'wp-auto-republish' ),
				'republished' => \__( 'Republished', 'wp-auto-republish' ),
				'before'      => \__( 'Date before', 'wp-auto-republish' ),
				'undo'        => \__( 'Undo', 'wp-auto-republish' ),
			);
		}

		$columns = array(
			'cb'      => '<input type="checkbox" />',
			'title'   => \__( 'Title', 'wp-auto-republish' ),
			'type'    => \__( 'Type', 'wp-auto-republish' ),
			'updated' => \__( 'Last updated', 'wp-auto-republish' ),
		);

		if ( 'stale' === $view ) {
			$columns['age'] = \__( 'Age', 'wp-auto-republish' );
		}

		$columns['published'] = \__( 'Published', 'wp-auto-republish' );

		/**
		 * Filters the columns of a Content Health tab (not the Recently
		 * republished one). Fill a new column with `revivepress/health/column`.
		 *
		 * @since 2.1.1
		 *
		 * @param array  $columns Column key => label.
		 * @param string $view    Current tab.
		 */
		return (array) $this->do_filter( 'health/columns', $columns, $view );
	}

	/**
	 * Bulk actions of the current view.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		$view = $this->page->view();

		if ( 'stale' === $view || $this->page->is_extra_view( $view ) ) {
			return array( 'rvp_exclude' => \__( 'Exclude from republishing', 'wp-auto-republish' ) );
		}

		if ( 'excluded' === $view ) {
			return array( 'rvp_include' => \__( 'Include again', 'wp-auto-republish' ) );
		}

		return array();
	}

	/**
	 * Tabs: Stale, Republished, Excluded, each with its count.
	 *
	 * @return array
	 */
	protected function get_views() {
		$labels = array(
			/* translators: %s: number of posts. */
			'stale'       => \__( 'Stale %s', 'wp-auto-republish' ),
			/* translators: %s: number of groups of overlapping posts. */
			'overlap'     => \__( 'Overlap %s', 'wp-auto-republish' ),
			/* translators: %s: number of posts. */
			'republished' => \__( 'Recently republished %s', 'wp-auto-republish' ),
			/* translators: %s: number of posts. */
			'excluded'    => \__( 'Excluded %s', 'wp-auto-republish' ),
		);
		// Added tabs go after Stale.
		$labels = \array_merge( \array_slice( $labels, 0, 1, true ), $this->page->extra_views(), \array_slice( $labels, 1, null, true ) );
		$counts = $this->page->view_counts();
		$views  = array();

		foreach ( $labels as $view => $label ) {
			$views[ $view ] = \sprintf(
				'<a href="%s"%s>%s</a>',
				\esc_url( $this->page->url( array( 'view' => $view, 'band' => false, 'paged' => false ) ) ),
				$view === $this->page->view() ? ' class="current" aria-current="page"' : '',
				\sprintf( \esc_html( $label ), '<span class="count">(' . \esc_html( \number_format_i18n( $counts[ $view ] ) ) . ')</span>' )
			);
		}

		return $views;
	}

	/**
	 * Load the rows of the current view.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'title' );

		// The Overlap tab prints its own groups (ContentHealth::render_overlap()).
		if ( 'overlap' === $this->page->view() ) {
			$this->items = array();
			return;
		}

		$query = new WP_Query( \array_merge(
			$this->page->query_args( $this->page->view() ),
			array(
				'posts_per_page'         => self::PER_PAGE,
				'paged'                  => $this->get_pagenum(),
				'update_post_term_cache' => false,
			)
		) );

		$this->items = $query->posts;

		$this->set_pagination_args( array(
			'total_items' => (int) $query->found_posts,
			'per_page'    => self::PER_PAGE,
			'total_pages' => (int) $query->max_num_pages,
		) );
	}

	/**
	 * Message for an empty view.
	 *
	 * @return void
	 */
	public function no_items() {
		$messages = array(
			'stale'       => \__( 'Nothing is stale at this age. Every post here was updated more recently.', 'wp-auto-republish' ),
			'republished' => \__( 'No republish to undo yet. Posts appear here after RevivePress republishes them.', 'wp-auto-republish' ),
			'excluded'    => \__( 'No posts are excluded. Exclude a post to keep rules from ever republishing it.', 'wp-auto-republish' ),
		);

		$view = $this->page->view();

		/**
		 * Filters the message of an empty Content Health tab.
		 *
		 * @since 2.1.1
		 *
		 * @param string $message Message (plain text).
		 * @param string $view    Current tab.
		 */
		echo \esc_html( (string) $this->do_filter( 'health/empty_message', isset( $messages[ $view ] ) ? $messages[ $view ] : '', $view ) );
	}

	/**
	 * Checkbox column.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_cb( $item ) {
		if ( ! \current_user_can( 'edit_post', $item->ID ) ) {
			return '';
		}

		return \sprintf(
			'<label class="screen-reader-text" for="rvp-health-%1$d">%2$s</label><input type="checkbox" id="rvp-health-%1$d" name="post[]" value="%1$d" />',
			(int) $item->ID,
			/* translators: %s: post title. */
			\esc_html( \sprintf( \__( 'Select “%s”', 'wp-auto-republish' ), \_draft_or_post_title( $item ) ) )
		);
	}

	/**
	 * Title column, linked to the editor.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_title( $item ) {
		$title = \_draft_or_post_title( $item );
		$edit  = \get_edit_post_link( $item->ID );

		return $edit
			? \sprintf( '<strong><a class="row-title" href="%s">%s</a></strong>', \esc_url( $edit ), \esc_html( $title ) )
			: '<strong>' . \esc_html( $title ) . '</strong>';
	}

	/**
	 * Row actions under the title.
	 *
	 * @param WP_Post $item        Post.
	 * @param string  $column_name Column.
	 * @param string  $primary     Primary column.
	 *
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $primary !== $column_name ) {
			return '';
		}

		$actions = array();
		$edit    = \get_edit_post_link( $item->ID );

		if ( $edit ) {
			$actions['edit'] = \sprintf( '<a href="%s">%s</a>', \esc_url( $edit ), \esc_html__( 'Edit', 'wp-auto-republish' ) );
		}

		$actions['view'] = \sprintf( '<a href="%s">%s</a>', \esc_url( (string) \get_permalink( $item ) ), \esc_html__( 'View', 'wp-auto-republish' ) );

		if ( \current_user_can( 'edit_post', $item->ID ) ) {
			$view = $this->page->view();

			if ( 'stale' === $view || $this->page->is_extra_view( $view ) ) {
				$actions['rvp_exclude'] = \sprintf(
					'<a href="%s" aria-label="%s">%s</a>',
					\esc_url( $this->page->action_url( 'exclude', $item->ID ) ),
					/* translators: %s: post title. */
					\esc_attr( \sprintf( \__( 'Exclude “%s” from republishing', 'wp-auto-republish' ), \_draft_or_post_title( $item ) ) ),
					\esc_html__( 'Exclude', 'wp-auto-republish' )
				);
			} elseif ( 'excluded' === $view ) {
				$actions['rvp_include'] = \sprintf(
					'<a href="%s" aria-label="%s">%s</a>',
					\esc_url( $this->page->action_url( 'include', $item->ID ) ),
					/* translators: %s: post title. */
					\esc_attr( \sprintf( \__( 'Include “%s” in republishing again', 'wp-auto-republish' ), \_draft_or_post_title( $item ) ) ),
					\esc_html__( 'Include again', 'wp-auto-republish' )
				);
			}
		}

		/**
		 * Row actions of one Content Health row (Premium adds "Republish").
		 *
		 * @param array   $actions Action key => link HTML.
		 * @param WP_Post $item    Post.
		 * @param string  $view    stale|republished|excluded.
		 */
		$actions = (array) $this->do_filter( 'health/row_actions', $actions, $item, $this->page->view() );

		return $this->row_actions( $actions );
	}

	/**
	 * Post type column.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_type( $item ) {
		$type = \get_post_type_object( $item->post_type );

		return \esc_html( $type ? $type->labels->singular_name : $item->post_type );
	}

	/**
	 * Last update: the date and how long ago.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_updated( $item ) {
		$time = \strtotime( $item->post_modified_gmt . ' UTC' );

		return \sprintf(
			'%s<br /><span class="rvp-health__muted">%s</span>',
			\esc_html( \mysql2date( $this->date_format, $item->post_modified ) ),
			/* translators: %s: human time difference. */
			\esc_html( \sprintf( \__( '%s ago', 'wp-auto-republish' ), \human_time_diff( $time ) ) )
		);
	}

	/**
	 * Age band, as a labelled pill (never colour alone).
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_age( $item ) {
		$band = $this->page->band_of( \strtotime( $item->post_modified_gmt . ' UTC' ) );
		if ( '' === $band ) {
			return '';
		}

		$bands = $this->page->bands();

		return \sprintf( '<span class="rvp-health-pill rvp-health-pill--%s">%s</span>', \esc_attr( $band ), \esc_html( $bands[ $band ]['label'] ) );
	}

	/**
	 * Publish date, and the original one when RevivePress moved it.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_published( $item ) {
		$out      = \esc_html( \mysql2date( $this->date_format, $item->post_date ) );
		$original = (string) \get_post_meta( $item->ID, '_wpar_original_pub_date', true );

		if ( '' !== $original && $original !== $item->post_date ) {
			$out .= '<br /><span class="rvp-health__muted">' . \esc_html( \sprintf(
				/* translators: %s: date the post was first published. */
				\__( 'First published %s', 'wp-auto-republish' ),
				\mysql2date( $this->date_format, $original )
			) ) . '</span>';
		}

		return $out;
	}

	/**
	 * Date the last republish set.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_republished( $item ) {
		$record = Restore::get( $item->ID );

		return $record ? \esc_html( \mysql2date( $this->date_format . ' ' . \get_option( 'time_format' ), $record['to'] ) ) : '';
	}

	/**
	 * Publish date before the last republish.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_before( $item ) {
		$record = Restore::get( $item->ID );

		return $record ? \esc_html( \mysql2date( $this->date_format . ' ' . \get_option( 'time_format' ), $record['from'] ) ) : '';
	}

	/**
	 * Undo link, or why the republish can no longer be undone.
	 *
	 * @param WP_Post $item Post.
	 *
	 * @return string
	 */
	protected function column_undo( $item ) {
		$check = Restore::check( $item );

		if ( \is_wp_error( $check ) ) {
			return '<span class="rvp-health__muted">' . \esc_html__( 'Date changed since', 'wp-auto-republish' ) . '</span>';
		}

		if ( ! Restore::user_can( $item->ID ) ) {
			return '';
		}

		return \sprintf(
			'<a class="button rvp-btn" href="%s" aria-label="%s">%s</a>',
			\esc_url( Restore::confirm_url( $item->ID ) ),
			/* translators: %s: post title. */
			\esc_attr( \sprintf( \__( 'Undo the last republish of “%s”', 'wp-auto-republish' ), \_draft_or_post_title( $item ) ) ),
			\esc_html__( 'Undo republish', 'wp-auto-republish' )
		);
	}

	/**
	 * Fallback for unknown columns.
	 *
	 * @param WP_Post $item        Post.
	 * @param string  $column_name Column.
	 *
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		/**
		 * Filters the HTML of a column added through
		 * `revivepress/health/columns`. Escape everything you return.
		 *
		 * @since 2.1.1
		 *
		 * @param string  $html        Cell HTML.
		 * @param WP_Post $item        Post.
		 * @param string  $column_name Column key.
		 * @param string  $view        Current tab.
		 */
		return (string) $this->do_filter( 'health/column', '', $item, $column_name, $this->page->view() );
	}
}
