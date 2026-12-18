<?php
/**
 * Overlapping posts (keyword cannibalization) for Content Health.
 *
 * Groups published posts that compete for the same search: the same focus
 * keyphrase in Yoast SEO, Rank Math or SEOPress, or titles that share most
 * of their words. Reads only the site's own database; the result is cached
 * for 12 hours.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages;


use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;

/**
 * Overlap finder.
 */
class Overlap {

	use Hooker;

	/**
	 * Cache transient prefix.
	 *
	 * @var string
	 */
	const CACHE = 'rvp_health_overlap_';

	/**
	 * Most posts compared, newest first.
	 *
	 * @var int
	 */
	const MAX_POSTS = 3000;

	/**
	 * Share of words two titles must have in common (Jaccard index).
	 *
	 * @var float
	 */
	const TITLE_SIMILARITY = 0.6;

	/**
	 * Focus keyphrase meta keys of the SEO plugins, first one set wins.
	 *
	 * @var string[]
	 */
	const KEYPHRASE_META = array( '_yoast_wpseo_focuskw', 'rank_math_focus_keyword', '_seopress_analysis_target_kw' );

	/**
	 * Overlapping groups for these post types, from the cache unless
	 * `$refresh`.
	 *
	 * @param string[] $types   Post types.
	 * @param bool     $refresh Scan again.
	 * @param bool     $any_age Accept a scan made before the latest edits (for
	 *                          a tab count; the Overlap tab itself wants it
	 *                          current).
	 *
	 * @return array{time:int,groups:array} Each group: reason (keyphrase|title),
	 *                                      term (keyphrase or shared words), ids.
	 */
	public static function groups( array $types, $refresh = false, $any_age = false ) {
		global $wpdb;

		\sort( $types );

		// The key changes when a post is published, edited or removed, so
		// the scan is never older than the posts.
		$state = $types ? $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS n, MAX(post_modified_gmt) AS m FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( " . \implode( ', ', \array_fill( 0, \count( $types ), '%s' ) ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$types
		), ARRAY_A ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// One cache entry per set of post types, holding the state it was
		// made at: an edit makes it out of date rather than adding a new
		// entry for every edit.
		$key       = self::CACHE . \md5( \implode( ',', $types ) );
		$signature = $state ? $state['n'] . '|' . $state['m'] : '';

		if ( ! $refresh ) {
			$cached = \get_transient( $key );
			if ( \is_array( $cached ) && isset( $cached['groups'], $cached['time'] ) && ( $any_age || ( isset( $cached['state'] ) && $cached['state'] === $signature ) ) ) {
				return $cached;
			}
		}

		$result = array(
			'time'   => \time(),
			'groups' => self::scan( $types ),
			'state'  => $signature,
		);
		\set_transient( $key, $result, 12 * HOUR_IN_SECONDS );

		return $result;
	}

	/**
	 * Find the groups.
	 *
	 * @param string[] $types Post types.
	 *
	 * @return array
	 */
	private static function scan( array $types ) {
		global $wpdb;

		if ( empty( $types ) ) {
			return array();
		}

		$in   = \implode( ', ', \array_fill( 0, \count( $types ), '%s' ) );
		$keys = \implode( ', ', \array_fill( 0, \count( self::KEYPHRASE_META ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in and $keys hold only placeholders.
		$posts = $wpdb->get_results( $wpdb->prepare(
			"SELECT ID, post_title FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$in} ) ORDER BY post_date DESC LIMIT %d",
			\array_merge( $types, array( self::MAX_POSTS ) )
		), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( \count( $posts ) < 2 ) {
			return array();
		}

		$ids  = \wp_list_pluck( $posts, 'ID' );
		$id_in = \implode( ', ', \array_map( 'intval', $ids ) );
		$meta = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ( {$keys} ) AND meta_value <> '' AND post_id IN ( {$id_in} )",
			self::KEYPHRASE_META
		), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// phpcs:enable

		$groups  = array();
		$grouped = array();

		// 1. Same focus keyphrase.
		$phrase = array();
		foreach ( self::KEYPHRASE_META as $meta_key ) {
			foreach ( $meta as $row ) {
				if ( $row['meta_key'] !== $meta_key || isset( $phrase[ (int) $row['post_id'] ] ) ) {
					continue;
				}
				// Rank Math and SEOPress keep several, comma-separated: the first is the focus.
				$first = \trim( (string) \strtok( (string) $row['meta_value'], ',' ) );
				$first = \function_exists( 'mb_strtolower' ) ? \mb_strtolower( $first ) : \strtolower( $first );
				if ( '' !== $first ) {
					$phrase[ (int) $row['post_id'] ] = $first;
				}
			}
		}

		$by_phrase = array();
		foreach ( $phrase as $post_id => $term ) {
			$by_phrase[ $term ][] = $post_id;
		}
		foreach ( $by_phrase as $term => $members ) {
			if ( \count( $members ) > 1 ) {
				$groups[] = array(
					'reason' => 'keyphrase',
					'term'   => (string) $term,
					'ids'    => $members,
				);
				foreach ( $members as $member ) {
					$grouped[ $member ] = true;
				}
			}
		}

		// 2. Similar titles, among posts not already in a keyphrase group.
		$words = array();
		$index = array();
		foreach ( $posts as $post ) {
			$id = (int) $post['ID'];
			if ( isset( $grouped[ $id ] ) ) {
				continue;
			}
			$set = self::words( (string) $post['post_title'] );
			if ( \count( $set ) < 2 ) {
				continue;
			}
			$words[ $id ] = $set;
			foreach ( $set as $word => $unused ) {
				$index[ $word ][] = $id;
			}
		}

		// Words in more than 2% of the posts (at least 20) say little about
		// the topic: pairs are only looked for through rarer ones.
		$common = \max( 20, (int) \ceil( \count( $words ) * 0.02 ) );
		$parent = array();
		$find   = function ( $id ) use ( &$parent ) {
			while ( isset( $parent[ $id ] ) && $parent[ $id ] !== $id ) {
				$id = $parent[ $id ];
			}
			return $id;
		};

		$checked = array();
		foreach ( $index as $word => $members ) {
			$count = \count( $members );
			if ( $count < 2 || $count > $common ) {
				continue;
			}
			for ( $i = 0; $i < $count; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$a    = \min( $members[ $i ], $members[ $j ] );
					$b    = \max( $members[ $i ], $members[ $j ] );
					$pair = $a . '-' . $b;
					if ( isset( $checked[ $pair ] ) ) {
						continue;
					}
					$checked[ $pair ] = true;

					$shared = \count( \array_intersect_key( $words[ $a ], $words[ $b ] ) );
					$union  = \count( $words[ $a ] + $words[ $b ] );
					if ( $shared >= 2 && $shared / $union >= self::TITLE_SIMILARITY ) {
						$parent += array( $a => $a, $b => $b );
						$parent[ $find( $b ) ] = $find( $a );
					}
				}
			}
		}

		$clusters = array();
		foreach ( \array_keys( $parent ) as $id ) {
			$clusters[ $find( $id ) ][] = $id;
		}
		foreach ( $clusters as $members ) {
			$shared = null;
			foreach ( $members as $member ) {
				$shared = null === $shared ? $words[ $member ] : \array_intersect_key( $shared, $words[ $member ] );
			}
			$groups[] = array(
				'reason' => 'title',
				'term'   => \implode( ' ', \array_keys( (array) $shared ) ),
				'ids'    => $members,
			);
		}

		// Biggest groups first.
		\usort( $groups, function ( $x, $y ) {
			return \count( $y['ids'] ) - \count( $x['ids'] );
		} );

		return $groups;
	}

	/**
	 * Meaningful words of a title, as a set.
	 *
	 * @param string $title Title.
	 *
	 * @return array word => true
	 */
	private static function words( $title ) {
		$title = \wp_strip_all_tags( \html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) );
		$title = \function_exists( 'mb_strtolower' ) ? \mb_strtolower( $title ) : \strtolower( $title );
		\preg_match_all( '/[\p{L}\p{N}]+/u', $title, $match );

		/**
		 * Filters the words ignored when titles are compared for overlap.
		 *
		 * @since 2.1.1
		 *
		 * @param string[] $stop Lowercase words.
		 */
		$stop = (array) self::do_filter( 'health/overlap_stopwords', array( 'a', 'an', 'the', 'and', 'or', 'of', 'to', 'in', 'on', 'for', 'with', 'how', 'what', 'why', 'when', 'your', 'you', 'is', 'are', 'do', 'does', 'can', 'it', 'its', 'my', 'our', 'from', 'by', 'at', 'vs', 'best', 'guide', 'top', 'tips', 'new' ) );
		$stop = \array_flip( $stop );

		$set = array();
		foreach ( $match[0] as $word ) {
			if ( isset( $stop[ $word ] ) || ( \strlen( $word ) < 3 && ! \preg_match( '/[^\x00-\x7F]/', $word ) ) || \ctype_digit( $word ) ) {
				continue;
			}
			$set[ $word ] = true;
		}

		return $set;
	}
}
