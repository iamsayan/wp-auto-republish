<?php

/**
 * "Write with AI" in the post editor.
 *
 *  - Block editor: a "Write with AI" panel in the post's document sidebar.
 *  - Classic editor: the "Write with AI" tab of the RevivePress AI box
 *    (AI\Admin\EditorBox) with the same actions.
 *  - Premium: a caption helper at the end of the RevivePress metabox's
 *    Social sharing panel.
 *
 * Shown on the post types and to the roles chosen on RevivePress → AI Tools →
 * In the Editor, to users who can edit the post, and only on cores with the AI client (WordPress 7.0+).
 * When no provider is connected, administrators see one muted "connect a
 * provider" notice instead of the buttons; everyone else sees nothing.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Admin
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI\Admin;

use RevivePress\AI\Settings;
use RevivePress\AI\Support;
use RevivePress\AI\Generation\Client;
use RevivePress\AI\Generation\Writer;
use RevivePress\Helpers\HelperFunctions;
use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;
/**
 * Editor integration of the writing helpers.
 */
final class Editor {
    use Hooker;
    use HelperFunctions;
    /**
     * Script and style handle.
     */
    const HANDLE = 'revivepress-ai-editor';

    /**
     * Hook in. Nothing happens on cores without the AI client or when the
     * owner turned "Write with AI" off.
     *
     * @return void
     */
    public function register() {
        if ( !\function_exists( 'wp_ai_client_prompt' ) || !Settings::get( 'writer_enabled' ) ) {
            return;
        }
        \add_action( 'admin_enqueue_scripts', array($this, 'enqueue'), 20 );
        // Classic editor: a tab of the RevivePress AI box (AI\Admin\EditorBox).
        // 20: the first tab; tabs keep the filter order.
        \add_filter(
            'revivepress/ai/editor_box/sections',
            array($this, 'add_section'),
            20,
            2
        );
        \add_action( 'revivepress/post_social_panel', array($this, 'social_panel') );
    }

    /**
     * Whether the helpers belong on this post's edit screen.
     *
     * @param mixed $post Post.
     *
     * @return bool
     */
    public function applies( $post ) {
        if ( !$post instanceof \WP_Post || !Support::has_ai_client() ) {
            return false;
        }
        // RevivePress → AI Tools → In the Editor: post types and roles, in both editors.
        $applies = EditorBox::allows( $post );
        /**
         * Filters whether the "Write with AI" helpers show for a post.
         *
         * @since 2.1.0
         *
         * @param bool     $applies Whether they show.
         * @param \WP_Post $post    Post being edited.
         */
        return (bool) $this->do_filter( 'ai/editor_enabled', $applies, $post );
    }

    /**
     * What the current user gets: `ready` (buttons), `connect` (the
     * "connect a provider" notice, administrators only) or '' (nothing).
     *
     * @return string
     */
    public function mode() {
        if ( Support::can_generate_text() ) {
            return 'ready';
        }
        return ( \current_user_can( 'manage_options' ) && '' !== Support::connectors_url() ? 'connect' : '' );
    }

    /**
     * Enqueue the editor script and style on post edit screens.
     *
     * @param string $hook Admin page hook suffix.
     *
     * @return void
     */
    public function enqueue( $hook ) {
        if ( !\in_array( $hook, array('post.php', 'post-new.php'), true ) ) {
            return;
        }
        $post = \get_post();
        if ( !$this->applies( $post ) ) {
            return;
        }
        $mode = $this->mode();
        if ( '' === $mode ) {
            return;
        }
        $block = \function_exists( 'use_block_editor_for_post' ) && \use_block_editor_for_post( $post );
        $deps = ( $block ? array(
            'clipboard',
            'wp-api-fetch',
            'wp-blocks',
            'wp-components',
            'wp-data',
            'wp-editor',
            'wp-element',
            'wp-escape-html',
            'wp-i18n',
            'wp-notices',
            'wp-plugins'
        ) : array(
            'clipboard',
            'wp-api-fetch',
            'wp-escape-html',
            'wp-i18n'
        ) );
        $script = ( \defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? 'ai-editor.js' : 'ai-editor.min.js' );
        if ( !\file_exists( REVIVEPRESS_PATH . 'assets/js/' . $script ) ) {
            $script = 'ai-editor.js';
        }
        // The classic metabox uses the shared RevivePress cards, inputs and
        // buttons (registered by Base\Enqueue on every admin screen).
        $styles = ( !$block && \wp_style_is( 'revivepress-styles', 'registered' ) ? array('revivepress-styles') : array() );
        \wp_enqueue_style(
            self::HANDLE,
            REVIVEPRESS_URL . 'assets/css/ai-editor.css',
            $styles,
            self::ver( 'css/ai-editor.css' )
        );
        \wp_enqueue_script(
            self::HANDLE,
            REVIVEPRESS_URL . 'assets/js/' . $script,
            $deps,
            self::ver( 'js/' . $script ),
            true
        );
        \wp_set_script_translations( self::HANDLE, 'wp-auto-republish', REVIVEPRESS_PATH . 'languages' );
        \wp_add_inline_script( self::HANDLE, 'window.rvpAiEditor = ' . \wp_json_encode( $this->script_data( $post, $mode, $block ) ) . ';', 'before' );
    }

    /**
     * Data handed to the script.
     *
     * @param \WP_Post $post  Post.
     * @param string   $mode  ready|connect.
     * @param bool     $block Block editor.
     *
     * @return array
     */
    private function script_data( \WP_Post $post, $mode, $block ) {
        $tones = array(
            'neutral'      => \__( 'Neutral', 'wp-auto-republish' ),
            'professional' => \__( 'Professional', 'wp-auto-republish' ),
            'friendly'     => \__( 'Friendly', 'wp-auto-republish' ),
            'bold'         => \__( 'Bold', 'wp-auto-republish' ),
        );
        return array(
            'postId'        => (int) $post->ID,
            'mode'          => $mode,
            'blockEditor'   => (bool) $block,
            'connectorsUrl' => ( 'connect' === $mode ? Support::connectors_url() : '' ),
            'budget'        => ( 'ready' === $mode ? Client::remaining_budget() : 0 ),
            'tones'         => \array_intersect_key( $tones, Writer::tones() ),
        );
    }

    /**
     * Add the "Write with AI" tab to the RevivePress AI box (classic editor;
     * the block editor has its own sidebar panel).
     *
     * @param array    $sections Sections so far.
     * @param \WP_Post $post     Post.
     *
     * @return array
     */
    public function add_section( $sections, $post ) {
        if ( !$this->applies( $post ) || '' === $this->mode() || EditorBox::is_block_editor( $post ) ) {
            return $sections;
        }
        $sections['write'] = array(
            'label'  => \__( 'Write with AI', 'wp-auto-republish' ),
            'icon'   => 'edit',
            'render' => array($this, 'render_metabox'),
        );
        return $sections;
    }

    /**
     * Classic editor metabox body.
     *
     * @param \WP_Post $post Post.
     *
     * @return void
     */
    public function render_metabox( $post ) {
        if ( 'connect' === $this->mode() ) {
            $this->connect_notice();
            return;
        }
        if ( '' !== (string) $post->post_password ) {
            $this->empty_state( 'lock', \__( 'Not available for this post', 'wp-auto-republish' ), \__( 'AI writing is not available for password-protected posts.', 'wp-auto-republish' ) );
            return;
        }
        $tones = $this->script_data( $post, 'ready', false )['tones'];
        ?>
		<div class="rvp-metabox rvp-ai rvp-ai--classic" data-rvp-ai-box>
			<section class="rvp-card">
				<header class="rvp-card__head">
					<div class="rvp-card__titles">
						<span class="rvp-card__icon rvp-card__icon--indigo" aria-hidden="true"><span class="dashicons dashicons-editor-textcolor"></span></span>
						<div>
							<h2><?php 
        \esc_html_e( 'Title ideas', 'wp-auto-republish' );
        ?></h2>
							<p><?php 
        \esc_html_e( 'Fresh titles for this post.', 'wp-auto-republish' );
        ?></p>
						</div>
					</div>
				</header>
				<div class="rvp-card__body">
					<div class="rvp-ai__field">
						<label for="rvp-ai-tone"><?php 
        \esc_html_e( 'Tone', 'wp-auto-republish' );
        ?></label>
						<select id="rvp-ai-tone" class="rvp-input" data-rvp-ai-tone>
							<?php 
        foreach ( $tones as $value => $label ) {
            ?>
								<option value="<?php 
            echo \esc_attr( $value );
            ?>"><?php 
            echo \esc_html( $label );
            ?></option>
							<?php 
        }
        ?>
						</select>
					</div>
					<div class="rvp-ai__field">
						<label for="rvp-ai-keywords"><?php 
        \esc_html_e( 'Focus keyword (optional)', 'wp-auto-republish' );
        ?></label>
						<input type="text" id="rvp-ai-keywords" class="rvp-input" maxlength="<?php 
        echo (int) Writer::INPUT_MAX;
        ?>" data-rvp-ai-keywords />
					</div>
					<button type="button" class="button rvp-btn rvp-btn--action" data-rvp-ai-action="titles"><span class="dashicons dashicons-lightbulb" aria-hidden="true"></span><?php 
        \esc_html_e( 'Suggest titles', 'wp-auto-republish' );
        ?></button>
					<div class="rvp-ai__results" data-rvp-ai-result="titles" aria-live="polite"></div>
				</div>
			</section>
			<section class="rvp-card">
				<header class="rvp-card__head">
					<div class="rvp-card__titles">
						<span class="rvp-card__icon rvp-card__icon--green" aria-hidden="true"><span class="dashicons dashicons-megaphone"></span></span>
						<div>
							<h2><?php 
        \esc_html_e( 'Update note', 'wp-auto-republish' );
        ?></h2>
							<p><?php 
        \esc_html_e( 'A short line that tells readers what changed.', 'wp-auto-republish' );
        ?></p>
						</div>
					</div>
				</header>
				<div class="rvp-card__body">
					<div class="rvp-ai__field">
						<label for="rvp-ai-notes"><?php 
        \esc_html_e( 'What changed? (optional)', 'wp-auto-republish' );
        ?></label>
						<textarea id="rvp-ai-notes" class="rvp-input rvp-ai__textarea" rows="2" maxlength="<?php 
        echo (int) Writer::INPUT_MAX;
        ?>" data-rvp-ai-notes></textarea>
					</div>
					<button type="button" class="button rvp-btn rvp-btn--action" data-rvp-ai-action="update-note"><span class="dashicons dashicons-edit" aria-hidden="true"></span><?php 
        \esc_html_e( 'Suggest update note', 'wp-auto-republish' );
        ?></button>
					<div class="rvp-ai__results" data-rvp-ai-result="update-note" aria-live="polite"></div>
				</div>
			</section>
			<p class="rvp-ai__error" role="alert" data-rvp-ai-error hidden></p>
		</div>
		<?php 
    }

    /**
     * Premium: caption helper at the end of the metabox's Social sharing
     * panel (fired by `revivepress/post_social_panel`).
     *
     * @param \WP_Post $post Post.
     *
     * @return void
     */
    public function social_panel( $post ) {
    }

    /**
     * Markup of the premium caption helper.
     *
     * @param \WP_Post $post Post.
     *
     * @return void
     */
    private function render_social_panel( $post ) {
        if ( !$this->applies( $post ) || 'ready' !== $this->mode() || '' !== (string) $post->post_password ) {
            return;
        }
        $platforms = Writer::social_platforms( $post );
        if ( empty( $platforms ) ) {
            return;
        }
        ?>
		<div class="rvp-ai rvp-ai--social" data-rvp-ai-box data-rvp-ai-platforms="<?php 
        echo \esc_attr( (string) \wp_json_encode( $platforms ) );
        ?>">
			<div class="rvp-ai__head">
				<strong><?php 
        \esc_html_e( 'Write with AI', 'wp-auto-republish' );
        ?></strong>
				<span class="rvp-ai__muted"><?php 
        \esc_html_e( 'One caption per network, sized to its limit with room for the link. Copy one into the account\'s share template or your post.', 'wp-auto-republish' );
        ?></span>
			</div>
			<button type="button" class="button" data-rvp-ai-action="social-captions"><?php 
        \esc_html_e( 'Write captions', 'wp-auto-republish' );
        ?></button>
			<div class="rvp-ai__results" data-rvp-ai-result="social-captions" aria-live="polite"></div>
			<p class="rvp-ai__error" role="alert" data-rvp-ai-error hidden></p>
		</div>
		<?php 
    }

    /**
     * The "connect a provider" notice (administrators only).
     *
     * @return void
     */
    private function connect_notice() {
        $url = Support::connectors_url();
        if ( '' === $url ) {
            return;
        }
        $this->empty_state(
            'admin-plugins',
            \__( 'Connect an AI provider', 'wp-auto-republish' ),
            \__( 'Title ideas and update notes are written by the AI provider connected to your site.', 'wp-auto-republish' ),
            $url
        );
    }

    /**
     * A tab of the box with nothing to do yet: icon, heading, text and an
     * optional button to Settings → Connectors.
     *
     * @since 2.1.3
     *
     * @param string $icon  Dashicon name.
     * @param string $title Heading.
     * @param string $text  Text.
     * @param string $url   Connectors screen, or ''.
     *
     * @return void
     */
    private function empty_state(
        $icon,
        $title,
        $text,
        $url = ''
    ) {
        ?>
		<div class="rvp-metabox">
			<div class="rvp-editor-box__empty">
				<span class="rvp-editor-box__empty-icon" aria-hidden="true"><span class="dashicons dashicons-<?php 
        echo \esc_attr( $icon );
        ?>"></span></span>
				<h3><?php 
        echo \esc_html( $title );
        ?></h3>
				<p><?php 
        echo \esc_html( $text );
        ?></p>
				<?php 
        if ( '' !== $url ) {
            ?>
					<a class="button rvp-btn" href="<?php 
            echo \esc_url( $url );
            ?>"><?php 
            \esc_html_e( 'Settings → Connectors', 'wp-auto-republish' );
            ?></a>
				<?php 
        }
        ?>
			</div>
		</div>
		<?php 
    }

    /**
     * Cache buster: the asset's modification time.
     *
     * @param string $relative Path under assets/.
     *
     * @return string
     */
    private static function ver( $relative ) {
        $mtime = @\filemtime( REVIVEPRESS_PATH . 'assets/' . $relative );
        // phpcs:ignore WordPress.PHP.NoSilencedErrors
        return ( $mtime ? (string) $mtime : REVIVEPRESS_VERSION );
    }

}
