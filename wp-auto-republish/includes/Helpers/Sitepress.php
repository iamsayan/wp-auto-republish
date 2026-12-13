<?php
/**
 * The Sitepress helpers.
 *
 * @since      1.3.2
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Sitepress class.
 *
 * Thin wrapper around WPML's global `$sitepress` object.
 */
class Sitepress {

	/**
	 * WPML term filters that limit term queries to the current language:
	 * hook, `$sitepress` method, priority and accepted args (for re-adding).
	 */
	const TERM_FILTERS = array(
		array( 'category_link', 'category_link_adjust_id', 1, 1 ),
		array( 'get_term', 'get_term_adjust_id', 1, 1 ),
		array( 'terms_clauses', 'terms_clauses', 10, 3 ),
		array( 'get_terms_args', 'get_terms_args_filter', 10, 2 ),
	);

	/**
	 * Whether each TERM_FILTERS hook was removed by remove_term_filters() and
	 * still has to be restored, keyed by hook name.
	 *
	 * @var bool[]
	 */
	private $removed = array();

	/**
	 * Main instance
	 *
	 * Ensure only one instance is loaded or can be loaded.
	 *
	 * @return Sitepress
	 */
	public static function get() {
		static $instance;

		if ( null === $instance ) {
			$instance = new Sitepress();
		}

		return $instance;
	}

	/**
	 * Remove WPML's term filters so term queries return every language.
	 *
	 * Pair every call with restore_term_filters().
	 */
	public function remove_term_filters() {
		if ( ! $this->is_active() ) {
			return;
		}

		$sitepress = $this->get_var();

		foreach ( self::TERM_FILTERS as $filter ) {
			$this->removed[ $filter[0] ] = remove_filter( $filter[0], array( $sitepress, $filter[1] ), $filter[2] );
		}
	}

	/**
	 * Re-add the WPML term filters removed by remove_term_filters().
	 */
	public function restore_term_filters() {
		if ( ! $this->is_active() ) {
			return;
		}

		$sitepress = $this->get_var();

		foreach ( self::TERM_FILTERS as $filter ) {
			if ( ! empty( $this->removed[ $filter[0] ] ) ) {
				$this->removed[ $filter[0] ] = false;
				add_filter( $filter[0], array( $sitepress, $filter[1] ), $filter[2], $filter[3] );
			}
		}
	}

	/**
	 * Whether WPML is active.
	 *
	 * @return bool
	 */
	public function is_active() {
		return isset( $GLOBALS['sitepress'] );
	}

	/**
	 * Get sitepress global variable.
	 *
	 * @return object
	 */
	public function get_var() {
		return $GLOBALS['sitepress'];
	}

	/**
	 * Get WPML active languages.
	 *
	 * @since   1.3.2
	 * @access  public
	 * @return  array List of `code` / `label` (native name) pairs. NOTE: Though the 'skip_missing' flag is set, WPML still returns all language codes, regardless if there are no posts using that translation on the website.
	 */
	public function get_languages() {
		$languages = array();
		if ( ! $this->is_active() ) {
			return $languages;
		}

		// WPML returns null when its own filter is not registered yet.
		$active_languages = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => true ) );

		foreach ( (array) $active_languages as $key => $value ) {
			$languages[] = array(
				'code'  => $key,
				'label' => isset( $value['native_name'] ) ? $value['native_name'] : $key,
			);
		}

		return $languages;
	}
}