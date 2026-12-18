<?php

/**
 * Feature detection for the AI layer.
 *
 * RevivePress still supports WordPress 5.3, while the AI layer builds on
 * APIs that only exist in newer cores: the Abilities API (6.9+) and the
 * provider-neutral AI client behind Settings → Connectors (7.0+). Every AI
 * entry point asks this class first, so on an older site the features stay
 * hidden instead of failing.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\AI
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\AI;

use RevivePress\Helpers\Hooker;
defined( 'ABSPATH' ) || exit;
/**
 * Static capability checks shared by every AI component.
 */
final class Support {
    use Hooker;
    /**
     * REST namespace shared by all AI routes.
     */
    const REST_NAMESPACE = 'revivepress/v1';

    /**
     * Ability namespace (the part before the slash in every ability name).
     */
    const ABILITY_NAMESPACE = 'revivepress';

    /**
     * Whether the core Abilities API is available (WordPress 6.9+).
     *
     * @return bool
     */
    public static function has_abilities() {
        return \function_exists( 'wp_register_ability' ) && \function_exists( 'wp_get_ability' );
    }

    /**
     * Whether the core AI client exists and the site allows AI (WordPress
     * 7.0+, not switched off by `WP_AI_SUPPORT` or the `wp_supports_ai`
     * filter).
     *
     * This does not mean a provider is connected; see `can_generate_text()`.
     *
     * @return bool
     */
    public static function has_ai_client() {
        return \function_exists( 'wp_ai_client_prompt' ) && \function_exists( 'wp_supports_ai' ) && \wp_supports_ai();
    }

    /**
     * Transient caching what the connected providers can do.
     */
    const CAPS_TRANSIENT = 'rvp_ai_caps';

    /**
     * Whether a connected provider can generate text right now.
     *
     * @return bool
     */
    public static function can_generate_text() {
        $caps = self::provider_caps();
        return $caps['text'];
    }

    /**
     * Whether a connected provider can generate images (used for the
     * optional featured-image refresh).
     *
     * @return bool
     */
    public static function can_generate_images() {
        $caps = self::provider_caps();
        return $caps['image'];
    }

    /**
     * What the connected providers support, cached.
     *
     * Asking the core client is not free: providers list their models over
     * HTTP (~250 ms) and core does not cache that between requests. The
     * answer is cached per request and in a transient tied to a fingerprint
     * of the connector settings and active plugins, so connecting,
     * disconnecting or changing a key is picked up immediately. A "no" is
     * kept only briefly, so a key supplied via an environment variable or a
     * provider that was down is retried soon.
     *
     * @return array{text:bool,image:bool}
     */
    private static function provider_caps() {
        static $caps = null;
        if ( null !== $caps ) {
            return $caps;
        }
        $caps = array(
            'text'  => false,
            'image' => false,
        );
        if ( !self::has_ai_client() || self::is_prompt_prevented() ) {
            return $caps;
        }
        $fingerprint = self::connector_fingerprint();
        $cached = \get_transient( self::CAPS_TRANSIENT );
        if ( \is_array( $cached ) && isset( $cached['fp'], $cached['text'], $cached['image'] ) && $cached['fp'] === $fingerprint ) {
            $caps = array(
                'text'  => (bool) $cached['text'],
                'image' => (bool) $cached['image'],
            );
            return $caps;
        }
        // Text is checked against the provider RevivePress pins, if any:
        // another connected provider being down must not switch AI off.
        $chosen = self::chosen_provider();
        try {
            // Core's probe ignores a pinned provider, so ask about it directly.
            $caps['text'] = ( '' !== $chosen['provider'] ? (bool) self::chosen_supports( array() ) : (bool) \wp_ai_client_prompt( 'ping' )->is_supported_for_text_generation() );
        } catch ( \Throwable $e ) {
            $caps['text'] = false;
        }
        try {
            $caps['image'] = (bool) \wp_ai_client_prompt( 'ping' )->is_supported_for_image_generation();
        } catch ( \Throwable $e ) {
            $caps['image'] = false;
        }
        \set_transient( self::CAPS_TRANSIENT, \array_merge( $caps, array(
            'fp' => $fingerprint,
        ) ), ( $caps['text'] ? 12 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS ) );
        return $caps;
    }

    /**
     * Transient caching the connected text providers and their models.
     */
    const PROVIDERS_TRANSIENT = 'rvp_ai_providers';

    /**
     * Connected providers that can generate text, in core's own order, with
     * their text models.
     *
     * The first entry is what core picks when RevivePress is left on
     * "Automatic". Listing models costs an HTTP call per provider, so the
     * list is cached against the same connector fingerprint as
     * provider_caps(): connecting, disconnecting or changing a key refreshes
     * it at once. Only the AI screen and the settings endpoint read it;
     * generation never does.
     *
     * @param bool $refresh Ignore the cache.
     *
     * @return array<string, array{name:string, models:array<string,string>}>
     */
    public static function text_providers( $refresh = false ) {
        static $list = null;
        if ( null !== $list && !$refresh ) {
            return $list;
        }
        $list = array();
        if ( !self::has_ai_client() || !\class_exists( '\\WordPress\\AiClient\\AiClient' ) ) {
            return $list;
        }
        $fingerprint = self::connector_fingerprint();
        $cached = ( $refresh ? false : \get_transient( self::PROVIDERS_TRANSIENT ) );
        if ( \is_array( $cached ) && isset( $cached['fp'], $cached['list'] ) && $cached['fp'] === $fingerprint && \is_array( $cached['list'] ) ) {
            $list = $cached['list'];
            return $list;
        }
        try {
            $registry = \WordPress\AiClient\AiClient::defaultRegistry();
            foreach ( $registry->getRegisteredProviderIds() as $id ) {
                if ( !$registry->isProviderConfigured( $id ) ) {
                    continue;
                }
                $class = $registry->getProviderClassName( $id );
                $models = array();
                try {
                    foreach ( $class::modelMetadataDirectory()->listModelMetadata() as $meta ) {
                        foreach ( $meta->getSupportedCapabilities() as $capability ) {
                            if ( $capability->isTextGeneration() ) {
                                $models[(string) $meta->getId()] = (string) $meta->getName();
                                break;
                            }
                        }
                    }
                } catch ( \Throwable $e ) {
                    $models = array();
                }
                if ( empty( $models ) ) {
                    continue;
                }
                $list[(string) $id] = array(
                    'name'   => (string) $class::metadata()->getName(),
                    'models' => $models,
                );
            }
        } catch ( \Throwable $e ) {
            $list = array();
        }
        \set_transient( self::PROVIDERS_TRANSIENT, array(
            'fp'   => $fingerprint,
            'list' => $list,
        ), ( empty( $list ) ? 5 * MINUTE_IN_SECONDS : 12 * HOUR_IN_SECONDS ) );
        return $list;
    }

    /**
     * The connected text providers from the cache only, never over HTTP.
     *
     * Generation uses this to know which providers it can fall back to
     * without listing models on every request.
     *
     * @since 2.1.0
     *
     * @return array<string, array{name:string, models:array<string,string>}>|null
     *               Null when the list is not cached for the current connectors.
     */
    public static function cached_text_providers() {
        $cached = \get_transient( self::PROVIDERS_TRANSIENT );
        if ( \is_array( $cached ) && isset( $cached['fp'], $cached['list'] ) && \is_array( $cached['list'] ) && $cached['fp'] === self::connector_fingerprint() ) {
            return $cached['list'];
        }
        return null;
    }

    /**
     * The provider and model RevivePress pins, or empty strings for
     * "Automatic".
     *
     * Cheap enough for every generation: it asks the registry whether the
     * saved provider is still registered and configured (no model listing).
     * A provider that was disconnected falls back to automatic instead of
     * breaking every AI feature.
     *
     * @return array{provider:string, model:string, missing:string} `missing`
     *               is the saved provider ID when it is no longer usable.
     */
    public static function chosen_provider() {
        $out = array(
            'provider' => '',
            'model'    => '',
            'missing'  => '',
        );
        $provider = (string) Settings::get( 'ai_provider' );
        if ( '' === $provider || !self::has_ai_client() || !\class_exists( '\\WordPress\\AiClient\\AiClient' ) ) {
            return $out;
        }
        try {
            $registry = \WordPress\AiClient\AiClient::defaultRegistry();
            $usable = $registry->hasProvider( $provider ) && $registry->isProviderConfigured( $provider );
        } catch ( \Throwable $e ) {
            $usable = false;
        }
        if ( !$usable ) {
            $out['missing'] = $provider;
            return $out;
        }
        $out['provider'] = $provider;
        $out['model'] = (string) Settings::get( 'ai_model' );
        return $out;
    }

    /**
     * Whether the pinned provider has a text model offering these options.
     *
     * Core's `is_supported_for_*()` ignores `using_provider()` and answers
     * for every connected provider, so with a provider pinned it can say yes
     * while generation, which runs only on that provider, then finds no
     * model. This asks the registry about the pinned provider alone.
     *
     * @param array $options OptionEnum method name => required value, e.g.
     *                       array( 'functionDeclarations' => true ).
     *
     * @return bool|null Null when no provider is pinned (ask the builder).
     */
    public static function chosen_supports( array $options ) {
        $chosen = self::chosen_provider();
        if ( '' === $chosen['provider'] ) {
            return null;
        }
        try {
            $required = array();
            foreach ( $options as $name => $value ) {
                $required[] = new \WordPress\AiClient\Providers\Models\DTO\RequiredOption(\WordPress\AiClient\Providers\Models\Enums\OptionEnum::$name(), $value);
            }
            $requirements = new \WordPress\AiClient\Providers\Models\DTO\ModelRequirements(array(\WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::textGeneration()), $required);
            $models = \WordPress\AiClient\AiClient::defaultRegistry()->findProviderModelsMetadataForSupport( $chosen['provider'], $requirements );
            return !empty( $models );
        } catch ( \Throwable $e ) {
            return false;
        }
    }

    /**
     * Whether core's per-request `wp_ai_client_prevent_prompt` filter blocks
     * prompts right now. Checked outside the cache: it can differ between
     * requests and users.
     *
     * @return bool
     */
    private static function is_prompt_prevented() {
        if ( !\has_filter( 'wp_ai_client_prevent_prompt' ) ) {
            return false;
        }
        try {
            return (bool) \apply_filters( 'wp_ai_client_prevent_prompt', false, \wp_ai_client_prompt( 'ping' ) );
        } catch ( \Throwable $e ) {
            return true;
        }
    }

    /**
     * Hash of everything that changes which providers are usable: each
     * connector's stored credential (hashed, never kept) and the active
     * plugin list (provider plugins).
     *
     * @return string
     */
    private static function connector_fingerprint() {
        $parts = array((array) \get_option( 'active_plugins', array() ), (string) Settings::get( 'ai_provider' ));
        if ( \function_exists( 'wp_get_connectors' ) ) {
            foreach ( (array) \wp_get_connectors() as $id => $connector ) {
                $setting = ( isset( $connector['authentication']['setting_name'] ) ? (string) $connector['authentication']['setting_name'] : '' );
                $parts[] = $id . ':' . (( '' !== $setting ? \md5( (string) \wp_json_encode( \get_option( $setting, '' ) ) ) : '' ));
            }
        }
        return \md5( (string) \wp_json_encode( $parts ) );
    }

    /**
     * URL of the core Connectors screen, where the site owner connects an AI
     * provider. Empty when the screen does not exist on this core.
     *
     * @return string
     */
    public static function connectors_url() {
        return ( \file_exists( ABSPATH . 'wp-admin/options-connectors.php' ) ? \admin_url( 'options-connectors.php' ) : '' );
    }

    /**
     * Whether the premium build is active and licensed.
     *
     * The literal `can_use_premium_code__premium_only()` call is kept as is:
     * Freemius' build step strips that exact pattern from the free package.
     *
     * @return bool
     */
    public static function is_premium() {
        $premium = false;
        return $premium;
    }

    /**
     * Capability required to manage RevivePress (filterable, same filter the
     * rest of the plugin uses).
     *
     * @return string
     */
    public static function manage_capability() {
        return (string) self::do_filter( 'manage_options_capability', 'manage_options' );
    }

}
