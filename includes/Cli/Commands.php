<?php

/**
 * WP-CLI commands: registration.
 *
 * Loaded only when WP-CLI runs (see Loader::register_services()); never on a
 * web request.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage RevivePress\Cli
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */
namespace RevivePress\Cli;

use WP_CLI;
use RevivePress\Core\Premium\Cli\RepublishCommand;
defined( 'ABSPATH' ) || exit;
/**
 * Registers the `wp revivepress` command tree.
 */
final class Commands {
    /**
     * Register every command.
     *
     * @return void
     */
    public static function register() {
        if ( !\defined( 'WP_CLI' ) || !WP_CLI || !\class_exists( 'WP_CLI' ) ) {
            return;
        }
        WP_CLI::add_command( 'revivepress', RootCommand::class );
        WP_CLI::add_command( 'revivepress rule', RuleCommand::class );
        WP_CLI::add_command( 'revivepress schedule', ScheduleCommand::class );
    }

}
