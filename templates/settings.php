<?php
/**
 * RevivePress — Modern Settings Screen.
 *
 * Master-detail category tabs, live search filter, segmented choice cards,
 * clickable template variable tags, per-network social panels, maintenance
 * tools and a persistent unsaved-changes save dock.
 *
 * Every repeated control (card header, toggle row, field row, select,
 * multi-select, template textarea, UTM textarea) is rendered by one of the
 * local closures below so each field type has a single markup source.
 * Closures are used rather than named functions because this template is
 * `require`d inside Dashboard::render_settings_page() and must not declare
 * global functions.
 *
 * Variables provided by Dashboard::render_settings_page():
 *
 * @var bool             $premium    Freemius premium state.
 * @var ManagerCallbacks $mgr        ManagerCallbacks class.
 * @var bool             $has_i18n   WPML/Polylang present.
 *
 * @since      2.0.0
 * @package    RevivePress
 * @subpackage Templates
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

use RevivePress\Pages\Dashboard;
use RevivePress\Core\Rules\RulesPage;

defined( 'ABSPATH' ) || exit;

$upgrade_url = $premium ? '' : revivepress_fs()->get_upgrade_url();

/* ------------------------------------------------------------------ *
 * Render helpers
 * ------------------------------------------------------------------ */

/**
 * Echo a toggle switch bound to `wpar_plugin_settings[$key]`.
 *
 * @param string $key     Setting key.
 * @param bool   $checked Whether the switch is on.
 * @param string $label   Accessible name (the switch itself shows no text).
 */
$rvp_switch = function ( $key, $checked, $label = '' ) {
	?>
	<label class="rvp-switch">
		<input type="checkbox" name="wpar_plugin_settings[<?php echo esc_attr( $key ); ?>]" id="rvp_<?php echo esc_attr( $key ); ?>" value="1"<?php echo '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : ''; ?> <?php checked( $checked ); ?> />
		<span class="rvp-switch__ui" aria-hidden="true"></span>
	</label>
	<?php
};

/**
 * Echo a multi-select (select2 is initialised by settings-page.js).
 *
 * @param string $key         Setting key.
 * @param array  $options     Value => label map.
 * @param mixed  $value       Selected value(s).
 * @param string $placeholder Placeholder text.
 */
$rvp_multi = function ( $key, array $options, $value, $placeholder ) {
	?>
	<select name="wpar_plugin_settings[<?php echo esc_attr( $key ); ?>][]" id="rvp_<?php echo esc_attr( $key ); ?>" class="rvp-input do-select2" multiple="multiple" data-placeholder="<?php echo esc_attr( $placeholder ); ?>">
		<?php foreach ( $options as $opt_key => $opt_label ) : ?>
			<option value="<?php echo esc_attr( $opt_key ); ?>" <?php selected( in_array( $opt_key, (array) $value, true ) ); ?>><?php echo esc_html( $opt_label ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
};

/**
 * Echo a taxonomy-term multi-select (every term pre-rendered; plain Select2
 * through `.do-select2`, as on the Rules screen).
 *
 * Saved values the groups do not list (deleted term, taxonomy no longer
 * public) are still printed as selected options so a save does not
 * silently drop them.
 *
 * @param string $key        Setting key.
 * @param mixed  $value      Selected term slugs.
 * @param array  $taxonomies Groups from ManagerCallbacks::get_taxonomies().
 */
$rvp_tax = function ( $key, $value, array $taxonomies ) {
	$rvp_selected = array_map( 'strval', (array) $value );
	$rvp_rendered = array();
	?>
	<select name="wpar_plugin_settings[<?php echo esc_attr( $key ); ?>][]" id="rvp_<?php echo esc_attr( $key ); ?>" class="rvp-input do-select2" multiple="multiple" data-placeholder="<?php esc_attr_e( 'Search taxonomies & terms…', 'wp-auto-republish' ); ?>">
		<?php foreach ( $taxonomies as $group ) : ?>
			<?php if ( empty( $group['categories'] ) ) { continue; } // No terms: skip the empty heading. ?>
			<optgroup label="<?php echo esc_attr( $group['label'] ); ?>">
				<?php foreach ( (array) $group['categories'] as $cat_slug => $cat_name ) : ?>
					<?php $rvp_rendered[] = (string) $cat_slug; ?>
					<option value="<?php echo esc_attr( $cat_slug ); ?>" <?php selected( in_array( (string) $cat_slug, $rvp_selected, true ) ); ?>><?php echo esc_html( $cat_name ); ?></option>
				<?php endforeach; ?>
			</optgroup>
		<?php endforeach; ?>
		<?php foreach ( array_diff( $rvp_selected, $rvp_rendered ) as $taxonomy ) : ?>
			<option value="<?php echo esc_attr( $taxonomy ); ?>" selected="selected"><?php echo esc_html( $taxonomy ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
};

/**
 * Echo a single-value select.
 *
 * @param string $key     Setting key.
 * @param array  $options Value => label map.
 * @param mixed  $current Current value.
 * @param bool   $with_id Whether to print the `rvp_{$key}` id attribute.
 */
$rvp_select = function ( $key, array $options, $current, $with_id ) {
	?>
	<select name="wpar_plugin_settings[<?php echo esc_attr( $key ); ?>]"<?php echo $with_id ? ' id="rvp_' . esc_attr( $key ) . '"' : ''; ?> class="rvp-input">
		<?php foreach ( $options as $opt_key => $opt_label ) : ?>
			<option value="<?php echo esc_attr( $opt_key ); ?>" <?php selected( $opt_key, $current ); ?>><?php echo esc_html( $opt_label ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
};

/**
 * Echo a card header (icon, title, description and, for premium-only
 * cards on the free build, the "Premium Feature" pill).
 *
 * @param string $tone      Icon colour modifier ('' for the default tone).
 * @param string $svg       Inner SVG markup (static, trusted).
 * @param string $title     Card title.
 * @param string $desc      Card description.
 * @param bool   $lockable  Show the premium pill when not premium.
 */
$rvp_card_head = function ( $tone, $svg, $title, $desc, $lockable = false ) use ( $premium ) {
	?>
	<header class="rvp-card__head">
		<div class="rvp-card__titles">
			<span class="rvp-card__icon<?php echo $tone ? ' rvp-card__icon--' . esc_attr( $tone ) : ''; ?>">
				<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG path markup. ?></svg>
			</span>
			<div>
				<h2><?php echo esc_html( $title ); ?></h2>
				<p><?php echo esc_html( $desc ); ?></p>
			</div>
		</div>
		<?php if ( $lockable && ! $premium ) : ?>
			<span class="rvp-pill rvp-pill--premium"><span class="dashicons dashicons-lock"></span><?php esc_html_e( 'Premium feature', 'wp-auto-republish' ); ?></span>
		<?php endif; ?>
	</header>
	<?php
};

/**
 * Echo a toggle row: title + description on the left, switch on the right.
 *
 * @param string    $key       Setting key.
 * @param string    $title     Row title.
 * @param string    $desc      Row description.
 * @param string    $modifiers Extra classes for the row wrapper.
 * @param bool|null $checked   Switch state; null reads the saved setting.
 */
$rvp_toggle_row = function ( $key, $title, $desc, $modifiers = '', $checked = null ) use ( $mgr, $rvp_switch ) {
	if ( null === $checked ) {
		$checked = 1 == $mgr->get_data( $key ); // Loose: stored as '1'.
	}
	?>
	<div class="rvp-row-toggle<?php echo $modifiers ? ' ' . esc_attr( $modifiers ) : ''; ?>">
		<div class="rvp-row-toggle__text">
			<strong><?php echo esc_html( $title ); ?></strong>
			<p><?php echo esc_html( $desc ); ?></p>
		</div>
		<div class="rvp-row-toggle__ctrl">
			<?php $rvp_switch( $key, $checked, $title ); ?>
		</div>
	</div>
	<?php
};

/**
 * Open a field row (label column + control column). Must be paired with
 * $rvp_field_close() once the control has been printed.
 *
 * @param string $title Field title.
 * @param string $hint  Plain-text hint under the title.
 * @param array  $args {
 *     Optional. Wrapper modifiers.
 *
 *     @type string $class Extra classes on the `.rvp-field` wrapper.
 *     @type string $for   Id the label points at.
 *     @type string $ctrl  Extra classes on the `.rvp-field__ctrl` column.
 *     @type array  $when  Show the row only while these conditions pass
 *                         (`data-rvp-when` list: [ ['n' => name, 'is' => 'a|b'] ]).
 * }
 */
$rvp_field_open = function ( $title, $hint, array $args = array() ) {
	$args = wp_parse_args( $args, array( 'class' => '', 'for' => '', 'ctrl' => '', 'when' => array() ) );
	?>
	<div class="rvp-field<?php echo $args['class'] ? ' ' . esc_attr( $args['class'] ) : ''; ?>"<?php echo $args['when'] ? " data-rvp-when='" . esc_attr( wp_json_encode( $args['when'] ) ) . "'" : ''; ?>>
		<label class="rvp-field__label"<?php echo $args['for'] ? ' for="' . esc_attr( $args['for'] ) . '"' : ''; ?>>
			<strong><?php echo esc_html( $title ); ?></strong>
			<span><?php echo esc_html( $hint ); ?></span>
		</label>
		<div class="rvp-field__ctrl<?php echo $args['ctrl'] ? ' ' . esc_attr( $args['ctrl'] ) : ''; ?>">
	<?php
};

/**
 * Close a field row opened by $rvp_field_open().
 */
$rvp_field_close = function () {
	?>
		</div>
	</div>
	<?php
};

/**
 * Echo a complete field row holding a multi-select.
 *
 * @param string $title       Field title.
 * @param string $hint        Field hint.
 * @param string $key         Setting key.
 * @param array  $options     Value => label map.
 * @param array  $default     Default selection.
 * @param string $placeholder Placeholder text.
 * @param string $class       Extra wrapper classes.
 */
$rvp_multi_field = function ( $title, $hint, $key, array $options, $default, $placeholder, $class = '' ) use ( $mgr, $rvp_field_open, $rvp_field_close, $rvp_multi ) {
	$rvp_field_open( $title, $hint, array( 'class' => $class, 'for' => 'rvp_' . $key ) );
	$rvp_multi( $key, $options, $mgr->get_data( $key, $default ), $placeholder );
	$rvp_field_close();
};

/**
 * Echo a role multi-select row with a note that shows while no role is
 * picked. An empty list means everyone who can edit the post
 * (HelperFunctions::role_setting()); the hidden empty field makes "no role"
 * a saved value instead of a missing one.
 *
 * @param string $title Field title.
 * @param string $hint  Field hint.
 * @param string $key   Setting key.
 * @param array  $roles Role => label map.
 * @param string $note  What an empty list means here.
 * @param string $extra Optional trusted HTML printed under the note.
 */
$rvp_roles_field = function ( $title, $hint, $key, array $roles, $note, $extra = '' ) use ( $mgr, $rvp_field_open, $rvp_field_close, $rvp_multi ) {
	$value = $mgr->role_setting( $key );
	$rvp_field_open( $title, $hint, array( 'for' => 'rvp_' . $key ) );
	?>
	<input type="hidden" name="wpar_plugin_settings[<?php echo esc_attr( $key ); ?>][]" value="" />
	<?php
	$rvp_multi( $key, $roles, $value, __( 'Everyone who can publish posts', 'wp-auto-republish' ) );
	?>
	<p class="rvp-field-note" data-rvp-roles-note="rvp_<?php echo esc_attr( $key ); ?>"<?php echo $value ? ' hidden' : ''; ?>><span class="dashicons dashicons-groups" aria-hidden="true"></span><?php echo esc_html( $note ); ?></p>
	<?php
	if ( '' !== $extra ) {
		echo '<p class="m-0! text-xs! leading-[1.45]! text-ink-500!">' . $extra . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted markup escaped by the caller.
	}
	$rvp_field_close();
};

/**
 * Echo a complete field row holding a single-value select.
 *
 * @param string $title   Field title.
 * @param string $hint    Field hint.
 * @param string $key     Setting key.
 * @param array  $options Value => label map.
 * @param string $default Default value.
 * @param array  $args    $rvp_field_open() args (`for` defaults to the select id).
 */
$rvp_select_field = function ( $title, $hint, $key, array $options, $default, array $args = array() ) use ( $mgr, $rvp_field_open, $rvp_field_close, $rvp_select ) {
	// Every select is labelled by its row title, so it always carries its id.
	$args = wp_parse_args( $args, array( 'for' => 'rvp_' . $key ) );
	$rvp_field_open( $title, $hint, $args );
	$rvp_select( $key, $options, $mgr->get_data( $key, $default ), true );
	$rvp_field_close();
};

/**
 * Echo a bar of clickable variable chips that insert into $target.
 *
 * @param string $target Target selector/id read by settings-page.js.
 * @param array  $tags   Variable tags, e.g. '%post_title%'.
 */
$rvp_tags_bar = function ( $target, array $tags ) {
	?>
	<div class="rvp-tags-bar flex flex-wrap items-center gap-1.5" data-rvp-target="<?php echo esc_attr( $target ); ?>">
		<?php foreach ( $tags as $tag ) : ?>
			<button type="button" class="rvp-tag-chip" data-tag="<?php echo esc_attr( $tag ); ?>"><?php echo esc_html( $tag ); ?></button>
		<?php endforeach; ?>
	</div>
	<?php
};

/**
 * Echo a message-template field: variable chips above a 3-row textarea.
 *
 * @param string $title   Field title.
 * @param string $hint    Field hint.
 * @param string $key     Setting key (textarea id is `rvp_{$key}`).
 * @param array  $tags    Variable chips to offer.
 * @param string $default Default template.
 */
$rvp_template_field = function ( $title, $hint, $key, array $tags, $default ) use ( $mgr, $rvp_field_open, $rvp_field_close, $rvp_tags_bar ) {
	$rvp_field_open( $title, $hint, array( 'class' => 'rvp-field--top', 'for' => 'rvp_' . $key, 'ctrl' => 'rvp-field__ctrl--stack gap-1.5!' ) );
	$rvp_tags_bar( '#rvp_' . $key, $tags );
	?>
	<textarea name="wpar_plugin_settings[<?php echo esc_attr( $key ); ?>]" id="rvp_<?php echo esc_attr( $key ); ?>" rows="3" class="rvp-input"><?php echo esc_textarea( $mgr->get_data( $key, $default ) ); ?></textarea>
	<?php
	$rvp_field_close();
};

/* ------------------------------------------------------------------ *
 * Data
 * ------------------------------------------------------------------ */

$post_types  = $mgr->get_post_types();
$roles       = $mgr->get_roles();
$taxonomies  = $mgr->get_taxonomies( array( 'public' => true ), false, false );
$post_status = $mgr->get_data( 'wpar_republish_position', 'disable' );
$date_format = $mgr->get_data( 'date_time_format_display', get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' ) );

$rvp_select_post_types = __( 'Select post types…', 'wp-auto-republish' );

// Static SVG icons shared between the sidebar navigation and card headers.
$rvp_icon_doc = '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline>';

$rvp_nav_items = array(
	'display'       => array(
		'label' => __( 'Display & Ordering', 'wp-auto-republish' ),
		'hint'  => __( 'Banner position, dates & archive sorting', 'wp-auto-republish' ),
		'tone'  => '',
		'lock'  => false,
		'icon'  => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle>',
	),
	'editor'        => array(
		'label' => __( 'Editor & Actions', 'wp-auto-republish' ),
		'hint'  => __( 'Post metabox & 1-click quick actions', 'wp-auto-republish' ),
		'tone'  => ' rvp-nav__icon--indigo',
		'lock'  => true,
		'icon'  => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>',
	),
	'social'        => array(
		'label' => __( 'Social Sharing', 'wp-auto-republish' ),
		'hint'  => __( 'Facebook, X, Bluesky, Mastodon, Telegram & more', 'wp-auto-republish' ),
		'tone'  => ' rvp-nav__icon--teal',
		'lock'  => true,
		'icon'  => '<circle cx="18" cy="5" r="3"></circle><circle cx="6" cy="12" r="3"></circle><circle cx="18" cy="19" r="3"></circle><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"></line><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"></line>',
	),
	'emails'        => array(
		'label' => __( 'Emails & Reports', 'wp-auto-republish' ),
		'hint'  => __( 'Republish alerts, weekly & client reports, newsletter', 'wp-auto-republish' ),
		'tone'  => ' rvp-nav__icon--amber',
		'lock'  => true,
		'icon'  => '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline>',
	),
	'system'        => array(
		'label' => __( 'System & Diagnostics', 'wp-auto-republish' ),
		'hint'  => __( 'Event logs, view counting, translations & uninstall', 'wp-auto-republish' ),
		'tone'  => ' rvp-nav__icon--green',
		'lock'  => false,
		'icon'  => '<line x1="18" y1="20" x2="18" y2="10"></line><line x1="12" y1="20" x2="12" y2="4"></line><line x1="6" y1="20" x2="6" y2="14"></line>',
	),
	'tools'         => array(
		'label' => __( 'Tools & Database', 'wp-auto-republish' ),
		'hint'  => __( 'Re-sync schedules, repair & maintenance', 'wp-auto-republish' ),
		'tone'  => ' rvp-nav__icon--danger',
		'lock'  => false,
		'icon'  => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"></path>',
	),
);

// Banner placement choice cards. `marker` is the index of the highlighted
// line in the mini preview (null = no banner).
$rvp_positions = array(
	'disable'        => array(
		'title'  => __( 'Hidden', 'wp-auto-republish' ),
		'desc'   => __( 'Do not display a banner on posts', 'wp-auto-republish' ),
		'marker' => null,
	),
	'before_content' => array(
		'title'  => __( 'Above Content', 'wp-auto-republish' ),
		'desc'   => __( 'Top of article before the first paragraph', 'wp-auto-republish' ),
		'marker' => 0,
	),
	'after_content'  => array(
		'title'  => __( 'Below Content', 'wp-auto-republish' ),
		'desc'   => __( 'Bottom of article right after post content', 'wp-auto-republish' ),
		'marker' => 2,
	),
);

// Social configuration. Brand marks come from Helpers\SocialIcons (24x24 SVG
// paths) so the Settings tabs and the post metabox share one source. The
// remaining keys describe the fields every network panel shares; settings
// keys are derived from the array key (`{$type}_template`, ...).
$rvp_marks    = \RevivePress\Helpers\SocialIcons::all();
$rvp_networks = array(
	'facebook'  => array_merge( $rvp_marks['facebook'], array(
		'label'         => __( 'Facebook', 'wp-auto-republish' ),
		'key'           => 'facebook_enable',
		'learn'         => __( 'Connect your Facebook App to automatically post to your managed pages.', 'wp-auto-republish' ),
		'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
		'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
		'tpl_title'     => __( 'Message template', 'wp-auto-republish' ),
		'tpl_hint'      => __( 'Click variable chips to insert into template:', 'wp-auto-republish' ),
		'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
		'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'facebook' ),
		'types_hint'    => __( 'Only share posts belonging to these types.', 'wp-auto-republish' ),
		'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
		'utm_title'     => __( 'Facebook campaign parameters', 'wp-auto-republish' ),
		'utm_hint'      => __( 'Appended strictly to Facebook shared links.', 'wp-auto-republish' ),
	) ),
	'twitter'   => array_merge( $rvp_marks['twitter'], array(
		'label'         => __( 'X (Twitter)', 'wp-auto-republish' ),
		'key'           => 'twitter_enable',
		'learn'         => __( 'Connect an X/Twitter developer application and publish tweets for republished posts.', 'wp-auto-republish' ),
		'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
		'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
		'tpl_title'     => __( 'Tweet template', 'wp-auto-republish' ),
		'tpl_hint'      => __( 'Must stay within standard character limits (280 chars):', 'wp-auto-republish' ),
		'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
		'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'twitter' ),
		'types_hint'    => __( 'Post types eligible for X auto-sharing.', 'wp-auto-republish' ),
		'tax_hint'      => __( 'Tags added automatically to the tweet.', 'wp-auto-republish' ),
		'utm_title'     => __( 'X campaign parameters', 'wp-auto-republish' ),
		'utm_hint'      => __( 'Appended to tweets.', 'wp-auto-republish' ),
	) ),
	'pinterest' => array_merge( $rvp_marks['pinterest'], array(
		'label'         => __( 'Pinterest', 'wp-auto-republish' ),
		'key'           => 'pinterest_enable',
		'learn'         => __( 'Connect your Pinterest account and pin newly revived posts directly to boards.', 'wp-auto-republish' ),
		'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
		'content_hint'  => __( 'Which post field replaces the %post_content% tag in the pin description.', 'wp-auto-republish' ),
		'tpl_title'     => __( 'Pin template', 'wp-auto-republish' ),
		'tpl_hint'      => __( 'Description format for newly created pins.', 'wp-auto-republish' ),
		'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
		'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'pinterest' ),
		'types_hint'    => __( 'Post types eligible for Pinterest pinning.', 'wp-auto-republish' ),
		'tax_hint'      => __( 'Taxonomies parsed into pin hashtags.', 'wp-auto-republish' ),
		'utm_title'     => __( 'Pinterest campaign parameters', 'wp-auto-republish' ),
		'utm_hint'      => __( 'Tracking query parameters for Pinterest clicks.', 'wp-auto-republish' ),
	) ),
	'tumblr'    => array_merge( $rvp_marks['tumblr'], array(
		'label'         => __( 'Tumblr', 'wp-auto-republish' ),
		'key'           => 'tumblr_enable',
		'learn'         => __( 'Authorize your Tumblr account to automatically post link or text summaries.', 'wp-auto-republish' ),
		'content_label' => __( 'Post Content', 'wp-auto-republish' ),
		'content_hint'  => __( 'Field replacing %post_content%.', 'wp-auto-republish' ),
		'tpl_title'     => __( 'Tumblr template', 'wp-auto-republish' ),
		'tpl_hint'      => __( 'Content published to Tumblr blogs.', 'wp-auto-republish' ),
		'tpl_tags'      => array( '%post_title%', '%post_content%', '%post_url%' ),
		'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'tumblr' ),
		'types_hint'    => __( 'Post types eligible for Tumblr sharing.', 'wp-auto-republish' ),
		'tax_hint'      => __( 'Taxonomies parsed into Tumblr tags.', 'wp-auto-republish' ),
		'utm_title'     => __( 'Tumblr campaign parameters', 'wp-auto-republish' ),
		'utm_hint'      => __( 'URL query parameters for Tumblr clicks.', 'wp-auto-republish' ),
	) ),
	'linkedin'  => array_merge( $rvp_marks['linkedin'], array(
		'label'         => __( 'LinkedIn', 'wp-auto-republish' ),
		'key'           => 'linkedin_enable',
		'learn'         => __( 'Connect a LinkedIn app to publish republished posts to your member feed.', 'wp-auto-republish' ),
		'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
		'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
		'tpl_title'     => __( 'Update template', 'wp-auto-republish' ),
		'tpl_hint'      => __( 'Must stay within LinkedIn limits (3000 chars):', 'wp-auto-republish' ),
		'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
		'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'linkedin' ),
		'types_hint'    => __( 'Post types eligible for LinkedIn sharing.', 'wp-auto-republish' ),
		'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
		'utm_title'     => __( 'LinkedIn campaign parameters', 'wp-auto-republish' ),
		'utm_hint'      => __( 'Appended strictly to LinkedIn shared links.', 'wp-auto-republish' ),
	) ),
);

// Meta networks (Threads, Instagram).
$rvp_networks['threads'] = array_merge( $rvp_marks['threads'], array(
	'label'         => __( 'Threads', 'wp-auto-republish' ),
	'key'           => 'threads_enable',
	'learn'         => __( 'Connect a Threads app to post republished articles to your Threads profile.', 'wp-auto-republish' ),
	'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
	'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
	'tpl_title'     => __( 'Thread template', 'wp-auto-republish' ),
	'tpl_hint'      => __( 'Must stay within Threads limits (500 chars; an emoji counts as several):', 'wp-auto-republish' ),
	'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
	'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'threads' ),
	'types_hint'    => __( 'Post types eligible for Threads sharing.', 'wp-auto-republish' ),
	'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
	'utm_title'     => __( 'Threads campaign parameters', 'wp-auto-republish' ),
	'utm_hint'      => __( 'Appended strictly to Threads shared links.', 'wp-auto-republish' ),
) );
$rvp_networks['instagram'] = array_merge( $rvp_marks['instagram'], array(
	'label'         => __( 'Instagram', 'wp-auto-republish' ),
	'key'           => 'instagram_enable',
	'learn'         => __( 'Connect an Instagram professional account to post the featured image of republished articles with a caption.', 'wp-auto-republish' ),
	'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
	'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
	'tpl_title'     => __( 'Caption template', 'wp-auto-republish' ),
	'tpl_hint'      => __( 'Up to 2200 chars and 30 hashtags. Links in captions are not clickable:', 'wp-auto-republish' ),
	'tpl_tags'      => array( '%post_title%', '%post_excerpt%', '%post_url%', '%post_content%', '%hashtags%' ),
	'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'instagram' ),
	'types_hint'    => __( 'Post types eligible for Instagram sharing.', 'wp-auto-republish' ),
	'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
	'utm_title'     => __( 'Instagram campaign parameters', 'wp-auto-republish' ),
	'utm_hint'      => __( 'Appended to the link shown in Instagram captions.', 'wp-auto-republish' ),
) );

// Token-connected networks (credentials pasted in Connect Account, no app).
$rvp_networks['mastodon'] = array_merge( $rvp_marks['mastodon'], array(
	'label'         => __( 'Mastodon', 'wp-auto-republish' ),
	'key'           => 'mastodon_enable',
	'learn'         => __( 'Connect a Mastodon account with an access token from your instance to post republished articles as statuses.', 'wp-auto-republish' ),
	'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
	'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
	'tpl_title'     => __( 'Status template', 'wp-auto-republish' ),
	'tpl_hint'      => __( 'Must stay within your instance limit (usually 500 chars):', 'wp-auto-republish' ),
	'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
	'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'mastodon' ),
	'types_hint'    => __( 'Post types eligible for Mastodon sharing.', 'wp-auto-republish' ),
	'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
	'utm_title'     => __( 'Mastodon campaign parameters', 'wp-auto-republish' ),
	'utm_hint'      => __( 'Appended strictly to Mastodon shared links.', 'wp-auto-republish' ),
) );
$rvp_networks['bluesky'] = array_merge( $rvp_marks['bluesky'], array(
	'label'         => __( 'Bluesky', 'wp-auto-republish' ),
	'key'           => 'bluesky_enable',
	'learn'         => __( 'Connect a Bluesky account with an App Password to post republished articles with a link card.', 'wp-auto-republish' ),
	'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
	'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
	'tpl_title'     => __( 'Post template', 'wp-auto-republish' ),
	'tpl_hint'      => __( 'Must stay within Bluesky limits (300 chars):', 'wp-auto-republish' ),
	'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
	'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'bluesky' ),
	'types_hint'    => __( 'Post types eligible for Bluesky sharing.', 'wp-auto-republish' ),
	'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
	'utm_title'     => __( 'Bluesky campaign parameters', 'wp-auto-republish' ),
	'utm_hint'      => __( 'Appended strictly to Bluesky shared links.', 'wp-auto-republish' ),
) );
$rvp_networks['telegram'] = array_merge( $rvp_marks['telegram'], array(
	'label'         => __( 'Telegram', 'wp-auto-republish' ),
	'key'           => 'telegram_enable',
	'learn'         => __( 'Connect your own Telegram bot to post republished articles to a channel or group.', 'wp-auto-republish' ),
	'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
	'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
	'tpl_title'     => __( 'Message template', 'wp-auto-republish' ),
	'tpl_hint'      => __( 'Up to 4096 chars, or 1024 when sent as a photo caption:', 'wp-auto-republish' ),
	'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
	'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'telegram' ),
	'types_hint'    => __( 'Post types eligible for Telegram sharing.', 'wp-auto-republish' ),
	'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
	'utm_title'     => __( 'Telegram campaign parameters', 'wp-auto-republish' ),
	'utm_hint'      => __( 'Appended strictly to Telegram shared links.', 'wp-auto-republish' ),
) );
$rvp_networks['discord'] = array_merge( $rvp_marks['discord'], array(
	'label'         => __( 'Discord', 'wp-auto-republish' ),
	'key'           => 'discord_enable',
	'learn'         => __( 'Connect a Discord channel webhook to post republished articles with a rich embed.', 'wp-auto-republish' ),
	'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
	'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
	'tpl_title'     => __( 'Message template', 'wp-auto-republish' ),
	'tpl_hint'      => __( 'Must stay within Discord limits (2000 chars):', 'wp-auto-republish' ),
	'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
	'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'discord' ),
	'types_hint'    => __( 'Post types eligible for Discord sharing.', 'wp-auto-republish' ),
	'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
	'utm_title'     => __( 'Discord campaign parameters', 'wp-auto-republish' ),
	'utm_hint'      => __( 'Appended strictly to Discord shared links.', 'wp-auto-republish' ),
) );
$rvp_networks['google_business'] = array_merge( $rvp_marks['google_business'], array(
	'label'         => __( 'Google Business Profile', 'wp-auto-republish' ),
	'key'           => 'google_business_enable',
	// Short name for the network grid; the full name is its tooltip.
	'tab_label'     => __( 'Google Business', 'wp-auto-republish' ),
	'learn'         => __( 'Connect a Google Business Profile to post republished articles as updates with a Learn more button.', 'wp-auto-republish' ),
	'content_label' => __( 'Full Post Content', 'wp-auto-republish' ),
	'content_hint'  => __( 'Which post field replaces the %post_content% tag.', 'wp-auto-republish' ),
	'tpl_title'     => __( 'Update template', 'wp-auto-republish' ),
	'tpl_hint'      => __( 'Up to 1500 chars. The Learn more button already links to the post:', 'wp-auto-republish' ),
	'tpl_tags'      => array( '%post_title%', '%post_url%', '%post_content%', '%hashtags%' ),
	'tpl_default'   => \RevivePress\Helpers\Defaults::share_template( 'google_business' ),
	'types_hint'    => __( 'Post types eligible for Business Profile updates.', 'wp-auto-republish' ),
	'tax_hint'      => __( 'Terms from these taxonomies are transformed into hashtags (%hashtags%).', 'wp-auto-republish' ),
	'utm_title'     => __( 'Business Profile campaign parameters', 'wp-auto-republish' ),
	'utm_hint'      => __( 'Appended strictly to the Learn more link.', 'wp-auto-republish' ),
) );

// WooCommerce product tags: offered only while WooCommerce is active.
$rvp_woo_active = class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
if ( $rvp_woo_active ) {
	foreach ( $rvp_networks as $rvp_type => $rvp_net ) {
		$rvp_networks[ $rvp_type ]['tpl_tags'] = array_merge( $rvp_net['tpl_tags'], array( '%product_price%', '%product_sale%', '%product_rating%', '%product_stock%' ) );
	}
}

// Premium social extras (AI captions, image cards, re-share queue).
$rvp_caption_modes = array(
	'template'    => __( 'Template', 'wp-auto-republish' ),
	'ai'          => __( 'AI caption (skip the share if it fails)', 'wp-auto-republish' ),
	'ai_fallback' => __( 'AI caption, template as fallback', 'wp-auto-republish' ),
);
$rvp_caption_tones = array(
	'neutral'      => __( 'Neutral', 'wp-auto-republish' ),
	'friendly'     => __( 'Friendly', 'wp-auto-republish' ),
	'professional' => __( 'Professional', 'wp-auto-republish' ),
	'witty'        => __( 'Witty', 'wp-auto-republish' ),
);
// Hint of each network's Image setting (Helpers\ShareImage).
$rvp_image_cards = __( 'Cards use the style in “Image cards” below.', 'wp-auto-republish' );
$rvp_image_hints = array(
	'default'         => __( 'Image shared with the post.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'facebook'        => __( 'Picture of the link preview, which Facebook reads from the og:image tag.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'twitter'         => __( 'Attached to the post as a picture.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'pinterest'       => __( 'Pins need an image: posts without one are skipped.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'tumblr'          => __( 'Thumbnail of the link post.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'linkedin'        => __( 'Picture of an image post, or the thumbnail of the link preview.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'threads'         => __( 'Picture of a “Text with Image” post.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'instagram'       => __( 'Instagram posts need an image: a JPEG between portrait 4:5 and landscape 1.91:1, on a publicly reachable site so Instagram can download it. Posts without one are skipped and the reason is logged.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'mastodon'        => __( 'Attached to the status. With no image, your instance shows its own link preview card.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'bluesky'         => __( 'Thumbnail of the link card (up to 1 MB).', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'telegram'        => __( 'Sent as a photo with the text as its caption (up to 1024 characters). With no image, a text message with a link preview is sent.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'discord'         => __( 'Picture in the embed.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
	'google_business' => __( 'Added to the update when it is a JPEG or PNG on a publicly reachable site; otherwise the update is posted without an image and the log says why.', 'wp-auto-republish' ) . ' ' . $rvp_image_cards,
);
$rvp_card_classes = class_exists( '\RevivePress\Core\Premium\Social\Cards' );
$rvp_card_fonts   = $rvp_card_classes ? \RevivePress\Core\Premium\Social\Cards::fonts() : array();
$rvp_card_engine  = $rvp_card_classes ? \RevivePress\Core\Premium\Social\Cards::engine() : '';
$rvp_queue_terms  = array();
foreach ( array( 'category', 'product_cat' ) as $rvp_tax_name ) {
	if ( ! taxonomy_exists( $rvp_tax_name ) ) {
		continue;
	}
	$rvp_tax_obj   = get_taxonomy( $rvp_tax_name );
	$rvp_tax_terms = get_terms( array(
		'taxonomy'   => $rvp_tax_name,
		'hide_empty' => false,
		'number'     => 500,
	) );
	if ( is_wp_error( $rvp_tax_terms ) ) {
		continue;
	}
	foreach ( $rvp_tax_terms as $rvp_term ) {
		$rvp_queue_terms[ (int) $rvp_term->term_id ] = ( 'product_cat' === $rvp_tax_name && $rvp_tax_obj ? $rvp_tax_obj->labels->singular_name . ': ' : '' ) . $rvp_term->name;
	}
}
$rvp_queue_hours = array( '' => __( 'Any time', 'wp-auto-republish' ) );
for ( $rvp_hour = 0; $rvp_hour < 24; $rvp_hour++ ) {
	$rvp_queue_hours[ (string) $rvp_hour ] = sprintf( '%02d:00', $rvp_hour );
}
// Raw setting reader: get_data() turns a stored '0' into its default.
$rvp_raw_settings = get_option( 'wpar_plugin_settings', array() );
$rvp_raw_settings = is_array( $rvp_raw_settings ) ? $rvp_raw_settings : array();
$rvp_raw          = function ( $key, $default = '' ) use ( $rvp_raw_settings ) {
	return isset( $rvp_raw_settings[ $key ] ) && '' !== $rvp_raw_settings[ $key ] && is_scalar( $rvp_raw_settings[ $key ] ) ? (string) $rvp_raw_settings[ $key ] : (string) $default;
};
$rvp_queue_summary = ( $premium && class_exists( '\RevivePress\Core\Premium\Social\Rest' ) ) ? \RevivePress\Core\Premium\Social\Rest::queue_summary() : null;

// "Post as" choices shared by Facebook and LinkedIn; only the third label
// differs (LinkedIn attaches the featured image, Facebook a link card).
$rvp_post_as = array(
	'link'   => __( 'Post as Link Preview', 'wp-auto-republish' ),
	'status' => __( 'Post as Status Message', 'wp-auto-republish' ),
);

// Maintenance action definitions.
$maintenance_tools = array(
	array(
		'heading' => __( 'Re-create Database Tables', 'wp-auto-republish' ),
		'hint'    => __( 'Verifies table schemas and restores any missing plugin database tables.', 'wp-auto-republish' ),
		'action'  => 'recreate_tables',
		'button'  => __( 'Re-Create Tables', 'wp-auto-republish' ),
		'type'    => 'brand',
		'level'   => 'safe',
		'icon'    => 'dashicons-database-add',
	),
	array(
		'heading' => __( 'Re-generate Republish Schedules', 'wp-auto-republish' ),
		'hint'    => __( 'Recomputes and schedules next republish events for all active rules & single posts.', 'wp-auto-republish' ),
		'notice'  => __( 'This will remove and rebuild all scheduled republish events. Running jobs will be rescheduled according to their current configuration. Continue?', 'wp-auto-republish' ),
		'action'  => 'regenerate_schedule',
		'button'  => __( 'Re-Generate Schedules', 'wp-auto-republish' ),
		'type'    => 'brand',
		'level'   => 'notice',
		'show'    => $premium,
		'icon'    => 'dashicons-update',
	),
	array(
		'heading' => __( 'De-schedule Republished Posts', 'wp-auto-republish' ),
		'hint'    => __( 'Reverts published dates back to their original first-published timestamps across all posts.', 'wp-auto-republish' ),
		'notice'  => __( 'This will change post publish dates back to their original historical published dates across all posts. Continue?', 'wp-auto-republish' ),
		'action'  => 'deschedule_posts',
		'button'  => __( 'De-Schedule Posts', 'wp-auto-republish' ),
		'type'    => 'danger',
		'level'   => 'warning',
		'icon'    => 'dashicons-undo',
	),
	array(
		'heading' => __( 'Clear Post Metas & Scheduled Events', 'wp-auto-republish' ),
		'hint'    => __( 'Purges all republish metadata from posts and cancels any active queue cron events.', 'wp-auto-republish' ),
		'notice'  => __( 'This deletes all post meta and scheduled events created by RevivePress. Scheduled republishes will stop. Continue?', 'wp-auto-republish' ),
		'action'  => 'remove_meta',
		'button'  => __( 'Clear Post Metas & Events', 'wp-auto-republish' ),
		'type'    => 'danger',
		'level'   => 'danger',
		'icon'    => 'dashicons-trash',
	),
	array(
		'heading' => __( 'Reset All Plugin Settings', 'wp-auto-republish' ),
		'hint'    => __( 'Restores every setting to its default. Rules, logs, connected social accounts and the Search Console connection are kept.', 'wp-auto-republish' ),
		'notice'  => __( 'Warning: This will reset all RevivePress settings to their defaults, including Settings, AI and Results settings. Rules, logs, connected social accounts and the Search Console connection are kept. Continue?', 'wp-auto-republish' ),
		'action'  => 'remove_data',
		'button'  => __( 'Reset to Factory Defaults', 'wp-auto-republish' ),
		'reload'  => true,
		'type'    => 'danger',
		'level'   => 'danger',
		'icon'    => 'dashicons-warning',
	),
);

// Feature list of the Freemius upgrade popup.
// The upgrade dialog (opened by the page-head Upgrade button, admin.js).
// Keep every line true to the code and to the docs' Free vs Premium page.
$rvp_pro_features = array(
	array(
		'icon'  => 'dashicons-update',
		'title' => __( 'Unlimited rules', 'wp-auto-republish' ),
		'text'  => __( 'Republish several posts per run, add daily limits and one-time or custom-date schedules, and filter by author, featured image or sticky status.', 'wp-auto-republish' ),
	),
	array(
		'icon'  => 'dashicons-edit-page',
		'title' => __( 'Single posts', 'wp-auto-republish' ),
		'text'  => __( 'Schedule any post from the editor, or Republish, Clone and Rewrite & Republish it in one click.', 'wp-auto-republish' ),
	),
	array(
		'icon'  => 'dashicons-share',
		'title' => __( 'Social sharing', 'wp-auto-republish' ),
		'text'  => __( 'Share republished posts to 12 networks, including Facebook, X, LinkedIn, Instagram, Threads and Bluesky, with AI captions and image cards.', 'wp-auto-republish' ),
	),
	array(
		'icon'  => 'dashicons-lightbulb',
		'title' => __( 'AI refresh', 'wp-auto-republish' ),
		'text'  => __( 'Freshen titles, excerpts and meta descriptions as posts republish, let AI pick evergreen posts, and ask the AI Assistant.', 'wp-auto-republish' ),
	),
	array(
		'icon'  => 'dashicons-chart-line',
		'title' => __( 'Results & SEO', 'wp-auto-republish' ),
		'text'  => __( 'Compare views before and after each republish, bring in Search Console data and notify search engines with IndexNow.', 'wp-auto-republish' ),
	),
	array(
		'icon'  => 'dashicons-calendar-alt',
		'title' => __( 'Calendar & tools', 'wp-auto-republish' ),
		'text'  => __( 'Content Calendar, Event Logs, email notifications, per-language AI refresh for WPML and Polylang, WooCommerce filters and LinkBoost.', 'wp-auto-republish' ),
	),
);

// Premium-only cards get a locked modifier on the free build.
$rvp_locked = $premium ? '' : ' rvp-card--locked';
?>

<div class="wrap rvp-wrap rvp-settings<?php echo $premium ? ' rvp-is-premium' : ''; ?>">

	<!-- ================= PAGE HEAD ================= -->
	<header class="rvp-page-head">
		<div class="rvp-page-head__id">
			<span class="rvp-page-head__icon" aria-hidden="true">
				<img src="<?php echo esc_attr( RulesPage::MENU_ICON ); ?>" alt="" />
			</span>
			<div class="rvp-page-head__titles">
				<div class="rvp-page-head__row">
					<h1 class="rvp-page-head__title"><?php esc_html_e( 'RevivePress Settings', 'wp-auto-republish' ); ?></h1>
					<?php if ( $premium ) : ?>
						<span class="rvp-pill rvp-pill--pro"><span class="dashicons dashicons-yes-alt"></span><?php esc_html_e( 'Premium', 'wp-auto-republish' ); ?></span>
					<?php else : ?>
						<span class="rvp-pill rvp-pill--free"><?php esc_html_e( 'Free', 'wp-auto-republish' ); ?></span>
					<?php endif; ?>
				</div>
				<p class="rvp-page-head__sub">
					<?php esc_html_e( 'Configure frontend display, editor metaboxes, instant actions, social networks, emails & reports, and maintenance tools.', 'wp-auto-republish' ); ?>
				</p>
			</div>
		</div>

		<div class="rvp-page-head__actions">
			<?php \RevivePress\Helpers\Docs::button( 'settings/overview/', 'settings' ); ?>
			<?php if ( ! $premium ) : ?>
				<a href="<?php echo esc_url( $upgrade_url ); ?>" target="_blank" rel="noopener" class="button button-primary rvp-btn rvp-btn--primary rvp-btn--upgrade rvp-upgrade">
					<span class="dashicons dashicons-star-filled"></span>
					<?php esc_html_e( 'Upgrade to Premium', 'wp-auto-republish' ); ?>
				</a>
			<?php endif; ?>
		</div>
	</header>

	<?php // WordPress relocates every admin notice to just after the first
	// .wrap h1/h2 unless this marker exists — without it Freemius' notices
	// are injected inside the page-head title row. ?>
	<hr class="wp-header-end" />

	<!-- ================= PRIMARY SETTINGS FORM ================= -->
	<form id="rvp-settings-form" method="post" action="options.php" novalidate>
		<?php settings_fields( Dashboard::OPTION_GROUP ); ?>

		<div class="grid grid-cols-[260px_minmax(0,1fr)] gap-5 items-start max-[980px]:grid-cols-1">

			<!-- ================= LEFT NAVIGATION SIDEBAR ================= -->
			<aside class="sticky top-[46px] flex flex-col gap-4">
				<nav class="rvp-nav" role="tablist" aria-label="<?php esc_attr_e( 'Settings categories', 'wp-auto-republish' ); ?>">
					<?php
					$rvp_first_tab = true;
					foreach ( $rvp_nav_items as $rvp_tab => $rvp_item ) :
						?>
						<button type="button" class="rvp-nav__item<?php echo $rvp_first_tab ? ' is-active' : ''; ?>" role="tab" id="rvp-tab-<?php echo esc_attr( $rvp_tab ); ?>" aria-controls="tab-<?php echo esc_attr( $rvp_tab ); ?>" aria-selected="<?php echo $rvp_first_tab ? 'true' : 'false'; ?>" data-rvp-tab="<?php echo esc_attr( $rvp_tab ); ?>">
							<span class="rvp-nav__icon<?php echo esc_attr( $rvp_item['tone'] ); ?>" aria-hidden="true">
								<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $rvp_item['icon']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG path markup. ?></svg>
							</span>
							<span class="rvp-nav__text">
								<strong><?php echo esc_html( $rvp_item['label'] ); ?></strong>
								<span><?php echo esc_html( $rvp_item['hint'] ); ?></span>
							</span>
							<?php if ( $rvp_item['lock'] && ! $premium ) : ?>
								<span class="rvp-nav__lock" title="<?php esc_attr_e( 'Premium feature', 'wp-auto-republish' ); ?>"><span class="dashicons dashicons-lock"></span></span>
							<?php endif; ?>
						</button>
						<?php
						$rvp_first_tab = false;
					endforeach;
					?>
				</nav>

				<!-- Aside Quick Helper Card -->
				<div class="flex flex-col gap-2.5 rounded-[10px] border border-ink-100 bg-canvas p-4">
					<div class="flex items-center gap-2 text-[13px] font-semibold text-ink-900">
						<span class="dashicons dashicons-calendar-alt h-[18px] w-[18px] text-[18px] leading-[18px] text-brand-700"></span>
						<strong><?php esc_html_e( 'Republish Rules', 'wp-auto-republish' ); ?></strong>
					</div>
					<p class="m-0! text-xs! leading-[1.45]! text-ink-500!"><?php esc_html_e( 'Individual schedules, post filters and recurrence intervals are managed on the Rules page.', 'wp-auto-republish' ); ?></p>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=revivepress' ) ); ?>" class="button rvp-btn w-full!">
						<span class="dashicons dashicons-arrow-right-alt2"></span>
						<?php esc_html_e( 'Manage Rules', 'wp-auto-republish' ); ?>
					</a>
				</div>
			</aside>

			<!-- ================= RIGHT CONTENT AREA / PANELS ================= -->
			<main class="min-w-0 flex flex-col gap-4">

				<!-- ######################################################## -->
				<!-- TAB 1: DISPLAY & ORDERING                               -->
				<!-- ######################################################## -->
				<div class="rvp-tab-panel hidden flex-col gap-4 [&.is-active]:flex! is-active" id="tab-display" role="tabpanel" aria-labelledby="rvp-tab-display" tabindex="0">

					<!-- Card: Original Date Banner -->
					<section class="rvp-card" id="rvp-sec-display">
						<?php $rvp_card_head( '', $rvp_icon_doc, __( 'Frontend publish date banner', 'wp-auto-republish' ), __( 'Inform readers of the original publication date to remain transparent and avoid editorial confusion.', 'wp-auto-republish' ) ); ?>

						<div class="rvp-card__body">
							<div class="rvp-field">
								<label class="rvp-field__label">
									<strong><?php esc_html_e( 'Banner display placement', 'wp-auto-republish' ); ?></strong>
									<span><?php esc_html_e( 'Choose where the “Originally posted on…” note appears within the article.', 'wp-auto-republish' ); ?></span>
								</label>

								<div class="grid grid-cols-[repeat(auto-fit,minmax(150px,1fr))] gap-2.5" data-name="wpar_plugin_settings[wpar_republish_position]">
									<?php foreach ( $rvp_positions as $rvp_pos => $rvp_choice ) : ?>
										<label class="rvp-choice-card<?php echo $rvp_pos === $post_status ? ' is-active' : ''; ?>">
											<input type="radio" name="wpar_plugin_settings[wpar_republish_position]" value="<?php echo esc_attr( $rvp_pos ); ?>" <?php checked( $rvp_pos, $post_status ); ?> />
											<span class="rvp-choice-preview" aria-hidden="true">
												<?php for ( $rvp_line = 0; $rvp_line < 3; $rvp_line++ ) : ?>
													<i<?php echo $rvp_line === $rvp_choice['marker'] ? ' class="is-marker"' : ''; ?>></i>
												<?php endfor; ?>
											</span>
											<strong><?php echo esc_html( $rvp_choice['title'] ); ?></strong>
											<small><?php echo esc_html( $rvp_choice['desc'] ); ?></small>
										</label>
									<?php endforeach; ?>
								</div>
							</div>

							<!-- Sub-options visible only when banner is active -->
							<div class="rvp-subfields" data-rvp-when='[{"n":"wpar_plugin_settings[wpar_republish_position]","is":"before_content|after_content"}]'>

								<?php $rvp_field_open( __( 'Banner prefix text', 'wp-auto-republish' ), __( 'Custom wording prepended to the formatted date.', 'wp-auto-republish' ), array( 'for' => 'rvp_wpar_republish_position_text' ) ); ?>
									<input type="text" id="rvp_wpar_republish_position_text" name="wpar_plugin_settings[wpar_republish_position_text]" class="rvp-input" value="<?php echo esc_attr( $mgr->get_text( 'wpar_republish_position_text' ) ); ?>" placeholder="Originally posted on " />
								<?php $rvp_field_close(); ?>

								<?php $rvp_multi_field( __( 'Target post types', 'wp-auto-republish' ), __( 'Display the date banner only on selected content types.', 'wp-auto-republish' ), 'wpar_post_types_display', $post_types, array( 'post' ), $rvp_select_post_types, 'rvp-premium-row' ); ?>

								<?php // Hint carries a docs link, so this row is not built by $rvp_field_open(). ?>
								<div class="rvp-field rvp-premium-row">
									<label class="rvp-field__label" for="rvp_date_time_format_display">
										<strong><?php esc_html_e( 'Banner date & time format', 'wp-auto-republish' ); ?></strong>
										<span>
											<?php esc_html_e( 'PHP date formatting string.', 'wp-auto-republish' ); ?>
											<a href="https://wordpress.org/support/article/formatting-date-and-time/" target="_blank" rel="noopener"><?php esc_html_e( 'Formatting Documentation ↗', 'wp-auto-republish' ); ?></a>
										</span>
									</label>
									<div class="rvp-field__ctrl rvp-field__ctrl--stack gap-2!">
										<input type="text" id="rvp_date_time_format_display" name="wpar_plugin_settings[date_time_format_display]" class="rvp-input" value="<?php echo esc_attr( $date_format ); ?>" />
										<div class="inline-flex self-start items-center gap-2 px-2.5 py-[5px] rounded-md bg-ink-25 border border-ink-200 text-xs">
											<span class="text-ink-500 font-medium"><?php esc_html_e( 'Preview:', 'wp-auto-republish' ); ?></span>
											<code id="rvp-date-preview" class="bg-white border border-ink-150 rounded px-[5px] py-0.5 text-[11px] text-ink-900 font-semibold"><?php echo esc_html( date_i18n( $date_format ) ); ?></code>
										</div>
									</div>
								</div>

							</div><!-- /.rvp-subfields -->
						</div>
					</section>

					<!-- Card: Frontend Sorting Order -->
					<section class="rvp-card rvp-premium-row">
						<?php $rvp_card_head( 'indigo', '<line x1="12" y1="5" x2="12" y2="19"></line><polyline points="19 12 12 19 5 12"></polyline>', __( 'Frontend archive sorting order', 'wp-auto-republish' ), __( 'Choose whether category and blog archive loops rank posts by their renewed date or preserve their historical chronology.', 'wp-auto-republish' ), true ); ?>
						<div class="rvp-card__body">
							<?php
							$rvp_select_field(
								__( 'Archive sorting behavior', 'wp-auto-republish' ),
								__( 'Affects front-page loops, archive listings, and author pages.', 'wp-auto-republish' ),
								'post_sorting_order',
								array(
									'default' => __( 'Default WordPress Behavior (Latest Republished Date)', 'wp-auto-republish' ),
									'asc'     => __( 'Original Publish Date — Oldest First (Ascending)', 'wp-auto-republish' ),
									'desc'    => __( 'Original Publish Date — Newest First (Descending)', 'wp-auto-republish' ),
								),
								'default',
								array( 'id' => true )
							);
							?>
						</div>
					</section>

				</div><!-- /#tab-display -->

				<!-- ######################################################## -->
				<!-- TAB 2: EDITOR & QUICK ACTIONS                          -->
				<!-- ######################################################## -->
				<div class="rvp-tab-panel hidden flex-col gap-4 [&.is-active]:flex!" id="tab-editor" role="tabpanel" aria-labelledby="rvp-tab-editor" tabindex="0">

					<!-- Card: Post Editor Controls -->
					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>" id="rvp-sec-editor">
						<?php $rvp_card_head( 'indigo', '<path d="M12 20h9"></path><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"></path>', __( 'Post editor metabox', 'wp-auto-republish' ), __( 'Adds a “RevivePress” box below the content on the post edit screen, where authors schedule one-off republish dates and custom intervals for that post.', 'wp-auto-republish' ), true ); ?>

						<div class="rvp-card__body">
							<?php $rvp_toggle_row( 'enable_single_metabox', __( 'Enable single post republish metabox', 'wp-auto-republish' ), __( 'Shows the “RevivePress” box below the post content in the Block and Classic editors.', 'wp-auto-republish' ) ); ?>

							<div class="rvp-subfields" data-rvp-when='[{"n":"wpar_plugin_settings[enable_single_metabox]","is":"1"}]'>
								<?php
								$rvp_multi_field( __( 'Allowed post types', 'wp-auto-republish' ), __( 'Select which post types should display the scheduling metabox.', 'wp-auto-republish' ), 'post_types_list_single', $post_types, array( 'post' ), $rvp_select_post_types );
								$rvp_roles_field(
									__( 'Allowed user roles', 'wp-auto-republish' ),
									__( 'Only users with these roles see the RevivePress box. Leave empty for everyone who can publish posts.', 'wp-auto-republish' ),
									'wpar_single_roles',
									$roles,
									__( 'No roles chosen: everyone who can publish posts sees the RevivePress box.', 'wp-auto-republish' ),
									sprintf(
										/* translators: %s: link to AI Tools → In the Editor. */
										esc_html__( 'The RevivePress AI box has its own post types and roles in %s.', 'wp-auto-republish' ),
										'<a href="' . esc_url( \RevivePress\AI\Admin\Page::url( 'writer' ) ) . '">' . esc_html__( 'AI Tools → In the Editor', 'wp-auto-republish' ) . '</a>'
									)
								);
								?>
							</div>
						</div>
					</section>

					<!-- Card: Quick Actions -->
					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>" id="rvp-sec-actions">
						<?php $rvp_card_head( 'green', '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon>', __( 'One-click quick actions', 'wp-auto-republish' ), __( 'Trigger instant republish, cloning, rewrite & republish, or social sharing from post list rows or the post edit screen.', 'wp-auto-republish' ), true ); ?>

						<div class="rvp-card__body">
							<?php $rvp_toggle_row( 'wpar_enable_instant_republishing', __( 'Enable one-click instant action links', 'wp-auto-republish' ), __( 'Adds action links to the rows of the posts list and, if chosen under Action link locations, a “RevivePress Actions” box in the post edit screen\'s sidebar.', 'wp-auto-republish' ) ); ?>

							<div class="rvp-subfields" data-rvp-when='[{"n":"wpar_plugin_settings[wpar_enable_instant_republishing]","is":"1"}]'>
								<?php
								$rvp_multi_field(
									__( 'Available action types', 'wp-auto-republish' ),
									__( 'Select which quick actions you want to provide.', 'wp-auto-republish' ),
									'allowed_actions',
									array(
										'republish' => __( 'Republish (Instant)', 'wp-auto-republish' ),
										'clone'     => __( 'Duplicate (Instant)', 'wp-auto-republish' ),
										'rewrite'   => __( 'Rewrite & Republish', 'wp-auto-republish' ),
										'share'     => __( 'Social Share', 'wp-auto-republish' ),
									),
									array( 'republish', 'clone' ),
									__( 'Select action buttons…', 'wp-auto-republish' )
								);
								$rvp_multi_field(
									__( 'Action link locations', 'wp-auto-republish' ),
									__( 'Locations in the WordPress admin where action links will render.', 'wp-auto-republish' ),
									'show_links_in',
									array(
										'post_list'   => __( 'Post List Table (Row Actions)', 'wp-auto-republish' ),
										'edit_screen' => __( 'Post Edit Screen', 'wp-auto-republish' ),
									),
									array( 'post_list' ),
									__( 'Select locations…', 'wp-auto-republish' )
								);
								$rvp_multi_field( __( 'Target post types', 'wp-auto-republish' ), __( 'Show quick action links on these post types.', 'wp-auto-republish' ), 'post_types_list_instant', $post_types, array( 'post' ), $rvp_select_post_types );
								$rvp_roles_field( __( 'Allowed user roles', 'wp-auto-republish' ), __( 'Only users with these roles get the quick actions. Leave empty for everyone who can publish posts.', 'wp-auto-republish' ), 'instant_roles', $roles, __( 'No roles chosen: everyone who can publish posts can use the quick actions.', 'wp-auto-republish' ) );
								?>
							</div>
						</div>
					</section>

				</div><!-- /#tab-editor -->

				<!-- ######################################################## -->
				<!-- TAB 3: EMAILS & REPORTS (2.1.1: republish alerts, weekly  -->
				<!-- report, monthly client report and newsletter digest)     -->
				<!-- ######################################################## -->
				<div class="rvp-tab-panel hidden flex-col gap-4 [&.is-active]:flex!" id="tab-emails" role="tabpanel" aria-labelledby="rvp-tab-emails" tabindex="0">

					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>" id="rvp-sec-email">
						<?php $rvp_card_head( 'amber', $rvp_nav_items['emails']['icon'], __( 'Republish alerts', 'wp-auto-republish' ), __( 'Email authors and administrators each time a post is republished by a rule or an instant action.', 'wp-auto-republish' ), true ); ?>

						<div class="rvp-card__body">
							<?php $rvp_toggle_row( 'enable_email_notify', __( 'Enable email notifications', 'wp-auto-republish' ), __( 'Sends an automated notification message after each successful republish cycle.', 'wp-auto-republish' ) ); ?>

							<div class="rvp-subfields" data-rvp-when='[{"n":"wpar_plugin_settings[enable_email_notify]","is":"1"}]'>

								<?php $rvp_toggle_row( 'enable_post_author_email', __( 'Notify the post author', 'wp-auto-republish' ), __( 'Automatically include the original author’s user email in the alert recipients list.', 'wp-auto-republish' ), 'rvp-row-toggle--bare' ); ?>

								<?php
								$rvp_field_open( __( 'Recipient email addresses', 'wp-auto-republish' ), __( 'Type an email address and press Enter to add multiple recipients.', 'wp-auto-republish' ), array( 'for' => 'rvp_email_recipients' ) );
								// Older versions stored a comma-separated string.
								$recipients = $mgr->get_data( 'email_recipients' );
								$recipients = is_array( $recipients ) ? $recipients : explode( ',', (string) $recipients );
								?>
									<select name="wpar_plugin_settings[email_recipients][]" id="rvp_email_recipients" class="rvp-input" multiple="multiple" data-placeholder="<?php echo esc_attr( get_bloginfo( 'admin_email' ) ); ?>">
										<?php foreach ( $recipients as $recipient ) : ?>
											<option value="<?php echo esc_attr( $recipient ); ?>" selected="selected"><?php echo esc_html( $recipient ); ?></option>
										<?php endforeach; ?>
									</select>
								<?php $rvp_field_close(); ?>

								<?php $rvp_multi_field( __( 'Filter by post types', 'wp-auto-republish' ), __( 'Only dispatch emails for republishes occurring on these content types.', 'wp-auto-republish' ), 'email_post_types', $post_types, array( 'post' ), $rvp_select_post_types ); ?>

								<!-- Email Subject with clickable tag chips -->
								<?php
								$rvp_field_open( __( 'Email subject line', 'wp-auto-republish' ), __( 'Click any variable tag below to insert it at cursor position:', 'wp-auto-republish' ), array( 'class' => 'rvp-field--top', 'for' => 'rvp_email_subject', 'ctrl' => 'rvp-field__ctrl--stack gap-1.5!' ) );
								$rvp_tags_bar( '#rvp_email_subject', array( '%site_name%', '%post_title%', '%post_type%', '%author_name%', '%republish_time%' ) );
								?>
									<input type="text" id="rvp_email_subject" name="wpar_plugin_settings[email_subject]" class="rvp-input" value="<?php echo esc_attr( $mgr->get_data( 'email_subject' ) ); ?>" />
								<?php $rvp_field_close(); ?>

								<!-- Email Body -->
								<?php
								$rvp_field_open( __( 'Email message template', 'wp-auto-republish' ), __( 'HTML supported. Click any variable chip above to add dynamic post metadata.', 'wp-auto-republish' ), array( 'class' => 'rvp-field--top', 'for' => 'rvp_email_message', 'ctrl' => 'rvp-field__ctrl--stack gap-1.5!' ) );
								// The editor id has no "#": settings-page.js resolves it via tinymce/quicktags.
								$rvp_tags_bar( 'rvp_email_message', array( '%post_title%', '%post_link%', '%author_name%', '%post_time%', '%republish_time%', '%site_url%' ) );
								wp_editor(
									html_entity_decode( $mgr->get_data( 'email_message' ), ENT_COMPAT, 'UTF-8' ),
									'rvp_email_message',
									array(
										'textarea_name' => 'wpar_plugin_settings[email_message]',
										'textarea_rows' => 8,
										'teeny'         => true,
										'tinymce'       => false,
										'media_buttons' => false,
									)
								);
								$rvp_field_close();
								?>

							</div>
						</div>
					</section>

					<?php
					// Weekly and monthly client report: their own options
					// (rvp_insights, rvp_client_report), saved with this form by
					// Core\Premium\Insights\SettingsCards. Locked previews on Free.
					$rvp_reports_ui = $premium && class_exists( \RevivePress\Core\Premium\Insights\SettingsCards::class );
					?>
					<section class="rvp-card<?php echo $rvp_reports_ui ? '' : ' rvp-card--locked'; ?>" id="rvp-insights-report">
						<?php $rvp_card_head( 'blue', '<path d="M3 3v18h18"></path><path d="m19 9-5 5-4-4-3 3"></path>', __( 'Weekly report', 'wp-auto-republish' ), __( 'A short summary of the week by email: posts republished, shares sent, views and your top posts.', 'wp-auto-republish' ), true ); ?>
						<div class="rvp-card__body">
							<?php if ( $rvp_reports_ui ) : ?>
								<?php \RevivePress\Core\Premium\Insights\SettingsCards::render_weekly(); ?>
							<?php else : ?>
								<p class="m-0! text-[13px]! text-ink-500!"><?php esc_html_e( 'See every week what your republishes did for your traffic, without opening WordPress.', 'wp-auto-republish' ); ?></p>
							<?php endif; ?>
						</div>
					</section>

					<section class="rvp-card<?php echo $rvp_reports_ui ? '' : ' rvp-card--locked'; ?>" id="rvp-client-report">
						<?php $rvp_card_head( 'green', $rvp_icon_doc, __( 'Monthly client report', 'wp-auto-republish' ), __( 'A branded monthly summary for your clients: what was revived, the traffic it brought, shares, search clicks, content health and what is coming up.', 'wp-auto-republish' ), true ); ?>
						<div class="rvp-card__body">
							<?php if ( $rvp_reports_ui ) : ?>
								<?php \RevivePress\Core\Premium\Insights\ClientReportPage::render_card(); ?>
							<?php else : ?>
								<p class="m-0! text-[13px]! text-ink-500!"><?php esc_html_e( 'Email your clients a report with your logo and colors on the 1st of each month, or save it as a PDF.', 'wp-auto-republish' ); ?></p>
							<?php endif; ?>
						</div>
					</section>

					<?php // "From the archive" newsletter digest (three cards). ?>
					<?php require __DIR__ . '/settings-newsletter.php'; ?>

				</div><!-- /#tab-emails -->

				<!-- ######################################################## -->
				<!-- TAB 4: SOCIAL SHARING                                   -->
				<!-- ######################################################## -->
				<div class="rvp-tab-panel hidden flex-col gap-4 [&.is-active]:flex!" id="tab-social" role="tabpanel" aria-labelledby="rvp-tab-social" tabindex="0">

					<!-- Global Social Settings -->
					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>" id="rvp-sec-social">
						<?php $rvp_card_head( 'teal', $rvp_nav_items['social']['icon'], __( 'Shared links', 'wp-auto-republish' ), __( 'How links in shared posts are built and tracked, on every network.', 'wp-auto-republish' ), true ); ?>

						<div class="rvp-card__body">
							<?php
							$rvp_select_field(
								__( 'Shared link format', 'wp-auto-republish' ),
								__( 'Which address the %post_url% tag resolves to on every network.', 'wp-auto-republish' ),
								'link_shortner',
								array(
									''          => __( 'Full permalink', 'wp-auto-republish' ),
									'wordpress' => __( 'WordPress shortlink (?p=123)', 'wp-auto-republish' ),
								),
								'',
								array( 'for' => 'rvp_link_shortner', 'id' => true )
							);

							$rvp_toggle_row( 'unique_posting', __( 'Unique share URLs (cache buster)', 'wp-auto-republish' ), __( 'Appends a unique query token to shared links to bypass social platform link duplicate protections.', 'wp-auto-republish' ), 'rvp-row-toggle--bare' );

							// On by default: a hidden '0' makes an unticked box save "off".
							?>
							<input type="hidden" name="wpar_plugin_settings[social_track_clicks]" value="0" />
							<?php
							$rvp_toggle_row( 'social_track_clicks', __( 'Track share clicks', 'wp-auto-republish' ), __( 'Adds utm_source=<network>&utm_medium=social&utm_campaign=revivepress to shared links, unless the URL parameters for that network already set utm_source.', 'wp-auto-republish' ), 'rvp-row-toggle--bare', '0' !== $rvp_raw( 'social_track_clicks', '1' ) );

							if ( class_exists( '\RevivePress\Core\Premium\Insights\ResultsPage' ) ) {
								?>
								<p class="m-0! text-xs! leading-[1.45]! text-ink-500!">
									<?php
									printf(
										/* translators: %s: link to the "Where visitors came from" card of RevivePress → Results. */
										esc_html__( 'The clicks are counted in %s (needs view counting on).', 'wp-auto-republish' ),
										'<a href="' . esc_url( \RevivePress\Core\Premium\Insights\ResultsPage::url() . '#rvp-insights-social' ) . '">' . esc_html__( 'Results → Where visitors came from', 'wp-auto-republish' ) . '</a>'
									);
									?>
								</p>
								<?php
							}

							$rvp_field_open( __( 'Campaign parameters for all networks', 'wp-auto-republish' ), __( 'Automatically appended to all published URLs for Google Analytics & Matomo campaign tracking. %provider% becomes the network name, so Results can still count clicks per network.', 'wp-auto-republish' ), array( 'class' => 'rvp-field--top', 'for' => 'rvp_url_patameters', 'ctrl' => 'rvp-field__ctrl--stack gap-1.5!' ) );
							?>
								<div class="flex gap-1.5">
									<button type="button" class="rvp-btn rvp-btn--sm rvp-preset-btn h-[26px] cursor-pointer rounded border border-ink-150 bg-ink-50 px-2 text-[11px] text-ink-600 hover:border-brand-700 hover:text-brand-700" data-insert="utm_source=%provider%&utm_medium=social&utm_campaign=revivepress">+ <?php esc_html_e( 'Standard UTM preset', 'wp-auto-republish' ); ?></button>
								</div>
								<textarea name="wpar_plugin_settings[url_patameters]" id="rvp_url_patameters" rows="2" class="rvp-input" placeholder="utm_source=%provider%&utm_medium=social&utm_campaign=revivepress"><?php echo esc_textarea( $mgr->get_data( 'url_patameters' ) ); ?></textarea>
							<?php $rvp_field_close(); ?>
						</div>
					</section>

					<!-- Network Tabs & Panels -->
					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>">
						<?php $rvp_card_head( 'indigo', '<path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7.5" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="23" y1="11" x2="17" y2="11"></line>', __( 'Network integrations & feeds', 'wp-auto-republish' ), __( 'Configure broadcast settings and connected profiles per platform.', 'wp-auto-republish' ) ); ?>

						<div class="rvp-card__body">
							<!-- Brand Network Switcher -->
							<div class="rvp-net-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Social networks', 'wp-auto-republish' ); ?>">
								<?php foreach ( $rvp_networks as $rvp_type => $rvp_net ) : ?>
									<?php
									$rvp_net_on    = 1 == $mgr->get_data( $rvp_net['key'] ); // Loose: stored as '1'.
									$rvp_net_state = $rvp_net_on ? __( 'Enabled', 'wp-auto-republish' ) : __( 'Disabled', 'wp-auto-republish' );
									?>
									<button type="button" role="tab" id="rvp-net-tab-<?php echo esc_attr( $rvp_type ); ?>" aria-controls="rvp-net-panel-<?php echo esc_attr( $rvp_type ); ?>" aria-selected="<?php echo 'facebook' === $rvp_type ? 'true' : 'false'; ?>" class="rvp-net-tab<?php echo 'facebook' === $rvp_type ? ' is-active' : ''; ?>" data-rvp-network-tab="<?php echo esc_attr( $rvp_type ); ?>">
										<span class="rvp-net-tab__icon" style="background-color: <?php echo esc_attr( $rvp_net['bg'] ); ?>; color: <?php echo esc_attr( $rvp_net['color'] ); ?>;">
											<svg width="13" height="13" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path d="<?php echo esc_attr( $rvp_net['icon'] ); ?>" /></svg>
										</span>
										<span class="rvp-net-tab__label"<?php echo isset( $rvp_net['tab_label'] ) ? ' title="' . esc_attr( $rvp_net['label'] ) . '"' : ''; ?>><?php echo esc_html( isset( $rvp_net['tab_label'] ) ? $rvp_net['tab_label'] : $rvp_net['label'] ); ?></span>
										<span class="rvp-net-state<?php echo $rvp_net_on ? ' is-on' : ' is-off'; ?>" data-rvp-network-state data-rvp-key="wpar_plugin_settings[<?php echo esc_attr( $rvp_net['key'] ); ?>]" role="img" aria-label="<?php echo esc_attr( $rvp_net_state ); ?>" title="<?php echo esc_attr( $rvp_net_state ); ?>"></span>
									</button>
								<?php endforeach; ?>
							</div>

							<!-- Network Panels -->
							<?php foreach ( $rvp_networks as $rvp_type => $rvp_net ) : ?>
								<div role="tabpanel" id="rvp-net-panel-<?php echo esc_attr( $rvp_type ); ?>" aria-labelledby="rvp-net-tab-<?php echo esc_attr( $rvp_type ); ?>" tabindex="0" class="rvp-net-panel<?php echo 'facebook' === $rvp_type ? ' is-active' : ''; ?>" data-rvp-network-panel="<?php echo esc_attr( $rvp_type ); ?>">

									<div class="rvp-net-hint">
										<p><?php echo esc_html( $rvp_net['learn'] ); ?> <a href="<?php echo esc_url( \RevivePress\Helpers\Docs::network_url( $rvp_type ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Integration Guide ↗', 'wp-auto-republish' ); ?></a></p>
									</div>

									<?php $rvp_toggle_row( $rvp_net['key'], sprintf( /* translators: %s: network name */ __( 'Auto-publish to %s', 'wp-auto-republish' ), $rvp_net['label'] ), __( 'Broadcast republished articles to this network automatically.', 'wp-auto-republish' ), 'rvp-row-toggle--plain' ); ?>

									<div class="rvp-subfields" data-rvp-when='[{"n":"wpar_plugin_settings[<?php echo esc_attr( $rvp_net['key'] ); ?>]","is":"1"}]'>

										<?php
										// Network-specific fields come first; the shared rows follow.
										if ( 'facebook' === $rvp_type ) {
											$rvp_select_field(
												__( 'Post type format', 'wp-auto-republish' ),
												__( 'How the post appears on your Facebook page.', 'wp-auto-republish' ),
												'facebook_post_as',
												$rvp_post_as + array( 'link_status' => __( 'Post as Status with Link Card', 'wp-auto-republish' ) ),
												'link_status'
											);
										} elseif ( 'tumblr' === $rvp_type ) {
											$rvp_select_field(
												__( 'Tumblr post type', 'wp-auto-republish' ),
												__( 'Publish as a link preview or full text post.', 'wp-auto-republish' ),
												'tumblr_posting_type',
												array(
													'link' => __( 'Link Posting', 'wp-auto-republish' ),
													'text' => __( 'Text Posting', 'wp-auto-republish' ),
												),
												'link'
											);
										} elseif ( 'linkedin' === $rvp_type ) {
											// Built by hand: the control column carries an extra note.
											$rvp_field_open( __( 'Post type format', 'wp-auto-republish' ), __( 'How the update appears in your LinkedIn feed.', 'wp-auto-republish' ), array( 'for' => 'rvp_linkedin_post_as' ) );
											$rvp_select( 'linkedin_post_as', $rvp_post_as + array( 'link_status' => __( 'Post as Status with Image', 'wp-auto-republish' ) ), $mgr->get_data( 'linkedin_post_as', 'link_status' ), true );
											?>
												<p class="m-0! text-xs! leading-[1.45]! text-ink-500!"><?php esc_html_e( 'Posts without an image fall back to the link preview automatically.', 'wp-auto-republish' ); ?></p>
											<?php
											$rvp_field_close();
										}

										if ( 'threads' === $rvp_type ) {
											$rvp_field_open( __( 'Post type format', 'wp-auto-republish' ), __( 'How the post appears on your Threads profile.', 'wp-auto-republish' ), array( 'for' => 'rvp_threads_post_as' ) );
											$rvp_select(
												'threads_post_as',
												array(
													'link'  => __( 'Text with Link Preview', 'wp-auto-republish' ),
													'text'  => __( 'Text Only', 'wp-auto-republish' ),
													'image' => __( 'Text with Image', 'wp-auto-republish' ),
												),
												$mgr->get_data( 'threads_post_as', 'link' ),
												true
											);
											?>
												<p class="m-0! text-xs! leading-[1.45]! text-ink-500!"><?php esc_html_e( 'Threads downloads images and link previews from your site, so both need a publicly reachable site. Without a usable image the post is shared as text.', 'wp-auto-republish' ); ?></p>
											<?php
											$rvp_field_close();
										}

										// Token-connected networks.
										if ( 'mastodon' === $rvp_type ) {
											$rvp_select_field(
												__( 'Visibility', 'wp-auto-republish' ),
												__( 'Who can see the statuses posted for republished articles.', 'wp-auto-republish' ),
												'mastodon_visibility',
												array(
													'public'   => __( 'Public', 'wp-auto-republish' ),
													'unlisted' => __( 'Unlisted (quiet public)', 'wp-auto-republish' ),
													'private'  => __( 'Followers only', 'wp-auto-republish' ),
												),
												'public'
											);
										} elseif ( 'discord' === $rvp_type ) {
											$rvp_select_field(
												__( 'Rich embed', 'wp-auto-republish' ),
												__( 'Add an embed with the title, summary and image under the message.', 'wp-auto-republish' ),
												'discord_embed',
												array(
													'yes' => __( 'Yes — Message with Embed', 'wp-auto-republish' ),
													'no'  => __( 'No — Message Only', 'wp-auto-republish' ),
												),
												'yes'
											);
										} elseif ( 'google_business' === $rvp_type ) {
											$rvp_field_open( __( 'Update format', 'wp-auto-republish' ), __( 'Posted as a "What\'s new" update on the chosen location.', 'wp-auto-republish' ) );
											?>
												<p class="m-0! text-xs! leading-[1.45]! text-ink-500!"><?php esc_html_e( 'The update gets a Learn more button that opens the post.', 'wp-auto-republish' ); ?></p>
											<?php
											$rvp_field_close();
										}

										// One Image setting per network (Helpers\ShareImage), shown
										// only for the formats that carry an image.
										$rvp_image_key  = $rvp_type . '_image';
										$rvp_image_args = array( 'for' => 'rvp_' . $rvp_image_key );
										$rvp_image_when = array(
											'linkedin' => array( 'linkedin_post_as', 'link|link_status' ),
											'threads'  => array( 'threads_post_as', 'image' ),
											'tumblr'   => array( 'tumblr_posting_type', 'link' ),
											'discord'  => array( 'discord_embed', 'yes' ),
										);
										if ( isset( $rvp_image_when[ $rvp_type ] ) ) {
											$rvp_image_args['when'] = array(
												array(
													'n'  => 'wpar_plugin_settings[' . $rvp_image_when[ $rvp_type ][0] . ']',
													'is' => $rvp_image_when[ $rvp_type ][1],
												),
											);
										}
										$rvp_field_open( __( 'Image', 'wp-auto-republish' ), $rvp_image_hints[ $rvp_type ] ?? $rvp_image_hints['default'], $rvp_image_args );
										$rvp_select( $rvp_image_key, \RevivePress\Helpers\ShareImage::options( $rvp_type ), \RevivePress\Helpers\ShareImage::mode( $rvp_type ), true );
										if ( 'facebook' === $rvp_type && class_exists( '\RevivePress\Core\Premium\Seo\Settings' ) ) {
											?>
												<p class="m-0! text-xs! leading-[1.45]! text-ink-500!">
													<?php
													printf(
														/* translators: %s: link to the Search & SEO screen. */
														esc_html__( 'Open Graph tags, which give the link preview its title and image, are set in %s.', 'wp-auto-republish' ),
														'<a href="' . esc_url( admin_url( 'admin.php?page=' . \RevivePress\Core\Premium\Seo\Settings::SLUG . '#rvp-seo-indexnow' ) ) . '">' . esc_html__( 'Search & SEO', 'wp-auto-republish' ) . '</a>'
													);
													?>
												</p>
											<?php
										}
										$rvp_field_close();

										$rvp_select_field(
											__( 'Content source', 'wp-auto-republish' ),
											$rvp_net['content_hint'],
											$rvp_type . '_content_source',
											array(
												'post_content' => $rvp_net['content_label'],
												'post_excerpt' => __( 'Post Excerpt', 'wp-auto-republish' ),
											),
											'post_content'
										);

										$rvp_template_field( $rvp_net['tpl_title'], $rvp_net['tpl_hint'], $rvp_type . '_template', $rvp_net['tpl_tags'], $rvp_net['tpl_default'] );

										$rvp_select_field(
											__( 'Caption', 'wp-auto-republish' ),
											__( 'Share text from the template, or a caption AI writes for this network when the share runs (within its length limit; the link is added after it, except on Google Business Profile, where the Learn more button carries it).', 'wp-auto-republish' ),
											$rvp_type . '_caption_mode',
											$rvp_caption_modes,
											'template'
										);
										?>
										<div class="rvp-subfields rvp-social-ai" data-rvp-when='[{"n":"wpar_plugin_settings[<?php echo esc_attr( $rvp_type ); ?>_caption_mode]","is":"ai|ai_fallback"}]'>
											<?php
											$rvp_select_field( __( 'Caption tone', 'wp-auto-republish' ), __( 'Voice of the AI caption.', 'wp-auto-republish' ), $rvp_type . '_caption_tone', $rvp_caption_tones, 'neutral' );
											$rvp_field_open( __( 'Hashtags', 'wp-auto-republish' ), __( 'Most hashtags the AI may add (0–10). Your hashtag taxonomies are suggested to it.', 'wp-auto-republish' ), array( 'for' => 'rvp_' . $rvp_type . '_caption_hashtags' ) );
											?>
												<input type="number" min="0" max="10" step="1" name="wpar_plugin_settings[<?php echo esc_attr( $rvp_type ); ?>_caption_hashtags]" id="rvp_<?php echo esc_attr( $rvp_type ); ?>_caption_hashtags" class="rvp-input rvp-input--narrow" value="<?php echo esc_attr( $rvp_raw( $rvp_type . '_caption_hashtags', '2' ) ); ?>" />
											<?php
											$rvp_field_close();
											?>
											<p class="rvp-social-note">
												<?php
												printf(
													/* translators: 1: link to AI Tools → AI Provider, 2: link to AI Tools → Usage & Costs. */
													esc_html__( 'Uses the provider and model chosen in %1$s and counts toward the limits in %2$s. A caption is written once per post and network and reused for retries; failures are logged with the reason.', 'wp-auto-republish' ),
													'<a href="' . esc_url( \RevivePress\AI\Admin\Page::url( 'provider' ) ) . '">' . esc_html__( 'AI Tools → AI Provider', 'wp-auto-republish' ) . '</a>',
													'<a href="' . esc_url( \RevivePress\AI\Admin\Page::url( 'usage' ) ) . '">' . esc_html__( 'AI Tools → Usage & Costs', 'wp-auto-republish' ) . '</a>'
												);
												?>
											</p>
										</div>
										<?php

										$rvp_multi_field( __( 'Target post types', 'wp-auto-republish' ), $rvp_net['types_hint'], $rvp_type . '_post_types_display', $post_types, array( 'post' ), $rvp_select_post_types );

										$rvp_field_open( __( 'Hashtag taxonomies', 'wp-auto-republish' ), $rvp_net['tax_hint'], array( 'for' => 'rvp_' . $rvp_type . '_social_taxonomy' ) );
										$rvp_tax( $rvp_type . '_social_taxonomy', $mgr->get_data( $rvp_type . '_social_taxonomy', array() ), $taxonomies );
										$rvp_field_close();

										$rvp_utm_key = $rvp_type . '_url_patameters';
										$rvp_field_open( $rvp_net['utm_title'], $rvp_net['utm_hint'], array( 'class' => 'rvp-field--top', 'for' => 'rvp_' . $rvp_utm_key ) );
										?>
											<textarea name="wpar_plugin_settings[<?php echo esc_attr( $rvp_utm_key ); ?>]" id="rvp_<?php echo esc_attr( $rvp_utm_key ); ?>" rows="2" class="rvp-input" placeholder="utm_medium=social&utm_source=<?php echo esc_attr( $rvp_type ); ?>"><?php echo esc_textarea( $mgr->get_data( $rvp_utm_key ) ); ?></textarea>
										<?php $rvp_field_close(); ?>

									</div><!-- /.rvp-subfields -->

									<?php
									// Meta app setup steps with the exact redirect URI to register.
									$rvp_guide         = null;
									$rvp_meta_provider = ( $premium && in_array( $rvp_type, array( 'threads', 'instagram' ), true ) && class_exists( '\RevivePress\Core\Premium\Social\Manager' ) ) ? \RevivePress\Core\Premium\Social\Manager::provider( $rvp_type ) : null;
									if ( $rvp_meta_provider && method_exists( $rvp_meta_provider, 'redirect_uri' ) ) :
										$rvp_meta_steps = 'threads' === $rvp_type
											? array(
												__( 'At developers.facebook.com/apps, create an app and choose the "Access the Threads API" use case.', 'wp-auto-republish' ),
												__( 'Under Use cases → Customize, add the threads_basic and threads_content_publish permissions.', 'wp-auto-republish' ),
												__( 'In the use case Settings, paste the redirect URI below into "Redirect Callback URLs" and save (Meta also asks for uninstall and delete callback URLs; your site address is fine for those).', 'wp-auto-republish' ),
												__( 'Under App roles → Roles, add your Threads profile as a Threads Tester, then accept the invite in Threads (Settings → Account → Website permissions → Invites).', 'wp-auto-republish' ),
												__( 'Copy the Threads App ID and Threads App Secret from the use case Settings (not the Meta App ID) and use them in Connect Account.', 'wp-auto-republish' ),
											)
											: array(
												__( 'Make sure the Instagram account is a professional account (Business or Creator). No Facebook Page is needed.', 'wp-auto-republish' ),
												__( 'At developers.facebook.com/apps, create an app with the Instagram use case and open "API setup with Instagram login".', 'wp-auto-republish' ),
												__( 'Under "Set up Instagram business login", paste the redirect URI below as an OAuth redirect URI and save.', 'wp-auto-republish' ),
												__( 'Under App roles → Roles, add the account as an Instagram Tester, then accept the invite in Instagram (Settings → Apps and websites → Tester invites).', 'wp-auto-republish' ),
												__( 'Copy the Instagram App ID and Instagram App Secret shown on that page (not the Meta App ID) and use them in Connect Account.', 'wp-auto-republish' ),
											);

										$rvp_guide = array(
											/* translators: %s: network name. */
											'title'        => sprintf( __( 'How to set up your %s app', 'wp-auto-republish' ), $rvp_net['label'] ),
											'redirect_uri' => $rvp_meta_provider->redirect_uri(),
											'steps'        => $rvp_meta_steps,
											'notes'        => array(
												__( 'Before other people can connect', 'wp-auto-republish' ) => array(
													__( 'Accounts with a role on your app (you and your testers) can connect right away. Connecting anybody else\'s account needs Meta App Review for these permissions.', 'wp-auto-republish' ),
												),
											),
										);
									endif;

									// Setup guide of the other networks, from the provider itself.
									$rvp_token_provider = ( $premium && in_array( $rvp_type, array( 'mastodon', 'bluesky', 'telegram', 'discord', 'facebook', 'twitter', 'pinterest', 'tumblr', 'linkedin', 'google_business' ), true ) && class_exists( '\RevivePress\Core\Premium\Social\Manager' ) ) ? \RevivePress\Core\Premium\Social\Manager::provider( $rvp_type ) : null;
									if ( $rvp_token_provider && method_exists( $rvp_token_provider, 'setup_guide' ) ) {
										$rvp_guide = (array) $rvp_token_provider->setup_guide();
										/* translators: %s: network name. */
										$rvp_guide['title'] = sprintf( __( 'How to set up %s', 'wp-auto-republish' ), $rvp_net['label'] );
									}

									if ( ! empty( $rvp_guide ) ) :
										$rvp_guide_id = 'rvp-guide-uri-' . $rvp_type;
										?>
										<details class="rvp-guide" data-rvp-guide="<?php echo esc_attr( $rvp_type ); ?>">
											<summary class="rvp-guide__summary">
												<span class="dashicons dashicons-book-alt" aria-hidden="true"></span>
												<span class="rvp-guide__title"><?php echo esc_html( (string) $rvp_guide['title'] ); ?></span>
												<span class="rvp-guide__hint"><?php esc_html_e( 'Step-by-step', 'wp-auto-republish' ); ?></span>
												<span class="dashicons dashicons-arrow-down-alt2 rvp-guide__chevron" aria-hidden="true"></span>
											</summary>
											<div class="rvp-guide__body">
												<?php if ( ! empty( $rvp_guide['redirect_uri'] ) ) : // OAuth networks: the exact URI the code sends. ?>
													<div class="rvp-guide__uri">
														<label class="rvp-guide__label" for="<?php echo esc_attr( $rvp_guide_id ); ?>"><?php esc_html_e( 'Redirect URI to register', 'wp-auto-republish' ); ?></label>
														<div class="rvp-guide__uri-row">
															<input type="text" id="<?php echo esc_attr( $rvp_guide_id ); ?>" class="rvp-input rvp-guide__uri-input" readonly="readonly" onfocus="this.select();" value="<?php echo esc_attr( (string) $rvp_guide['redirect_uri'] ); ?>" />
															<button type="button" class="button rvp-btn rvp-guide__copy" data-rvp-copy="#<?php echo esc_attr( $rvp_guide_id ); ?>">
																<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
																<span class="rvp-guide__copy-label"><?php esc_html_e( 'Copy', 'wp-auto-republish' ); ?></span>
															</button>
														</div>
														<p class="rvp-guide__help"><?php esc_html_e( 'Paste it exactly as shown: one different character and the network refuses the login.', 'wp-auto-republish' ); ?></p>
													</div>
												<?php endif; ?>

												<ol class="rvp-guide__steps">
													<?php foreach ( (array) ( $rvp_guide['steps'] ?? array() ) as $rvp_guide_step ) : ?>
														<li><?php echo esc_html( $rvp_guide_step ); ?></li>
													<?php endforeach; ?>
												</ol>

												<?php foreach ( (array) ( $rvp_guide['notes'] ?? array() ) as $rvp_guide_title => $rvp_guide_lines ) : ?>
													<div class="rvp-guide__note">
														<h4 class="rvp-guide__note-title"><?php echo esc_html( $rvp_guide_title ); ?></h4>
														<ul class="rvp-guide__list">
															<?php
															foreach ( (array) $rvp_guide_lines as $rvp_guide_line ) :
																$rvp_guide_line = (string) $rvp_guide_line;
																$rvp_guide_cut  = strpos( $rvp_guide_line, ': ' );
																// "Error 190 (…): what to do" reads faster with the error in bold.
																if ( false !== $rvp_guide_cut && $rvp_guide_cut <= 90 ) :
																	?>
																	<li><strong><?php echo esc_html( substr( $rvp_guide_line, 0, $rvp_guide_cut + 1 ) ); ?></strong> <?php echo esc_html( substr( $rvp_guide_line, $rvp_guide_cut + 2 ) ); ?></li>
																<?php else : ?>
																	<li><?php echo esc_html( $rvp_guide_line ); ?></li>
																<?php endif; ?>
															<?php endforeach; ?>
														</ul>
													</div>
												<?php endforeach; ?>

												<?php if ( ! empty( $rvp_guide['link'] ) ) : ?>
													<a class="rvp-guide__link" href="<?php echo esc_url( $rvp_guide['link'] ); ?>" target="_blank" rel="noopener noreferrer">
														<?php echo esc_html( (string) ( $rvp_guide['link_label'] ?? $rvp_guide['link'] ) ); ?>
														<span class="dashicons dashicons-external" aria-hidden="true"></span>
														<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'wp-auto-republish' ); ?></span>
													</a>
												<?php endif; ?>
											</div>
										</details>
									<?php endif; ?>

									<!-- Connected Accounts Sub-Section -->
									<?php if ( $premium ) : ?>
										<div class="border border-ink-100 rounded-lg p-3.5 bg-canvas" data-rvp-accounts="<?php echo esc_attr( $rvp_type ); ?>">
											<div class="flex items-center justify-between gap-3 mb-3">
												<div>
													<strong><?php esc_html_e( 'Connected accounts', 'wp-auto-republish' ); ?></strong>
													<p class="mt-0.5! mb-0! text-xs text-ink-500"><?php esc_html_e( 'Authorize profile, pages or boards where updates should publish.', 'wp-auto-republish' ); ?></p>
												</div>
												<button type="button" class="button rvp-btn rvp-social-connect" data-rvp-provider="<?php echo esc_attr( $rvp_type ); ?>" aria-haspopup="dialog">
													<span class="dashicons dashicons-plus-alt2"></span>
													<?php esc_html_e( 'Connect Account', 'wp-auto-republish' ); ?>
													<span class="spinner"></span>
												</button>
											</div>
											<div class="rvp-social-state mb-2 text-xs text-ink-500 empty:hidden" data-rvp-provider-message="<?php echo esc_attr( $rvp_type ); ?>" aria-live="polite"></div>
											<?php $this->do_action( 'social/accounts/' . $rvp_type ); // Rendered inside Dashboard::render_settings_page(), which uses Hooker. ?>
										</div>
									<?php endif; ?>

								</div><!-- /.rvp-net-panel -->
							<?php endforeach; ?>

						</div>
					</section>

					<!-- Image Cards -->
					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>" id="rvp-sec-social-cards">
						<?php $rvp_card_head( 'amber', '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><circle cx="8.5" cy="8.5" r="1.5"></circle><polyline points="21 15 16 10 5 21"></polyline>', __( 'Image cards', 'wp-auto-republish' ), __( 'Style of the generated share images: the post title over the darkened featured image (or your brand colour), with the site name.', 'wp-auto-republish' ), true ); ?>

						<div class="rvp-card__body">
							<?php
							$rvp_field_open( __( 'Background colour', 'wp-auto-republish' ), __( 'Card background when the post has no featured image, and the tint over the photo.', 'wp-auto-republish' ), array( 'for' => 'rvp_social_card_background' ) );
							?>
								<input type="color" name="wpar_plugin_settings[social_card_background]" id="rvp_social_card_background" class="rvp-color-input" value="<?php echo esc_attr( (string) $mgr->get_data( 'social_card_background', '#1e293b' ) ); ?>" />
							<?php
							$rvp_field_close();

							$rvp_field_open( __( 'Text colour', 'wp-auto-republish' ), __( 'Colour of the title and site name.', 'wp-auto-republish' ), array( 'for' => 'rvp_social_card_text' ) );
							?>
								<input type="color" name="wpar_plugin_settings[social_card_text]" id="rvp_social_card_text" class="rvp-color-input" value="<?php echo esc_attr( (string) $mgr->get_data( 'social_card_text', '#ffffff' ) ); ?>" />
							<?php
							$rvp_field_close();

							$rvp_select_field(
								__( 'Font', 'wp-auto-republish' ),
								__( 'TrueType fonts found on this server. Pick one that covers your language (more can be added with the revivepress/social/card_fonts filter).', 'wp-auto-republish' ),
								'social_card_font',
								array( '' => __( 'Automatic (first font found)', 'wp-auto-republish' ) ) + $rvp_card_fonts + array( 'builtin' => __( 'Built-in bitmap font (Latin only)', 'wp-auto-republish' ) ),
								''
							);

							$rvp_toggle_row( 'social_card_icon', __( 'Show site icon', 'wp-auto-republish' ), __( 'Draw the site icon (Settings → General) next to the site name.', 'wp-auto-republish' ), 'rvp-row-toggle--bare' );
							?>
							<p class="rvp-social-note">
								<?php
								if ( 'gd' === $rvp_card_engine ) {
									esc_html_e( 'Cards are drawn with GD. Sizes: 1200×630, Instagram 1080×1080 (JPEG), Pinterest 1000×1500. They are cached in uploads/revivepress-cards until the title, featured image or style changes.', 'wp-auto-republish' );
								} elseif ( 'imagick' === $rvp_card_engine ) {
									esc_html_e( 'Cards are drawn with Imagick. Sizes: 1200×630, Instagram 1080×1080 (JPEG), Pinterest 1000×1500. They are cached in uploads/revivepress-cards until the title, featured image or style changes.', 'wp-auto-republish' );
								} else {
									esc_html_e( 'This server has neither GD nor Imagick, so cards cannot be drawn: networks set to a card share without an image (the log says why).', 'wp-auto-republish' );
								}
								?>
							</p>
						</div>
					</section>

					<!-- Evergreen Re-share Queue -->
					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>" id="rvp-sec-social-queue">
						<?php $rvp_card_head( 'green', '<polyline points="17 1 21 5 17 9"></polyline><path d="M3 11V9a4 4 0 0 1 4-4h14"></path><polyline points="7 23 3 19 7 15"></polyline><path d="M21 13v2a4 4 0 0 1-4 4H3"></path>', __( 'Evergreen re-share queue', 'wp-auto-republish' ), __( 'Keep sharing your older posts on a schedule, without republishing them.', 'wp-auto-republish' ), true ); ?>

						<div class="rvp-card__body">
							<?php $rvp_toggle_row( 'social_queue_enable', __( 'Enable re-share queue', 'wp-auto-republish' ), __( 'Share the next eligible posts on every run, through the networks below.', 'wp-auto-republish' ), 'rvp-row-toggle--plain' ); ?>

							<div class="rvp-subfields" data-rvp-when='[{"n":"wpar_plugin_settings[social_queue_enable]","is":"1"}]'>
								<?php
								$rvp_queue_networks = array();
								foreach ( $rvp_networks as $rvp_type => $rvp_net ) {
									$rvp_connected = $premium && class_exists( '\RevivePress\Core\Premium\Social\Accounts' ) ? ! empty( \RevivePress\Core\Premium\Social\Accounts::valid_ids( $rvp_type ) ) : false;
									$rvp_selected  = in_array( $rvp_type, (array) $mgr->get_data( 'social_queue_networks', array() ), true );
									if ( $rvp_connected || $rvp_selected ) {
										$rvp_queue_networks[ $rvp_type ] = $rvp_net['label'] . ( $rvp_connected ? '' : ' ' . __( '(no active account)', 'wp-auto-republish' ) );
									}
								}

								$rvp_multi_field( __( 'Networks', 'wp-auto-republish' ), __( 'Connected networks to re-share to (every active account of each).', 'wp-auto-republish' ), 'social_queue_networks', $rvp_queue_networks, array(), __( 'Select networks…', 'wp-auto-republish' ) );

								$rvp_number = function ( $key, $title, $hint, $default, $min, $max ) use ( $rvp_raw, $rvp_field_open, $rvp_field_close ) {
									$rvp_field_open( $title, $hint, array( 'for' => 'rvp_' . $key ) );
									?>
										<input type="number" min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" step="1" name="wpar_plugin_settings[<?php echo esc_attr( $key ); ?>]" id="rvp_<?php echo esc_attr( $key ); ?>" class="rvp-input rvp-input--narrow" value="<?php echo esc_attr( $rvp_raw( $key, (string) $default ) ); ?>" />
									<?php
									$rvp_field_close();
								};

								$rvp_number( 'social_queue_interval', __( 'Run every (hours)', 'wp-auto-republish' ), __( 'Hours between two runs (at least 1).', 'wp-auto-republish' ), (int) \RevivePress\Helpers\Defaults::get( 'social_queue_interval' ), 1, 720 );
								$rvp_number( 'social_queue_posts', __( 'Posts per run', 'wp-auto-republish' ), __( 'How many posts each run shares (1–20).', 'wp-auto-republish' ), (int) \RevivePress\Helpers\Defaults::get( 'social_queue_posts' ), 1, 20 );
								$rvp_number( 'social_queue_min_age', __( 'Minimum post age (days)', 'wp-auto-republish' ), __( 'Only posts published at least this long ago.', 'wp-auto-republish' ), (int) \RevivePress\Helpers\Defaults::get( 'social_queue_min_age' ), 0, 3650 );
								$rvp_number( 'social_queue_no_repeat', __( 'No-repeat window (days)', 'wp-auto-republish' ), __( 'A post shared (or queued) within this window is skipped.', 'wp-auto-republish' ), (int) \RevivePress\Helpers\Defaults::get( 'social_queue_no_repeat' ), 1, 3650 );

								$rvp_multi_field( __( 'Post types', 'wp-auto-republish' ), __( 'Post types the queue picks from.', 'wp-auto-republish' ), 'social_queue_post_types', $post_types, (array) \RevivePress\Helpers\Defaults::get( 'social_queue_post_types' ), $rvp_select_post_types );
								$rvp_multi_field( __( 'Only these categories', 'wp-auto-republish' ), __( 'Leave empty for every category.', 'wp-auto-republish' ), 'social_queue_cat_include', $rvp_queue_terms, array(), __( 'Any category', 'wp-auto-republish' ) );
								$rvp_multi_field( __( 'Skip these categories', 'wp-auto-republish' ), __( 'Posts in these categories are never re-shared.', 'wp-auto-republish' ), 'social_queue_cat_exclude', $rvp_queue_terms, array(), __( 'None', 'wp-auto-republish' ) );

								$rvp_select_field(
									__( 'Order', 'wp-auto-republish' ),
									__( 'Which eligible posts go first. "Most viewed" uses Insights and falls back to oldest shared without view data.', 'wp-auto-republish' ),
									'social_queue_order',
									array(
										'oldest_shared' => __( 'Oldest shared first', 'wp-auto-republish' ),
										'random'        => __( 'Random', 'wp-auto-republish' ),
										'top_views'     => __( 'Most viewed (last 30 days)', 'wp-auto-republish' ),
									),
									'oldest_shared'
								);

								$rvp_field_open( __( 'Active hours', 'wp-auto-republish' ), __( 'Scheduled runs outside these hours (site time) share nothing. "Run now" ignores them.', 'wp-auto-republish' ), array( 'for' => 'rvp_social_queue_start_hour' ) );
								?>
									<div class="rvp-social-hours">
										<?php $rvp_select( 'social_queue_start_hour', $rvp_queue_hours, $rvp_raw( 'social_queue_start_hour' ), true ); ?>
										<span aria-hidden="true">–</span>
										<?php $rvp_select( 'social_queue_end_hour', $rvp_queue_hours, $rvp_raw( 'social_queue_end_hour' ), true ); ?>
									</div>
								<?php
								$rvp_field_close();

								if ( $rvp_woo_active ) {
									$rvp_toggle_row( 'social_queue_wc_in_stock', __( 'In-stock products only', 'wp-auto-republish' ), __( 'Skip WooCommerce products that are out of stock.', 'wp-auto-republish' ), 'rvp-row-toggle--bare' );
									$rvp_toggle_row( 'social_queue_wc_skip_hidden', __( 'Skip hidden products', 'wp-auto-republish' ), __( 'Skip products whose catalog visibility is "Hidden".', 'wp-auto-republish' ), 'rvp-row-toggle--bare' );
								}
								?>

								<div class="rvp-social-queue-status" data-rvp-queue>
									<p>
										<strong><?php esc_html_e( 'Next run:', 'wp-auto-republish' ); ?></strong>
										<span data-rvp-queue-next><?php echo esc_html( $rvp_queue_summary ? $rvp_queue_summary['next_text'] : __( 'Not scheduled', 'wp-auto-republish' ) ); ?></span>
										<span class="rvp-social-queue-sep" aria-hidden="true">·</span>
										<strong><?php esc_html_e( 'Last run:', 'wp-auto-republish' ); ?></strong>
										<span data-rvp-queue-last><?php echo esc_html( $rvp_queue_summary ? $rvp_queue_summary['last_text'] : __( 'Never', 'wp-auto-republish' ) ); ?></span>
									</p>
									<?php if ( $premium ) : ?>
										<button type="button" class="button rvp-btn rvp-social-queue-run" data-rvp-queue-run>
											<span class="dashicons dashicons-controls-play" aria-hidden="true"></span>
											<?php esc_html_e( 'Run Now', 'wp-auto-republish' ); ?>
										</button>
										<span class="rvp-social-queue-message" data-rvp-queue-message aria-live="polite"></span>
									<?php endif; ?>
									<p class="rvp-social-note"><?php esc_html_e( 'Save your changes before running: "Run now" uses the saved settings. Shares are logged with the context "queue".', 'wp-auto-republish' ); ?></p>
								</div>
							</div>
						</div>
					</section>

				</div><!-- /#tab-social -->

				<!-- ######################################################## -->
				<!-- TAB 5: SYSTEM & DIAGNOSTICS                             -->
				<!-- ######################################################## -->
				<div class="rvp-tab-panel hidden flex-col gap-4 [&.is-active]:flex!" id="tab-system" role="tabpanel" aria-labelledby="rvp-tab-system" tabindex="0">

					<!-- Event Logging -->
					<section class="rvp-card<?php echo $rvp_locked; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static class. ?>" id="rvp-sec-log">
						<?php $rvp_card_head( 'green', $rvp_icon_doc, __( 'Event logging & audit trail', 'wp-auto-republish' ), __( 'Records every republish run, clone event, email alert, and social transmission into a high-performance log table.', 'wp-auto-republish' ), true ); ?>

						<div class="rvp-card__body">
							<?php
							// Mirrors LogStore::record_event(): missing = on, a stored '0' = off
							// (get_data() would treat '0' as empty and fall back to the default).
							// Shown as stored wherever logging runs (also with a lapsed licence),
							// so saving another setting does not switch it off.
							$rvp_log_settings = get_option( 'wpar_plugin_settings', array() );
							$rvp_logging_on   = ! is_array( $rvp_log_settings ) || ! isset( $rvp_log_settings['enable_logging'] ) || (bool) $rvp_log_settings['enable_logging'];
							$rvp_toggle_row( 'enable_logging', __( 'Enable event logging', 'wp-auto-republish' ), __( 'Stores audit records for troubleshooting and analytics review on the Event Logs screen.', 'wp-auto-republish' ), 'rvp-row-toggle--bare rvp-premium-row', ( $premium || class_exists( \RevivePress\Core\Premium\LogStore::class ) ) && $rvp_logging_on );

							$rvp_select_field(
								__( 'Automatic log pruning & retention', 'wp-auto-republish' ),
								__( 'Entries older than the chosen duration are automatically deleted during daily maintenance to conserve database space.', 'wp-auto-republish' ),
								'log_history_duration',
								array(
									'3'         => __( '3 Days', 'wp-auto-republish' ),
									'7'         => __( '7 Days', 'wp-auto-republish' ),
									'15'        => __( '15 Days', 'wp-auto-republish' ),
									'30'        => __( '30 Days', 'wp-auto-republish' ),
									'45'        => __( '45 Days', 'wp-auto-republish' ),
									'60'        => __( '60 Days', 'wp-auto-republish' ),
									'90'        => __( '90 Days', 'wp-auto-republish' ),
									'unlimited' => __( 'Unlimited (Never Delete)', 'wp-auto-republish' ),
								),
								'unlimited',
								array( 'class' => 'rvp-premium-row', 'for' => 'rvp_log_history_duration', 'id' => true )
							);
							?>
						</div>
					</section>

					<!-- Data & tracking: view counting (option rvp_insights, saved with
					     this form by Core\Premium\Insights\SettingsCards). -->
					<?php $rvp_tracking_ui = $premium && class_exists( \RevivePress\Core\Premium\Insights\SettingsCards::class ); ?>
					<section class="rvp-card<?php echo $rvp_tracking_ui ? '' : ' rvp-card--locked'; ?>" id="rvp-sec-tracking">
						<?php $rvp_card_head( 'amber', '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle>', __( 'Data & tracking', 'wp-auto-republish' ), __( 'How RevivePress counts post views, and how long it keeps them. Results, Content Health and the best times to republish use these counts.', 'wp-auto-republish' ), true ); ?>
						<div class="rvp-card__body">
							<?php if ( $rvp_tracking_ui ) : ?>
								<?php \RevivePress\Core\Premium\Insights\SettingsCards::render_tracking(); ?>
							<?php else : ?>
								<p class="m-0! text-[13px]! text-ink-500!"><?php esc_html_e( 'Count post views without cookies or IP addresses, to see what each republish did for your traffic.', 'wp-auto-republish' ); ?></p>
							<?php endif; ?>
						</div>
					</section>

					<!-- Advanced / Lifecycle -->
					<section class="rvp-card" id="rvp-sec-advanced">
						<?php $rvp_card_head( '', '<circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>', __( 'Lifecycle & compatibility', 'wp-auto-republish' ), __( 'Multilingual sync options and uninstall data retention policies.', 'wp-auto-republish' ) ); ?>

						<div class="rvp-card__body">
							<?php
							if ( $has_i18n ) {
								$rvp_toggle_row( 'enable_republish_translated', __( 'Republish translations together (WPML / Polylang)', 'wp-auto-republish' ), __( 'When RevivePress republishes a post, its published translations get the same new date in the same run, and rules do not pick them again on their own. Undoing the republish undoes them too. With Premium, the rule\'s AI refresh also updates each translation in its own language.', 'wp-auto-republish' ) );
							}
							$rvp_toggle_row( 'wpar_remove_plugin_data', __( 'Erase all plugin data on uninstall', 'wp-auto-republish' ), __( 'Deletes all plugin options, schedules, and custom log database tables when RevivePress is uninstalled from the Plugins screen.', 'wp-auto-republish' ), 'rvp-row-toggle--danger' );
							?>
						</div>
					</section>

				</div><!-- /#tab-system -->

				<!-- ######################################################## -->
				<!-- TAB 6: TOOLS & DATABASE                                 -->
				<!-- ######################################################## -->
				<div class="rvp-tab-panel hidden flex-col gap-4 [&.is-active]:flex!" id="tab-tools" role="tabpanel" aria-labelledby="rvp-tab-tools" tabindex="0">

					<!-- Maintenance & Database -->
					<section class="rvp-card" id="rvp-sec-tools-maint">
						<?php $rvp_card_head( 'danger', $rvp_nav_items['tools']['icon'], __( 'Database & schedule maintenance', 'wp-auto-republish' ), __( 'Run repair routines, rebuild cron events, or purge cached post republish timestamps.', 'wp-auto-republish' ) ); ?>

						<div class="rvp-card__body">
							<div class="grid grid-cols-[repeat(auto-fit,minmax(300px,1fr))] gap-3.5">
								<?php foreach ( $maintenance_tools as $tool ) :
									$tool = wp_parse_args( $tool, array(
										'show'   => true,
										'reload' => false,
										'type'   => 'danger',
										'button' => $tool['heading'],
										'notice' => '',
										'level'  => 'notice',
										'icon'   => 'dashicons-admin-tools',
									) );
									if ( ! $tool['show'] ) {
										continue;
									}
									// Tone (danger / brand) as the confirm dialog's tone and the button style.
									$btn_class = 'danger' === $tool['type'] ? ' rvp-btn--danger' : ' rvp-btn--action';
									?>
									<div class="rvp-tool-card rvp-tool-card--<?php echo esc_attr( $tool['level'] ); ?>">
										<div class="rvp-tool-card__head">
											<span class="dashicons <?php echo esc_attr( $tool['icon'] ); ?>"></span>
											<div>
												<strong><?php echo esc_html( $tool['heading'] ); ?></strong>
												<p><?php echo esc_html( $tool['hint'] ); ?></p>
											</div>
										</div>
										<div class="rvp-tool-card__foot">
											<input type="button" class="button rvp-btn rvp-reset<?php echo esc_attr( $btn_class ); ?>" data-type="<?php echo esc_attr( $tool['type'] ); ?>" data-action="<?php echo esc_attr( $tool['action'] ); ?>" data-reload="<?php echo $tool['reload'] ? 'yes' : 'no'; ?>" data-notice="<?php echo esc_attr( $tool['notice'] ); ?>" value="<?php echo esc_attr( $tool['button'] ); ?>" />
										</div>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
					</section>

				</div><!-- /#tab-tools -->

			</main>
		</div><!-- /nav + content grid -->

		<?php \RevivePress\Helpers\SaveBar::render( 'rvp-settings-form' ); ?>

	</form>


	<!-- ================= UPGRADE DIALOG CONTENT (copied into rvpDialog by admin.js) ================= -->
	<div class="rvp-premium-popup" style="display: none !important;">
		<div class="rvp-upsell">
			<div class="rvp-upsell__lead"><?php esc_html_e( 'Everything in the free plugin, plus:', 'wp-auto-republish' ); ?></div>
			<div class="rvp-upsell__grid">
				<?php foreach ( $rvp_pro_features as $rvp_feature ) : ?>
					<div class="rvp-upsell__item">
						<span class="rvp-upsell__icon dashicons <?php echo esc_attr( $rvp_feature['icon'] ); ?>" aria-hidden="true"></span>
						<div>
							<div class="rvp-upsell__title"><?php echo esc_html( $rvp_feature['title'] ); ?></div>
							<div class="rvp-upsell__text"><?php echo esc_html( $rvp_feature['text'] ); ?></div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
			<div class="rvp-upsell__note">
				<span class="dashicons dashicons-yes" aria-hidden="true"></span>
				<?php esc_html_e( 'Try it free for 7 days, no credit card needed. Your rules and settings stay as they are.', 'wp-auto-republish' ); ?>
			</div>
		</div>
	</div>

</div>
