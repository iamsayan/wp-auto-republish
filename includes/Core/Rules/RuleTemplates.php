<?php
/**
 * Ready-made starting points for the rule builder.
 *
 * Each template is an ordinary rule config that opens in the builder for
 * review; nothing is saved until Save. They go through the same sanitizer
 * as every other rule, so free-build limits apply as usual.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Core\Rules
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Core\Rules;

use RevivePress\Engine\Schedule\Config;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * Rule templates.
 */
final class RuleTemplates {

	use Hooker;

	/**
	 * Template definitions.
	 *
	 * @return array<string, array{title:string, desc:string, icon:string, config:array, schedule:array}>
	 */
	public static function all() {
		$recurring = function ( $time, array $weekdays = array() ) {
			return array(
				'mode'       => 'recurring',
				'repeats'    => 'daily',
				'every'      => 1,
				'at_time'    => $time,
				'weekdays'   => $weekdays,
				'start_date' => \wp_date( 'Y-m-d' ),
			);
		};

		$templates = array(
			'daily_oldest'   => array(
				'title'    => \__( 'Daily evergreen boost', 'wp-auto-republish' ),
				'desc'     => \__( 'Every morning, bring back your oldest post that is at least 6 months old.', 'wp-auto-republish' ),
				'icon'     => 'backup',
				'config'   => array(
					'post_types'   => array( 'post' ),
					'orderby'      => 'date',
					'order'        => 'old_first',
					'age_min'      => '6m',
					'number_posts' => 1,
				),
				'schedule' => $recurring( '09:00' ),
			),
			'weekly_random'  => array(
				'title'    => \__( 'Monday throwback', 'wp-auto-republish' ),
				'desc'     => \__( 'Every Monday, republish random posts from more than a year ago.', 'wp-auto-republish' ),
				'icon'     => 'randomize',
				'config'   => array(
					'post_types'   => array( 'post' ),
					'orderby'      => 'rand',
					'order'        => 'old_first',
					'age_min'      => '1y',
					'number_posts' => 3,
				),
				'schedule' => $recurring( '10:00', array( 'mon' ) ),
			),
			'weekend'        => array(
				'title'    => \__( 'Weekend revival', 'wp-auto-republish' ),
				'desc'     => \__( 'On Saturdays and Sundays, revive a random post older than 3 months.', 'wp-auto-republish' ),
				'icon'     => 'coffee',
				'config'   => array(
					'post_types'   => array( 'post' ),
					'orderby'      => 'rand',
					'order'        => 'old_first',
					'age_min'      => '3m',
					'number_posts' => 1,
				),
				'schedule' => $recurring( '08:00', array( 'sat', 'sun' ) ),
			),
			'most_commented' => array(
				'title'    => \__( 'Popular posts, twice a week', 'wp-auto-republish' ),
				'desc'     => \__( 'Tuesdays and Fridays, resurface your most discussed older posts.', 'wp-auto-republish' ),
				'icon'     => 'admin-comments',
				'config'   => array(
					'post_types'   => array( 'post' ),
					'orderby'      => 'comment_count',
					'order'        => 'new_first',
					'age_min'      => '3m',
					'number_posts' => 1,
				),
				'schedule' => $recurring( '11:00', array( 'tue', 'fri' ) ),
			),
		);

		/**
		 * Filters the rule builder's templates.
		 *
		 * @param array $templates Key => {title, desc, icon (dashicon), config, schedule}.
		 */
		return (array) self::do_filter( 'rule_templates', $templates );
	}

	/**
	 * A template as a sanitized builder draft.
	 *
	 * @param string $key Template key.
	 *
	 * @return array|null {name, config} or null when unknown.
	 */
	public static function get( $key ) {
		$templates = self::all();
		$key       = \sanitize_key( (string) $key );

		if ( ! isset( $templates[ $key ] ) || ! \is_array( $templates[ $key ] ) ) {
			return null;
		}

		$template           = $templates[ $key ];
		$config             = RuleStore::sanitize_config( isset( $template['config'] ) ? (array) $template['config'] : array() );
		$config['schedule'] = Config::sanitize( isset( $template['schedule'] ) ? (array) $template['schedule'] : array() );

		return array(
			'name'   => RuleStore::sanitize_name( isset( $template['title'] ) ? (string) $template['title'] : '' ),
			'config' => $config,
		);
	}
}
