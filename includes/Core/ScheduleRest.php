<?php

/**
 * Schedule REST endpoints.
 *
 * Shared backend for every editor: the Gutenberg sidebar reads and writes
 * through this controller; the Classic metabox posts through the same
 * Config validation. No internal scheduler/action IDs are exposed.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage RevivePress\Core
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Core;

use WP_REST_Server;
use WP_REST_Request;
use RevivePress\Engine\Clock;
use RevivePress\Engine\Recurrence;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;
use RevivePress\Engine\ScheduleStore;
use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Core\Rules\RulesPage;
use RevivePress\Core\Rules\RuleStore;
defined( 'ABSPATH' ) || exit;
/**
 * Schedule REST controller.
 */
final class ScheduleRest {
    use Hooker;
    use HelperFunctions;
    /**
     * REST namespace of the schedule routes.
     */
    const REST_NAMESPACE = 'revivepress/v1';

    /**
     * Schedule manager used to (re)arm saved schedules.
     *
     * @var Manager
     */
    private $manager;

    /**
     * Constructor.
     */
    public function __construct() {
        $this->manager = new Manager();
    }

    /**
     * Register functions.
     *
     * @return void
     */
    public function register() {
        $this->action( 'rest_api_init', 'register_routes' );
    }

    /**
     * Register the routes.
     *
     * @return void
     */
    public function register_routes() {
        register_rest_route( self::REST_NAMESPACE, '/schedule/(?P<object_type>post|rule)/(?P<object_id>\\d+)', array(array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => array($this, 'get_schedule'),
            'permission_callback' => array($this, 'can_edit'),
            'args'                => array(
                'object_type' => array(
                    'required' => true,
                ),
                'object_id'   => array(
                    'required'          => true,
                    'sanitize_callback' => 'absint',
                ),
            ),
        ), array(
            'methods'             => WP_REST_Server::EDITABLE,
            'callback'            => array($this, 'save_schedule'),
            'permission_callback' => array($this, 'can_edit_schedule'),
            'args'                => array(
                'object_type' => array(
                    'required' => true,
                ),
                'object_id'   => array(
                    'required'          => true,
                    'sanitize_callback' => 'absint',
                ),
            ),
        )) );
        register_rest_route( self::REST_NAMESPACE, '/schedule/preview', array(array(
            'methods'             => WP_REST_Server::EDITABLE,
            'callback'            => array($this, 'preview_schedule'),
            'permission_callback' => array($this, 'can_manage'),
            'args'                => array(
                'config'  => array(
                    'required' => true,
                ),
                'post_id' => array(
                    'required'          => false,
                    'sanitize_callback' => 'absint',
                ),
                'rule_id' => array(
                    'required'          => false,
                    'sanitize_callback' => 'absint',
                ),
            ),
        )) );
    }

    /**
     * Permission check for the schedule preview.
     *
     * Admins (rules page) or any user that can edit the post whose metabox
     * is asking for a preview.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function can_manage( $request ) {
        $post_id = (int) $request->get_param( 'post_id' );
        if ( $post_id && \get_post( $post_id ) && \current_user_can( 'edit_post', $post_id ) ) {
            return true;
        }
        return \current_user_can( $this->do_filter( 'manage_options_capability', 'manage_options' ) );
    }

    /**
     * Permission check: the user must be able to edit the object.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool
     */
    public function can_edit( $request ) {
        $object_type = (string) $request->get_param( 'object_type' );
        $object_id = (int) $request->get_param( 'object_id' );
        if ( 'rule' === $object_type ) {
            // Same (filterable) capability the Rules screen uses.
            return \current_user_can( $this->do_filter( 'manage_options_capability', 'manage_options' ) );
        }
        if ( !$object_id || !\get_post( $object_id ) ) {
            return false;
        }
        return \current_user_can( 'edit_post', $object_id );
    }

    /**
     * Permission check for writing a schedule (single-post editor path).
     *
     * The per-post schedule editor (metabox / Gutenberg sidebar) is a
     * premium capability: free builds get a 403 even for users who can
     * edit the post. Rule writes are rejected by the callback itself.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return bool|\WP_Error
     */
    public function can_edit_schedule( $request ) {
        $can_edit = $this->can_edit( $request );
        if ( !$can_edit || 'rule' === (string) $request->get_param( 'object_type' ) ) {
            return $can_edit;
        }
        $object_id = (int) $request->get_param( 'object_id' );
        return new \WP_Error('revivepress_rest_premium_required', \__( 'Per-post republish schedules are available in the premium version.', 'wp-auto-republish' ), array(
            'status' => 403,
        ));
    }

    /**
     * GET: the normalized config + schedule state summary.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return \WP_REST_Response
     */
    public function get_schedule( $request ) {
        $object_type = (string) $request->get_param( 'object_type' );
        $object_id = (int) $request->get_param( 'object_id' );
        return \rest_ensure_response( $this->payload( $object_type, $object_id ) );
    }

    /**
     * POST: validate + store the config, then (re)arm the schedule.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return \WP_REST_Response|\WP_Error
     */
    public function save_schedule( $request ) {
        if ( 'rule' === $request->get_param( 'object_type' ) ) {
            return new \WP_Error('revivepress_rest_forbidden', \__( 'Rules are managed from the Republish Rules page.', 'wp-auto-republish' ), array(
                'status' => 400,
            ));
        }
        $object_type = 'post';
        $object_id = (int) $request->get_param( 'object_id' );
        $config = $request->get_param( 'config' );
        $config = Config::sanitize( ( is_array( $config ) ? $config : array() ) );
        Config::store( $object_id, $config );
        // A post given its own schedule is no longer "Off" for republishing
        // (as in the editor box), or every run would be skipped.
        if ( Config::is_enabled( $config ) ) {
            \delete_post_meta( $object_id, '_wpar_exclude_auto_republish' );
        }
        // Editing a schedule resets the occurrence counter (parity with the
        // metabox save path); otherwise an "end after N runs" series edited
        // here would finish early, counting runs of the previous schedule.
        if ( ScheduleStore::row( $object_type, $object_id ) ) {
            ScheduleStore::update( $object_type, $object_id, array(
                'occurrences' => 0,
            ) );
        }
        // enable() also disarms a disabled config, but only a run this
        // per-post schedule owns: a run a rule scheduled stays pending.
        $this->manager->enable(
            $object_type,
            $object_id,
            $config,
            'single'
        );
        return \rest_ensure_response( $this->payload( $object_type, $object_id ) );
    }

    /**
     * POST: validate a schedule config without saving and return the
     * human summary, upcoming runs and validation warnings. Powers the
     * live preview in the rule builder.
     *
     * @param WP_REST_Request $request Request.
     *
     * @return \WP_REST_Response
     */
    public function preview_schedule( $request ) {
        $config = $request->get_param( 'config' );
        $config = ( is_array( $config ) ? $config : array() );
        // Tolerate flat client payloads (older cached builders) by nesting
        // the interval before sanitizing.
        if ( !isset( $config['after'] ) && (isset( $config['after_number'] ) || isset( $config['after_unit'] )) ) {
            $config['after'] = array(
                'number' => ( isset( $config['after_number'] ) ? $config['after_number'] : 1 ),
                'unit'   => ( isset( $config['after_unit'] ) ? $config['after_unit'] : 'days' ),
            );
        }
        $raw_dates = ( isset( $config['dates'] ) ? $config['dates'] : array() );
        $config = Config::sanitize( $config );
        $past_once = '';
        // Runs the saved rule already had, as long as its schedule stays the
        // same series: "end after N runs" may have finished it.
        $rule = ( $request->get_param( 'rule_id' ) ? RuleStore::get( (int) $request->get_param( 'rule_id' ) ) : null );
        $occurrences = ( $rule && !Config::starts_new_series( RuleStore::schedule_from_config( RuleStore::decode_config( $rule ) ), $config ) ? (int) $rule['occurrences'] : 0 );
        $warnings = array();
        $enabled = Config::is_enabled( $config );
        $now = Clock::now();
        if ( !$enabled ) {
            $warnings[] = \__( 'The schedule is disabled — nothing will run.', 'wp-auto-republish' );
        }
        if ( 'recurring' === $config['mode'] && '' === $config['start_date'] ) {
            $warnings[] = \__( 'Recurring schedules need a start date.', 'wp-auto-republish' );
        }
        if ( 'date' === $config['mode'] ) {
            if ( '' === $config['on_date'] ) {
                $warnings[] = \__( 'Pick a date for this schedule.', 'wp-auto-republish' );
            } else {
                // A one-time run in the past is still armed (it catches up
                // about a minute after saving), so say so instead of listing it
                // as an ordinary upcoming run.
                $once = Recurrence::first( $config, $now );
                if ( null !== $once && $once <= $now ) {
                    $past_once = \__( 'This date and time is in the past — it will run right away once saved.', 'wp-auto-republish' );
                    $warnings[] = $past_once;
                }
            }
        }
        if ( 'custom' === $config['mode'] ) {
            // A line that is not a date is dropped on save: name it.
            $lines = ( \is_array( $raw_dates ) ? \array_values( $raw_dates ) : \preg_split( '/\\r\\n|\\r|\\n/', (string) $raw_dates ) );
            $bad = array();
            foreach ( (array) $lines as $index => $line ) {
                if ( \is_scalar( $line ) && '' !== \trim( (string) $line ) && null === Config::sanitize_datetime( $line ) ) {
                    $bad[] = \number_format_i18n( $index + 1 );
                }
            }
            if ( $bad && !empty( $config['dates'] ) ) {
                /* translators: %s: line number, or several separated by commas. */
                $warnings[] = \sprintf( \_n(
                    'Line %s of the custom dates is not a valid date. Use YYYY-MM-DD HH:MM, for example 2030-05-15 09:30.',
                    'Lines %s of the custom dates are not valid dates. Use YYYY-MM-DD HH:MM, for example 2030-05-15 09:30.',
                    \count( $bad ),
                    'wp-auto-republish'
                ), \implode( ', ', $bad ) );
            }
            if ( empty( $config['dates'] ) ) {
                $warnings[] = \__( 'Add at least one valid date (YYYY-MM-DD HH:MM:SS).', 'wp-auto-republish' );
            } else {
                $future = array_filter( $config['dates'], function ( $date ) use($now) {
                    $epoch = Clock::local_to_utc( (string) $date );
                    return null !== $epoch && $epoch > $now;
                } );
                if ( empty( $future ) ) {
                    $warnings[] = \__( 'All custom dates are in the past — add future dates.', 'wp-auto-republish' );
                }
            }
        }
        if ( 'on' === $config['end'] ) {
            if ( '' === $config['end_on'] ) {
                $warnings[] = \__( 'Pick an end date for this schedule.', 'wp-auto-republish' );
            } else {
                $end_on = Clock::local_to_utc( $config['end_on'] . ' 23:59:59' );
                if ( null !== $end_on && $end_on <= $now ) {
                    $warnings[] = \__( 'The end date is in the past — the schedule will never run.', 'wp-auto-republish' );
                }
            }
        }
        // Config::sanitize() pins the window end to :59 seconds, so compare
        // the H:i part only (an exact match could never trigger otherwise).
        if ( '' !== $config['window_start'] && substr( $config['window_start'], 0, 5 ) === substr( $config['window_end'], 0, 5 ) ) {
            $warnings[] = \__( 'The daily window start and end are identical.', 'wp-auto-republish' );
        }
        if ( 'recurring' === $config['mode'] && ('' === $config['window_start']) !== ('' === $config['window_end']) ) {
            $warnings[] = \__( 'The daily window needs both a start and an end time. Fill in both, or clear both to run at any time.', 'wp-auto-republish' );
        }
        $runs = (int) $this->do_filter( 'preview/runs', 5 );
        $preview_local = ( $enabled ? $this->format_epochs( Recurrence::preview(
            $config,
            $now,
            $runs,
            $occurrences
        ) ) : array() );
        // Only when nothing above explains it (a missing start date does).
        if ( $enabled && empty( $preview_local ) && empty( $warnings ) ) {
            $warnings[] = \__( 'No upcoming runs — this schedule has finished.', 'wp-auto-republish' );
        }
        return \rest_ensure_response( array(
            'valid'     => $enabled && !empty( $preview_local ),
            'summary'   => RulesPage::schedule_summary( $config ),
            'preview'   => $preview_local,
            'warnings'  => $warnings,
            'past_once' => $past_once,
        ) );
    }

    /**
     * Response payload (no internal scheduler/action IDs).
     *
     * @param string $object_type post|rule.
     * @param int    $object_id   Object ID.
     *
     * @return array
     */
    private function payload( $object_type, $object_id ) {
        $config = ( 'rule' === $object_type ? Config::sanitize( RuleStore::get_schedule_config( $object_id ) ) : Config::get( $object_id ) );
        $row = ScheduleStore::row( $object_type, $object_id );
        $format = Clock::display_format();
        return array(
            'config'   => $config,
            'summary'  => RulesPage::schedule_summary( $config ),
            'enabled'  => Config::is_enabled( $config ),
            'schedule' => array(
                'state'       => ( $row ? (string) $row['state'] : ScheduleStore::IDLE ),
                'next_run'    => ( $row && (int) $row['run_at_gmt'] > 0 ? \wp_date( $format, (int) $row['run_at_gmt'] ) : '' ),
                'occurrences' => ( $row ? (int) $row['occurrences'] : 0 ),
                'last_run'    => ( $row && (int) $row['last_run_gmt'] > 0 ? \wp_date( $format, (int) $row['last_run_gmt'] ) : '' ),
                'preview'     => $this->format_epochs( Recurrence::preview( $config, Clock::now(), 3 ) ),
            ),
        );
    }

    /**
     * Format UTC epochs as site-local display strings.
     *
     * @param int[] $epochs UTC epochs.
     *
     * @return string[]
     */
    private function format_epochs( array $epochs ) {
        $format = Clock::display_format();
        return array_map( function ( $epoch ) use($format) {
            return \wp_date( $format, $epoch );
        }, $epochs );
    }

}
