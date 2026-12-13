<?php
/**
 * Results screen teaser (free build).
 *
 * Shows a blurred, clearly fake sample of the premium Results dashboard
 * with an upgrade button. Static sample numbers only: nothing here reads
 * site data. The premium build drops this service from the Loader and
 * registers the real screen under the same slug instead.
 *
 * @since      2.1.0
 * @package    RevivePress
 * @subpackage RevivePress\Pages
 * @author     Sayan Datta <iamsayan@protonmail.com>
 */

namespace RevivePress\Pages;

defined( 'ABSPATH' ) || exit;

/**
 * Free Results teaser page.
 */
class ResultsTeaser
{
	/**
	 * Menu slug (same as the premium screen).
	 */
	const SLUG = 'revivepress-results';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 21 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ), 20 );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Capability (the plugin-wide filter).
	 *
	 * @return string
	 */
	private static function capability() {
		return (string) apply_filters( 'revivepress/manage_options_capability', 'manage_options' );
	}

	/**
	 * Hook suffix of this screen.
	 *
	 * @return string
	 */
	private static function hook_suffix() {
		return (string) get_plugin_page_hookname( self::SLUG, 'revivepress' );
	}

	/**
	 * Add the submenu.
	 *
	 * @return void
	 */
	public function add_page() {
		add_submenu_page(
			'revivepress',
			__( 'Republish Results', 'wp-auto-republish' ),
			__( 'Results', 'wp-auto-republish' ),
			self::capability(),
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Body class (screen background).
	 *
	 * @param string $classes Classes.
	 *
	 * @return string
	 */
	public function body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && self::hook_suffix() === $screen->id ) {
			$classes .= ' rvp-insights-page';
		}

		return $classes;
	}

	/**
	 * Enqueue the shared stylesheet.
	 *
	 * @param string $hook_suffix Current screen.
	 *
	 * @return void
	 */
	public function assets( $hook_suffix ) {
		if ( self::hook_suffix() === (string) $hook_suffix ) {
			wp_enqueue_style( 'revivepress-styles' );
		}
	}

	/**
	 * Upgrade URL.
	 *
	 * @return string
	 */
	private static function upgrade_url() {
		if ( function_exists( 'revivepress_fs' ) ) {
			return (string) revivepress_fs()->get_upgrade_url();
		}

		return admin_url( 'admin.php?page=revivepress-pricing' );
	}

	/**
	 * Render the teaser.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}

		// Static sample numbers — never real data.
		$tiles = array(
			array( __( 'Republishes', 'wp-auto-republish' ), '24', 'text-ink-900' ),
			array( __( 'Extra views', 'wp-auto-republish' ), '+3,180', 'text-success-700' ),
			array( __( 'Average lift', 'wp-auto-republish' ), '+38.5%', 'text-success-700' ),
			array( __( 'Posts with no lift', 'wp-auto-republish' ), '3', 'text-warning' ),
		);
		$bars  = array( 12, 18, 15, 22, 19, 25, 21, 30, 46, 52, 44, 39, 41, 37, 35, 48, 58, 61, 54, 50, 47, 45, 49, 63, 70, 66, 59, 57, 60, 62 );
		$rows  = array(
			array( 'How to plan a content calendar', '412', '689', '+67.2%' ),
			array( 'Beginner guide to evergreen posts', '301', '455', '+51.2%' ),
			array( '10 headline formulas that work', '268', '322', '+20.1%' ),
			array( 'Why old posts still rank', '190', '176', '−7.4%' ),
		);
		?>
		<div class="wrap rvp-wrap rvp-settings rvp-insights" id="rvp-insights-teaser">
			<header class="rvp-page-head">
				<div class="rvp-page-head__id">
					<span class="rvp-page-head__icon" aria-hidden="true">
						<img src="<?php echo esc_attr( \RevivePress\Core\Rules\RulesPage::MENU_ICON ); ?>" alt="" />
					</span>
					<div class="rvp-page-head__titles">
						<div class="rvp-page-head__row">
							<h1 class="rvp-page-head__title"><?php esc_html_e( 'Republish Results', 'wp-auto-republish' ); ?></h1>
							<span class="rvp-pill rvp-pill--premium"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e( 'Premium feature', 'wp-auto-republish' ); ?></span>
						</div>
						<p class="rvp-page-head__sub"><?php esc_html_e( 'See what each republish did for your traffic: views before and after, where visitors came from, and which posts gained the most — counted without cookies or IP addresses.', 'wp-auto-republish' ); ?></p>
					</div>
				</div>
				<div class="rvp-page-head__actions">
					<?php \RevivePress\Helpers\Docs::button( 'insights/results/', 'results' ); ?>
				</div>
			</header>

			<hr class="wp-header-end" />

			<div class="relative">
				<div class="rvp-insights-teaser__sample pointer-events-none select-none" aria-hidden="true" inert>
					<div class="flex flex-col gap-4">
						<div class="grid grid-cols-4 gap-4 max-[1100px]:grid-cols-2">
							<?php foreach ( $tiles as $tile ) : ?>
								<div class="flex flex-col gap-1 rounded-[10px] border border-ink-100 bg-white p-4">
									<span class="text-xs font-medium text-ink-500"><?php echo esc_html( $tile[0] ); ?></span>
									<strong class="text-[22px] font-semibold leading-tight <?php echo esc_attr( $tile[2] ); ?>"><?php echo esc_html( $tile[1] ); ?></strong>
								</div>
							<?php endforeach; ?>
						</div>
						<div class="rounded-[10px] border border-ink-100 bg-white p-4">
							<svg class="block h-auto w-full" viewBox="0 0 600 140" xmlns="http://www.w3.org/2000/svg" focusable="false">
								<?php foreach ( $bars as $i => $value ) : ?>
									<rect x="<?php echo esc_attr( 4 + $i * 20 ); ?>" y="<?php echo esc_attr( 130 - $value * 1.7 ); ?>" width="14" height="<?php echo esc_attr( $value * 1.7 ); ?>" rx="1" fill="#005ae0" />
								<?php endforeach; ?>
								<circle cx="171" cy="136" r="3.5" fill="#b45309" />
								<circle cx="471" cy="136" r="3.5" fill="#b45309" />
							</svg>
						</div>
						<div class="rounded-[10px] border border-ink-100 bg-white">
							<table class="widefat striped border-0!">
								<thead><tr><th><?php esc_html_e( 'Post', 'wp-auto-republish' ); ?></th><th><?php esc_html_e( 'Before', 'wp-auto-republish' ); ?></th><th><?php esc_html_e( 'After', 'wp-auto-republish' ); ?></th><th><?php esc_html_e( 'Change', 'wp-auto-republish' ); ?></th></tr></thead>
								<tbody>
									<?php foreach ( $rows as $row ) : ?>
										<tr><td><?php echo esc_html( $row[0] ); ?></td><td><?php echo esc_html( $row[1] ); ?></td><td><?php echo esc_html( $row[2] ); ?></td><td><?php echo esc_html( $row[3] ); ?></td></tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</div>
					</div>
				</div>

				<span class="absolute left-4 top-4 rounded-md bg-ink-900 px-2.5 py-1 text-xs font-semibold text-white"><?php esc_html_e( 'Sample data', 'wp-auto-republish' ); ?></span>

				<div class="absolute inset-0 flex items-center justify-center p-4">
					<section class="rvp-card max-w-[460px] shadow-lg" aria-labelledby="rvp-insights-teaser-h">
						<div class="rvp-card__body items-center p-6! text-center">
							<span class="inline-flex h-11 w-11 items-center justify-center rounded-full bg-brand-50 text-brand-700" aria-hidden="true"><span class="dashicons dashicons-chart-area"></span></span>
							<h2 id="rvp-insights-teaser-h" class="m-0! text-base! text-ink-900!"><?php esc_html_e( 'Know which republishes pay off', 'wp-auto-republish' ); ?></h2>
							<ul class="m-0! flex list-none flex-col gap-1.5 p-0 text-left text-[13px] text-ink-600">
								<li class="m-0!"><?php esc_html_e( 'Views before vs after every republish, with the % lift', 'wp-auto-republish' ); ?></li>
								<li class="m-0!"><?php esc_html_e( 'Visits from search, social networks and other sites', 'wp-auto-republish' ); ?></li>
								<li class="m-0!"><?php esc_html_e( 'A weekly email with your top posts', 'wp-auto-republish' ); ?></li>
								<li class="m-0!"><?php esc_html_e( 'Privacy-friendly: no cookies, no IP addresses', 'wp-auto-republish' ); ?></li>
							</ul>
							<div class="rvp-empty__actions">
								<a class="button button-primary rvp-btn rvp-btn--primary rvp-btn--upgrade" href="<?php echo esc_url( self::upgrade_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Unlock Results with Premium', 'wp-auto-republish' ); ?></a>
							</div>
							<p class="m-0! text-xs! text-ink-500!"><?php esc_html_e( 'The dashboard behind this message shows sample data, not your site.', 'wp-auto-republish' ); ?></p>
						</div>
					</section>
				</div>
			</div>
		</div>
		<?php
	}
}
