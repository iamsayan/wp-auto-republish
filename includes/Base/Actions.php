<?php

/**
 * Admin Actions.
 *
 * @since      1.4.0
 * @package    RevivePress
 * @subpackage RevivePress\Base
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Base;

use RevivePress\Helpers\Ajax;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;
defined( 'ABSPATH' ) || exit;
/**
 * Admin AJAX actions (currently the taxonomy term search behind the Select2
 * term pickers).
 */
class Actions {
    use Ajax;
    use Hooker;
    use HelperFunctions;
    /**
     * Register hooks.
     */
    public function register() {
        $this->ajax( 'process_get_taxonomies', 'get_taxonomies_list' );
    }

    /**
     * Search taxonomy terms by name and send them grouped by taxonomy, in the
     * Select2 `{ results: [ { text, children: [ { id, text } ] } ] }` format.
     */
    public function get_taxonomies_list() {
        $this->verify_request( 'edit_posts' );
        $search_term = ( !empty( $_POST['searchTerm'] ) ? sanitize_text_field( wp_unslash( $_POST['searchTerm'] ) ) : '' );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $filter_data = array(
            'results' => array(),
        );
        // Nothing to match: skip loading every term of every taxonomy.
        if ( empty( $search_term ) ) {
            wp_send_json( $filter_data );
            return;
        }
        // Free: built-in post types and their category/tag only. Premium: every
        // public post type and all of its taxonomies.
        $args = array(
            'public'   => true,
            '_builtin' => true,
        );
        $builtin = true;
        foreach ( $this->get_taxonomies( $args, false, $builtin ) as $taxonomy ) {
            if ( empty( $taxonomy['categories'] ) || !is_array( $taxonomy['categories'] ) ) {
                continue;
            }
            $children = array();
            foreach ( $taxonomy['categories'] as $term_key => $term_name ) {
                // The stored text is the bare term name now. This used to
                // explode() on ":" to strip a "Categories: " prefix, which
                // also mis-split any term name that contained a colon.
                if ( stripos( $term_name, $search_term ) !== false ) {
                    $children[] = array(
                        'id'   => $term_key,
                        'text' => $term_name,
                    );
                }
            }
            if ( !empty( $children ) ) {
                $filter_data['results'][] = array(
                    'text'     => $taxonomy['label'],
                    'children' => $children,
                );
            }
        }
        wp_send_json( $filter_data );
    }

}
