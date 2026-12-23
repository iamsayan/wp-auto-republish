<?php
/**
 * The Updates routine for version 2.1.3
 *
 * @since      2.1.3
 * @package    RevivePress
 * @subpackage RevivePress\Tools\updates
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

defined( 'ABSPATH' ) || exit;

// Rebuild the stored rewrite rules once: with %rvp_*% permalink tags they
// broke the year and month archives (RewritePermalinks::restore_date_archives()).
if ( false !== strpos( (string) get_option( 'permalink_structure' ), '%rvp_' ) ) {
	flush_rewrite_rules();
}
