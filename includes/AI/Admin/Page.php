<?php

/**
 * RevivePress → AI Tools admin screen.
 *
 * One screen, four panels behind the same category navigation the Settings
 * screen uses:
 *
 *  - Assistant      the in-dashboard chat (Premium: Core\Premium\Assistant\Assistant)
 *  - AI provider    what core's Connectors screen has connected
 *  - Write with AI  the editor helpers and the shared hourly budget
 *  - AI apps        the MCP server, per-app setup recipes, connected apps
 *                   and a connection self-test
 *
 * Switches live-save through `revivepress/v1/ai/settings` with a toast,
 * like the rule switches on the Rules screen. Secrets never pass through
 * this class: provider keys stay on the Connectors screen, and application
 * passwords are created by core's REST API and shown once in the browser.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI\Admin
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI\Admin;

use RevivePress\AI\Settings;
use RevivePress\AI\Support;
use RevivePress\AI\Usage;
use RevivePress\Helpers\SaveBar;
use RevivePress\AI\Generation\Client;
use RevivePress\AI\Mcp\AdminRest;
use RevivePress\Core\Rules\RulesPage;
use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;
/**
 * The AI submenu page.
 */
final class Page {
    use Hooker;
    /**
     * Menu slug.
     */
    const SLUG = 'revivepress-ai';

    /**
     * Script handle.
     */
    const HANDLE = 'revivepress-ai-page';

    /**
     * Loader hook. Nothing is added on cores without the Abilities API: no
     * part of the AI layer works there.
     *
     * @return void
     */
    public function register() {
        if ( !Support::has_abilities() ) {
            return;
        }
        // 20: same pass as Settings (Pages\Dashboard), which this item follows.
        \add_action( 'admin_menu', array($this, 'add_page'), 20 );
        // 20: after Base\Enqueue registered the shared `revivepress-*` handles.
        \add_action( 'admin_enqueue_scripts', array($this, 'assets'), 20 );
        \add_filter( 'admin_body_class', array($this, 'body_class') );
    }

    /**
     * Hook suffix of this screen (follows the translatable menu title).
     *
     * @return string
     */
    public static function hook_suffix() {
        return (string) \get_plugin_page_hookname( self::SLUG, 'revivepress' );
    }

    /**
     * URL of this screen, optionally opened on a panel.
     *
     * @param string $panel assistant, provider, writer or apps.
     *
     * @return string
     */
    public static function url( $panel = '' ) {
        return \admin_url( 'admin.php?page=' . self::SLUG ) . (( $panel ? '#' . $panel : '' ));
    }

    /**
     * Register the submenu. It lands right after Settings: both are added
     * on admin_menu priority 20 and Pages\Dashboard registers first.
     *
     * @return void
     */
    public function add_page() {
        \add_submenu_page(
            'revivepress',
            \__( 'RevivePress AI', 'wp-auto-republish' ),
            \__( 'AI Tools', 'wp-auto-republish' ),
            Support::manage_capability(),
            self::SLUG,
            array($this, 'render')
        );
    }

    /**
     * Body class for the screen background.
     *
     * @param string $classes Classes.
     *
     * @return string
     */
    public function body_class( $classes ) {
        $screen = ( \function_exists( 'get_current_screen' ) ? \get_current_screen() : null );
        if ( $screen && self::hook_suffix() === $screen->id ) {
            $classes .= ' rvp-ai-page';
        }
        return $classes;
    }

    /**
     * Enqueue the screen's assets.
     *
     * @param string $hook_suffix Current screen.
     *
     * @return void
     */
    public function assets( $hook_suffix ) {
        if ( self::hook_suffix() !== (string) $hook_suffix ) {
            return;
        }
        // Release builds ship only the minified file; the source is used
        // under SCRIPT_DEBUG when it is present.
        $debug = \defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG && \file_exists( REVIVEPRESS_PATH . 'assets/js/ai-page.js' );
        $file = ( $debug ? 'ai-page.js' : 'ai-page.min.js' );
        $ver = (string) @\filemtime( REVIVEPRESS_PATH . 'assets/js/' . $file );
        // phpcs:ignore WordPress.PHP.NoSilencedErrors
        \wp_enqueue_style( 'revivepress-select2' );
        \wp_enqueue_style( 'revivepress-styles' );
        $deps = array(
            'jquery',
            'wp-api-fetch',
            'wp-i18n',
            'wp-escape-html',
            'clipboard'
        );
        // The post type and role pickers of "AI box in the editor".
        if ( \wp_script_is( 'revivepress-select2', 'registered' ) ) {
            $deps[] = 'revivepress-select2';
        }
        if ( \wp_script_is( 'revivepress-dialog', 'registered' ) ) {
            $deps[] = 'revivepress-dialog';
        }
        if ( \wp_script_is( 'revivepress-save-bar', 'registered' ) ) {
            $deps[] = 'revivepress-save-bar';
        }
        \wp_enqueue_script(
            self::HANDLE,
            REVIVEPRESS_URL . 'assets/js/' . $file,
            $deps,
            ( $ver ? $ver : REVIVEPRESS_VERSION ),
            true
        );
        \wp_set_script_translations( self::HANDLE, 'wp-auto-republish', REVIVEPRESS_PATH . 'languages' );
        \wp_localize_script( self::HANDLE, 'rvpAiL10n', $this->script_data() );
    }

    /**
     * Whether the Assistant can answer now. The Assistant ships only in
     * the premium build; the free screen shows its locked preview.
     *
     * @since 2.1.1
     *
     * @return true|\WP_Error
     */
    private static function assistant_ready() {
        if ( \class_exists( '\\RevivePress\\Core\\Premium\\Assistant\\Assistant' ) ) {
            return \RevivePress\Core\Premium\Assistant\Assistant::check_available();
        }
        return new \WP_Error('revivepress_ai_premium', \__( 'The RevivePress Assistant is a Premium feature.', 'wp-auto-republish' ), array(
            'status' => 403,
        ));
    }

    /**
     * Longest message the Assistant accepts.
     *
     * @since 2.1.1
     *
     * @return int
     */
    private static function assistant_max_input() {
        return ( \class_exists( '\\RevivePress\\Core\\Premium\\Assistant\\Assistant' ) ? (int) \RevivePress\Core\Premium\Assistant\Assistant::MAX_INPUT : 2000 );
    }

    /**
     * Data handed to ai-page.js.
     *
     * @return array
     */
    private function script_data() {
        $user = \wp_get_current_user();
        $assistant = self::assistant_ready();
        return array(
            'settings'     => Settings::all(),
            'mcp'          => self::mcp_status(),
            'user'         => $user->user_login,
            'site'         => \wp_specialchars_decode( \get_bloginfo( 'name' ), ENT_QUOTES ),
            'origins'      => \array_values( \array_unique( array(self::origin( \home_url() ), self::origin( \admin_url() ), self::origin( \site_url() )) ) ),
            'appPasswords' => self::app_passwords(),
            'assistant'    => array(
                'available' => true === $assistant,
                'reason'    => ( \is_wp_error( $assistant ) ? $assistant->get_error_message() : '' ),
                'remaining' => Client::remaining_budget(),
                'maxInput'  => self::assistant_max_input(),
            ),
        );
    }

    /**
     * Scheme + host (+ port) of a URL.
     *
     * @param string $url URL.
     *
     * @return string
     */
    private static function origin( $url ) {
        $parts = \wp_parse_url( $url );
        if ( empty( $parts['host'] ) ) {
            return '';
        }
        return (( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' )) . '://' . $parts['host'] . (( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ));
    }

    /**
     * MCP status (the body of `ai/mcp/status`), built once per request:
     * the screen and its script data both use it.
     *
     * @return array
     */
    private static function mcp_status() {
        static $status = null;
        if ( null === $status ) {
            $status = AdminRest::status_data();
        }
        return $status;
    }

    /**
     * Whether the current user can create application passwords, and why
     * not when they cannot.
     *
     * @return array
     */
    private static function app_passwords() {
        $available = \function_exists( 'wp_is_application_passwords_available' ) && \wp_is_application_passwords_available();
        $for_user = $available && \wp_is_application_passwords_available_for_user( \wp_get_current_user() );
        $reason = '';
        if ( !$available ) {
            $reason = ( !\is_ssl() && 'local' !== \wp_get_environment_type() ? \__( 'WordPress only offers application passwords on sites served over HTTPS. Switch the site to HTTPS, or use Claude or ChatGPT, which sign in with OAuth instead.', 'wp-auto-republish' ) : \__( 'Application passwords are turned off on this site (by a plugin, a security tool or the wp_is_application_passwords_available filter).', 'wp-auto-republish' ) );
        } elseif ( !$for_user ) {
            $reason = \__( 'Application passwords are turned off for your account.', 'wp-auto-republish' );
        }
        return array(
            'available'  => $for_user,
            'reason'     => $reason,
            'manage_url' => \admin_url( 'profile.php#application-passwords-section' ),
        );
    }

    /**
     * AI provider connectors and whether each is connected. Never exposes a
     * key: only names and state.
     *
     * @return array[] List of { id, name, description, connected }.
     */
    private static function providers() {
        if ( !\function_exists( 'wp_get_connectors' ) ) {
            return array();
        }
        $registry = ( \class_exists( '\\WordPress\\AiClient\\AiClient' ) ? \WordPress\AiClient\AiClient::defaultRegistry() : null );
        $out = array();
        foreach ( (array) \wp_get_connectors() as $id => $connector ) {
            if ( !\is_array( $connector ) || !isset( $connector['type'] ) || 'ai_provider' !== $connector['type'] ) {
                continue;
            }
            $connected = false;
            if ( $registry ) {
                try {
                    $connected = $registry->hasProvider( (string) $id ) && $registry->isProviderConfigured( (string) $id );
                } catch ( \Throwable $e ) {
                    $connected = false;
                }
            }
            $out[] = array(
                'id'          => (string) $id,
                'name'        => ( isset( $connector['name'] ) ? (string) $connector['name'] : (string) $id ),
                'description' => ( isset( $connector['description'] ) ? (string) $connector['description'] : '' ),
                'connected'   => $connected,
            );
        }
        return $out;
    }

    /* ------------------------------------------------------------------ *
     * Rendering
     * ------------------------------------------------------------------ */
    /**
     * Static SVG icon bodies (24×24, stroke).
     *
     * @param string $name Icon name.
     *
     * @return string
     */
    private static function icon( $name ) {
        $icons = array(
            'chat'     => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>',
            'plug'     => '<path d="M12 22v-5"></path><path d="M9 8V2"></path><path d="M15 8V2"></path><path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8z"></path>',
            'box'      => '<rect x="3" y="3" width="18" height="18" rx="2"></rect><path d="M3 9h18"></path><path d="M9 21V9"></path>',
            'pen'      => '<path d="M12 20h9"></path><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"></path>',
            'apps'     => '<rect x="3" y="3" width="7" height="7" rx="1"></rect><rect x="14" y="3" width="7" height="7" rx="1"></rect><rect x="14" y="14" width="7" height="7" rx="1"></rect><rect x="3" y="14" width="7" height="7" rx="1"></rect>',
            'server'   => '<rect x="2" y="2" width="20" height="8" rx="2"></rect><rect x="2" y="14" width="20" height="8" rx="2"></rect><line x1="6" y1="6" x2="6.01" y2="6"></line><line x1="6" y1="18" x2="6.01" y2="18"></line>',
            'link'     => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path>',
            'shield'   => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>',
            'refresh'  => '<polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>',
            'activity' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"></polyline>',
            'check'    => '<path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>',
        );
        return ( isset( $icons[$name] ) ? $icons[$name] : '' );
    }

    /**
     * Echo an SVG icon.
     *
     * @param string $name Icon name.
     * @param int    $size Pixel size.
     *
     * @return void
     */
    private static function svg( $name, $size = 20 ) {
        ?>
		<svg width="<?php 
        echo (int) $size;
        ?>" height="<?php 
        echo (int) $size;
        ?>" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><?php 
        echo self::icon( $name );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup.
        ?></svg>
		<?php 
    }

    /**
     * Echo a card head.
     *
     * @param string $icon  Icon name.
     * @param string $tone  Icon tone modifier ('' for brand).
     * @param string $title Title.
     * @param string $desc  Description.
     * @param string $extra Trailing markup callback output (already escaped).
     *
     * @return void
     */
    private static function card_head(
        $icon,
        $tone,
        $title,
        $desc,
        $extra = ''
    ) {
        ?>
		<header class="rvp-card__head">
			<div class="rvp-card__titles">
				<span class="rvp-card__icon<?php 
        echo ( $tone ? ' rvp-card__icon--' . \esc_attr( $tone ) : '' );
        ?>"><?php 
        self::svg( $icon );
        ?></span>
				<div>
					<h2><?php 
        echo \esc_html( $title );
        ?></h2>
					<p><?php 
        echo \esc_html( $desc );
        ?></p>
				</div>
			</div>
			<?php 
        echo $extra;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by the caller.
        ?>
		</header>
		<?php 
    }

    /**
     * Markup of a live-saving switch bound to an AI setting.
     *
     * @param string $key     Setting key.
     * @param bool   $checked State.
     * @param string $label   Accessible label.
     *
     * @return string
     */
    private static function switch_html( $key, $checked, $label ) {
        return \sprintf(
            '<label class="rvp-switch"><input type="checkbox" id="rvp-ai-%1$s" name="%1$s" form="rvp-ai-settings-form" data-ai-setting="%1$s" value="1"%2$s aria-label="%3$s" /><span class="rvp-switch__ui" aria-hidden="true"></span></label>',
            \esc_attr( $key ),
            ( $checked ? ' checked="checked"' : '' ),
            \esc_attr( $label )
        );
    }

    /**
     * Echo a toggle row bound to an AI setting.
     *
     * @param string $key      Setting key.
     * @param string $title    Title.
     * @param string $desc     Description.
     * @param bool   $checked  State.
     * @param string $modifier Extra row classes.
     *
     * @return void
     */
    private static function toggle_row(
        $key,
        $title,
        $desc,
        $checked,
        $modifier = 'rvp-row-toggle--plain'
    ) {
        ?>
		<div class="rvp-row-toggle <?php 
        echo \esc_attr( $modifier );
        ?>">
			<div class="rvp-row-toggle__text">
				<strong><?php 
        echo \esc_html( $title );
        ?></strong>
				<p><?php 
        echo \esc_html( $desc );
        ?></p>
			</div>
			<div class="rvp-row-toggle__ctrl">
				<?php 
        echo self::switch_html( $key, $checked, $title );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in switch_html().
        ?>
			</div>
		</div>
		<?php 
    }

    /**
     * Render the screen.
     *
     * @return void
     */
    public function render() {
        if ( !\current_user_can( Support::manage_capability() ) ) {
            return;
        }
        $settings = Settings::all();
        $client = Support::has_ai_client();
        $can_text = Support::can_generate_text();
        $providers = self::providers();
        $mcp = self::mcp_status();
        $apps = self::app_passwords();
        $ready = self::assistant_ready();
        $nav = array(
            'assistant' => array(
                'label' => \__( 'Assistant', 'wp-auto-republish' ),
                'hint'  => \__( 'Ask, plan and approve changes', 'wp-auto-republish' ),
                'tone'  => '',
                'icon'  => 'chat',
            ),
            'provider'  => array(
                'label' => \__( 'AI Provider', 'wp-auto-republish' ),
                'hint'  => \__( 'Provider, model & fallback', 'wp-auto-republish' ),
                'tone'  => ' rvp-nav__icon--green',
                'icon'  => 'plug',
            ),
            'usage'     => array(
                'label' => \__( 'Usage & Costs', 'wp-auto-republish' ),
                'hint'  => \__( 'Tokens, estimated cost & limits', 'wp-auto-republish' ),
                'tone'  => ' rvp-nav__icon--green',
                'icon'  => 'activity',
            ),
            'writer'    => array(
                'label' => \__( 'In the Editor', 'wp-auto-republish' ),
                'hint'  => \__( 'AI box, who sees it & Write with AI', 'wp-auto-republish' ),
                'tone'  => ' rvp-nav__icon--indigo',
                'icon'  => 'pen',
            ),
            'apps'      => array(
                'label' => \__( 'AI Apps (MCP)', 'wp-auto-republish' ),
                'hint'  => \__( 'Claude, ChatGPT, Cursor & more', 'wp-auto-republish' ),
                'tone'  => ' rvp-nav__icon--teal',
                'icon'  => 'apps',
            ),
        );
        /**
         * Filters the AI screen's sections (premium adds the review queue).
         * Each item: label, hint, tone, icon (one of icon()), optional count.
         * A section's panel is printed on `revivepress/ai/page_panels`.
         *
         * @since 2.1.0
         *
         * @param array $nav Sections keyed by panel id.
         */
        $nav = (array) $this->do_filter( 'ai/page_nav', $nav );
        ?>
		<div class="wrap rvp-wrap rvp-settings rvp-ai<?php 
        echo ( Support::is_premium() ? ' rvp-is-premium' : '' );
        ?>" id="rvp-ai">

			<header class="rvp-page-head">
				<div class="rvp-page-head__id">
					<span class="rvp-page-head__icon" aria-hidden="true">
						<img src="<?php 
        echo \esc_attr( RulesPage::MENU_ICON );
        ?>" alt="" />
					</span>
					<div class="rvp-page-head__titles">
						<div class="rvp-page-head__row">
							<h1 class="rvp-page-head__title"><?php 
        \esc_html_e( 'RevivePress AI', 'wp-auto-republish' );
        ?></h1>
							<?php 
        if ( $can_text ) {
            ?>
								<span class="rvp-pill rvp-pill--connected"><span class="dashicons dashicons-yes-alt"></span><?php 
            \esc_html_e( 'Provider connected', 'wp-auto-republish' );
            ?></span>
							<?php 
        } else {
            ?>
								<span class="rvp-pill rvp-pill--status"><?php 
            \esc_html_e( 'No AI provider', 'wp-auto-republish' );
            ?></span>
							<?php 
        }
        ?>
							<span class="rvp-pill rvp-pill--status" data-ai-mcp-pill><?php 
        echo ( $settings['mcp_enabled'] ? \esc_html__( 'MCP on', 'wp-auto-republish' ) : \esc_html__( 'MCP off', 'wp-auto-republish' ) );
        ?></span>
						</div>
						<p class="rvp-page-head__sub"><?php 
        \esc_html_e( 'Let AI help you keep old posts fresh: chat with the Assistant, write with AI in the editor, and connect AI apps to RevivePress.', 'wp-auto-republish' );
        ?></p>
					</div>
				</div>
				<div class="rvp-page-head__actions">
					<?php 
        \RevivePress\Helpers\Docs::button( 'ai/overview/', 'ai' );
        ?>
					<?php 
        if ( Support::connectors_url() ) {
            ?>
						<a href="<?php 
            echo \esc_url( Support::connectors_url() );
            ?>" class="button rvp-btn">
							<span class="dashicons dashicons-admin-plugins"></span><?php 
            \esc_html_e( 'Connectors', 'wp-auto-republish' );
            ?>
						</a>
					<?php 
        }
        ?>
				</div>
			</header>

			<hr class="wp-header-end" />

			<noscript><div class="notice notice-warning inline"><p><?php 
        \esc_html_e( 'This screen needs JavaScript.', 'wp-auto-republish' );
        ?></p></div></noscript>

			<div class="grid grid-cols-[260px_minmax(0,1fr)] gap-5 items-start max-[980px]:grid-cols-1">
				<aside class="sticky top-[46px] flex flex-col gap-4 max-[980px]:static">
					<nav class="rvp-nav" role="tablist" aria-label="<?php 
        \esc_attr_e( 'AI sections', 'wp-auto-republish' );
        ?>">
						<?php 
        $first = true;
        ?>
						<?php 
        foreach ( $nav as $tab => $item ) {
            ?>
							<button type="button" class="rvp-nav__item<?php 
            echo ( $first ? ' is-active' : '' );
            ?>" role="tab" id="rvp-ai-tab-<?php 
            echo \esc_attr( $tab );
            ?>" aria-controls="rvp-ai-panel-<?php 
            echo \esc_attr( $tab );
            ?>" aria-selected="<?php 
            echo ( $first ? 'true' : 'false' );
            ?>" data-ai-tab="<?php 
            echo \esc_attr( $tab );
            ?>">
								<span class="rvp-nav__icon<?php 
            echo \esc_attr( $item['tone'] );
            ?>" aria-hidden="true"><?php 
            self::svg( $item['icon'], 18 );
            ?></span>
								<span class="rvp-nav__text">
									<strong><?php 
            echo \esc_html( $item['label'] );
            ?></strong>
									<span><?php 
            echo \esc_html( $item['hint'] );
            ?></span>
								</span>
								<?php 
            if ( !empty( $item['count'] ) ) {
                ?>
									<span class="rvp-nav__count" aria-label="<?php 
                echo \esc_attr( \sprintf( 
                    /* translators: %s: number of items. */
                    \__( '%s waiting', 'wp-auto-republish' ),
                    \number_format_i18n( (int) $item['count'] )
                 ) );
                ?>"><?php 
                echo \esc_html( \number_format_i18n( (int) $item['count'] ) );
                ?></span>
								<?php 
            }
            ?>
								<?php 
            if ( 'assistant' === $tab && !Support::is_premium() ) {
                ?>
									<span class="rvp-nav__lock" title="<?php 
                \esc_attr_e( 'Premium feature', 'wp-auto-republish' );
                ?>"><span class="dashicons dashicons-lock"></span></span>
								<?php 
            }
            ?>
							</button>
							<?php 
            $first = false;
            ?>
						<?php 
        }
        ?>
					</nav>

					<div class="flex flex-col gap-2.5 rounded-[10px] border border-ink-100 bg-canvas p-4">
						<div class="flex items-center gap-2 text-[13px] font-semibold text-ink-900">
							<span class="dashicons dashicons-shield h-[18px] w-[18px] text-[18px] leading-[18px] text-brand-700"></span>
							<strong><?php 
        \esc_html_e( 'You stay in control', 'wp-auto-republish' );
        ?></strong>
						</div>
						<p class="m-0! text-xs! leading-[1.45]! text-ink-500!"><?php 
        \esc_html_e( 'RevivePress never stores AI keys. The Assistant only changes something after you approve it, and AI apps can only read unless you allow changes.', 'wp-auto-republish' );
        ?></p>
					</div>
				</aside>

				<main class="min-w-0 flex flex-col gap-4">
					<?php 
        $this->panel_assistant( $settings, $ready, $client );
        $this->panel_provider(
            $settings,
            $client,
            $can_text,
            $providers
        );
        $this->panel_usage( $settings );
        // The "AI refresh in republish rules" card sits on the Review Queue
        // tab, where rule AI changes are reviewed; without that tab (free
        // build) it stays in the editor panel as the upgrade pointer.
        $this->panel_writer(
            $settings,
            $client,
            $can_text,
            !isset( $nav['review'] )
        );
        $this->panel_apps( $settings, $mcp, $apps );
        /**
         * Prints extra panels of the AI screen (see `revivepress/ai/page_nav`).
         *
         * @since 2.1.0
         */
        $this->do_action( 'ai/page_panels' );
        ?>
				</main>
			</div>
			<?php 
        // The settings controls sit in several tabs and join this form with form="…"; ai-page.js saves it over REST.
        ?>
			<form id="rvp-ai-settings-form" class="hidden" novalidate></form>
			<?php 
        SaveBar::render( 'rvp-ai-settings-form' );
        ?>
		</div>
		<?php 
    }

    /**
     * Open a tab panel.
     *
     * @param string $tab    Tab id.
     * @param bool   $active Initially visible.
     *
     * @return void
     */
    private static function panel_open( $tab, $active = false ) {
        ?>
		<div class="rvp-tab-panel hidden flex-col gap-4 [&.is-active]:flex!<?php 
        echo ( $active ? ' is-active' : '' );
        ?>" id="rvp-ai-panel-<?php 
        echo \esc_attr( $tab );
        ?>" role="tabpanel" aria-labelledby="rvp-ai-tab-<?php 
        echo \esc_attr( $tab );
        ?>" tabindex="0" data-ai-panel="<?php 
        echo \esc_attr( $tab );
        ?>">
		<?php 
    }

    /**
     * Assistant panel.
     *
     * @param array          $settings Settings.
     * @param true|\WP_Error $ready    Assistant availability.
     * @param bool           $client   Core AI client present.
     *
     * @return void
     */
    private function panel_assistant( array $settings, $ready, $client ) {
        $enabled = (bool) $settings['assistant_enabled'];
        if ( Support::is_premium() ) {
            $extra = '<div class="flex items-center gap-2.5">' . '<button type="button" class="button rvp-btn rvp-btn--sm" aria-expanded="false" aria-controls="rvp-ai-history" data-ai-history-toggle' . (( true === $ready ? '' : ' hidden' )) . '><span class="dashicons dashicons-backup"></span>' . \esc_html__( 'History', 'wp-auto-republish' ) . '</button>' . '<button type="button" class="button rvp-btn rvp-btn--sm" data-ai-chat-reset' . (( true === $ready ? '' : ' hidden' )) . '><span class="dashicons dashicons-plus-alt2"></span>' . \esc_html__( 'New chat', 'wp-auto-republish' ) . '</button>' . self::switch_html( 'assistant_enabled', $enabled, \__( 'Enable the Assistant', 'wp-auto-republish' ) ) . '</div>';
        } else {
            $extra = '<span class="rvp-pill rvp-pill--premium"><span class="dashicons dashicons-lock" aria-hidden="true"></span>' . \esc_html__( 'Premium feature', 'wp-auto-republish' ) . '</span>';
        }
        self::panel_open( 'assistant', true );
        ?>
		<section class="rvp-card rvp-ai-chat-card">
			<?php 
        self::card_head(
            'chat',
            '',
            \__( 'RevivePress Assistant', 'wp-auto-republish' ),
            \__( 'Ask about your rules and posts, or ask for changes. Anything that changes your site waits for your approval.', 'wp-auto-republish' ),
            $extra
        );
        ?>

			<div class="rvp-card__body p-0!">
				<?php 
        if ( true === $ready ) {
            ?>
					<div class="rvp-ai-chat" data-ai-chat>
						<div class="rvp-ai-history" id="rvp-ai-history" role="region" aria-labelledby="rvp-ai-history-title" data-ai-history hidden>
							<div class="rvp-ai-history__head">
								<h3 id="rvp-ai-history-title"><?php 
            \esc_html_e( 'Recent chats', 'wp-auto-republish' );
            ?></h3>
								<button type="button" class="button rvp-btn rvp-btn--sm" data-ai-history-close><?php 
            \esc_html_e( 'Back to chat', 'wp-auto-republish' );
            ?></button>
							</div>
							<p class="rvp-ai-history__note"><?php 
            \esc_html_e( 'Your last 20 chats from the past 30 days, visible only to you. Open one to continue it.', 'wp-auto-republish' );
            ?></p>
							<ul class="rvp-ai-history__list" data-ai-history-list></ul>
						</div>
						<div class="rvp-ai-chat__log" data-ai-chat-log role="log" aria-live="polite" aria-relevant="additions">
							<div class="rvp-ai-chat__intro" data-ai-chat-intro>
								<span class="rvp-ai-chat__intro-icon" aria-hidden="true"><?php 
            self::svg( 'chat', 22 );
            ?></span>
								<h3><?php 
            \esc_html_e( 'How can I help with republishing?', 'wp-auto-republish' );
            ?></h3>
								<p><?php 
            \esc_html_e( 'I can look up rules, upcoming and recent republishes and stale posts, and prepare changes for you to approve.', 'wp-auto-republish' );
            ?></p>
								<div class="rvp-ai-chat__suggestions">
									<?php 
            $suggestions = array(
                \__( 'What is scheduled to republish this week?', 'wp-auto-republish' ),
                \__( 'Find 5 posts not updated in a year', 'wp-auto-republish' ),
                \__( 'Summarise my republish rules', 'wp-auto-republish' ),
                \__( 'Is anything wrong with my republishing setup?', 'wp-auto-republish' )
            );
            foreach ( $suggestions as $suggestion ) {
                ?>
										<button type="button" class="rvp-ai-chip" data-ai-suggest="<?php 
                echo \esc_attr( $suggestion );
                ?>"><?php 
                echo \esc_html( $suggestion );
                ?></button>
									<?php 
            }
            ?>
								</div>
							</div>
						</div>
						<form class="rvp-ai-chat__composer" data-ai-chat-form>
							<label class="screen-reader-text" for="rvp-ai-chat-input"><?php 
            \esc_html_e( 'Message the Assistant', 'wp-auto-republish' );
            ?></label>
							<div class="rvp-ai-chat__box">
								<textarea id="rvp-ai-chat-input" rows="1" maxlength="<?php 
            echo (int) self::assistant_max_input();
            ?>" placeholder="<?php 
            \esc_attr_e( 'Ask the Assistant…', 'wp-auto-republish' );
            ?>" aria-describedby="rvp-ai-chat-foot" data-ai-chat-input></textarea>
								<button type="submit" class="button button-primary rvp-btn rvp-btn--primary" data-ai-chat-send>
									<span class="dashicons dashicons-arrow-up-alt" aria-hidden="true"></span><span class="screen-reader-text"><?php 
            \esc_html_e( 'Send', 'wp-auto-republish' );
            ?></span>
								</button>
							</div>
						</form>
						<p class="rvp-ai-chat__foot" id="rvp-ai-chat-foot" data-ai-chat-foot></p>
					</div>
				<?php 
        } else {
            ?>
					<?php 
            $this->assistant_unavailable( $enabled, $ready, $client );
            ?>
				<?php 
        }
        ?>
			</div>
		</section>
		</div>
		<?php 
    }

    /**
     * Empty state when the Assistant cannot run.
     *
     * @param bool      $enabled Setting state.
     * @param \WP_Error $ready   Why not.
     * @param bool      $client  Core AI client present.
     *
     * @return void
     */
    private function assistant_unavailable( $enabled, $ready, $client ) {
        $code = ( \is_wp_error( $ready ) ? $ready->get_error_code() : '' );
        ?>
		<div class="rvp-ai-empty">
			<span class="rvp-ai-empty__icon" aria-hidden="true"><?php 
        self::svg( ( 'off' === $code ? 'chat' : 'plug' ), 24 );
        ?></span>
			<?php 
        if ( 'revivepress_ai_premium' === $code ) {
            ?>
				<h3><?php 
            \esc_html_e( 'Manage republishing by chatting', 'wp-auto-republish' );
            ?></h3>
				<p><?php 
            \esc_html_e( 'Ask what is scheduled, find stale posts, or say “republish 5 posts older than a year every Monday” — the Assistant plans it with your own rules and data, and waits for your approval before changing anything.', 'wp-auto-republish' );
            ?></p>
				<p><?php 
            \esc_html_e( 'Free alternative: connect Claude or ChatGPT under “AI Apps (MCP)”.', 'wp-auto-republish' );
            ?></p>
				<div class="rvp-empty__actions">
					<a class="button button-primary rvp-btn rvp-btn--upgrade" href="<?php 
            echo \esc_url( \revivepress_fs()->get_upgrade_url() );
            ?>" target="_blank" rel="noopener"><?php 
            \esc_html_e( 'Upgrade to Premium', 'wp-auto-republish' );
            ?></a>
				</div>
			<?php 
        } elseif ( !$enabled ) {
            ?>
				<h3><?php 
            \esc_html_e( 'The Assistant is turned off', 'wp-auto-republish' );
            ?></h3>
				<p><?php 
            \esc_html_e( 'Turn it on with the switch above, then reload this screen to start chatting.', 'wp-auto-republish' );
            ?></p>
			<?php 
        } elseif ( !$client ) {
            ?>
				<h3><?php 
            \esc_html_e( 'The Assistant needs WordPress 7.0', 'wp-auto-republish' );
            ?></h3>
				<p><?php 
            \esc_html_e( 'It uses the AI client that ships with WordPress 7.0 and later. Update WordPress, then connect an AI provider.', 'wp-auto-republish' );
            ?></p>
			<?php 
        } elseif ( 'revivepress_ai_unavailable' === $code ) {
            ?>
				<h3><?php 
            \esc_html_e( 'Connect an AI provider to start', 'wp-auto-republish' );
            ?></h3>
				<p><?php 
            \esc_html_e( 'The Assistant uses the AI provider connected under Settings → Connectors (Anthropic, Google, OpenAI or another connector). RevivePress never sees your key.', 'wp-auto-republish' );
            ?></p>
				<?php 
            if ( Support::connectors_url() ) {
                ?>
					<div class="rvp-empty__actions">
						<a class="button button-primary rvp-btn rvp-btn--primary" href="<?php 
                echo \esc_url( Support::connectors_url() );
                ?>"><span class="dashicons dashicons-admin-plugins"></span><?php 
                \esc_html_e( 'Connect a provider', 'wp-auto-republish' );
                ?></a>
					</div>
				<?php 
            }
            ?>
			<?php 
        } else {
            ?>
				<h3><?php 
            \esc_html_e( 'The Assistant is not available', 'wp-auto-republish' );
            ?></h3>
				<p><?php 
            echo \esc_html( ( \is_wp_error( $ready ) ? $ready->get_error_message() : '' ) );
            ?></p>
			<?php 
        }
        ?>
		</div>
		<?php 
    }

    /**
     * AI provider panel.
     *
     * @param array $settings  Saved settings.
     * @param bool  $client    Core AI client present.
     * @param bool  $can_text  A provider can generate text.
     * @param array $providers Connectors.
     *
     * @return void
     */
    private function panel_provider(
        array $settings,
        $client,
        $can_text,
        array $providers
    ) {
        self::panel_open( 'provider' );
        ?>
		<section class="rvp-card">
			<?php 
        self::card_head(
            'plug',
            'green',
            \__( 'AI provider', 'wp-auto-republish' ),
            \__( 'RevivePress uses whichever AI provider the site connects under Settings → Connectors. Keys stay there.', 'wp-auto-republish' ),
            ( $can_text ? '<span class="rvp-pill rvp-pill--connected"><span class="dashicons dashicons-yes-alt"></span>' . \esc_html__( 'Ready', 'wp-auto-republish' ) . '</span>' : '<span class="rvp-pill rvp-pill--status">' . \esc_html__( 'Not ready', 'wp-auto-republish' ) . '</span>' )
        );
        ?>
			<div class="rvp-card__body">
				<?php 
        if ( !$client ) {
            ?>
					<div class="rvp-notice rvp-notice--warning">
						<strong><?php 
            \esc_html_e( 'AI writing needs WordPress 7.0 or later', 'wp-auto-republish' );
            ?></strong>
						<p><?php 
            \esc_html_e( 'This site runs a WordPress version without the built-in AI client (or AI is turned off with WP_AI_SUPPORT). Write with AI and the Assistant appear once it is available. AI apps (MCP) work already.', 'wp-auto-republish' );
            ?></p>
					</div>
				<?php 
        } else {
            ?>
					<ul class="rvp-ai-status">
						<li class="is-ok">
							<span class="rvp-ai-status__dot" aria-hidden="true"></span>
							<span class="rvp-ai-status__text"><strong><?php 
            \esc_html_e( 'WordPress AI client', 'wp-auto-republish' );
            ?></strong><span><?php 
            \esc_html_e( 'Available on this site.', 'wp-auto-republish' );
            ?></span></span>
						</li>
						<li class="<?php 
            echo ( $can_text ? 'is-ok' : 'is-warn' );
            ?>">
							<span class="rvp-ai-status__dot" aria-hidden="true"></span>
							<span class="rvp-ai-status__text"><strong><?php 
            \esc_html_e( 'Text generation', 'wp-auto-republish' );
            ?></strong><span><?php 
            echo ( $can_text ? \esc_html__( 'A connected provider can write text. Write with AI and the Assistant are ready.', 'wp-auto-republish' ) : \esc_html__( 'No connected provider can write text yet.', 'wp-auto-republish' ) );
            ?></span></span>
						</li>
					</ul>

					<?php 
            $this->provider_choice( $can_text );
            ?>

					<?php 
            if ( !empty( $providers ) ) {
                ?>
						<div class="rvp-fields">
							<?php 
                foreach ( $providers as $provider ) {
                    ?>
								<div class="rvp-field rvp-ai-provider">
									<div class="rvp-field__label">
										<strong><?php 
                    echo \esc_html( $provider['name'] );
                    ?></strong>
										<span><?php 
                    echo \esc_html( $provider['description'] );
                    ?></span>
									</div>
									<div class="rvp-field__ctrl">
										<?php 
                    if ( $provider['connected'] ) {
                        ?>
											<span class="rvp-pill rvp-pill--connected"><span class="dashicons dashicons-yes-alt"></span><?php 
                        \esc_html_e( 'Connected', 'wp-auto-republish' );
                        ?></span>
										<?php 
                    } else {
                        ?>
											<span class="rvp-pill rvp-pill--status"><?php 
                        \esc_html_e( 'Not connected', 'wp-auto-republish' );
                        ?></span>
										<?php 
                    }
                    ?>
									</div>
								</div>
							<?php 
                }
                ?>
						</div>
					<?php 
            }
            ?>
				<?php 
        }
        ?>

				<?php 
        if ( Support::connectors_url() ) {
            ?>
					<div class="rvp-actions">
						<a class="button <?php 
            echo ( $can_text ? '' : 'button-primary rvp-btn--primary ' );
            ?>rvp-btn" href="<?php 
            echo \esc_url( Support::connectors_url() );
            ?>"><span class="dashicons dashicons-admin-plugins"></span><?php 
            \esc_html_e( 'Open Settings → Connectors', 'wp-auto-republish' );
            ?></a>
					</div>
				<?php 
        }
        ?>
			</div>
		</section>

		</div>
		<?php 
    }

    /**
     * "Used by RevivePress" rows: which connected provider and model write
     * for RevivePress. Only providers that can write text are offered.
     *
     * @param bool $can_text A provider can generate text.
     *
     * @return void
     */
    private function provider_choice( $can_text ) {
        $text_providers = ( $can_text ? Support::text_providers() : array() );
        if ( empty( $text_providers ) ) {
            return;
        }
        $settings = Settings::all();
        $chosen = Support::chosen_provider();
        $current = $chosen['provider'];
        $first = \reset( $text_providers );
        $models = array();
        foreach ( $text_providers as $id => $provider ) {
            $models[$id] = $provider['models'];
        }
        $model_list = ( '' !== $current && isset( $text_providers[$current] ) ? $text_providers[$current]['models'] : array() );
        $model = ( isset( $model_list[$settings['ai_model']] ) ? $settings['ai_model'] : '' );
        ?>
		<?php 
        if ( '' !== $chosen['missing'] ) {
            ?>
			<div class="rvp-notice rvp-notice--warning" role="status">
				<?php 
            echo \esc_html( \sprintf( 
                /* translators: %s: AI provider ID, e.g. openai. */
                \__( 'The provider chosen for RevivePress (%s) is no longer connected, so RevivePress uses the automatic choice. Pick another provider or reconnect it under Settings → Connectors.', 'wp-auto-republish' ),
                $chosen['missing']
             ) );
            ?>
			</div>
		<?php 
        }
        ?>
		<?php 
        $fallback = Client::last_fallback();
        if ( $fallback && \count( $text_providers ) > 1 ) {
            $failed = array();
            foreach ( $fallback['failed'] as $name => $message ) {
                /* translators: 1: AI provider name, 2: its error message. */
                $failed[] = \sprintf( \__( '%1$s said: “%2$s”', 'wp-auto-republish' ), $name, $message );
            }
            ?>
			<div class="rvp-notice rvp-notice--warning" role="status">
				<p>
					<?php 
            echo \esc_html( \sprintf( 
                /* translators: 1: how long ago, e.g. "2 hours", 2: provider that answered instead. */
                \__( '%1$s ago a provider failed, so %2$s answered instead.', 'wp-auto-republish' ),
                \human_time_diff( (int) $fallback['time'] ),
                $fallback['used']
             ) );
            ?>
				</p>
				<p><?php 
            echo \esc_html( \implode( ' ', $failed ) );
            ?></p>
			</div>
		<?php 
        }
        ?>
		<div class="rvp-fields" id="rvp-ai-provider-choice">
			<div class="rvp-field">
				<label class="rvp-field__label" for="rvp-ai-ai_provider">
					<strong><?php 
        \esc_html_e( 'Provider for RevivePress', 'wp-auto-republish' );
        ?></strong>
					<span>
						<?php 
        echo \esc_html( \sprintf( 
            /* translators: %s: AI provider name, e.g. Anthropic. */
            \__( 'Which connected provider writes for RevivePress: Build with AI, Write with AI, captions, AI refresh and the Assistant. Automatic uses the one WordPress picks first (now %s).', 'wp-auto-republish' ),
            $first['name']
         ) );
        ?>
					</span>
				</label>
				<div class="rvp-field__ctrl">
					<select class="rvp-input" id="rvp-ai-ai_provider" name="ai_provider" form="rvp-ai-settings-form" data-ai-setting="ai_provider" data-ai-models="<?php 
        echo \esc_attr( (string) \wp_json_encode( $models ) );
        ?>">
						<option value=""<?php 
        \selected( $current, '' );
        ?>><?php 
        \esc_html_e( 'Automatic', 'wp-auto-republish' );
        ?></option>
						<?php 
        foreach ( $text_providers as $id => $provider ) {
            ?>
							<option value="<?php 
            echo \esc_attr( $id );
            ?>"<?php 
            \selected( $current, $id );
            ?>><?php 
            echo \esc_html( $provider['name'] );
            ?></option>
						<?php 
        }
        ?>
					</select>
				</div>
			</div>
			<div class="rvp-field">
				<label class="rvp-field__label" for="rvp-ai-ai_model">
					<strong><?php 
        \esc_html_e( 'Model', 'wp-auto-republish' );
        ?></strong>
					<span><?php 
        \esc_html_e( 'Pick a faster or cheaper model, or leave the provider default. If the model is retired later, the provider default is used.', 'wp-auto-republish' );
        ?></span>
				</label>
				<div class="rvp-field__ctrl">
					<select class="rvp-input" id="rvp-ai-ai_model" name="ai_model" form="rvp-ai-settings-form" data-ai-setting="ai_model"<?php 
        \disabled( '' === $current );
        ?>>
						<option value=""<?php 
        \selected( $model, '' );
        ?>><?php 
        \esc_html_e( 'Provider default', 'wp-auto-republish' );
        ?></option>
						<?php 
        foreach ( $model_list as $model_id => $model_name ) {
            ?>
							<option value="<?php 
            echo \esc_attr( $model_id );
            ?>"<?php 
            \selected( $model, $model_id );
            ?>><?php 
            echo \esc_html( ( $model_name !== $model_id ? $model_name . ' (' . $model_id . ')' : $model_id ) );
            ?></option>
						<?php 
        }
        ?>
					</select>
				</div>
			</div>
			<?php 
        if ( \count( $text_providers ) > 1 ) {
            ?>
				<div class="rvp-field">
					<div class="rvp-field__label">
						<strong id="rvp-ai-ai_fallback-label"><?php 
            \esc_html_e( 'Use another provider if this one fails', 'wp-auto-republish' );
            ?></strong>
						<span><?php 
            \esc_html_e( 'When the provider rejects the key, runs out of credit, hits a usage limit or is down, RevivePress asks your next connected provider instead. A provider that failed is tried last for the next hour.', 'wp-auto-republish' );
            ?></span>
					</div>
					<div class="rvp-field__ctrl">
						<?php 
            echo self::switch_html( 'ai_fallback', (bool) $settings['ai_fallback'], \__( 'Use another provider if this one fails', 'wp-auto-republish' ) );
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in switch_html().
            ?>
					</div>
				</div>
			<?php 
        }
        ?>
		</div>
		<?php 
    }

    /**
     * Write with AI panel.
     *
     * @param array $settings     Settings.
     * @param bool  $client       Core AI client present.
     * @param bool  $can_text     A provider can generate text.
     * @param bool  $refresh_card Print the "AI refresh in republish rules"
     *                            card (no Review Queue tab to hold it).
     *
     * @return void
     */
    private function panel_writer(
        array $settings,
        $client,
        $can_text,
        $refresh_card = true
    ) {
        self::panel_open( 'writer' );
        $box = new EditorBox();
        $types = $box->get_post_types();
        $roles = $box->get_roles( true );
        ?>
		<section class="rvp-card" id="rvp-ai-editor-box">
			<?php 
        self::card_head(
            'box',
            'blue',
            \__( 'AI box in the editor', 'wp-auto-republish' ),
            ( Support::is_premium() ? \__( 'The RevivePress AI box holds Write with AI and Refresh with AI. Choose where it appears and who sees it.', 'wp-auto-republish' ) : \__( 'The RevivePress AI box holds Write with AI. Choose where it appears and who sees it.', 'wp-auto-republish' ) )
        );
        ?>
			<div class="rvp-card__body">
				<div class="rvp-fields">
					<div class="rvp-field">
						<label class="rvp-field__label" for="rvp-ai-editor_post_types">
							<strong><?php 
        \esc_html_e( 'Show on these post types', 'wp-auto-republish' );
        ?></strong>
							<span><?php 
        \esc_html_e( 'Edit screens that show the AI box. In the block editor, the AI panels in the sidebar follow this list.', 'wp-auto-republish' );
        ?></span>
						</label>
						<div class="rvp-field__ctrl">
							<select class="rvp-input do-select2" id="rvp-ai-editor_post_types" name="editor_post_types[]" form="rvp-ai-settings-form" multiple="multiple" data-ai-setting="editor_post_types" data-placeholder="<?php 
        \esc_attr_e( 'Select post types…', 'wp-auto-republish' );
        ?>">
								<?php 
        foreach ( $types as $type => $label ) {
            ?>
									<option value="<?php 
            echo \esc_attr( $type );
            ?>" <?php 
            \selected( \in_array( $type, (array) $settings['editor_post_types'], true ) );
            ?>><?php 
            echo \esc_html( $label );
            ?></option>
								<?php 
        }
        ?>
							</select>
						</div>
					</div>
					<div class="rvp-field">
						<label class="rvp-field__label" for="rvp-ai-editor_roles">
							<strong><?php 
        \esc_html_e( 'Who can use it', 'wp-auto-republish' );
        ?></strong>
							<span><?php 
        \esc_html_e( 'Only users with these roles see the AI tools. Leave empty for everyone who can edit the post.', 'wp-auto-republish' );
        ?></span>
						</label>
						<div class="rvp-field__ctrl">
							<select class="rvp-input do-select2" id="rvp-ai-editor_roles" name="editor_roles[]" form="rvp-ai-settings-form" multiple="multiple" data-ai-setting="editor_roles" data-placeholder="<?php 
        \esc_attr_e( 'Everyone who can edit the post', 'wp-auto-republish' );
        ?>">
								<?php 
        foreach ( $roles as $role => $label ) {
            ?>
									<option value="<?php 
            echo \esc_attr( $role );
            ?>" <?php 
            \selected( \in_array( $role, (array) $settings['editor_roles'], true ) );
            ?>><?php 
            echo \esc_html( $label );
            ?></option>
								<?php 
        }
        ?>
							</select>
							<p class="rvp-field-note" data-ai-roles-empty<?php 
        echo ( empty( $settings['editor_roles'] ) ? '' : ' hidden' );
        ?>><span class="dashicons dashicons-groups" aria-hidden="true"></span><?php 
        \esc_html_e( 'No roles chosen: everyone who can edit the post sees the AI tools.', 'wp-auto-republish' );
        ?></p>
							<p class="m-0! text-xs! leading-[1.45]! text-ink-500!">
								<?php 
        \printf( 
            /* translators: %s: link to Settings → Editor & Actions. */
            \esc_html__( 'The RevivePress box (one post\'s republish schedule) and the quick actions have their own post types and roles in %s.', 'wp-auto-republish' ),
            '<a href="' . \esc_url( \admin_url( 'admin.php?page=revivepress-settings#rvp-sec-editor' ) ) . '">' . \esc_html__( 'Settings → Editor & Actions', 'wp-auto-republish' ) . '</a>'
         );
        ?>
							</p>
						</div>
					</div>
				</div>
			</div>
		</section>

		<section class="rvp-card">
			<?php 
        self::card_head(
            'pen',
            'indigo',
            \__( 'Write with AI', 'wp-auto-republish' ),
            \__( 'AI helpers in the post editor for refreshing a post before it is republished.', 'wp-auto-republish' )
        );
        ?>
			<div class="rvp-card__body">
				<?php 
        if ( !$client ) {
            ?>
					<div class="rvp-notice rvp-notice--warning">
						<p><?php 
            \esc_html_e( 'Write with AI needs WordPress 7.0 or later. Your choices here are kept and apply after the update.', 'wp-auto-republish' );
            ?></p>
					</div>
				<?php 
        } elseif ( !$can_text ) {
            ?>
					<div class="rvp-notice">
						<p><?php 
            \esc_html_e( 'Connect an AI provider first — the helpers stay hidden in the editor until one is connected.', 'wp-auto-republish' );
            ?></p>
					</div>
				<?php 
        }
        ?>

				<div class="rvp-fields">
					<div class="rvp-field">
						<div class="rvp-field__label">
							<strong><?php 
        \esc_html_e( 'Show Write with AI in the editor', 'wp-auto-republish' );
        ?></strong>
							<span>
								<?php 
        echo ( Support::is_premium() ? \esc_html__( 'Title ideas and an update note in the AI box (the Write with AI panel in the block editor\'s sidebar), and the AI caption writer in the Social sharing section of the RevivePress box. Turning this off hides all of them. Nothing changes until you pick a suggestion.', 'wp-auto-republish' ) : \esc_html__( 'Title ideas and an update note in the AI box (the Write with AI panel in the block editor\'s sidebar). Turning this off hides them. Nothing changes until you pick a suggestion.', 'wp-auto-republish' ) );
        ?>
							</span>
						</div>
						<div class="rvp-field__ctrl">
							<?php 
        echo self::switch_html( 'writer_enabled', (bool) $settings['writer_enabled'], \__( 'Show Write with AI in the editor', 'wp-auto-republish' ) );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in switch_html().
        ?>
						</div>
					</div>
				</div>
			</div>
		</section>

		<?php 
        if ( $refresh_card ) {
            self::refresh_card();
        }
        ?>
		</div>
		<?php 
    }

    /**
     * Usage & Costs panel: this month's tokens and estimated cost, by
     * feature and model, recent requests, the monthly limit and prices.
     *
     * @since 2.1.1
     *
     * @param array $settings Settings.
     *
     * @return void
     */
    private function panel_usage( array $settings ) {
        self::panel_open( 'usage' );
        $month = Usage::month();
        $cap = Usage::cap();
        $used = $month['input'] + $month['output'];
        $cost = Usage::cost( $month['input'], $month['output'] );
        $features = Usage::features();
        $money = function ( $value ) {
            return ( null === $value ? '—' : '$' . \number_format_i18n( $value, ( $value > 0 && $value < 1 ? 4 : 2 ) ) );
        };
        $stats = array(
            array(\__( 'AI requests', 'wp-auto-republish' ), \number_format_i18n( $month['calls'] )),
            array(\__( 'Tokens sent', 'wp-auto-republish' ), \number_format_i18n( $month['input'] )),
            array(\__( 'Tokens received', 'wp-auto-republish' ), \number_format_i18n( $month['output'] )),
            array(\__( 'Estimated cost', 'wp-auto-republish' ), $money( $cost ))
        );
        if ( !empty( $month['images'] ) ) {
            // Images are counted apart. Any tokens an image provider reports
            // are in the totals above and priced at the text rates.
            \array_splice(
                $stats,
                1,
                0,
                array(array(\__( 'Images generated', 'wp-auto-republish' ), \number_format_i18n( (int) $month['images'] )))
            );
        }
        ?>
		<section class="rvp-card">
			<?php 
        self::card_head(
            'activity',
            'green',
            \__( 'This month', 'wp-auto-republish' ),
            \__( 'Every AI request RevivePress sent this month, with the tokens your provider reported. The cost is an estimate from the prices below; your provider\'s bill is what counts.', 'wp-auto-republish' )
        );
        ?>
			<div class="rvp-card__body">
				<div class="rvp-ai-usage__stats">
					<?php 
        foreach ( $stats as $stat ) {
            ?>
						<div class="rvp-ai-usage__stat">
							<span><?php 
            echo \esc_html( $stat[0] );
            ?></span>
							<strong><?php 
            echo \esc_html( $stat[1] );
            ?></strong>
						</div>
					<?php 
        }
        ?>
				</div>
				<?php 
        if ( $cap > 0 ) {
            ?>
					<div class="rvp-ai-usage__cap">
						<div class="rvp-ai-usage__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php 
            echo (int) \min( 100, \round( 100 * $used / $cap ) );
            ?>" aria-label="<?php 
            \esc_attr_e( 'Monthly token limit used', 'wp-auto-republish' );
            ?>">
							<span style="width:<?php 
            echo (int) \min( 100, \round( 100 * $used / $cap ) );
            ?>%"></span>
						</div>
						<p class="m-0! text-xs! text-ink-500!">
							<?php 
            echo \esc_html( \sprintf( 
                /* translators: 1: tokens used this month, 2: monthly token limit. */
                \__( '%1$s of %2$s tokens used this month. At the limit, RevivePress sends no AI requests until next month; republishing goes on without AI.', 'wp-auto-republish' ),
                \number_format_i18n( $used ),
                \number_format_i18n( $cap )
             ) );
            ?>
						</p>
					</div>
				<?php 
        }
        ?>

				<?php 
        if ( $month['calls'] > 0 ) {
            ?>
					<div class="rvp-ai-usage__tables">
						<?php 
            foreach ( array(array(\__( 'By feature', 'wp-auto-republish' ), $month['features'], true), array(\__( 'By provider and model', 'wp-auto-republish' ), $month['models'], false)) as $table ) {
                \uasort( $table[1], function ( $a, $b ) {
                    return $b['input'] + $b['output'] - ($a['input'] + $a['output']);
                } );
                ?>
							<table class="widefat striped rvp-ai-usage__table">
								<thead>
									<tr>
										<th scope="col"><?php 
                echo \esc_html( $table[0] );
                ?></th>
										<th scope="col" class="num"><?php 
                \esc_html_e( 'Requests', 'wp-auto-republish' );
                ?></th>
										<th scope="col" class="num"><?php 
                \esc_html_e( 'Tokens', 'wp-auto-republish' );
                ?></th>
										<th scope="col" class="num"><?php 
                \esc_html_e( 'Cost', 'wp-auto-republish' );
                ?></th>
									</tr>
								</thead>
								<tbody>
									<?php 
                foreach ( $table[1] as $name => $row ) {
                    ?>
										<tr>
											<td><?php 
                    echo \esc_html( ( $table[2] && isset( $features[$name] ) ? $features[$name] : (string) $name ) );
                    ?></td>
											<td class="num"><?php 
                    echo \esc_html( \number_format_i18n( (int) $row['calls'] ) );
                    ?></td>
											<td class="num"><?php 
                    echo \esc_html( \number_format_i18n( (int) $row['input'] + (int) $row['output'] ) );
                    ?></td>
											<td class="num"><?php 
                    echo \esc_html( $money( Usage::cost( (int) $row['input'], (int) $row['output'] ) ) );
                    ?></td>
										</tr>
									<?php 
                }
                ?>
								</tbody>
							</table>
						<?php 
            }
            ?>
					</div>
				<?php 
        } else {
            ?>
					<p class="rvp-field-note"><?php 
            \esc_html_e( 'No AI requests yet this month.', 'wp-auto-republish' );
            ?></p>
				<?php 
        }
        ?>

				<?php 
        $recent = \array_slice( Usage::recent(), 0, 10 );
        ?>
				<?php 
        if ( $recent ) {
            ?>
					<details class="rvp-setting-details">
						<summary><?php 
            \esc_html_e( 'Last 10 requests', 'wp-auto-republish' );
            ?></summary>
						<table class="widefat striped rvp-ai-usage__table">
							<thead>
								<tr>
									<th scope="col"><?php 
            \esc_html_e( 'When', 'wp-auto-republish' );
            ?></th>
									<th scope="col"><?php 
            \esc_html_e( 'Feature', 'wp-auto-republish' );
            ?></th>
									<th scope="col"><?php 
            \esc_html_e( 'Model', 'wp-auto-republish' );
            ?></th>
									<th scope="col" class="num"><?php 
            \esc_html_e( 'Tokens', 'wp-auto-republish' );
            ?></th>
								</tr>
							</thead>
							<tbody>
								<?php 
            foreach ( $recent as $row ) {
                ?>
									<tr>
										<td><?php 
                echo \esc_html( \sprintf( 
                    /* translators: %s: human time difference. */
                    \__( '%s ago', 'wp-auto-republish' ),
                    \human_time_diff( (int) $row['time'] )
                 ) );
                ?></td>
										<td><?php 
                echo \esc_html( ( isset( $features[$row['feature']] ) ? $features[$row['feature']] : (string) $row['feature'] ) );
                ?></td>
										<td><?php 
                echo \esc_html( \implode( ' / ', \array_filter( array((string) $row['provider'], (string) $row['model']) ) ) );
                ?></td>
										<td class="num"><?php 
                echo \esc_html( \number_format_i18n( (int) $row['input'] + (int) $row['output'] ) );
                ?></td>
									</tr>
								<?php 
            }
            ?>
							</tbody>
						</table>
					</details>
				<?php 
        }
        ?>
			</div>
		</section>

		<section class="rvp-card" id="rvp-ai-usage">
			<?php 
        self::card_head(
            'shield',
            'blue',
            \__( 'Limits and prices', 'wp-auto-republish' ),
            \__( 'Cap AI requests per hour and tokens per month, and enter your model\'s prices to see costs.', 'wp-auto-republish' )
        );
        ?>
			<div class="rvp-card__body">
				<div class="rvp-fields">
					<div class="rvp-field">
						<label class="rvp-field__label" for="rvp-ai-hourly_limit">
							<strong><?php 
        \esc_html_e( 'AI requests per hour', 'wp-auto-republish' );
        ?></strong>
							<span><?php 
        \esc_html_e( 'Every AI request counts: Write with AI, the Assistant, Build with AI, social captions, and the AI refresh and evergreen scoring in rules (a generated featured image counts as 3). Each user has their own count; scheduled tasks share one. A rule\'s daily AI limit cannot go past this cap.', 'wp-auto-republish' );
        ?></span>
						</label>
						<div class="rvp-field__ctrl">
							<input type="number" class="rvp-input max-w-[120px]!" id="rvp-ai-hourly_limit" name="hourly_limit" form="rvp-ai-settings-form" min="1" max="1000" step="1" required value="<?php 
        echo (int) $settings['hourly_limit'];
        ?>" data-ai-setting="hourly_limit" />
							<span class="text-xs text-ink-500">
								<?php 
        /* translators: %s: number of AI requests left for the current user this hour. */
        echo \esc_html( \sprintf( \__( '%s left for you this hour', 'wp-auto-republish' ), \number_format_i18n( Client::remaining_budget() ) ) );
        ?>
							</span>
						</div>
					</div>
					<div class="rvp-field">
						<label class="rvp-field__label" for="rvp-ai-monthly_token_cap">
							<strong><?php 
        \esc_html_e( 'Monthly token limit', 'wp-auto-republish' );
        ?></strong>
							<span><?php 
        \esc_html_e( 'Tokens sent and received, for every feature and user together. 0 means no limit.', 'wp-auto-republish' );
        ?></span>
						</label>
						<div class="rvp-field__ctrl">
							<input type="number" class="rvp-input max-w-[160px]!" id="rvp-ai-monthly_token_cap" name="monthly_token_cap" form="rvp-ai-settings-form" min="0" max="1000000000" step="1" required value="<?php 
        echo (int) $settings['monthly_token_cap'];
        ?>" data-ai-setting="monthly_token_cap" />
							<span class="text-xs text-ink-500"><?php 
        \esc_html_e( 'tokens a month', 'wp-auto-republish' );
        ?></span>
						</div>
					</div>
					<div class="rvp-field">
						<label class="rvp-field__label" for="rvp-ai-price_input">
							<strong><?php 
        \esc_html_e( 'Prices per million tokens', 'wp-auto-republish' );
        ?></strong>
							<span><?php 
        \esc_html_e( 'From your provider\'s price list, in US dollars. Leave empty to show tokens only.', 'wp-auto-republish' );
        ?></span>
						</label>
						<div class="rvp-field__ctrl">
							<label class="text-xs text-ink-500" for="rvp-ai-price_input"><?php 
        \esc_html_e( 'Sent', 'wp-auto-republish' );
        ?></label>
							<input type="text" inputmode="decimal" class="rvp-input max-w-[100px]!" id="rvp-ai-price_input" name="price_input" form="rvp-ai-settings-form" placeholder="0.00" value="<?php 
        echo \esc_attr( (string) $settings['price_input'] );
        ?>" data-ai-setting="price_input" />
							<label class="text-xs text-ink-500" for="rvp-ai-price_output"><?php 
        \esc_html_e( 'Received', 'wp-auto-republish' );
        ?></label>
							<input type="text" inputmode="decimal" class="rvp-input max-w-[100px]!" id="rvp-ai-price_output" name="price_output" form="rvp-ai-settings-form" placeholder="0.00" value="<?php 
        echo \esc_attr( (string) $settings['price_output'] );
        ?>" data-ai-setting="price_output" />
						</div>
					</div>
				</div>
			</div>
		</section>
		</div>
		<?php 
    }

    /**
     * "AI refresh in rules" card: where to turn it on (premium) or what it
     * does with an upgrade link (free). Printed at the top of the Review
     * Queue tab when that tab exists, else in the In the Editor panel.
     *
     * @since 2.1.1 Public, so the Review Queue tab can print it.
     *
     * @return void
     */
    public static function refresh_card() {
        $premium = Support::is_premium();
        $pill = ( $premium ? '' : '<span class="rvp-pill rvp-pill--premium"><span class="dashicons dashicons-lock" aria-hidden="true"></span>' . \esc_html__( 'Premium feature', 'wp-auto-republish' ) . '</span>' );
        ?>
		<section class="rvp-card">
			<?php 
        self::card_head(
            'refresh',
            'amber',
            \__( 'AI refresh in republish rules', 'wp-auto-republish' ),
            \__( 'Let a rule freshen every post it republishes, automatically.', 'wp-auto-republish' ),
            $pill
        );
        ?>
			<div class="rvp-card__body">
				<ul class="rvp-ai-checklist">
					<li><?php 
        \esc_html_e( 'A fresh, accurate title that keeps the post\'s topic and keywords. Optionally, the old and new titles take turns and the one with more clicks is kept.', 'wp-auto-republish' );
        ?></li>
					<li><?php 
        \esc_html_e( 'An “Updated on …” note at the top of the post (replaced, never stacked).', 'wp-auto-republish' );
        ?></li>
					<li><?php 
        \esc_html_e( 'A rewritten excerpt for archives and search results.', 'wp-auto-republish' );
        ?></li>
					<li><?php 
        \esc_html_e( 'Outdated facts rewritten without inventing new ones, and a fresh meta description for Yoast SEO, Rank Math, SEOPress or All in One SEO — applied right away or kept for your approval in the Review queue.', 'wp-auto-republish' );
        ?></li>
					<li><?php 
        \esc_html_e( 'A fresh featured image: generated by your AI provider, or a matching image from your media library at no AI cost.', 'wp-auto-republish' );
        ?></li>
					<li><?php 
        \esc_html_e( 'Evergreen selection: the AI scores candidates and the rule skips time-bound or outdated posts. Scores are cached, so each post is checked only once until it is edited.', 'wp-auto-republish' );
        ?></li>
					<li><?php 
        \esc_html_e( 'A daily limit per rule, within the AI requests per hour set in Usage & Costs. If the AI is unavailable, posts are still republished unchanged.', 'wp-auto-republish' );
        ?></li>
				</ul>
				<p class="m-0!">
					<?php 
        if ( $premium ) {
            ?>
						<a class="button rvp-btn" href="<?php 
            echo \esc_url( \admin_url( 'admin.php?page=revivepress' ) );
            ?>"><?php 
            \esc_html_e( 'Turn it on in a rule', 'wp-auto-republish' );
            ?></a>
					<?php 
        } else {
            ?>
						<a class="button button-primary rvp-btn rvp-btn--upgrade" href="<?php 
            echo \esc_url( \revivepress_fs()->get_upgrade_url() );
            ?>" target="_blank" rel="noopener"><?php 
            \esc_html_e( 'Upgrade to Premium', 'wp-auto-republish' );
            ?></a>
					<?php 
        }
        ?>
				</p>
			</div>
		</section>
		<?php 
    }

    /**
     * AI apps (MCP) panel.
     *
     * @param array      $settings Settings.
     * @param array $settings Settings.
     * @param array $mcp      MCP status.
     * @param array $apps     Application password availability.
     *
     * @return void
     */
    private function panel_apps( array $settings, array $mcp, array $apps ) {
        $on = (bool) $settings['mcp_enabled'];
        self::panel_open( 'apps' );
        ?>
		<section class="rvp-card">
			<?php 
        self::card_head(
            'server',
            'teal',
            \__( 'MCP server', 'wp-auto-republish' ),
            \__( 'Let AI apps such as Claude, ChatGPT, Cursor or VS Code work with RevivePress through the Model Context Protocol.', 'wp-auto-republish' )
        );
        ?>
			<div class="rvp-card__body">
				<?php 
        self::toggle_row(
            'mcp_enabled',
            \__( 'Enable the MCP server', 'wp-auto-republish' ),
            \__( 'AI apps can connect only while this is on. Each app signs in as a WordPress user and can never do more than that user.', 'wp-auto-republish' ),
            $on
        );
        ?>

				<div class="rvp-subfields" data-ai-when="mcp" <?php 
        echo ( $on ? '' : 'hidden' );
        ?>>
					<?php 
        self::toggle_row(
            'mcp_allow_write',
            \__( 'Allow AI apps to make changes', 'wp-auto-republish' ),
            \__( 'Off: apps can only read rules, schedules and posts. On: apps may also create and edit rules, schedule, cancel and republish posts. Apps that sign in with OAuth still need the “write” permission at approval time.', 'wp-auto-republish' ),
            (bool) $settings['mcp_allow_write'],
            'rvp-row-toggle--plain rvp-row-toggle--danger'
        );
        ?>

					<div class="rvp-fields">
						<div class="rvp-field">
							<label class="rvp-field__label" for="rvp-ai-endpoint">
								<strong><?php 
        \esc_html_e( 'Server URL', 'wp-auto-republish' );
        ?></strong>
								<span><?php 
        \esc_html_e( 'Paste this into the AI app.', 'wp-auto-republish' );
        ?></span>
							</label>
							<div class="rvp-field__ctrl flex-nowrap!">
								<input type="text" class="rvp-input rvp-ai-code-input" id="rvp-ai-endpoint" readonly value="<?php 
        echo \esc_attr( ( isset( $mcp['endpoint'] ) ? (string) $mcp['endpoint'] : '' ) );
        ?>" data-ai-endpoint />
								<button type="button" class="button rvp-btn" data-ai-copy="#rvp-ai-endpoint"><span class="dashicons dashicons-admin-page"></span><?php 
        \esc_html_e( 'Copy', 'wp-auto-republish' );
        ?></button>
							</div>
						</div>
					</div>
				</div>
			</div>
		</section>

		<div class="rvp-ai-off-hint" data-ai-when="mcp-off" <?php 
        echo ( $on ? 'hidden' : '' );
        ?>>
			<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
			<p><?php 
        \esc_html_e( 'Turn on the MCP server to see setup steps for each AI app, connected apps and the connection check.', 'wp-auto-republish' );
        ?></p>
		</div>

		<section class="rvp-card" data-ai-when="mcp" <?php 
        echo ( $on ? '' : 'hidden' );
        ?>>
			<?php 
        self::card_head(
            'link',
            '',
            \__( 'Connect an AI app', 'wp-auto-republish' ),
            \__( 'Pick your app for step-by-step setup.', 'wp-auto-republish' )
        );
        ?>
			<div class="rvp-card__body">
				<?php 
        $this->recipes( $apps );
        ?>
			</div>
		</section>

		<section class="rvp-card" data-ai-when="mcp" <?php 
        echo ( $on ? '' : 'hidden' );
        ?>>
			<?php 
        self::card_head(
            'shield',
            'amber',
            \__( 'Connected AI apps', 'wp-auto-republish' ),
            \__( 'Apps that signed in with OAuth (Claude, ChatGPT). Revoke one to sign it out at once.', 'wp-auto-republish' ),
            '<button type="button" class="button rvp-btn rvp-btn--danger rvp-btn--sm" data-ai-revoke-all hidden><span class="dashicons dashicons-dismiss"></span>' . \esc_html__( 'Revoke all', 'wp-auto-republish' ) . '</button>'
        );
        ?>
			<div class="rvp-card__body">
				<div data-ai-clients class="rvp-ai-clients"></div>
				<p class="rvp-ai-muted">
					<?php 
        \printf( 
            /* translators: %s: link to the profile screen's Application Passwords section. */
            \esc_html__( 'Apps that use an application password (Claude Code, Cursor, VS Code…) are listed under %s.', 'wp-auto-republish' ),
            '<a href="' . \esc_url( $apps['manage_url'] ) . '">' . \esc_html__( 'Profile → Application Passwords', 'wp-auto-republish' ) . '</a>'
         );
        ?>
				</p>
			</div>
		</section>

		<section class="rvp-card" data-ai-when="mcp" <?php 
        echo ( $on ? '' : 'hidden' );
        ?>>
			<?php 
        self::card_head(
            'activity',
            'green',
            \__( 'Connection health', 'wp-auto-republish' ),
            \__( 'Checks that AI apps can reach and sign in to this site.', 'wp-auto-republish' ),
            '<button type="button" class="button rvp-btn rvp-btn--sm" data-ai-selftest><span class="dashicons dashicons-update"></span>' . \esc_html__( 'Run check', 'wp-auto-republish' ) . '</button>'
        );
        ?>
			<div class="rvp-card__body">
				<div data-ai-selftest-out>
					<p class="rvp-ai-muted"><?php 
        \esc_html_e( 'Run the check after setting things up, or when an app cannot connect.', 'wp-auto-republish' );
        ?></p>
				</div>
			</div>
		</section>
		</div>
		<?php 
    }

    /**
     * Per-app setup recipes.
     *
     * @param array $apps Application password availability.
     *
     * @return void
     */
    private function recipes( array $apps ) {
        $clients = array(
            'claude'     => array(\__( 'Claude', 'wp-auto-republish' ), 'oauth'),
            'chatgpt'    => array(\__( 'ChatGPT', 'wp-auto-republish' ), 'oauth'),
            'claudecode' => array(\__( 'Claude Code', 'wp-auto-republish' ), 'token'),
            'cursor'     => array(\__( 'Cursor', 'wp-auto-republish' ), 'token'),
            'vscode'     => array(\__( 'VS Code', 'wp-auto-republish' ), 'token'),
            'other'      => array(\__( 'Other apps', 'wp-auto-republish' ), 'token'),
        );
        $oauth_steps = array(
            'claude'  => array(
                \__( 'In Claude (web, desktop or mobile), open Settings → Connectors and choose “Add custom connector”.', 'wp-auto-republish' ),
                \__( 'Name it “RevivePress” and paste the server URL above.', 'wp-auto-republish' ),
                \__( 'Click Connect. A WordPress sign-in opens: log in if needed and approve access. Tick “Also allow changes” only if Claude should be able to edit rules and schedules.', 'wp-auto-republish' ),
                \__( 'Enable the connector in a chat (the tools menu) and ask, e.g. “Which posts will RevivePress republish next?”', 'wp-auto-republish' )
            ),
            'chatgpt' => array(
                \__( 'In ChatGPT, open Settings → Apps & Connectors → Advanced settings and turn on developer mode (needed for custom connectors).', 'wp-auto-republish' ),
                \__( 'Choose “Create” (or “Add connector”), name it “RevivePress”, paste the server URL above and pick OAuth as the authentication.', 'wp-auto-republish' ),
                \__( 'Save. A WordPress sign-in opens: log in if needed and approve access.', 'wp-auto-republish' ),
                \__( 'Select the connector in a new chat and ask about your republish schedule.', 'wp-auto-republish' )
            ),
        );
        ?>
		<div class="rvp-net-tabs rvp-ai-tabs" role="tablist" aria-label="<?php 
        \esc_attr_e( 'AI apps', 'wp-auto-republish' );
        ?>">
			<?php 
        $first = true;
        ?>
			<?php 
        foreach ( $clients as $id => $client ) {
            ?>
				<button type="button" role="tab" class="rvp-net-tab<?php 
            echo ( $first ? ' is-active' : '' );
            ?>" id="rvp-ai-app-tab-<?php 
            echo \esc_attr( $id );
            ?>" aria-controls="rvp-ai-app-<?php 
            echo \esc_attr( $client[1] );
            ?>" aria-selected="<?php 
            echo ( $first ? 'true' : 'false' );
            ?>" data-ai-app="<?php 
            echo \esc_attr( $id );
            ?>" data-ai-app-kind="<?php 
            echo \esc_attr( $client[1] );
            ?>">
					<span class="rvp-net-tab__label"><?php 
            echo \esc_html( $client[0] );
            ?></span>
				</button>
				<?php 
            $first = false;
            ?>
			<?php 
        }
        ?>
		</div>

		<?php 
        foreach ( $oauth_steps as $id => $steps ) {
            ?>
			<div class="rvp-ai-recipe<?php 
            echo ( 'claude' === $id ? ' is-active' : '' );
            ?>" data-ai-recipe="<?php 
            echo \esc_attr( $id );
            ?>" role="tabpanel">
				<div class="rvp-net-hint"><p><?php 
            \esc_html_e( 'This app signs in with OAuth: you approve it in WordPress, and there is nothing secret to copy.', 'wp-auto-republish' );
            ?></p></div>
				<ol class="rvp-ai-steps">
					<?php 
            foreach ( $steps as $step ) {
                ?>
						<li><?php 
                echo \esc_html( $step );
                ?></li>
					<?php 
            }
            ?>
				</ol>
			</div>
		<?php 
        }
        ?>

		<div class="rvp-ai-recipe" data-ai-recipe="token" role="tabpanel">
			<div class="rvp-net-hint">
				<p data-ai-token-intro><?php 
        \esc_html_e( 'This app signs in with a WordPress application password. Create one below: RevivePress builds the setup for you in this browser and never stores or sees the password.', 'wp-auto-republish' );
        ?></p>
			</div>

			<?php 
        if ( !$apps['available'] ) {
            ?>
				<div class="rvp-notice rvp-notice--warning">
					<strong><?php 
            \esc_html_e( 'Application passwords are not available', 'wp-auto-republish' );
            ?></strong>
					<p><?php 
            echo \esc_html( $apps['reason'] );
            ?></p>
				</div>
			<?php 
        } else {
            ?>
				<div class="rvp-actions" data-ai-token-create-row>
					<button type="button" class="button button-primary rvp-btn rvp-btn--primary" data-ai-token-create><span class="dashicons dashicons-admin-network"></span><span data-ai-token-create-label><?php 
            \esc_html_e( 'Create application password', 'wp-auto-republish' );
            ?></span></button>
					<a class="button rvp-btn" href="<?php 
            echo \esc_url( $apps['manage_url'] );
            ?>"><?php 
            \esc_html_e( 'Manage application passwords', 'wp-auto-republish' );
            ?></a>
				</div>

				<div class="rvp-ai-secret" data-ai-token-out hidden>
					<div class="rvp-notice rvp-notice--danger">
						<strong><?php 
            \esc_html_e( 'Treat this like a password', 'wp-auto-republish' );
            ?></strong>
						<p>
							<?php 
            \printf( 
                /* translators: %s: link to Profile → Application Passwords. */
                \esc_html__( 'It is shown only once and lets the app act as you. Do not paste it into chats or share it. Revoke it any time under %s.', 'wp-auto-republish' ),
                '<a href="' . \esc_url( $apps['manage_url'] ) . '">' . \esc_html__( 'Profile → Application Passwords', 'wp-auto-republish' ) . '</a>'
             );
            ?>
						</p>
					</div>
					<div data-ai-token-recipe></div>
					<div class="rvp-actions">
						<button type="button" class="button rvp-btn" data-ai-token-clear><span class="dashicons dashicons-hidden"></span><?php 
            \esc_html_e( 'Done — hide the password', 'wp-auto-republish' );
            ?></button>
					</div>
				</div>
			<?php 
        }
        ?>
		</div>
		<?php 
    }

}
