<?php
/**
 * "From the archive" block and shortcode.
 *
 * A server-rendered block (`revivepress/archive`) and the shortcode
 * `[revivepress_archive]` that list posts RevivePress republished recently,
 * newest republish first. A post counts as republished when it carries
 * `_wpar_original_pub_date` (written by the update strategy on its first
 * republish, removed again when that republish is undone) and its current
 * publish date is later than that original date.
 *
 * The block registers only where the block API exists. Its stylesheet is
 * enqueued from the render callback, so it loads only on pages that show the
 * list.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Core;

use WP_Post;
use WP_Query;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Archive block class.
 */
class ArchiveBlock {

	use Hooker;

	/**
	 * Block name.
	 *
	 * @var string
	 */
	const BLOCK = 'revivepress/archive';

	/**
	 * Shortcode tag.
	 *
	 * @var string
	 */
	const SHORTCODE = 'revivepress_archive';

	/**
	 * Transient holding the cached post IDs, one entry per attribute set.
	 *
	 * @var string
	 */
	const CACHE = 'rvp_archive_block';

	/**
	 * Most attribute sets kept in the cache transient.
	 *
	 * @var int
	 */
	const CACHE_ENTRIES = 20;

	/**
	 * Largest number of posts the list shows.
	 *
	 * @var int
	 */
	const MAX_COUNT = 12;

	/**
	 * Guards against a listed post rendering the list again.
	 *
	 * @var bool
	 */
	private static $rendering = false;

	/**
	 * Register hooks.
	 */
	public function register() {
		$this->action( 'init', 'register_block' );
		\add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );

		// A new republish or an undo changes the list.
		$this->action( 'revivepress/republished', 'flush' );
		$this->action( 'revivepress/restored', 'flush' );
	}

	/**
	 * Register the block, its editor script and its stylesheet.
	 *
	 * @return void
	 */
	public function register_block() {
		\wp_register_style(
			'revivepress-archive',
			REVIVEPRESS_URL . 'assets/css/archive-block.css',
			array(),
			$this->ver( 'css/archive-block.css' )
		);

		if ( ! \function_exists( 'register_block_type' ) ) {
			return;
		}

		\wp_register_script(
			'revivepress-archive-block',
			REVIVEPRESS_URL . 'assets/js/archive-block.min.js',
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-data', 'wp-i18n' ),
			$this->ver( 'js/archive-block.min.js' ),
			true
		);

		if ( \function_exists( 'wp_set_script_translations' ) ) {
			\wp_set_script_translations( 'revivepress-archive-block', 'wp-auto-republish', REVIVEPRESS_PATH . 'languages' );
		}

		$dir  = REVIVEPRESS_PATH . 'assets/blocks/archive';
		$args = array(
			'render_callback' => array( $this, 'render_block' ),
			'title'           => \__( 'From the archive', 'wp-auto-republish' ),
			'description'     => \__( 'Shows posts RevivePress republished recently, so readers notice your refreshed content.', 'wp-auto-republish' ),
		);

		// WordPress 5.5+ reads block.json; older cores get the same settings by hand.
		if ( \function_exists( 'register_block_type_from_metadata' ) ) {
			\register_block_type_from_metadata( $dir, $args );
			return;
		}

		$meta = \json_decode( (string) \file_get_contents( $dir . '/block.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! \is_array( $meta ) ) {
			return;
		}

		\register_block_type( self::BLOCK, \array_merge( array(
			'attributes'    => isset( $meta['attributes'] ) ? $meta['attributes'] : array(),
			'supports'      => isset( $meta['supports'] ) ? $meta['supports'] : array(),
			'category'      => 'widgets',
			'editor_script' => 'revivepress-archive-block',
			'editor_style'  => 'revivepress-archive',
		), $args ) );
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @param string $content   Inner content (unused: the block has none).
	 * @param mixed  $block     WP_Block instance (WordPress 5.5+).
	 *
	 * @return string
	 */
	public function render_block( $attributes = array(), $content = '', $block = null ) {
		$wrapper = '';

		// Alignment and custom classes from the block supports (WordPress 5.6+).
		if ( $block instanceof \WP_Block && \function_exists( 'get_block_wrapper_attributes' ) ) {
			$wrapper = \get_block_wrapper_attributes();
		} else {
			$classes = array();
			if ( ! empty( $attributes['align'] ) && \in_array( $attributes['align'], array( 'wide', 'full' ), true ) ) {
				$classes[] = 'align' . $attributes['align'];
			}
			if ( ! empty( $attributes['className'] ) && \is_string( $attributes['className'] ) ) {
				$classes[] = $attributes['className'];
			}
			$wrapper = $classes ? 'class="' . \esc_attr( \implode( ' ', $classes ) ) . '"' : '';
		}

		return $this->render( $this->normalize( (array) $attributes ), $wrapper );
	}

	/**
	 * Shortcode callback: `[revivepress_archive count="5" post_type="post,page"
	 * show_original="yes" show_updated="yes" show_thumbnail="no"
	 * show_excerpt="no" layout="list"]`.
	 *
	 * @param array|string $atts Shortcode attributes.
	 *
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts = \shortcode_atts( array(
			'count'          => 5,
			'post_type'      => 'post',
			'show_original'  => 'yes',
			'show_updated'   => 'yes',
			'show_thumbnail' => 'no',
			'show_excerpt'   => 'no',
			'layout'         => 'list',
			'class'          => '',
		), (array) $atts, self::SHORTCODE );

		$attributes = array(
			'count'         => $atts['count'],
			'postTypes'     => \explode( ',', (string) $atts['post_type'] ),
			'showOriginal'  => $this->truthy( $atts['show_original'] ),
			'showUpdated'   => $this->truthy( $atts['show_updated'] ),
			'showThumbnail' => $this->truthy( $atts['show_thumbnail'] ),
			'showExcerpt'   => $this->truthy( $atts['show_excerpt'] ),
			'layout'        => $atts['layout'],
		);

		$classes = \array_filter( \array_map( 'sanitize_html_class', \preg_split( '/\s+/', (string) $atts['class'] ) ) );
		$wrapper = $classes ? 'class="' . \esc_attr( \implode( ' ', $classes ) ) . '"' : '';

		return $this->render( $this->normalize( $attributes ), $wrapper );
	}

	/**
	 * Clean attributes against the allowed values and defaults.
	 *
	 * @param array $attributes Raw attributes (block or shortcode).
	 *
	 * @return array
	 */
	public function normalize( array $attributes ) {
		$count = isset( $attributes['count'] ) ? (int) $attributes['count'] : 5;
		$count = \max( 1, \min( self::MAX_COUNT, $count ) );

		$types = isset( $attributes['postTypes'] ) ? (array) $attributes['postTypes'] : array( 'post' );
		$types = \array_map( 'sanitize_key', \array_map( 'strval', $types ) );
		$types = \array_values( \array_unique( \array_filter( $types, array( $this, 'listable_type' ) ) ) );
		if ( empty( $types ) ) {
			$types = array( 'post' );
		}
		\sort( $types );

		$layout = isset( $attributes['layout'] ) && 'grid' === $attributes['layout'] ? 'grid' : 'list';

		return array(
			'count'         => $count,
			'postTypes'     => \array_slice( $types, 0, 10 ),
			'showOriginal'  => $this->flag( $attributes, 'showOriginal', true ),
			'showUpdated'   => $this->flag( $attributes, 'showUpdated', true ),
			'showThumbnail' => $this->flag( $attributes, 'showThumbnail', false ),
			'showExcerpt'   => $this->flag( $attributes, 'showExcerpt', false ),
			'layout'        => $layout,
		);
	}

	/**
	 * Build the list.
	 *
	 * @param array  $attributes Normalized attributes.
	 * @param string $wrapper    Extra wrapper attributes (already escaped).
	 *
	 * @return string Empty when no republished post qualifies.
	 */
	public function render( array $attributes, $wrapper = '' ) {
		if ( self::$rendering ) {
			return '';
		}

		self::$rendering = true;

		try {
			$posts = $this->posts( $attributes );

			if ( empty( $posts ) ) {
				return $this->is_editor_preview() ? $this->placeholder() : '';
			}

			\wp_enqueue_style( 'revivepress-archive' );

			$items = '';
			foreach ( $posts as $post ) {
				$items .= $this->item( $post, $attributes );
			}

			$class = 'rvp-archive rvp-archive--' . $attributes['layout'];

			// Merge our classes into the class attribute block supports built.
			if ( \preg_match( '/class="([^"]*)"/', $wrapper ) ) {
				$wrapper = \preg_replace( '/class="([^"]*)"/', 'class="' . $class . ' $1"', $wrapper, 1 );
			} else {
				$wrapper = 'class="' . $class . '" ' . $wrapper;
			}

			$html  = '<div ' . \trim( $wrapper ) . '>';
			$html .= '<ul class="rvp-archive__list" role="list">' . $items . '</ul>';
			$html .= '</div>';

			/**
			 * Filter the "From the archive" list markup.
			 *
			 * @since 2.1.1
			 *
			 * @param string    $html       Markup.
			 * @param WP_Post[] $posts      Listed posts.
			 * @param array     $attributes Normalized attributes.
			 */
			return (string) $this->do_filter( 'archive_block_html', $html, $posts, $attributes );
		} finally {
			self::$rendering = false;
		}
	}

	/**
	 * Recently republished posts for an attribute set.
	 *
	 * @param array $attributes Normalized attributes.
	 *
	 * @return WP_Post[]
	 */
	public function posts( array $attributes ) {
		$ids = $this->ids( $attributes );
		if ( empty( $ids ) ) {
			return array();
		}

		\_prime_post_caches( $ids, false, true );

		$current = \is_singular() ? (int) \get_queried_object_id() : 0;
		$posts   = array();

		// The IDs may be up to CACHE_TTL old: check each post again.
		foreach ( $ids as $id ) {
			$post = \get_post( $id );

			if ( ! $post instanceof WP_Post || $post->ID === $current || ! $this->is_republished( $post ) ) {
				continue;
			}

			$posts[] = $post;

			if ( \count( $posts ) >= $attributes['count'] ) {
				break;
			}
		}

		if ( $attributes['showThumbnail'] && \function_exists( 'update_post_thumbnail_cache' ) ) {
			$query        = new WP_Query();
			$query->posts = $posts;
			\update_post_thumbnail_cache( $query );
		}

		return $posts;
	}

	/**
	 * Whether a post is published, public and was republished.
	 *
	 * @param WP_Post $post Post.
	 *
	 * @return bool
	 */
	public function is_republished( WP_Post $post ) {
		if ( 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return false;
		}

		$original = \get_post_meta( $post->ID, '_wpar_original_pub_date', true );
		if ( ! \is_string( $original ) || '' === $original ) {
			return false;
		}

		$from = \strtotime( $original );
		$to   = \strtotime( $post->post_date );

		return false !== $from && false !== $to && $to > $from;
	}

	/**
	 * Cached candidate IDs, newest publish date first.
	 *
	 * A few more than the count are kept so posts that stopped qualifying
	 * since the cache was filled can be skipped without a new query.
	 *
	 * @param array $attributes Normalized attributes.
	 *
	 * @return int[]
	 */
	private function ids( array $attributes ) {
		$args = array(
			'post_type'              => $attributes['postTypes'],
			'post_status'            => 'publish',
			'has_password'           => false,
			'posts_per_page'         => $attributes['count'] + 4,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => true,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => '_wpar_original_pub_date',
					'compare' => 'EXISTS',
				),
			),
		);

		/**
		 * Filter the query that finds republished posts for the list.
		 *
		 * @since 2.1.1
		 *
		 * @param array $args       WP_Query arguments.
		 * @param array $attributes Normalized attributes.
		 */
		$args = (array) $this->do_filter( 'archive_block_query_args', $args, $attributes );

		// Multilingual plugins filter queries by the current language: WPML,
		// Polylang, and the request locale for anything else.
		$language = \apply_filters( 'wpml_current_language', '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$pll      = \function_exists( 'pll_current_language' ) ? \pll_current_language() : '';
		$key      = \md5( \wp_json_encode( array(
			$args,
			\is_string( $language ) ? $language : '',
			\is_string( $pll ) ? $pll : '',
			\determine_locale(),
		) ) );

		$cache = \get_transient( self::CACHE );
		$cache = \is_array( $cache ) ? $cache : array();

		if ( isset( $cache[ $key ] ) && \is_array( $cache[ $key ] ) ) {
			return \array_map( 'intval', $cache[ $key ] );
		}

		$query = new WP_Query( $args );
		$ids   = \array_map( 'intval', (array) $query->posts );

		$cache[ $key ] = $ids;
		if ( \count( $cache ) > self::CACHE_ENTRIES ) {
			$cache = \array_slice( $cache, -self::CACHE_ENTRIES, null, true );
		}

		/**
		 * How long the list of republished posts is cached, in seconds.
		 *
		 * @since 2.1.1
		 *
		 * @param int $ttl Seconds. Default 15 minutes.
		 */
		\set_transient( self::CACHE, $cache, (int) $this->do_filter( 'archive_block_cache_ttl', 15 * MINUTE_IN_SECONDS ) );

		return $ids;
	}

	/**
	 * Drop the cached lists.
	 *
	 * @return void
	 */
	public function flush() {
		\delete_transient( self::CACHE );
	}

	/**
	 * Markup of one post.
	 *
	 * @param WP_Post $post       Post.
	 * @param array   $attributes Normalized attributes.
	 *
	 * @return string
	 */
	private function item( WP_Post $post, array $attributes ) {
		$title = \get_the_title( $post );
		if ( '' === \trim( \wp_strip_all_tags( $title ) ) ) {
			$title = \__( '(no title)', 'wp-auto-republish' );
		}

		$html = '<li class="rvp-archive__item">';

		if ( $attributes['showThumbnail'] && \has_post_thumbnail( $post ) ) {
			// Alt text comes from the attachment, as core prints it.
			$image = \get_the_post_thumbnail( $post, $this->do_filter( 'archive_block_image_size', 'medium' ), array( 'class' => 'rvp-archive__image', 'loading' => 'lazy' ) );
			if ( $image ) {
				$html .= '<div class="rvp-archive__thumb">' . $image . '</div>';
			}
		}

		$html .= '<div class="rvp-archive__body">';
		$html .= '<a class="rvp-archive__title" href="' . \esc_url( \get_permalink( $post ) ) . '">' . \esc_html( \wp_strip_all_tags( $title ) ) . '</a>';

		$meta = array();

		if ( $attributes['showUpdated'] ) {
			$meta[] = '<span class="rvp-archive__date rvp-archive__date--updated">' . \sprintf(
				/* translators: %s: date the post was republished. */
				\esc_html__( 'Updated %s', 'wp-auto-republish' ),
				'<time datetime="' . \esc_attr( \get_the_date( 'c', $post ) ) . '">' . \esc_html( \get_the_date( '', $post ) ) . '</time>'
			) . '</span>';
		}

		// Premium can hide the original date per post; respect it here too.
		if ( $attributes['showOriginal'] && 'yes' !== \get_post_meta( $post->ID, '_wpar_hide_original_info', true ) ) {
			$original = (string) \get_post_meta( $post->ID, '_wpar_original_pub_date', true );

			$meta[] = '<span class="rvp-archive__date rvp-archive__date--original">' . \sprintf(
				/* translators: %s: date the post was first published. */
				\esc_html__( 'First published %s', 'wp-auto-republish' ),
				'<time datetime="' . \esc_attr( \mysql2date( 'Y-m-d', $original, false ) ) . '">' . \esc_html( \mysql2date( (string) \get_option( 'date_format' ), $original ) ) . '</time>'
			) . '</span>';
		}

		if ( $meta ) {
			$html .= '<p class="rvp-archive__meta">' . \implode( '<span class="rvp-archive__sep" aria-hidden="true"> · </span>', $meta ) . '</p>';
		}

		if ( $attributes['showExcerpt'] ) {
			$excerpt = $this->excerpt( $post );
			if ( '' !== $excerpt ) {
				$html .= '<p class="rvp-archive__excerpt">' . \esc_html( $excerpt ) . '</p>';
			}
		}

		$html .= '</div></li>';

		return $html;
	}

	/**
	 * Plain-text excerpt: the post's own excerpt, or the start of its content.
	 *
	 * Built without the `the_content` filters so other plugins' output (and
	 * this list itself) never ends up inside it.
	 *
	 * @param WP_Post $post Post.
	 *
	 * @return string
	 */
	private function excerpt( WP_Post $post ) {
		$text = '' !== \trim( $post->post_excerpt ) ? $post->post_excerpt : $post->post_content;

		$text = \strip_shortcodes( $text );
		if ( \function_exists( 'excerpt_remove_blocks' ) ) {
			$text = \excerpt_remove_blocks( $text );
		}

		$text = \trim( \preg_replace( '/\s+/', ' ', \html_entity_decode( \wp_strip_all_tags( $text ), ENT_QUOTES, \get_bloginfo( 'charset' ) ) ) );

		/**
		 * Number of words in the list's excerpts.
		 *
		 * @since 2.1.1
		 *
		 * @param int $words Words. Default 20.
		 */
		return \wp_trim_words( $text, (int) $this->do_filter( 'archive_block_excerpt_words', 20 ), '…' );
	}

	/**
	 * Editor placeholder for an empty list.
	 *
	 * @return string
	 */
	private function placeholder() {
		return '<div class="rvp-archive rvp-archive--empty"><p>'
			. \esc_html__( 'From the archive: no republished posts yet. Posts appear here after RevivePress republishes them; visitors see nothing until then.', 'wp-auto-republish' )
			. '</p></div>';
	}

	/**
	 * Whether this is the block editor's server-side preview request.
	 *
	 * @return bool
	 */
	private function is_editor_preview() {
		if ( ! \defined( 'REST_REQUEST' ) || ! REST_REQUEST || empty( $GLOBALS['wp'] ) || ! \is_object( $GLOBALS['wp'] ) ) {
			return false;
		}

		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

		return false !== \strpos( $route, '/block-renderer/' ) && \current_user_can( 'edit_posts' );
	}

	/**
	 * Whether a post type can be listed: registered and publicly viewable.
	 *
	 * @param string $type Post type.
	 *
	 * @return bool
	 */
	private function listable_type( $type ) {
		return '' !== $type && 'attachment' !== $type && \post_type_exists( $type ) && \is_post_type_viewable( $type );
	}

	/**
	 * Read a boolean attribute.
	 *
	 * @param array  $attributes Attributes.
	 * @param string $key        Key.
	 * @param bool   $default    Default.
	 *
	 * @return bool
	 */
	private function flag( array $attributes, $key, $default ) {
		return isset( $attributes[ $key ] ) ? (bool) $attributes[ $key ] : $default;
	}

	/**
	 * Shortcode yes/no value to a boolean.
	 *
	 * @param mixed $value Value.
	 *
	 * @return bool
	 */
	private function truthy( $value ) {
		return \in_array( \strtolower( \trim( (string) $value ) ), array( '1', 'yes', 'true', 'on' ), true );
	}

	/**
	 * Cache-buster from the asset's modification time.
	 *
	 * @param string $relative Path relative to the assets directory.
	 *
	 * @return string
	 */
	private function ver( $relative ) {
		$mtime = @\filemtime( REVIVEPRESS_PATH . 'assets/' . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		return $mtime ? (string) $mtime : REVIVEPRESS_VERSION;
	}
}
