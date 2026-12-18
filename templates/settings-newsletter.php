<?php
/**
 * Settings → Emails & Reports: the "From the archive" newsletter digest
 * cards (Premium).
 *
 * Required from templates/settings.php inside the tab panel, so the render
 * closures of that template ($rvp_card_head, $rvp_field_open, …) are in
 * scope. The API keys are posted beside the settings as
 * `rvp_digest_key[provider]` and saved by Core\Premium\Digest\Digest
 * (autoload off); they are never printed here.
 *
 * @since      2.1.1
 * @package    RevivePress
 * @subpackage Templates
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

defined( 'ABSPATH' ) || exit;

$rvp_digest_icon = '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><line x1="7" y1="9" x2="17" y2="9"></line><line x1="7" y1="13" x2="17" y2="13"></line><line x1="7" y1="17" x2="12" y2="17"></line>';

// Free build, or Premium without an active licence: a locked preview card.
if ( ! $premium || ! class_exists( \RevivePress\Core\Premium\Digest\Digest::class ) ) :
	?>
	<section class="rvp-card rvp-card--locked" id="rvp-sec-digest">
		<?php $rvp_card_head( 'teal', $rvp_digest_icon, __( '"From the archive" newsletter digest', 'wp-auto-republish' ), __( 'Send a weekly or monthly digest of the posts RevivePress republished to your Mailchimp, Kit or Brevo list, or by email.', 'wp-auto-republish' ), true ); ?>
		<div class="rvp-card__body">
			<p class="m-0! text-[13px]! text-ink-500!"><?php esc_html_e( 'Revived posts reach your subscribers too, as a draft for review or sent automatically.', 'wp-auto-republish' ); ?></p>
		</div>
	</section>
	<?php
	return;
endif;

$rvp_dg      = 'RevivePress\Core\Premium\Digest\Config';
$rvp_dg_stat = \RevivePress\Core\Premium\Digest\Digest::status();
$rvp_dg_when = function ( $providers ) {
	return wp_json_encode( array( array( 'n' => 'wpar_plugin_settings[digest_provider]', 'is' => implode( '|', (array) $providers ) ) ) );
};

/**
 * Echo an API key field: never shows the saved key, blank keeps it.
 *
 * @param string $slug  Provider slug.
 * @param string $title Field title.
 * @param string $hint  Where to find the key.
 */
$rvp_dg_key = function ( $slug, $title, $hint ) use ( $rvp_field_open, $rvp_field_close, $rvp_dg_stat ) {
	$saved = ! empty( $rvp_dg_stat['has_key'][ $slug ] );
	$rvp_field_open( $title, $hint, array( 'for' => 'rvp_digest_key_' . $slug, 'ctrl' => 'rvp-field__ctrl--stack gap-1.5!' ) );
	?>
	<input type="password" id="rvp_digest_key_<?php echo esc_attr( $slug ); ?>" name="rvp_digest_key[<?php echo esc_attr( $slug ); ?>]" class="rvp-input" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo $saved ? esc_attr__( 'Saved. Leave blank to keep it.', 'wp-auto-republish' ) : ''; ?>" />
	<?php // Shown while a key is saved; digest.js keeps it in step after each save. ?>
	<label class="inline-flex items-center gap-1.5 text-[13px] text-ink-600" data-rvp-digest-remove="<?php echo esc_attr( $slug ); ?>"<?php echo $saved ? '' : ' hidden'; ?>>
		<input type="checkbox" name="rvp_digest_key_remove[<?php echo esc_attr( $slug ); ?>]" value="1" />
		<?php esc_html_e( 'Remove the saved key', 'wp-auto-republish' ); ?>
	</label>
	<?php
	$rvp_field_close();
};

$rvp_dg_days = array(
	'0' => __( 'Sunday', 'wp-auto-republish' ),
	'1' => __( 'Monday', 'wp-auto-republish' ),
	'2' => __( 'Tuesday', 'wp-auto-republish' ),
	'3' => __( 'Wednesday', 'wp-auto-republish' ),
	'4' => __( 'Thursday', 'wp-auto-republish' ),
	'5' => __( 'Friday', 'wp-auto-republish' ),
	'6' => __( 'Saturday', 'wp-auto-republish' ),
);
$rvp_dg_monthdays = array();
for ( $rvp_i = 1; $rvp_i <= 28; $rvp_i++ ) {
	$rvp_dg_monthdays[ (string) $rvp_i ] = number_format_i18n( $rvp_i );
}
?>
<input type="hidden" name="rvp_digest_present" value="1" data-rvp-savebar-ignore />

<!-- Card: digest on/off + schedule -->
<section class="rvp-card" id="rvp-sec-digest">
	<?php $rvp_card_head( 'teal', $rvp_digest_icon, __( '"From the archive" newsletter digest', 'wp-auto-republish' ), __( 'Send a weekly or monthly digest of the posts RevivePress republished, so revived posts reach your subscribers too.', 'wp-auto-republish' ), true ); ?>

	<div class="rvp-card__body">
		<?php $rvp_toggle_row( 'digest_enable', __( 'Send the digest on a schedule', 'wp-auto-republish' ), __( 'Builds the digest from the posts republished since the last period and delivers it to the destination below. A period without republished posts is skipped.', 'wp-auto-republish' ), '', $rvp_dg::enabled() ); ?>

		<div class="rvp-subfields" data-rvp-when='[{"n":"wpar_plugin_settings[digest_enable]","is":"1"}]'>
			<?php
			$rvp_field_open( __( 'How often', 'wp-auto-republish' ), __( 'Weekly digests cover the last 7 days, monthly digests the last month.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_frequency' ) );
			$rvp_select(
				'digest_frequency',
				array(
					'weekly'  => __( 'Weekly', 'wp-auto-republish' ),
					'monthly' => __( 'Monthly', 'wp-auto-republish' ),
				),
				(string) $rvp_dg::get( 'digest_frequency' ),
				true
			);
			$rvp_field_close();
			?>

			<div data-rvp-when='[{"n":"wpar_plugin_settings[digest_frequency]","is":"weekly"}]'>
				<?php
				$rvp_field_open( __( 'Day of the week', 'wp-auto-republish' ), __( 'The day the weekly digest goes out.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_weekday' ) );
				$rvp_select( 'digest_weekday', $rvp_dg_days, (string) $rvp_dg::get( 'digest_weekday' ), true );
				$rvp_field_close();
				?>
			</div>

			<div data-rvp-when='[{"n":"wpar_plugin_settings[digest_frequency]","is":"monthly"}]'>
				<?php
				$rvp_field_open( __( 'Day of the month', 'wp-auto-republish' ), __( 'The day the monthly digest goes out (1 to 28, so it exists in every month).', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_monthday' ) );
				$rvp_select( 'digest_monthday', $rvp_dg_monthdays, (string) $rvp_dg::get( 'digest_monthday' ), true );
				$rvp_field_close();
				?>
			</div>

			<?php $rvp_field_open( __( 'Time', 'wp-auto-republish' ), __( 'In your site\'s time zone (Settings → General).', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_time' ) ); ?>
				<input type="time" id="rvp_digest_time" name="wpar_plugin_settings[digest_time]" class="rvp-input rvp-input--narrow" value="<?php echo esc_attr( (string) $rvp_dg::get( 'digest_time' ) ); ?>" />
				<?php if ( '' !== $rvp_dg_stat['next'] ) : ?>
					<p class="rvp-field-note"><span class="dashicons dashicons-clock" aria-hidden="true"></span>
					<?php
					/* translators: %s: date and time of the next digest. */
					echo esc_html( sprintf( __( 'Next digest: %s', 'wp-auto-republish' ), $rvp_dg_stat['next'] ) );
					?>
					</p>
				<?php endif; ?>
			<?php $rvp_field_close(); ?>
		</div>
	</div>
</section>

<!-- Card: destination -->
<section class="rvp-card" id="rvp-sec-digest-destination">
	<?php $rvp_card_head( 'teal', '<path d="M22 2 11 13"></path><path d="M22 2 15 22l-4-9-9-4 20-7z"></path>', __( 'Destination', 'wp-auto-republish' ), __( 'Where the digest goes. Keys are checked when you save and are never shown again.', 'wp-auto-republish' ) ); ?>

	<div class="rvp-card__body">
		<?php
		$rvp_field_open( __( 'Send through', 'wp-auto-republish' ), __( 'Your newsletter service, or plain email for a small list.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_provider' ) );
		$rvp_select( 'digest_provider', $rvp_dg::providers(), $rvp_dg::provider(), true );
		$rvp_field_close();
		?>

		<div class="rvp-subfields">
		<div class="flex flex-col gap-3" data-rvp-when='<?php echo esc_attr( $rvp_dg_when( 'mailchimp' ) ); ?>'>
			<?php
			$rvp_dg_key( 'mailchimp', __( 'Mailchimp API key', 'wp-auto-republish' ), __( 'Mailchimp → Profile → Extras → API keys. The key ends in your data center, such as -us21.', 'wp-auto-republish' ) );
			$rvp_field_open( __( 'Audience ID', 'wp-auto-republish' ), __( 'Audience → Settings → Audience name and defaults → Audience ID.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_mailchimp_list' ) );
			?>
				<input type="text" id="rvp_digest_mailchimp_list" name="wpar_plugin_settings[digest_mailchimp_list]" class="rvp-input" value="<?php echo esc_attr( (string) $rvp_dg::get( 'digest_mailchimp_list' ) ); ?>" spellcheck="false" />
			<?php $rvp_field_close(); ?>
		</div>

		<div class="flex flex-col gap-3" data-rvp-when='<?php echo esc_attr( $rvp_dg_when( 'kit' ) ); ?>'>
			<?php $rvp_dg_key( 'kit', __( 'Kit API key', 'wp-auto-republish' ), __( 'Kit → Settings → Developer → API keys (a v4 key). Broadcasts go to all your subscribers.', 'wp-auto-republish' ) ); ?>
		</div>

		<div class="flex flex-col gap-3" data-rvp-when='<?php echo esc_attr( $rvp_dg_when( 'brevo' ) ); ?>'>
			<?php
			$rvp_dg_key( 'brevo', __( 'Brevo API key', 'wp-auto-republish' ), __( 'Brevo → SMTP & API → API keys.', 'wp-auto-republish' ) );
			$rvp_field_open( __( 'Contact list ID', 'wp-auto-republish' ), __( 'Contacts → Lists: the number in the ID column.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_brevo_list' ) );
			?>
				<input type="text" inputmode="numeric" id="rvp_digest_brevo_list" name="wpar_plugin_settings[digest_brevo_list]" class="rvp-input rvp-input--narrow" value="<?php echo esc_attr( (string) $rvp_dg::get( 'digest_brevo_list' ) ); ?>" />
			<?php $rvp_field_close(); ?>
		</div>

		<div class="flex flex-col gap-3" data-rvp-when='<?php echo esc_attr( $rvp_dg_when( array( 'mailchimp', 'brevo' ) ) ); ?>'>
			<?php $rvp_field_open( __( 'Sender name', 'wp-auto-republish' ), __( 'Blank uses the site title.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_from_name' ) ); ?>
				<input type="text" id="rvp_digest_from_name" name="wpar_plugin_settings[digest_from_name]" class="rvp-input" value="<?php echo esc_attr( (string) $rvp_dg::get( 'digest_from_name' ) ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" />
			<?php $rvp_field_close(); ?>
			<?php $rvp_field_open( __( 'Sender email', 'wp-auto-republish' ), __( 'Must be an address your newsletter service has verified. Blank uses the site admin email.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_from_email' ) ); ?>
				<input type="email" id="rvp_digest_from_email" name="wpar_plugin_settings[digest_from_email]" class="rvp-input" value="<?php echo esc_attr( (string) $rvp_dg::get( 'digest_from_email' ) ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
			<?php $rvp_field_close(); ?>
		</div>

		<div class="flex flex-col gap-3" data-rvp-when='<?php echo esc_attr( $rvp_dg_when( 'email' ) ); ?>'>
			<?php $rvp_field_open( __( 'Recipients', 'wp-auto-republish' ), __( 'Type an email address and press Enter. Each address gets its own copy. For a real subscriber list, use a newsletter service.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_recipients' ) ); ?>
				<select name="wpar_plugin_settings[digest_recipients][]" id="rvp_digest_recipients" class="rvp-input" multiple="multiple" data-rvp-recipients data-placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
					<?php foreach ( (array) $rvp_dg::get( 'digest_recipients' ) as $rvp_recipient ) : ?>
						<option value="<?php echo esc_attr( $rvp_recipient ); ?>" selected="selected"><?php echo esc_html( $rvp_recipient ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php $rvp_field_close(); ?>
		</div>

		<div class="flex flex-col gap-3" data-rvp-when='<?php echo esc_attr( $rvp_dg_when( array( 'mailchimp', 'kit', 'brevo' ) ) ); ?>'>
			<?php
			$rvp_field_open( __( 'When the digest is ready', 'wp-auto-republish' ), __( 'A draft waits in your newsletter service until you send it. Kit schedules automatic sends 5 minutes ahead.', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_mode' ) );
			$rvp_select(
				'digest_mode',
				array(
					'draft' => __( 'Create as draft for review', 'wp-auto-republish' ),
					'send'  => __( 'Send automatically', 'wp-auto-republish' ),
				),
				(string) $rvp_dg::get( 'digest_mode' ),
				true
			);
			$rvp_field_close();
			?>
		</div>
		</div><!-- /provider fields -->

		<?php
		$rvp_dg_check = $rvp_dg_stat['check'];
		$rvp_dg_class = null === $rvp_dg_check ? '' : ( $rvp_dg_check['ok'] ? ' rvp-notice--success' : ' rvp-notice--danger' );
		?>
		<div class="rvp-notice<?php echo esc_attr( $rvp_dg_class ); ?>" data-rvp-digest-check role="status"<?php echo null === $rvp_dg_check ? ' hidden' : ''; ?>>
			<p>
				<strong data-rvp-digest-check-label><?php echo null === $rvp_dg_check ? '' : ( $rvp_dg_check['ok'] ? esc_html__( 'Connection works:', 'wp-auto-republish' ) : esc_html__( 'Connection problem:', 'wp-auto-republish' ) ); ?></strong>
				<span data-rvp-digest-check-text><?php echo null === $rvp_dg_check ? '' : esc_html( $rvp_dg_check['message'] ); ?></span>
			</p>
		</div>
	</div>
</section>

<!-- Card: content -->
<section class="rvp-card" id="rvp-sec-digest-content">
	<?php $rvp_card_head( 'teal', $rvp_icon_doc, __( 'Digest content', 'wp-auto-republish' ), __( 'Each post shows its featured image, title, a short excerpt and when it was first published. Links carry UTM tags (utm_source=newsletter).', 'wp-auto-republish' ) ); ?>

	<div class="rvp-card__body">
		<?php
		$rvp_field_open( __( 'Subject line', 'wp-auto-republish' ), __( 'Click a tag to insert it:', 'wp-auto-republish' ), array( 'class' => 'rvp-field--top', 'for' => 'rvp_digest_subject', 'ctrl' => 'rvp-field__ctrl--stack gap-1.5!' ) );
		$rvp_tags_bar( '#rvp_digest_subject', array( '%site_name%', '%count%', '%date%' ) );
		?>
			<input type="text" id="rvp_digest_subject" name="wpar_plugin_settings[digest_subject]" class="rvp-input" value="<?php echo esc_attr( (string) $rvp_dg::get( 'digest_subject' ) ); ?>" />
		<?php $rvp_field_close(); ?>

		<?php $rvp_field_open( __( 'Intro line', 'wp-auto-republish' ), __( 'Plain text shown above the posts. Leave blank for none.', 'wp-auto-republish' ), array( 'class' => 'rvp-field--top', 'for' => 'rvp_digest_intro' ) ); ?>
			<textarea id="rvp_digest_intro" name="wpar_plugin_settings[digest_intro]" rows="3" class="rvp-input"><?php echo esc_textarea( (string) $rvp_dg::get( 'digest_intro' ) ); ?></textarea>
		<?php $rvp_field_close(); ?>

		<?php $rvp_field_open( __( 'Posts per digest', 'wp-auto-republish' ), __( 'The most recently republished posts first (1 to 20).', 'wp-auto-republish' ), array( 'for' => 'rvp_digest_count' ) ); ?>
			<input type="number" min="1" max="20" step="1" id="rvp_digest_count" name="wpar_plugin_settings[digest_count]" class="rvp-input rvp-input--narrow" value="<?php echo esc_attr( (string) $rvp_dg::get( 'digest_count' ) ); ?>" />
		<?php $rvp_field_close(); ?>

		<?php $rvp_multi_field( __( 'Post types', 'wp-auto-republish' ), __( 'Only republished posts of these types are included.', 'wp-auto-republish' ), 'digest_post_types', $post_types, array( 'post' ), $rvp_select_post_types ); ?>

		<input type="hidden" name="wpar_plugin_settings[digest_thumbnails]" value="0" />
		<?php $rvp_toggle_row( 'digest_thumbnails', __( 'Show featured images', 'wp-auto-republish' ), __( 'Adds each post\'s featured image above its title.', 'wp-auto-republish' ), '', '0' !== (string) $rvp_dg::get( 'digest_thumbnails' ) ); ?>

		<div class="rvp-actions flex flex-wrap items-center gap-2">
			<button type="button" class="button rvp-btn" data-rvp-digest-preview>
				<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
				<?php esc_html_e( 'Preview', 'wp-auto-republish' ); ?>
			</button>
			<button type="button" class="button rvp-btn rvp-btn--action" data-rvp-digest-run data-rvp-when='<?php echo esc_attr( $rvp_dg_when( array( 'mailchimp', 'kit', 'brevo' ) ) ); ?>'>
				<span class="dashicons dashicons-media-document" aria-hidden="true"></span>
				<?php esc_html_e( 'Create a draft now', 'wp-auto-republish' ); ?>
			</button>
			<button type="button" class="button rvp-btn rvp-btn--action" data-rvp-digest-run data-rvp-when='<?php echo esc_attr( $rvp_dg_when( 'email' ) ); ?>'>
				<span class="dashicons dashicons-email" aria-hidden="true"></span>
				<?php esc_html_e( 'Send a test to me', 'wp-auto-republish' ); ?>
			</button>
			<a href="<?php echo esc_url( \RevivePress\Helpers\Docs::url( 'tools/newsletter-digest/', 'settings-newsletter' ) ); ?>" target="_blank" rel="noopener" class="text-[13px]"><?php esc_html_e( 'How the digest works', 'wp-auto-republish' ); ?></a>
		</div>
		<p class="rvp-field-note" data-rvp-digest-last<?php echo empty( $rvp_dg_stat['last'] ) ? ' hidden' : ''; ?>>
			<span class="dashicons dashicons-backup" aria-hidden="true"></span>
			<span data-rvp-digest-last-text>
			<?php
			if ( ! empty( $rvp_dg_stat['last'] ) ) {
				/* translators: 1: date and time, 2: result message. */
				echo esc_html( sprintf( __( 'Last run %1$s: %2$s', 'wp-auto-republish' ), $rvp_dg_stat['last']['when'], $rvp_dg_stat['last']['message'] ) );
			}
			?>
			</span>
		</p>
		<div class="flex flex-col gap-2" data-rvp-digest-preview-box hidden>
			<p class="m-0! text-[13px]! text-ink-600!" data-rvp-digest-preview-note></p>
			<iframe sandbox="" referrerpolicy="no-referrer" title="<?php esc_attr_e( 'Digest preview', 'wp-auto-republish' ); ?>" class="h-[560px] w-full rounded-lg border border-ink-100 bg-white" data-rvp-digest-frame></iframe>
		</div>
	</div>
</section>
