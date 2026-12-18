<?php

/**
 * Republish translations together (WPML / Polylang).
 *
 * With the setting "Republish translations together" on, every republish of
 * an existing post (rule, per-post schedule or manual run) re-dates the
 * post's published translations in the same run, through the same update
 * strategy: same new date, undo record, original-date meta, "skip unchanged"
 * marker, `revivepress/republished` event (cache purge, notifications,
 * sharing) and log entry. With Premium, the rule's AI refresh runs on each
 * translation too, written in that translation's language.
 *
 * A translation group is republished once: rule selections keep one post per
 * group, skip posts whose translation already has a run queued and skip
 * translations synced within the cooldown. Undoing the source post's
 * republish also undoes the translations that sync re-dated, as long as
 * nobody changed their date since.
 *
 * Does nothing unless WPML or Polylang is active.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Core;

use WP_Post;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Engine\StrategyUpdate;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Logger;
defined( 'ABSPATH' ) || exit;
/**
 * TranslationSync class.
 */
class TranslationSync {
    use Hooker;
    use HelperFunctions;
    use Logger;
    /**
     * Settings key of the switch.
     */
    const SETTING = 'enable_republish_translated';

    /**
     * Log event of a synced translation.
     */
    const EVENT = 'translation';

    /**
     * Set while translations are being synced, so their own
     * `revivepress/republished` events do not sync again.
     *
     * @var bool
     */
    private static $syncing = false;

    /**
     * Register hooks.
     *
     * @return void
     */
    public function register() {
        // Early, so listeners of the source's event (sharing, e-mail) run
        // after the whole group has its new date.
        $this->action( 'revivepress/republished', 'on_republished', 5 );
        // After the AI refresh undo (priority 10) of the source post.
        $this->action( 'revivepress/restored', 'on_restored', 20 );
        $this->filter(
            'revivepress/restore_preview',
            'restore_preview',
            20,
            3
        );
        // Rule selection: one post per translation group.
        $this->filter(
            'revivepress/rule_selection_query_args',
            'query_args',
            30,
            4
        );
        // Before AI evergreen selection (10) scores candidates it would drop.
        $this->filter( 'revivepress/rule_selected_posts', 'filter_selection', 4 );
    }

    /**
     * Whether WPML or Polylang is active and the setting is on.
     *
     * @return bool
     */
    public function is_active() {
        return '' !== self::provider() && $this->is_enabled( self::SETTING );
    }

    /**
     * The active multilingual plugin: `polylang`, `wpml` or ''.
     *
     * @return string
     */
    public static function provider() {
        if ( \function_exists( 'pll_get_post_translations' ) ) {
            return 'polylang';
        }
        if ( \has_filter( 'wpml_element_trid' ) && \has_filter( 'wpml_get_element_translations' ) ) {
            return 'wpml';
        }
        return '';
    }

    /**
     * The other posts of a post's translation group.
     *
     * @param int $post_id Post ID.
     *
     * @return array Post ID => locale ('' when unknown), without `$post_id`.
     */
    public static function translations( $post_id ) {
        $post_id = (int) $post_id;
        $provider = self::provider();
        $found = array();
        if ( 'polylang' === $provider ) {
            foreach ( (array) \pll_get_post_translations( $post_id ) as $id ) {
                $found[(int) $id] = '';
            }
        } elseif ( 'wpml' === $provider ) {
            $type = \apply_filters( 'wpml_element_type', \get_post_type( $post_id ) );
            $type = ( \is_string( $type ) && 0 === \strpos( $type, 'post_' ) ? $type : 'post_' . \get_post_type( $post_id ) );
            $trid = \apply_filters(
                'wpml_element_trid',
                null,
                $post_id,
                $type
            );
            if ( $trid ) {
                foreach ( (array) \apply_filters(
                    'wpml_get_element_translations',
                    null,
                    $trid,
                    $type
                ) as $row ) {
                    $id = ( \is_object( $row ) && isset( $row->element_id ) ? (int) $row->element_id : 0 );
                    if ( $id ) {
                        $found[$id] = '';
                    }
                }
            }
        }
        unset($found[$post_id], $found[0]);
        foreach ( $found as $id => $locale ) {
            $found[$id] = self::locale( $id );
        }
        /**
         * Filters the translations that are republished together with a post.
         *
         * Return an array of post ID => locale. Remove an ID to keep that
         * translation out of the sync; the locale tells the Premium AI refresh
         * which language to write in.
         *
         * @since 2.1.1
         *
         * @param array  $found    Post ID => locale of the other languages.
         * @param int    $post_id  Post being republished.
         * @param string $provider `wpml` or `polylang`.
         */
        $found = self::do_filter(
            'translation_sync/posts',
            $found,
            $post_id,
            $provider
        );
        $clean = array();
        foreach ( (array) $found as $id => $locale ) {
            $id = (int) $id;
            if ( $id > 0 && $id !== $post_id ) {
                $clean[$id] = ( \is_string( $locale ) && \preg_match( '/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $locale ) ? $locale : '' );
            }
        }
        return $clean;
    }

    /**
     * Locale of a post from WPML or Polylang ('' when unknown).
     *
     * @param int $post_id Post ID.
     *
     * @return string
     */
    public static function locale( $post_id ) {
        $locale = '';
        if ( \function_exists( 'pll_get_post_language' ) ) {
            $locale = (string) \pll_get_post_language( (int) $post_id, 'locale' );
        } elseif ( \has_filter( 'wpml_post_language_details' ) ) {
            $details = \apply_filters( 'wpml_post_language_details', null, (int) $post_id );
            if ( \is_array( $details ) && !empty( $details['locale'] ) ) {
                $locale = (string) $details['locale'];
            }
        }
        return $locale;
    }

    /**
     * Seconds during which a re-dated translation is not republished again.
     *
     * @return int
     */
    private function cooldown() {
        /**
         * Filters how long a translation group is left alone after one of its
         * posts was republished: rules do not pick a synced translation again
         * and a sync skips translations re-dated within this time.
         *
         * @since 2.1.1
         *
         * @param int $seconds Default 12 hours.
         */
        return \max( 0, (int) $this->do_filter( 'translation_sync/cooldown', 12 * HOUR_IN_SECONDS ) );
    }

    /**
     * Why a translation is not re-dated with its source now ('' = go ahead).
     *
     * @param int $post_id Translation post ID.
     *
     * @return string
     */
    private function skip_reason( $post_id ) {
        if ( 'publish' !== \get_post_status( $post_id ) ) {
            return 'status';
        }
        if ( \get_post_meta( $post_id, '_wpar_exclude_auto_republish', true ) || \get_post_meta( $post_id, 'wpar_rewrite_post_id', true ) ) {
            return 'excluded';
        }
        if ( $this->recently_redated( $post_id ) ) {
            return 'recent';
        }
        if ( $this->has_pending_run( $post_id ) ) {
            return 'pending';
        }
        return '';
    }

    /**
     * Whether a post was republished or synced within the cooldown.
     *
     * @param int  $post_id     Post ID.
     * @param bool $synced_only Only count a re-date by translation sync.
     *
     * @return bool
     */
    private function recently_redated( $post_id, $synced_only = false ) {
        $record = Restore::get( $post_id );
        if ( null === $record || empty( $record['time'] ) || $synced_only && empty( $record['translation_of'] ) ) {
            return false;
        }
        return (int) $record['time'] >= \time() - $this->cooldown();
    }

    /**
     * Whether a post has a run of its own pending: that run republishes it
     * (and syncs its group) itself.
     *
     * A running row and any armed one-time run (a rule pick or a one-off
     * schedule) count whenever they are due: a rule's randomness can queue a
     * pick up to a day ahead, past the cooldown. A recurring per-post series
     * counts only when its next run falls within the cooldown, or one far-off
     * occurrence would keep the whole group out of every rule.
     *
     * @param int $post_id Post ID.
     *
     * @return bool
     */
    private function has_pending_run( $post_id ) {
        $row = ScheduleStore::get( (int) $post_id );
        if ( !\is_array( $row ) || empty( $row['state'] ) ) {
            return false;
        }
        if ( ScheduleStore::RUNNING === $row['state'] ) {
            return true;
        }
        if ( !\in_array( $row['state'], array(ScheduleStore::ACTIVE, ScheduleStore::QUEUED), true ) ) {
            return false;
        }
        $source = ( isset( $row['source'] ) ? (string) $row['source'] : '' );
        if ( 'recurring' !== (( isset( $row['mode'] ) ? (string) $row['mode'] : 'once' )) || ScheduleStore::rule_id_from_source( $source ) ) {
            return true;
        }
        return !empty( $row['run_at_gmt'] ) && (int) $row['run_at_gmt'] <= \time() + $this->cooldown();
    }

    /**
     * Re-date the published translations of a post that was just republished.
     *
     * @param array $payload `revivepress/republished` payload.
     *
     * @return void
     */
    public function on_republished( $payload ) {
        if ( self::$syncing || !\is_array( $payload ) || !empty( $payload['translation_of'] ) ) {
            return;
        }
        $source_id = ( isset( $payload['post_id'] ) ? (int) $payload['post_id'] : 0 );
        $new_id = ( isset( $payload['new_post_id'] ) ? (int) $payload['new_post_id'] : 0 );
        $mode = ( isset( $payload['mode'] ) ? (string) $payload['mode'] : '' );
        // Only a re-dated original: a duplicate is a new post, a Rewrite &
        // Republish copy replaces the original.
        if ( !$source_id || $source_id !== $new_id || 'republish' !== $mode || !$this->is_active() ) {
            return;
        }
        $source = \get_post( $source_id );
        if ( !$source instanceof WP_Post || '0000-00-00 00:00:00' === $source->post_date_gmt ) {
            return;
        }
        $translations = self::translations( $source_id );
        if ( empty( $translations ) ) {
            return;
        }
        $epoch = (int) \strtotime( $source->post_date_gmt . ' UTC' );
        $origin = ( isset( $payload['source'] ) ? (string) $payload['source'] : '' );
        $rule_id = ScheduleStore::rule_id_from_source( $origin );
        $rule = ( $rule_id ? RuleStore::config( $rule_id ) : null );
        $rule = ( \is_array( $rule ) && !empty( $rule ) ? $rule : null );
        $strategy = new StrategyUpdate();
        $synced = array();
        self::$syncing = true;
        try {
            foreach ( $translations as $post_id => $locale ) {
                if ( '' !== $this->skip_reason( $post_id ) ) {
                    continue;
                }
                $ctx = array(
                    'run_at_utc'     => $epoch,
                    'exact_utc'      => $epoch,
                    'position'       => 'one',
                    'statuses'       => array('publish'),
                    'rule'           => $this->rule_for( $rule, $post_id, $source_id ),
                    'rule_id'        => $rule_id,
                    'translation_of' => $source_id,
                    'language'       => $locale,
                );
                try {
                    $result = $strategy->execute( $post_id, $ctx );
                } catch ( \Throwable $e ) {
                    $result = new \WP_Error('revivepress_exception', $e->getMessage());
                }
                if ( \is_wp_error( $result ) ) {
                    $this->log( $post_id, array(
                        'action'  => self::EVENT,
                        'status'  => false,
                        'rule_id' => $rule_id,
                        'info'    => \sprintf( 
                            /* translators: 1: source post ID, 2: error message. */
                            \__( 'Not republished with its translation #%1$d: %2$s', 'wp-auto-republish' ),
                            $source_id,
                            $result->get_error_message()
                         ),
                    ) );
                    continue;
                }
                $this->mark_record( $post_id, array(
                    'translation_of' => $source_id,
                ) );
                $synced[] = (int) $post_id;
                $this->log( $post_id, array(
                    'action'  => self::EVENT,
                    'rule_id' => $rule_id,
                    'info'    => \sprintf( 
                        /* translators: 1: source post ID, 2: language locale such as fr_FR. */
                        \__( 'Republished together with its translation #%1$d (%2$s).', 'wp-auto-republish' ),
                        $source_id,
                        ( '' !== $locale ? $locale : \__( 'unknown language', 'wp-auto-republish' ) )
                     ),
                ) );
                $translated = \get_post( $post_id );
                // The same event as any republish: cache purge, history,
                // notifications, sharing. `translation_of` marks it.
                $this->do_action( 'republished', array(
                    'post_id'              => (int) $post_id,
                    'new_post_id'          => (int) $post_id,
                    'mode'                 => 'republish',
                    'source'               => $origin,
                    'run_at_utc'           => ( isset( $payload['run_at_utc'] ) ? (int) $payload['run_at_utc'] : 0 ),
                    'republished_at_local' => ( $translated ? $translated->post_date : '' ),
                    'translation_of'       => $source_id,
                ) );
            }
        } finally {
            self::$syncing = false;
        }
        // The source's undo record lists what the sync re-dated, so undoing
        // the source undoes them too.
        if ( $synced ) {
            $this->mark_record( $source_id, array(
                'translations' => $synced,
            ) );
        }
    }

    /**
     * The rule config a translation's republish runs with.
     *
     * The AI refresh (Premium) is kept only with the licence, so the
     * translation is refreshed at the same level as its source.
     *
     * @param array|null $rule      Rule config of the source's run.
     * @param int        $post_id   Translation post ID.
     * @param int        $source_id Source post ID.
     *
     * @return array|null
     */
    private function rule_for( $rule, $post_id, $source_id ) {
        if ( !\is_array( $rule ) ) {
            return null;
        }
        $with_ai = false;
        if ( !$with_ai ) {
            unset($rule['ai_refresh']);
        }
        return $rule;
    }

    /**
     * Add keys to a post's undo record.
     *
     * @param int   $post_id Post ID.
     * @param array $data    Keys to add.
     *
     * @return void
     */
    private function mark_record( $post_id, array $data ) {
        $record = Restore::get( $post_id );
        if ( null !== $record ) {
            \update_post_meta( (int) $post_id, Restore::META, \array_merge( $record, $data ) );
        }
    }

    /**
     * Translations an undo of the source's record would put back: re-dated
     * by that sync and unchanged since.
     *
     * @param int   $source_id Source post ID.
     * @param array $record    Source undo record.
     *
     * @return int[]
     */
    private function undoable( $source_id, $record ) {
        if ( !\is_array( $record ) || empty( $record['translations'] ) || !\is_array( $record['translations'] ) ) {
            return array();
        }
        $ids = array();
        foreach ( \wp_parse_id_list( $record['translations'] ) as $post_id ) {
            $own = Restore::get( $post_id );
            if ( null === $own || empty( $own['translation_of'] ) || (int) $own['translation_of'] !== (int) $source_id ) {
                continue;
                // Republished again on its own since, or undone.
            }
            if ( !empty( $record['time'] ) && (int) $own['time'] < (int) $record['time'] ) {
                continue;
                // Synced by an earlier republish of the source.
            }
            if ( true !== Restore::check( $post_id ) ) {
                continue;
                // Its date was changed after the sync.
            }
            if ( \is_user_logged_in() && !\current_user_can( 'edit_post', $post_id ) ) {
                continue;
            }
            $ids[] = (int) $post_id;
        }
        return $ids;
    }

    /**
     * Undo the translations synced by the republish that was just undone.
     *
     * @param array $payload post_id and the undo record.
     *
     * @return void
     */
    public function on_restored( $payload ) {
        $source_id = ( isset( $payload['post_id'] ) ? (int) $payload['post_id'] : 0 );
        $record = ( isset( $payload['record'] ) && \is_array( $payload['record'] ) ? $payload['record'] : array() );
        $ids = ( $source_id ? $this->undoable( $source_id, $record ) : array() );
        if ( empty( $ids ) ) {
            return;
        }
        $restore = new Restore();
        foreach ( $ids as $post_id ) {
            $restore->restore( $post_id );
        }
    }

    /**
     * Tell the undo confirmation which translations go back too.
     *
     * @param string[] $lines   Lines so far.
     * @param int      $post_id Source post ID.
     * @param array    $record  Undo record.
     *
     * @return string[]
     */
    public function restore_preview( $lines, $post_id, $record ) {
        $ids = $this->undoable( (int) $post_id, $record );
        if ( empty( $ids ) ) {
            return $lines;
        }
        $names = array();
        foreach ( $ids as $id ) {
            $locale = self::locale( $id );
            $names[] = '“' . \wp_strip_all_tags( \get_the_title( $id ) ) . '”' . (( '' !== $locale ? ' (' . $locale . ')' : '' ));
        }
        $lines = (array) $lines;
        $lines[] = \sprintf( 
            /* translators: %s: comma-separated list of post titles with their language. */
            \__( 'The translations republished with it go back to their earlier dates too: %s.', 'wp-auto-republish' ),
            \implode( ', ', $names )
         );
        return $lines;
    }

    /**
     * Fetch extra candidates, so the posts filter_selection() leaves out
     * still fill the run.
     *
     * @param array $args    WP_Query arguments.
     * @param int   $rule_id Rule ID.
     * @param array $config  Rule config.
     * @param int   $limit   Posts the run will use.
     *
     * @return array
     */
    public function query_args(
        $args,
        $rule_id,
        $config = array(),
        $limit = 1
    ) {
        if ( !\is_array( $args ) || !$this->is_active() ) {
            return $args;
        }
        $limit = \max( 1, (int) $limit );
        $fetch = \min( $limit * 3, $limit + 50 );
        $args['posts_per_page'] = \max( $fetch, ( isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : $limit ) );
        return $args;
    }

    /**
     * Keep one post per translation group in a rule selection.
     *
     * Leaves out a candidate when another post of its group comes earlier,
     * when a post of its group already has a run queued, or when the sync
     * re-dated it within the cooldown.
     *
     * @param int[] $ids Ordered candidate post IDs.
     *
     * @return int[]
     */
    public function filter_selection( $ids ) {
        if ( !\is_array( $ids ) || empty( $ids ) || !$this->is_active() ) {
            return $ids;
        }
        $groups = array();
        $all = array();
        foreach ( \wp_parse_id_list( $ids ) as $id ) {
            $groups[$id] = \array_keys( self::translations( $id ) );
            $all = \array_merge( $all, array($id), $groups[$id] );
        }
        ScheduleStore::prime( 'post', $all );
        $seen = array();
        $kept = array();
        foreach ( $groups as $id => $group ) {
            if ( isset( $seen[$id] ) ) {
                continue;
            }
            $blocked = $this->recently_redated( $id, true );
            foreach ( $group as $other ) {
                if ( $blocked ) {
                    break;
                }
                $blocked = isset( $seen[$other] ) || $this->has_pending_run( $other );
            }
            if ( $blocked ) {
                continue;
            }
            $kept[] = $id;
            $seen[$id] = true;
            foreach ( $group as $other ) {
                $seen[$other] = true;
            }
        }
        return $kept;
    }

}
