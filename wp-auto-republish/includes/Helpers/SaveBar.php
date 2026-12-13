<?php
/**
 * The floating "unsaved changes" bar shared by every settings screen.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Helpers
 * @author     WPHouse
 */

namespace RevivePress\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the bar; assets/js/save-bar.js shows it when the form it belongs to
 * differs from its last saved state.
 *
 * One pattern for every settings form: change what you like, then Save
 * Changes (or Ctrl/Cmd + S) or Discard. A save that fails keeps the bar, and
 * leaving the screen with unsaved changes asks first.
 */
class SaveBar {

	/**
	 * Print the bar for a form.
	 *
	 * The form either submits normally (admin-post, PRG) or is saved by the
	 * screen's own script, which then triggers `rvp:saved` on the form.
	 * Controls outside the form join it with the `form="…"` attribute.
	 *
	 * @param string $form_id ID of the form the bar saves.
	 *
	 * @return void
	 */
	public static function render( $form_id ) {
		$id = 'rvp-savebar-' . \sanitize_key( $form_id );
		?>
		<aside class="rvp-savebar" id="<?php echo \esc_attr( $id ); ?>" data-rvp-savebar="<?php echo \esc_attr( $form_id ); ?>" aria-hidden="true" aria-label="<?php \esc_attr_e( 'Unsaved changes', 'wp-auto-republish' ); ?>">
			<div class="rvp-savebar__inner">
				<p class="rvp-savebar__text" role="status">
					<span class="rvp-dot rvp-dot--warning" aria-hidden="true"></span>
					<span><?php \esc_html_e( 'You have unsaved changes', 'wp-auto-republish' ); ?></span>
					<kbd class="rvp-savebar__kbd" data-rvp-savebar-kbd>Ctrl S</kbd>
				</p>
				<div class="rvp-savebar__actions">
					<button type="button" class="button rvp-btn rvp-btn--subtle" data-rvp-savebar-discard tabindex="-1">
						<?php \esc_html_e( 'Discard', 'wp-auto-republish' ); ?>
					</button>
					<button type="submit" form="<?php echo \esc_attr( $form_id ); ?>" class="button button-primary rvp-btn rvp-btn--primary rvp-save" tabindex="-1">
						<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
						<span><?php \esc_html_e( 'Save Changes', 'wp-auto-republish' ); ?></span>
					</button>
				</div>
			</div>
		</aside>
		<?php
	}
}
