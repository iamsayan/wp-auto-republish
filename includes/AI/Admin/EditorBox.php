<?php
/**
 * The "RevivePress AI" box on the post edit screen.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Admin
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\AI\Admin;

use RevivePress\AI\Settings;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Hooker;

defined( 'ABSPATH' ) || exit;

/**
 * One metabox for the AI tools of the classic editor. It has no content of
 * its own: the tools add tabs through the `revivepress/ai/editor_box/sections`
 * filter, each deciding whether it applies. The box shows only when a tab is
 * left; with a single tab there is no tab bar.
 *
 * Who sees the AI tools is set on RevivePress → AI Tools → In the Editor: the post
 * types and the user roles. The block editor's AI sidebar panels follow the
 * same rules (see allows()).
 *
 * Tabs:
 *  - write    AI\Admin\Editor                (block editor: sidebar panel)
 *  - refresh  Premium\AiRefreshPro\Editor    (block editor: sidebar panel)
 *
 * The scheduling box ("RevivePress", Premium\PostMetaBox) is separate and
 * keeps its own settings under Settings → Editor & Actions.
 */
class EditorBox
{

	use Hooker;
	use HelperFunctions;

	/**
	 * Metabox ID.
	 */
	const ID = 'rvp_ai_box';

	/**
	 * Tabs of the box being rendered.
	 *
	 * @var array[]
	 */
	private $sections = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		// Late: the tools hook the sections filter from their own register().
		\add_action( 'add_meta_boxes', array( $this, 'add_metabox' ), 20, 2 );
		\add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 30 );
	}

	/**
	 * Post types that get the AI tools.
	 *
	 * The AI settings' list, limited to the post types RevivePress handles
	 * (Free: Posts and Pages).
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$self  = new self();
		$types = array_values( array_intersect( (array) Settings::get( 'editor_post_types' ), $self->get_post_types( true ) ) );

		/**
		 * Filters the post types that show the AI tools in the editor.
		 *
		 * @since 2.1.0
		 *
		 * @param string[] $types Post type names.
		 */
		return array_values( (array) self::do_filter( 'ai/editor_post_types', $types ) );
	}

	/**
	 * Whether the current user's roles may use the AI tools. An empty role
	 * list means every role (who can edit the post).
	 *
	 * @return bool
	 */
	public static function role_allowed() {
		$roles = (array) Settings::get( 'editor_roles' );
		if ( empty( $roles ) ) {
			return true;
		}

		$user = \wp_get_current_user();

		return ! empty( array_intersect( $roles, (array) $user->roles ) ) || ( \is_multisite() && \is_super_admin() );
	}

	/**
	 * Whether the AI tools apply to a post for the current user: its type is
	 * listed, the user's role is allowed and the user can edit the post.
	 *
	 * @param \WP_Post|null $post Post.
	 *
	 * @return bool
	 */
	public static function allows( $post ) {
		return $post instanceof \WP_Post
			&& in_array( $post->post_type, self::post_types(), true )
			&& self::role_allowed()
			&& \current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Whether the post opens in the block editor.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return bool
	 */
	public static function is_block_editor( $post ) {
		return \function_exists( 'use_block_editor_for_post' ) && \use_block_editor_for_post( $post );
	}

	/**
	 * Collect the tabs for a post, in order.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return array[] Each: label, icon (dashicon slug), render (callable).
	 */
	private function collect( $post ) {
		if ( ! self::allows( $post ) || self::is_block_editor( $post ) ) {
			return array();
		}

		/**
		 * Filters the tabs of the RevivePress AI box (classic editor). Add
		 * one only when it applies to this post and the current user. Tabs
		 * show in the order they are added: pick the filter priority
		 * (built-in: `write` at 20, `refresh` at 30).
		 *
		 * @since 2.1.0
		 * @since 2.1.1 Tabs keep the filter's order; the `order` key is gone.
		 *
		 * @param array    $sections Tab ID => array( 'label', 'icon', 'render' ).
		 * @param \WP_Post $post     Post being edited.
		 */
		$sections = (array) $this->do_filter( 'ai/editor_box/sections', array(), $post );

		$valid = array();
		foreach ( $sections as $id => $section ) {
			if ( is_array( $section ) && isset( $section['label'], $section['render'] ) && is_callable( $section['render'] ) ) {
				$valid[ sanitize_key( $id ) ] = wp_parse_args( $section, array( 'icon' => 'admin-generic' ) );
			}
		}

		return $valid;
	}

	/**
	 * Add the box when at least one tab applies.
	 *
	 * @param string   $post_type Post type.
	 * @param \WP_Post $post      Post.
	 *
	 * @return void
	 */
	public function add_metabox( $post_type, $post ) {
		$this->sections = $this->collect( $post );

		if ( empty( $this->sections ) ) {
			return;
		}

		\add_meta_box( self::ID, \__( 'RevivePress AI', 'wp-auto-republish' ), array( $this, 'render' ), $post_type, 'normal', 'default' );
	}

	/**
	 * Tab script, only where the box has tabs.
	 *
	 * @param string $hook Admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$post = \get_post();
		// add_meta_boxes runs before the admin header.
		$sections = $this->sections ? $this->sections : ( $post ? $this->collect( $post ) : array() );
		if ( empty( $sections ) ) {
			return;
		}

		\wp_enqueue_style( 'revivepress-styles' );

		if ( count( $sections ) < 2 ) {
			return;
		}

		$file = ( \defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) || ! \file_exists( REVIVEPRESS_PATH . 'assets/js/ai-box.min.js' ) ? 'ai-box.js' : 'ai-box.min.js';
		$ver  = (string) @\filemtime( REVIVEPRESS_PATH . 'assets/js/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		\wp_enqueue_script( 'revivepress-ai-box', REVIVEPRESS_URL . 'assets/js/' . $file, array(), $ver ? $ver : REVIVEPRESS_VERSION, true );
	}

	/**
	 * Render the tab bar and the tabs.
	 *
	 * @param \WP_Post $post Post.
	 *
	 * @return void
	 */
	public function render( $post ) {
		$sections = $this->sections ? $this->sections : $this->collect( $post );
		$tabs     = count( $sections ) > 1;
		$first    = true;

		if ( $tabs ) :
			?>
			<div class="rvp-metabox rvp-editor-box__nav">
				<div class="rvp-segment rvp-editor-box__tabs" role="tablist" aria-label="<?php esc_attr_e( 'RevivePress AI tools', 'wp-auto-republish' ); ?>" data-rvp-box-tabs>
					<?php foreach ( $sections as $id => $section ) : ?>
						<button type="button" role="tab" class="rvp-segment__item<?php echo $first ? ' is-active' : ''; ?>" id="rvp-box-tab-<?php echo esc_attr( $id ); ?>" aria-controls="rvp-box-panel-<?php echo esc_attr( $id ); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>" tabindex="<?php echo $first ? '0' : '-1'; ?>" data-rvp-box-tab="<?php echo esc_attr( $id ); ?>">
							<span class="dashicons dashicons-<?php echo esc_attr( $section['icon'] ); ?>" aria-hidden="true"></span>
							<?php echo esc_html( $section['label'] ); ?>
						</button>
						<?php $first = false; ?>
					<?php endforeach; ?>
				</div>
			</div>
			<?php
			$first = true;
		endif;

		foreach ( $sections as $id => $section ) :
			?>
			<div class="rvp-editor-box__panel" id="rvp-box-panel-<?php echo esc_attr( $id ); ?>" data-rvp-box-panel="<?php echo esc_attr( $id ); ?>"<?php echo $tabs ? ' role="tabpanel" aria-labelledby="rvp-box-tab-' . esc_attr( $id ) . '"' : ''; ?><?php echo $tabs && ! $first ? ' hidden' : ''; ?>>
				<?php call_user_func( $section['render'], $post ); ?>
			</div>
			<?php
			$first = false;
		endforeach;
	}
}
