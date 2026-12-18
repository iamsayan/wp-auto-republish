<?php
/**
 * "Build with AI": turn a plain-language description into a republish rule.
 *
 * The site owner types e.g. "Every Monday at 9am, republish 3 posts older
 * than 6 months from the News category". The AI answers with the same input
 * the `create-rule` ability accepts; it is run through the exact sanitizers
 * the rule builder uses (so free-build limits and premium-only options are
 * enforced as usual) and kept as a per-user draft. The draft is shown as a
 * plain-language summary that can be refined ("make it 5 posts"), created
 * in one click, or opened in the full builder with the AI-filled fields
 * highlighted. Nothing is saved before the person confirms.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Generation
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Generation;

use RevivePress\AI\Abilities\CreateRule;
use RevivePress\AI\Abilities\Helpers;
use RevivePress\AI\Support;
use RevivePress\Core\Rules\RuleStore;
use RevivePress\Core\Rules\RulesPage;
use RevivePress\Engine\Schedule\Config;
use RevivePress\Engine\Schedule\Manager;

defined( 'ABSPATH' ) || exit;

/**
 * Drafts rules from a description and keeps the draft until it is used.
 */
final class RuleDrafter {

	/**
	 * Transient prefix of the per-user draft.
	 */
	const DRAFT_PREFIX = 'rvp_ai_ruledraft_';

	/**
	 * Longest accepted description or change request.
	 */
	const INPUT_MAX = 600;

	/**
	 * How long an unused draft is kept.
	 */
	const DRAFT_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Register the REST routes.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! Support::has_ai_client() || ! Support::has_abilities() ) {
			return;
		}

		\add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * `POST revivepress/v1/ai/rules/draft` {description, refine} and
	 * `POST revivepress/v1/ai/rules/draft/save` {name, enabled}.
	 *
	 * @return void
	 */
	public function register_routes() {
		$permission = function () {
			return \current_user_can( Support::manage_capability() );
		};

		\register_rest_route(
			Support::REST_NAMESPACE,
			'/ai/rules/draft',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_draft' ),
				'permission_callback' => $permission,
				'args'                => array(
					'description' => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 3,
						'maxLength' => self::INPUT_MAX,
					),
					'refine'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		\register_rest_route(
			Support::REST_NAMESPACE,
			'/ai/rules/draft/save',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rest_save' ),
				'permission_callback' => $permission,
				'args'                => array(
					'name'    => array(
						'type'      => 'string',
						'maxLength' => 190,
					),
					'enabled' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
			)
		);
	}

	/**
	 * REST: draft (or refine the current draft) and return its summary card.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_draft( $request ) {
		if ( ! RuleStore::can_create_rules() ) {
			return self::limit_error();
		}

		$base = null;
		if ( $request->get_param( 'refine' ) ) {
			$base = self::peek_draft();
			if ( ! $base ) {
				return new \WP_Error( 'revivepress_ai_draft_expired', \__( 'That draft has expired. Describe the rule again to start over.', 'wp-auto-republish' ), array( 'status' => 409 ) );
			}
		}

		$draft = self::draft( (string) $request->get_param( 'description' ), $base );
		if ( \is_wp_error( $draft ) ) {
			return $draft;
		}

		\set_transient( self::DRAFT_PREFIX . \get_current_user_id(), $draft, self::DRAFT_TTL );

		return \rest_ensure_response( self::card( $draft ) );
	}

	/**
	 * REST: create the rule from the current draft.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_save( $request ) {
		if ( ! RuleStore::can_create_rules() ) {
			return self::limit_error();
		}

		$draft = self::peek_draft();

		// Claim the draft before creating anything: only the request whose
		// delete removed it goes on, so a double submit makes one rule.
		if ( ! $draft || ! \delete_transient( self::DRAFT_PREFIX . \get_current_user_id() ) ) {
			return new \WP_Error( 'revivepress_ai_draft_expired', \__( 'That draft has expired. Describe the rule again to start over.', 'wp-auto-republish' ), array( 'status' => 409 ) );
		}

		$name = RuleStore::sanitize_name( (string) $request->get_param( 'name' ) );
		if ( '' === $name ) {
			$name = $draft['name'];
		}

		$enabled = (bool) $request->get_param( 'enabled' );
		$config  = RuleStore::sanitize_config( $draft['config'] );

		$config['schedule'] = Config::sanitize( isset( $draft['config']['schedule'] ) ? (array) $draft['config']['schedule'] : array() );

		$rule_id = RuleStore::create( $name, $config, $enabled );
		if ( ! $rule_id ) {
			\set_transient( self::DRAFT_PREFIX . \get_current_user_id(), $draft, self::DRAFT_TTL );
			return new \WP_Error( 'revivepress_rule_save_failed', \__( 'The rule could not be saved.', 'wp-auto-republish' ), array( 'status' => 500 ) );
		}

		// Arm the rule's durable schedule (same as the rule builder).
		$manager = new Manager();
		if ( $enabled && Config::is_enabled( $config['schedule'] ) ) {
			$manager->enable( 'rule', $rule_id, $config['schedule'], 'rule' );
		} else {
			$manager->disable( 'rule', $rule_id );
		}

		return \rest_ensure_response(
			array(
				'rule_id'  => (int) $rule_id,
				'redirect' => \admin_url( 'admin.php?page=revivepress&saved=1' ),
			)
		);
	}

	/**
	 * Draft a rule from a description, or apply a change to `$base`.
	 *
	 * @param string     $description What the rule should do (or the change), any language.
	 * @param array|null $base        Current draft when refining.
	 *
	 * @return array|\WP_Error Draft {name, config, fields, history, summary, warnings, description}.
	 */
	public static function draft( $description, $base = null ) {
		$description = Writer::clean_line( $description, self::INPUT_MAX );
		if ( '' === $description ) {
			return new \WP_Error( 'revivepress_ai_empty', \__( 'Describe what the rule should do.', 'wp-auto-republish' ), array( 'status' => 400 ) );
		}

		$refining = \is_array( $base ) && isset( $base['config'] );

		$system = \implode(
			"\n",
			array(
				'You configure a "republish rule" for RevivePress, a WordPress plugin that periodically moves older posts back to the top of the site with a fresh date.',
				$refining
					? 'You are given the current rule settings and a change request. Apply only the requested change and reply with the complete updated settings, keeping everything else as it is.'
					: 'Turn the site owner\'s description into the rule settings described by the JSON schema.',
				'Rules:',
				'- Only set what is asked for or clearly implied; leave everything else out so the defaults apply.',
				'- Times are site-local, 24-hour "HH:MM". Dates are "YYYY-MM-DD". Ages use shorthand such as "6m" (months), "1y", "3w", "10d".',
				'- A recurring schedule needs "repeats" and "at_time". For specific days of the week use repeats "daily" with "weekdays".',
				'- Only use post types and taxonomy terms from the lists below, written exactly as given. If something named does not exist, leave it out.',
				'- "name": a short, descriptive rule name in the language of the description.',
				Client::data_rule(),
				'Reply with JSON only, matching the given schema.',
			)
		);

		$parts = array(
			'Today: ' . \wp_date( 'l, Y-m-d H:i' ) . ' (' . \wp_timezone_string() . ').',
			'Post types: ' . \implode( ', ', self::post_types() ) . '.',
			'Taxonomy terms (value = name): ' . self::terms(),
		);

		if ( $refining ) {
			$current         = Helpers::public_config( $base['config'] );
			$current['name'] = $base['name'];
			unset( $current['taxonomy_labels'], $current['social'] );

			$parts[] = 'Current rule settings: ' . Client::fence( 'current', \wp_json_encode( $current ), 6000 );
			$parts[] = 'Change request: ' . Client::fence( 'change', $description, self::INPUT_MAX );
		} else {
			$parts[] = 'Description: ' . Client::fence( 'description', $description, self::INPUT_MAX );
		}

		$data = Client::json(
			$system,
			\implode( "\n\n", $parts ),
			self::schema(),
			array(
				'temperature' => 0.2,
				'max_tokens'  => 1500,
				'feature'     => 'rule',
			)
		);
		if ( \is_wp_error( $data ) ) {
			return $data;
		}

		return self::to_draft( $data, $description, $base );
	}

	/**
	 * Turn the model's answer into a sanitized draft. Public for tests.
	 *
	 * @param array      $data        Model output (create-rule input shape).
	 * @param string     $description Description or change request.
	 * @param array|null $base        Draft being refined.
	 *
	 * @return array
	 */
	public static function to_draft( array $data, $description = '', $base = null ) {
		$refining = \is_array( $base ) && isset( $base['config'] );
		$schema   = self::schema();
		$data     = \array_intersect_key( $data, $schema['properties'] );

		// Providers do not always honour the schema: drop values of the wrong
		// JSON type (an array where a string belongs, …) before they reach the
		// config code, which expects the shapes the ability input guarantees.
		foreach ( $data as $key => $value ) {
			$prop = $schema['properties'][ $key ];
			if ( \is_array( $value ) && isset( $prop['properties'] ) && \is_array( $prop['properties'] ) ) {
				foreach ( $value as $sub => $sub_value ) {
					if ( isset( $prop['properties'][ $sub ] ) && ! self::type_matches( $sub_value, $prop['properties'][ $sub ] ) ) {
						unset( $data[ $key ][ $sub ] );
					}
				}
			} elseif ( ! self::type_matches( $value, $prop ) ) {
				unset( $data[ $key ] );
			}
		}

		// Unknown post types would be rejected by the ability; drop them
		// instead so one wrong guess does not lose the whole draft.
		if ( isset( $data['post_types'] ) ) {
			$data['post_types'] = \array_values( \array_intersect( (array) $data['post_types'], self::post_types() ) );
			if ( empty( $data['post_types'] ) ) {
				unset( $data['post_types'] );
			}
		}

		if ( \is_wp_error( Helpers::check_post_types( $data ) ) ) {
			unset( $data['post_types'] );
		}

		$name = RuleStore::sanitize_name( isset( $data['name'] ) && \is_scalar( $data['name'] ) ? (string) $data['name'] : '' );
		if ( '' === $name ) {
			$name = $refining ? $base['name'] : \__( 'AI drafted rule', 'wp-auto-republish' );
		}

		$start  = $refining ? $base['config'] : Helpers::default_config();
		$config = Helpers::config_from_input( $data, $start );

		// Fields the AI set, so the builder can point them out.
		$fields = $refining && isset( $base['fields'] ) ? (array) $base['fields'] : array();
		$before = Helpers::public_config( $start );
		$after  = Helpers::public_config( $config );
		foreach ( $after as $key => $value ) {
			if ( 'taxonomy_labels' !== $key && ( ! \array_key_exists( $key, $before ) || \wp_json_encode( $before[ $key ] ) !== \wp_json_encode( $value ) ) ) {
				$fields[] = self::field_name( $key );
			}
		}
		if ( ! $refining || $name !== $base['name'] ) {
			$fields[] = self::field_name( 'name' );
		}

		$history   = $refining && isset( $base['history'] ) ? (array) $base['history'] : array();
		$history[] = $description;

		$preview = Helpers::preview_schedule( $config['schedule'], 3 );

		return array(
			'name'        => $name,
			'config'      => $config,
			'fields'      => \array_values( \array_unique( \array_filter( $fields ) ) ),
			'history'     => \array_slice( $history, -10 ),
			'description' => (string) \reset( $history ),
			'summary'     => RulesPage::schedule_summary( $config['schedule'] ),
			'warnings'    => isset( $preview['warnings'] ) ? \array_values( (array) $preview['warnings'] ) : array(),
			'next_runs'   => isset( $preview['next_runs'] ) ? \array_values( (array) $preview['next_runs'] ) : array(),
		);
	}

	/**
	 * The summary card the builder shows for a draft.
	 *
	 * @param array $draft Draft.
	 *
	 * @return array {name, items[{icon, text}], runs[], warnings[], history[], edit_url}
	 */
	public static function card( array $draft ) {
		$format = \get_option( 'date_format' ) . ' ' . \get_option( 'time_format' );
		$runs   = array();

		foreach ( (array) $draft['next_runs'] as $iso ) {
			$epoch = \strtotime( (string) $iso );
			if ( $epoch ) {
				$runs[] = \wp_date( $format, $epoch );
			}
		}

		return array(
			'name'     => $draft['name'],
			'items'    => self::describe( $draft['config'] ),
			'runs'     => $runs,
			'warnings' => \array_values( \array_filter( \array_map( 'strval', (array) $draft['warnings'] ) ) ),
			'history'  => \array_values( (array) $draft['history'] ),
			'edit_url' => \admin_url( 'admin.php?page=revivepress&add=1&ai_draft=1' ),
		);
	}

	/**
	 * Plain-language lines describing a rule config.
	 *
	 * @param array $config Rule config (with schedule).
	 *
	 * @return array[] {icon (dashicon), text}
	 */
	public static function describe( array $config ) {
		$schedule = isset( $config['schedule'] ) ? Config::sanitize( (array) $config['schedule'] ) : Config::defaults();
		$config   = RuleStore::sanitize_config( $config );
		$items    = array();

		$items[] = array(
			'icon' => 'clock',
			'text' => self::schedule_text( $schedule ),
		);

		$number = (int) $config['number_posts'];
		$combos = RulesPage::order_combo_labels();
		$combo  = RulesPage::order_combo_key( $config['orderby'], $config['order'] );
		$order  = isset( $combos[ $combo ] ) ? $combos[ $combo ] : RulesPage::orderby_label( $config['orderby'] );

		$items[] = array(
			'icon' => 'admin-post',
			'text' => ( 0 === $number
				? \__( 'Every eligible post each run', 'wp-auto-republish' )
				/* translators: %s: number of posts. */
				: \sprintf( \_n( '%s post per run', '%s posts per run', $number, 'wp-auto-republish' ), \number_format_i18n( $number ) ) )
				. ' · ' . $order,
		);

		$types = array();
		foreach ( (array) $config['post_types'] as $type ) {
			$object  = \get_post_type_object( $type );
			$types[] = $object ? $object->labels->name : $type;
		}
		if ( $types ) {
			$items[] = array(
				'icon' => 'admin-page',
				/* translators: %s: post type names. */
				'text' => \sprintf( \__( 'From: %s', 'wp-auto-republish' ), \implode( ', ', $types ) ),
			);
		}

		$age = self::age_text( $config['age_min'], $config['age_max'] );
		if ( '' !== $age ) {
			$items[] = array(
				'icon' => 'calendar-alt',
				'text' => $age,
			);
		}

		if ( ! empty( $config['taxonomies'] ) ) {
			$labels = \array_filter( \array_map( array( Helpers::class, 'term_label' ), (array) $config['taxonomies'] ) );
			if ( $labels ) {
				$items[] = array(
					'icon' => 'category',
					'text' => \sprintf(
						/* translators: %s: term names. */
						'exclude' === $config['taxonomies_filter'] ? \__( 'Not in: %s', 'wp-auto-republish' ) : \__( 'Only in: %s', 'wp-auto-republish' ),
						\implode( ', ', $labels )
					),
				);
			}
		}

		if ( (int) $config['daily_cap'] > 0 ) {
			$items[] = array(
				'icon' => 'shield',
				/* translators: %s: number of posts. */
				'text' => \sprintf( \__( 'At most %s per day', 'wp-auto-republish' ), \number_format_i18n( (int) $config['daily_cap'] ) ),
			);
		}

		if ( 'clone' === $config['republish_action'] ) {
			$items[] = array(
				'icon' => 'admin-page',
				'text' => \__( 'Publishes a fresh copy; the original stays as it is', 'wp-auto-republish' ),
			);
		}

		if ( ! empty( $config['ai_refresh'] ) && \is_array( $config['ai_refresh'] ) ) {
			$parts = array();
			if ( ! empty( $config['ai_refresh']['title'] ) ) {
				$parts[] = ! empty( $config['ai_refresh']['title_test'] ) && empty( $config['ai_refresh']['review'] ) && ! empty( $config['ai_refresh']['title'] )
					/* translators: %d: number of days. */
					? \sprintf( \__( 'title (A/B tested for %d days)', 'wp-auto-republish' ), isset( $config['ai_refresh']['test_days'] ) ? (int) $config['ai_refresh']['test_days'] : 14 )
					: \__( 'title', 'wp-auto-republish' );
			}
			if ( ! empty( $config['ai_refresh']['note'] ) ) {
				$parts[] = \__( '“Updated” note', 'wp-auto-republish' );
			}
			if ( ! empty( $config['ai_refresh']['excerpt'] ) ) {
				$parts[] = \__( 'excerpt', 'wp-auto-republish' );
			}
			if ( ! empty( $config['ai_refresh']['facts'] ) ) {
				$parts[] = ! empty( $config['ai_refresh']['web_check'] ) ? \__( 'outdated facts (checked on the web)', 'wp-auto-republish' ) : \__( 'outdated facts', 'wp-auto-republish' );
			}
			if ( ! empty( $config['ai_refresh']['meta'] ) ) {
				$parts[] = \__( 'meta description', 'wp-auto-republish' );
			}
			// The featured image is never part of a review.
			$image = empty( $config['ai_refresh']['review'] ) && isset( $config['ai_refresh']['image'] ) ? (string) $config['ai_refresh']['image'] : 'off';
			if ( 'generate' === $image ) {
				$parts[] = \__( 'featured image (generated)', 'wp-auto-republish' );
			} elseif ( 'library' === $image ) {
				$parts[] = \__( 'featured image (from the media library)', 'wp-auto-republish' );
			}
			if ( $parts ) {
				$items[] = array(
					'icon' => 'superhero-alt',
					'text' => ! empty( $config['ai_refresh']['review'] )
						/* translators: %s: refreshed parts. */
						? \sprintf( \__( 'AI proposes changes to the %s for your review', 'wp-auto-republish' ), \implode( ', ', $parts ) )
						/* translators: %s: refreshed parts. */
						: \sprintf( \__( 'AI refreshes the %s', 'wp-auto-republish' ), \implode( ', ', $parts ) ),
				);
			}
		}

		if ( ! empty( $config['ai_select']['enabled'] ) ) {
			$items[] = array(
				'icon' => 'superhero-alt',
				/* translators: %s: minimum score out of 10. */
				'text' => \sprintf( \__( 'AI picks only evergreen posts (score %s/10 or more)', 'wp-auto-republish' ), \number_format_i18n( (int) $config['ai_select']['min_score'] ) ),
			);
		}

		$search = isset( $config['search'] ) && \is_array( $config['search'] ) ? RuleStore::sanitize_search( $config['search'] ) : null;
		if ( $search && 'declining' === $search['mode'] ) {
			$items[] = array(
				'icon' => 'chart-line',
				/* translators: %s: minimum drop in percent, such as "30%". */
				'text' => \sprintf( \__( 'Picks posts losing search traffic (down %s or more)', 'wp-auto-republish' ), \number_format_i18n( (int) $search['drop'] ) . '%' ),
			);
		} elseif ( $search && 'striking' === $search['mode'] ) {
			$items[] = array(
				'icon' => 'chart-line',
				/* translators: 1: best average position, 2: worst average position. */
				'text' => \sprintf( \__( 'Picks posts ranking at positions %1$s to %2$s in Google', 'wp-auto-republish' ), \number_format_i18n( (float) $search['min_position'], 1 ), \number_format_i18n( (float) $search['max_position'], 1 ) ),
			);
		} elseif ( $search && 'seasonal' === $search['mode'] ) {
			$items[] = array(
				'icon' => 'chart-line',
				/* translators: %s: number of days. */
				'text' => \sprintf( \_n( 'Picks seasonal posts %s day before their busiest season', 'Picks seasonal posts %s days before their busiest season', (int) $search['lead_days'], 'wp-auto-republish' ), \number_format_i18n( (int) $search['lead_days'] ) ),
			);
		}

		return $items;
	}

	/**
	 * Take (and forget) the current user's draft; the builder's prefill.
	 *
	 * @return array|null
	 */
	public static function take_draft() {
		$draft = self::peek_draft();
		\delete_transient( self::DRAFT_PREFIX . \get_current_user_id() );

		return $draft;
	}

	/**
	 * The current user's draft, left in place.
	 *
	 * @return array|null
	 */
	public static function peek_draft() {
		$draft = \get_transient( self::DRAFT_PREFIX . \get_current_user_id() );

		return \is_array( $draft ) && isset( $draft['config'], $draft['name'] ) ? $draft : null;
	}

	/**
	 * "Free version allows one rule" error.
	 *
	 * @return \WP_Error
	 */
	private static function limit_error() {
		return new \WP_Error( 'revivepress_rule_limit', \__( 'The free version allows exactly one Republish Rule. Upgrade to Premium to create unlimited rules.', 'wp-auto-republish' ), array( 'status' => 403 ) );
	}

	/**
	 * Builder form field name (prefix) for a create-rule input key.
	 *
	 * @param string $key Input key.
	 *
	 * @return string
	 */
	private static function field_name( $key ) {
		$map = array(
			'name'                   => 'rvp_rule[name]',
			'schedule'               => 'rvp_rule[schedule]',
			'require_featured_image' => 'rvp_rule[config][thumbnail]',
			'exclude_sticky'         => 'rvp_rule[config][sticky]',
			'skip_unchanged'         => 'rvp_rule[config][unchanged]',
			'order'                  => 'rvp_rule[config][orderby]',
		);

		return isset( $map[ $key ] ) ? $map[ $key ] : 'rvp_rule[config][' . \sanitize_key( $key ) . ']';
	}

	/**
	 * Plain-language schedule, e.g. "Every Mon, Fri at 9:00 am".
	 *
	 * @param array $sched Sanitized schedule.
	 *
	 * @return string
	 */
	public static function schedule_text( array $sched ) {
		$mode = isset( $sched['mode'] ) ? $sched['mode'] : 'disable';

		if ( 'recurring' !== $mode ) {
			return RulesPage::schedule_summary( $sched );
		}

		$repeats = isset( $sched['repeats'] ) ? $sched['repeats'] : 'daily';
		$every   = \max( 1, (int) ( isset( $sched['every'] ) ? $sched['every'] : 1 ) );
		$time    = self::time_text( isset( $sched['at_time'] ) ? (string) $sched['at_time'] : '' );
		$days    = array();

		foreach ( (array) ( isset( $sched['weekdays'] ) ? $sched['weekdays'] : array() ) as $day ) {
			$epoch = \strtotime( 'next ' . $day );
			if ( $epoch ) {
				$days[] = \date_i18n( 'D', $epoch );
			}
		}

		if ( \in_array( $repeats, array( 'minutes', 'hourly' ), true ) ) {
			$text = RulesPage::schedule_summary( $sched );
		} elseif ( 'daily' === $repeats && 1 === $every && $days && \count( $days ) < 7 ) {
			/* translators: %s: weekday names. */
			$text = \sprintf( \__( 'Every %s', 'wp-auto-republish' ), \implode( ', ', $days ) );
		} elseif ( 'daily' === $repeats && 1 === $every ) {
			$text = \__( 'Every day', 'wp-auto-republish' );
		} elseif ( 'weekly' === $repeats && 1 === $every ) {
			$start = isset( $sched['start_date'] ) ? \strtotime( (string) $sched['start_date'] ) : 0;
			if ( $start ) {
				/* translators: %s: weekday name. */
				$text = \sprintf( \__( 'Every week on %s', 'wp-auto-republish' ), \date_i18n( 'l', $start ) );
			} else {
				$text = \__( 'Every week', 'wp-auto-republish' );
			}
		} elseif ( 'monthly' === $repeats && 1 === $every ) {
			$text = \__( 'Every month', 'wp-auto-republish' );
		} else {
			$text = RulesPage::schedule_summary( $sched );
		}

		if ( '' !== $time && ! \in_array( $repeats, array( 'minutes', 'hourly' ), true ) ) {
			/* translators: 1: when, 2: time of day. */
			$text = \sprintf( \__( '%1$s at %2$s', 'wp-auto-republish' ), $text, $time );
		}

		return $text;
	}

	/**
	 * "HH:MM[:SS]" in the site's time format.
	 *
	 * @param string $value Time.
	 *
	 * @return string
	 */
	private static function time_text( $value ) {
		if ( ! \preg_match( '/^(\d{1,2}):(\d{2})/', $value, $m ) ) {
			return '';
		}

		$date = new \DateTime( 'today', \wp_timezone() );
		$date->setTime( (int) $m[1], (int) $m[2] );

		return \wp_date( (string) \get_option( 'time_format' ), $date->getTimestamp() );
	}

	/**
	 * Plain-language age window.
	 *
	 * @param string $min Minimum age shorthand ("6m").
	 * @param string $max Maximum age shorthand.
	 *
	 * @return string
	 */
	private static function age_text( $min, $max ) {
		$min = self::age_words( $min );
		$max = self::age_words( $max );

		if ( '' !== $min && '' !== $max ) {
			/* translators: 1: shorter age, 2: longer age. */
			return \sprintf( \__( 'Published between %1$s and %2$s ago', 'wp-auto-republish' ), $min, $max );
		}

		if ( '' !== $min ) {
			/* translators: %s: age, e.g. "6 months". */
			return \sprintf( \__( 'Published more than %s ago', 'wp-auto-republish' ), $min );
		}

		if ( '' !== $max ) {
			/* translators: %s: age, e.g. "6 months". */
			return \sprintf( \__( 'Published within the last %s', 'wp-auto-republish' ), $max );
		}

		return '';
	}

	/**
	 * "6m" → "6 months".
	 *
	 * @param string $value Age shorthand.
	 *
	 * @return string
	 */
	private static function age_words( $value ) {
		list( $number, $unit ) = RulesPage::parse_age( $value );
		if ( '' === $number ) {
			return '';
		}

		$n     = (int) $number;
		$units = array(
			/* translators: %s: number. */
			'y' => \_n( '%s year', '%s years', $n, 'wp-auto-republish' ),
			/* translators: %s: number. */
			'm' => \_n( '%s month', '%s months', $n, 'wp-auto-republish' ),
			/* translators: %s: number. */
			'w' => \_n( '%s week', '%s weeks', $n, 'wp-auto-republish' ),
			/* translators: %s: number. */
			'd' => \_n( '%s day', '%s days', $n, 'wp-auto-republish' ),
			/* translators: %s: number. */
			'h' => \_n( '%s hour', '%s hours', $n, 'wp-auto-republish' ),
			/* translators: %s: number. */
			'i' => \_n( '%s minute', '%s minutes', $n, 'wp-auto-republish' ),
		);

		return \sprintf( isset( $units[ $unit ] ) ? $units[ $unit ] : $units['d'], \number_format_i18n( $n ) );
	}

	/**
	 * Output schema: the create-rule input without `enabled`, reduced to the
	 * keywords AI providers accept.
	 *
	 * @return array
	 */
	private static function schema() {
		$schema = ( new CreateRule() )->input_schema();

		unset( $schema['properties']['enabled'], $schema['default'] );
		$schema['required'] = array( 'name' );

		return \function_exists( 'wp_prepare_json_schema_for_client' ) ? \wp_prepare_json_schema_for_client( $schema ) : $schema;
	}

	/**
	 * Whether a value has the JSON type (and item types) a schema asks for.
	 * Formats, patterns and ranges are left to the sanitizers.
	 *
	 * @param mixed $value  Value.
	 * @param array $schema Property schema.
	 *
	 * @return bool
	 */
	private static function type_matches( $value, $schema ) {
		$reduce = function ( $schema ) use ( &$reduce ) {
			$out = \array_intersect_key( (array) $schema, array( 'type' => 1 ) );
			if ( isset( $schema['items'] ) && \is_array( $schema['items'] ) ) {
				$out['items'] = $reduce( $schema['items'] );
			}
			if ( isset( $schema['properties'] ) && \is_array( $schema['properties'] ) ) {
				$out['properties'] = \array_map( $reduce, $schema['properties'] );
			}
			return $out;
		};

		$schema = $reduce( $schema );

		return ! isset( $schema['type'] ) || ! \is_wp_error( \rest_validate_value_from_schema( $value, $schema ) );
	}

	/**
	 * Post types a rule may use on this build.
	 *
	 * @return string[]
	 */
	private static function post_types() {
		return \array_values( (array) Helpers::allowed_post_types() );
	}

	/**
	 * The most used terms of public taxonomies, as "taxonomy|id = Name".
	 *
	 * @return string
	 */
	private static function terms() {
		$lines = array();

		foreach ( \get_taxonomies( array( 'public' => true, 'show_ui' => true ), 'names' ) as $taxonomy ) {
			if ( 'post_format' === $taxonomy ) {
				continue;
			}

			$terms = \get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => true,
					'orderby'    => 'count',
					'order'      => 'DESC',
					'number'     => 30,
				)
			);

			if ( \is_wp_error( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				$lines[] = $taxonomy . '|' . $term->term_id . ' = ' . \wp_strip_all_tags( $term->name );
			}
		}

		return empty( $lines ) ? 'none' : Client::fence( 'terms', \implode( '; ', $lines ), 3000 );
	}
}
