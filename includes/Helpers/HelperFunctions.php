<?php

/**
 * Helper functions.
 *
 * @since      1.1.3
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Helpers;

use DateTime;
use RevivePress\Helpers\Sitepress;
use RevivePress\Helpers\SettingsData;
use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;
/**
 * Helper functions trait.
 *
 * Shared by most services. Every non-private method is plugin-wide API, so
 * names and signatures must stay stable.
 */
trait HelperFunctions
{
    use SettingsData;
    // get_post_statuses() filters through do_filter(), so the trait carries
    // Hooker itself rather than relying on every consumer to compose it.
    use Hooker;
    /**
     * Get the public post types the plugin can work with.
     *
     * Free: built-in types only. Premium: every public type. Media and
     * Elementor templates are always excluded.
     *
     * @param bool $only_types Optional. Return the type names only. Default false.
     * @return array Labels keyed by post type name, or a list of names.
     */
    public function get_post_types( $only_types = false ) {
        $args = array(
            'public'   => true,
            '_builtin' => true,
        );
        $data = array();
        foreach ( \get_post_types( $args, 'objects' ) as $post_type ) {
            $label = $this->get_listable_post_type_label( $post_type );
            if ( null !== $label ) {
                $data[$post_type->name] = $label;
            }
        }
        return ( $only_types ? array_keys( $data ) : $data );
    }

    /**
     * Label of a post type the plugin lists, or null for one it skips.
     *
     * Media (attachments) and Elementor templates are skipped.
     *
     * @since 2.0.1
     *
     * @param mixed $post_type Post type object from get_post_types( ..., 'objects' ).
     * @return string|null The plural label (falls back to the name), or null to skip.
     */
    private function get_listable_post_type_label( $post_type ) {
        if ( !is_object( $post_type ) ) {
            return null;
        }
        if ( isset( $post_type->labels ) ) {
            $label = ( $post_type->labels->name ? $post_type->labels->name : $post_type->name );
        } else {
            $label = $post_type->name;
        }
        // Match the name too: the "Media" label is translated on non-English sites.
        if ( 'attachment' === $post_type->name || $label == 'Media' || $label == 'media' || $post_type->name == 'elementor_library' ) {
            return null;
        }
        return $label;
    }

    /**
     * Get the terms of every taxonomy attached to the matching post types,
     * grouped by taxonomy, for the term pickers.
     *
     * WooCommerce attribute/internal taxonomies and post formats are skipped.
     *
     * @param array $args    get_post_types() query args.
     * @param bool  $hide    Optional. Hide empty terms. Default false.
     * @param bool  $builtin Optional. Only the post category and tag taxonomies. Default true.
     * @return array Keyed by taxonomy name: `scope` (post type labels), `label`
     *               (group heading) and `categories` (term names keyed by
     *               "{taxonomy}|{term_id}").
     */
    public function get_taxonomies( $args, $hide = false, $builtin = true ) {
        // Remove WPML filters while getting terms, to get all languages.
        Sitepress::get()->remove_term_filters();
        $post_types = \get_post_types( $args, 'objects' );
        $post_types = ( is_array( $post_types ) ? $post_types : array() );
        $data = $attribute_taxonomy_array = array();
        if ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_attribute_taxonomies' ) ) {
            $attribute_taxonomies = \wc_get_attribute_taxonomies();
            foreach ( $attribute_taxonomies as $attribute_taxonomy ) {
                $attribute_taxonomy_array[] = 'pa_' . $attribute_taxonomy->attribute_name;
            }
        }
        $wc_taxonomy_array = array(
            'product_shipping_class',
            'product_visibility',
            'product_type',
            'post_format'
        );
        $taxonomy_array = array_merge( $attribute_taxonomy_array, $wc_taxonomy_array );
        foreach ( $post_types as $post_type ) {
            $label = $this->get_listable_post_type_label( $post_type );
            if ( null === $label ) {
                continue;
            }
            $post_type = $post_type->name;
            foreach ( \get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
                if ( !is_object( $taxonomy ) || in_array( $taxonomy->name, $taxonomy_array ) ) {
                    continue;
                }
                if ( $builtin && ('post' !== $post_type || !in_array( $taxonomy->name, array('category', 'post_tag') )) ) {
                    continue;
                }
                $terms_array = array();
                $terms = \get_terms( array(
                    'taxonomy'   => $taxonomy->name,
                    'hide_empty' => $hide,
                    'lang'       => '',
                ) );
                $terms = ( is_array( $terms ) ? $terms : array() );
                // WP_Error on a failed term query.
                foreach ( $terms as $term ) {
                    // Term name only — the optgroup heading already names the taxonomy.
                    $terms_array[$taxonomy->name . '|' . $term->term_id] = $term->name;
                }
                /*
                 * The group heading names the TAXONOMY, with the post
                 * types it covers as a scope hint. It used to be built
                 * from the post-type names alone, so any two taxonomies
                 * attached to the same post type produced two identical
                 * headings — "Posts" for both Categories and Tags.
                 */
                $scope = ( !empty( $data[$taxonomy->name]['scope'] ) ? $data[$taxonomy->name]['scope'] . ' + ' . $label : $label );
                $data[$taxonomy->name]['scope'] = $scope;
                $data[$taxonomy->name]['label'] = ucwords( $taxonomy->label ) . ' (' . $scope . ')';
                $data[$taxonomy->name]['categories'] = $terms_array;
            }
        }
        // Register the WPML filters back.
        Sitepress::get()->restore_term_filters();
        return $data;
    }

    /**
     * get_posts() across every WPML/Polylang language, bypassing the post,
     * meta and term caches (callers run large one-off batch queries).
     *
     * @param array $args get_posts() args.
     * @return array
     */
    protected function get_posts( $args ) {
        $current_language = \apply_filters( 'wpml_current_language', null );
        // Query every language, then switch WPML back afterwards.
        \do_action( 'wpml_switch_language', 'all' );
        $args = \array_merge( $args, array(
            'cache_results'          => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
            'lang'                   => '',
        ) );
        $posts = \get_posts( $args );
        \do_action( 'wpml_switch_language', $current_language );
        return $posts;
    }

    /**
     * Whether a checkbox setting is on (stored as 1).
     *
     * @param string $name    Setting key.
     * @param bool   $prefix  Optional. Prepend the legacy `wpar_` prefix to the key. Default false.
     * @param mixed  $default Optional. Value used when the setting is not saved. Default false.
     * @return bool
     */
    protected function is_enabled( $name, $prefix = false, $default = false ) {
        $name = ( $prefix ? 'wpar_' . $name : $name );
        return 1 === (int) $this->get_data( $name, $default );
    }

    /**
     * Get the selectable post statuses, filterable via `revivepress/post_statuses`.
     *
     * @since 1.4.8
     * @return array Labels keyed by status.
     */
    protected function get_post_statuses() {
        $statuses = get_post_statuses();
        return $this->do_filter( 'post_statuses', $statuses );
    }

    /**
     * Get the editable user roles.
     *
     * @since 1.3.0
     *
     * @param bool $can_edit_post Optional. Only roles that can edit posts. Default false.
     * @return array Translated role names keyed by role.
     */
    public function get_roles( $can_edit_post = false ) {
        $options = array();
        $roles = \get_editable_roles();
        foreach ( $roles as $role => $details ) {
            if ( $can_edit_post && (!isset( $details['capabilities']['edit_posts'] ) || !$details['capabilities']['edit_posts']) ) {
                continue;
            }
            $options[$role] = \translate_user_role( $details['name'] );
        }
        return $options;
    }

    /**
     * Current timestamp, in the site's timezone unless GMT is requested.
     *
     * @since 1.2.6
     *
     * @param bool $gmt Optional. Return the GMT timestamp. Default false.
     * @return int
     */
    protected function current_timestamp( $gmt = false ) {
        return current_time( 'timestamp', $gmt );
        // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
    }

    /**
     * Parse a timestamp or date string into a date in the site's timezone.
     *
     * With a format, a strict createFromFormat() parse is tried first; any
     * error or warning falls back to the lenient constructor.
     *
     * @since 1.2.6
     *
     * @param int|string  $datetime Unix timestamp or date string.
     * @param string|null $format   Optional. Expected date format. Default null.
     * @return \DateTimeImmutable
     * @throws \Exception When the string cannot be parsed at all.
     */
    protected function parse_datetime( $datetime, $format = null ) {
        $timezone = wp_timezone();
        if ( is_numeric( $datetime ) ) {
            return ( new \DateTimeImmutable('@' . (int) $datetime) )->setTimezone( $timezone );
        }
        if ( $format ) {
            $parsed = \DateTimeImmutable::createFromFormat( $format, (string) $datetime, $timezone );
            $errors = \DateTime::getLastErrors();
            if ( $parsed instanceof \DateTimeImmutable && (!is_array( $errors ) || (int) ($errors['error_count'] ?? 0) === 0 && (int) ($errors['warning_count'] ?? 0) === 0) ) {
                return $parsed;
            }
        }
        return new \DateTimeImmutable((string) $datetime, $timezone);
    }

    /**
     * Determines if a post exists based on title, content, date and type.
     *
     * Loads the admin-only core implementation on demand.
     *
     * @since 1.3.2
     *
     * @param string $title   Post title.
     * @param string $content Optional. Post content.
     * @param string $date    Optional. Post date.
     * @param string $type    Optional. Post type.
     * @return int Post ID if post exists, 0 otherwise.
     */
    protected function post_exists(
        $title,
        $content = '',
        $date = '',
        $type = ''
    ) {
        if ( !function_exists( 'post_exists' ) ) {
            require_once ABSPATH . 'wp-admin/includes/post.php';
        }
        return \post_exists(
            $title,
            $content,
            $date,
            $type
        );
    }

    /**
     * Convert a duration string such as "1d 2h, 30i" to seconds.
     *
     * Parts are separated by spaces, commas, dashes or underscores and summed.
     *
     * @since 1.3.0
     *
     * @param string $input Duration string.
     * @return int
     */
    protected function str_to_second( $input ) {
        $times = explode( ' ', preg_replace( '!\\s+!', ' ', str_replace( array(',', '-', '_'), ' ', (string) $input ) ) );
        $total_time = 0;
        foreach ( $times as $time ) {
            $total_time += $this->convert_str_to_second( $time );
        }
        return (int) $total_time;
    }

    /**
     * Convert one duration part such as "2h" to seconds.
     *
     * Units: y(ear), m(onth), d(ay), w(eek), h(our), i (minute). A part
     * without a known unit counts as minutes.
     *
     * @since 1.3.0
     *
     * @param string $input Duration part.
     * @return int
     */
    protected function convert_str_to_second( $input ) {
        $units = array(
            'y' => YEAR_IN_SECONDS,
            'm' => MONTH_IN_SECONDS,
            'd' => DAY_IN_SECONDS,
            'w' => WEEK_IN_SECONDS,
            'h' => HOUR_IN_SECONDS,
            'i' => MINUTE_IN_SECONDS,
        );
        $unit = preg_replace( '/[^a-z]/i', '', strtolower( $input ) );
        if ( !isset( $units[$unit] ) ) {
            $input = filter_var( $input, FILTER_SANITIZE_NUMBER_INT );
            if ( '' === $input || null === $input ) {
                return 0;
            }
            return (int) $input * MINUTE_IN_SECONDS;
        }
        return (int) ((int) preg_replace( '/[^0-9]/', '', $input ) * $units[$unit]);
    }

    /**
     * Determines whether the current screen is an edit post screen.
     *
     * @since 1.3.2
     * @return bool Whether or not the current screen is editing an existing post.
     */
    protected function is_edit_post_screen() {
        if ( !\is_admin() ) {
            return false;
        }
        $current_screen = \get_current_screen();
        return $current_screen->base === 'post' && $current_screen->action !== 'add';
    }

    /**
     * Determines whether the current screen is an new post screen.
     *
     * @since 1.3.2
     * @return bool Whether or not the current screen is editing an new post.
     */
    protected function is_new_post_screen() {
        if ( !\is_admin() ) {
            return false;
        }
        $current_screen = \get_current_screen();
        return $current_screen->base === 'post' && $current_screen->action === 'add';
    }

    /**
     * Determines if we are currently editing a post with Classic editor.
     *
     * @since 1.3.2
     * @return bool Whether we are currently editing a post with Classic editor.
     */
    protected function is_classic_editor() {
        if ( !$this->is_edit_post_screen() && !$this->is_new_post_screen() ) {
            return false;
        }
        return !\get_current_screen()->is_block_editor();
    }

    /**
     * Determines if we are currently editing a post with Block editor.
     *
     * @since 1.3.2
     * @return bool Whether we are currently editing a post with Block editor.
     */
    protected function is_block_editor() {
        $screen = \get_current_screen();
        return \method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor();
    }

    /**
     * Convert a comma separated list of post IDs to an array of integers.
     *
     * @since 1.3.1
     *
     * @param string|array $input Comma separated IDs, or an array of IDs.
     * @return int[]
     */
    protected function filter_post_ids( $input ) {
        if ( !is_array( $input ) ) {
            $input = preg_replace( array(
                '/[^\\d,]/',
                '/(?<=,),+/',
                '/^,+/',
                '/,+$/'
            ), '', $input );
            $input = explode( ',', $input );
        }
        return array_map( 'intval', $input );
    }

    /**
     * Whether a string is a valid date in the given format.
     *
     * @since 1.3.2
     *
     * @param mixed  $date   Value to check.
     * @param string $format Optional. Expected format. Default 'Y-m-d H:i:s'.
     * @return bool
     */
    protected function validate_date( $date, $format = 'Y-m-d H:i:s' ) {
        // createFromFormat() throws a TypeError on a non-string (e.g. corrupted array meta).
        if ( !is_string( $date ) ) {
            return false;
        }
        $date_time = DateTime::createFromFormat( $format, $date );
        return $date_time && $date_time->format( $format ) == $date;
    }

    /**
     * Original publish date stored before the first republish
     * (`_wpar_original_pub_date`), when it is a valid "Y-m-d H:i:s" date.
     *
     * Corrupted or malformed values are reported as missing, so callers can
     * fall back to the current post date instead of failing to parse it.
     *
     * @since 2.0.1
     *
     * @param int $post_id Post ID.
     * @return string The date, or an empty string when absent or invalid.
     */
    protected function get_valid_original_pub_date( $post_id ) {
        $date = $this->get_meta( $post_id, '_wpar_original_pub_date' );
        return ( $date && $this->validate_date( $date ) ? $date : '' );
    }

    /**
     * Split a saved "{taxonomy}|{term_id}" value into its parts.
     *
     * Older values carry a leading post type ("{post_type}|{taxonomy}|{term_id}"),
     * which is dropped.
     *
     * @since 1.4.9
     *
     * @param string $taxonomy Saved value.
     * @return array Taxonomy name and term ID.
     */
    protected function process_taxonomy( $taxonomy ) {
        $data = explode( '|', $taxonomy );
        if ( count( $data ) > 2 ) {
            array_shift( $data );
        }
        return $data;
    }

}