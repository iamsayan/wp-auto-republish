<?php
/**
 * Content health line in the post editor.
 *
 * Shows how long ago a published post was last updated, with its Content
 * Health band (Aging, Stale, Very stale) and a link to the screen. Block
 * editor: a line in the Summary panel, computed from the post's live
 * modified date. Classic editor: a line in the Publish box.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages;

use RevivePress\Helpers\Hooker;
use RevivePress\Helpers\HelperFunctions;

defined( 'ABSPATH' ) || exit;

/**
 * Editor badge class.
 */
class HealthBadge {

	use Hooker;
	use HelperFunctions;

	/**
	 * Register hooks.
	 */
	public function register() {
		$this->action( 'enqueue_block_editor_assets', 'block_editor' );
		$this->action( 'post_submitbox_misc_actions', 'classic', 20 );
		$this->action( 'admin_enqueue_scripts', 'classic_style' );
	}

	/**
	 * Whether the badge applies to this post for the current user.
	 *
	 * @param \WP_Post|null $post Post.
	 *
	 * @return bool
	 */
	private function applies( $post ) {
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return false;
		}

		if ( ! \in_array( $post->post_type, $this->get_post_types( true ), true ) ) {
			return false;
		}

		/**
		 * Filters whether the post editor shows the Content Health line.
		 *
		 * @since 2.1.1
		 *
		 * @param bool     $show Whether to show it.
		 * @param \WP_Post $post Post being edited.
		 */
		return (bool) $this->do_filter( 'health/editor_badge', \current_user_can( 'edit_post', $post->ID ), $post );
	}

	/**
	 * Data the badge needs: bands in days, labels and the screen link.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return array
	 */
	private function data( \WP_Post $post ) {
		$health = new ContentHealth();
		$bands  = array();
		foreach ( $health->bands() as $band => $def ) {
			$bands[] = array(
				'band'  => $band,
				'label' => $def['label'],
				'min'   => (int) $def['min'],
				'max'   => (int) $def['max'],
			);
		}

		$can_open = \current_user_can( $this->do_filter( 'manage_options_capability', 'manage_options' ) );

		return array(
			'bands'    => $bands,
			'fresh'    => \__( 'Fresh', 'wp-auto-republish' ),
			'excluded' => 'yes' === \get_post_meta( $post->ID, ContentHealth::EXCLUDE_META, true ),
			'url'      => $can_open ? \admin_url( 'admin.php?page=' . ContentHealth::SLUG ) : '',
		);
	}

	/**
	 * Block editor: enqueue the Summary panel line.
	 *
	 * @return void
	 */
	public function block_editor() {
		$post = \get_post();
		if ( ! $this->applies( $post ) ) {
			return;
		}

		\wp_enqueue_script(
			'revivepress-health-badge',
			REVIVEPRESS_URL . 'assets/js/health-badge.min.js',
			array( 'wp-plugins', 'wp-element', 'wp-data', 'wp-i18n', 'wp-editor' ),
			(string) \filemtime( REVIVEPRESS_PATH . 'assets/js/health-badge.min.js' ),
			true
		);
		\wp_set_script_translations( 'revivepress-health-badge', 'wp-auto-republish', REVIVEPRESS_PATH . 'languages' );
		\wp_localize_script( 'revivepress-health-badge', 'rvpHealthBadge', $this->data( $post ) );
	}

	/**
	 * Classic editor: a line in the Publish box.
	 *
	 * @param \WP_Post $post Post being edited.
	 *
	 * @return void
	 */
	public function classic( $post ) {
		if ( ! $this->applies( $post ) ) {
			return;
		}

		$data     = $this->data( $post );
		$health   = new ContentHealth();
		$modified = (int) \get_post_modified_time( 'U', true, $post );
		$band     = $health->band_of( $modified );
		$label    = $data['fresh'];
		foreach ( $data['bands'] as $def ) {
			if ( $def['band'] === $band ) {
				$label = $def['label'];
			}
		}
		$days = \max( 0, (int) \floor( ( \time() - $modified ) / DAY_IN_SECONDS ) );
		?>
		<div class="misc-pub-section rvp-health-badge">
			<span class="dashicons dashicons-heart" aria-hidden="true"></span>
			<?php \esc_html_e( 'Content health:', 'wp-auto-republish' ); ?>
			<strong class="rvp-health-badge__label rvp-health-badge__label--<?php echo \esc_attr( '' === $band ? 'fresh' : $band ); ?>"><?php echo \esc_html( $label ); ?></strong>
			<span class="rvp-health-badge__age">
				<?php
				echo \esc_html( $days < 1
					? \__( 'Updated today.', 'wp-auto-republish' )
					/* translators: %s: duration, such as "3 months". */
					: \sprintf( \__( 'Updated %s ago.', 'wp-auto-republish' ), \human_time_diff( $modified ) ) );
				?>
			</span>
			<?php if ( $data['excluded'] ) : ?>
				<span class="rvp-health-badge__age"><?php \esc_html_e( 'Excluded from republishing.', 'wp-auto-republish' ); ?></span>
			<?php endif; ?>
			<?php if ( '' !== $band && '' !== $data['url'] ) : ?>
				<a href="<?php echo \esc_url( $data['url'] ); ?>"><?php \esc_html_e( 'Content Health', 'wp-auto-republish' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Classic editor: the few rules the Publish box line needs.
	 *
	 * @param string $hook Admin page hook.
	 *
	 * @return void
	 */
	public function classic_style( $hook ) {
		if ( ! \in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		\wp_add_inline_style( 'wp-admin', '.rvp-health-badge .dashicons{color:#8c8f94;margin-right:2px}.rvp-health-badge__age{display:block;margin:2px 0 0 26px;color:#50575e}.rvp-health-badge a{margin-left:26px}.rvp-health-badge__label--aging{color:#7a5a00}.rvp-health-badge__label--stale{color:#b45309}.rvp-health-badge__label--old{color:#b32d2e}' );
	}
}
