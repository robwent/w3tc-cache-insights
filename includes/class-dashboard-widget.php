<?php
/**
 * Compact "Cache Insights" widget on the main WordPress Dashboard.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a small at-a-glance panel. The cheap parts (engine + on/off per
 * module) are rendered server-side for an instant paint; sizes are filled in
 * client-side from the throttled snapshot so a dashboard load never blocks on a
 * disk walk.
 */
class Dashboard_Widget {

	const ID = 'w3tcci_dashboard';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_dashboard_setup', array( $this, 'add_widget' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Add the widget (admins only).
	 *
	 * @return void
	 */
	public function add_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			self::ID,
			__( 'Cache Insights', 'w3tc-cache-insights' ),
			array( $this, 'render' )
		);
	}

	/**
	 * Enqueue assets only on the Dashboard screen.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( 'index.php' !== $hook || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_enqueue_style(
			'w3tc-cache-insights',
			W3TCCI_URL . 'assets/admin.css',
			array(),
			Plugin::asset_ver( 'assets/admin.css' )
		);

		wp_enqueue_script(
			'w3tc-cache-insights-widget',
			W3TCCI_URL . 'assets/widget.js',
			array( 'wp-api-fetch', 'wp-i18n' ),
			Plugin::asset_ver( 'assets/widget.js' ),
			true
		);

		wp_localize_script(
			'w3tc-cache-insights-widget',
			'W3TCCIWidget',
			array( 'namespace' => REST::NS )
		);
	}

	/**
	 * Render the widget shell with server-side overview data.
	 *
	 * @return void
	 */
	public function render() {
		$overview = ( new Collector() )->get_overview();
		$tools    = admin_url( 'tools.php?page=' . Admin::SLUG );
		?>
		<table class="w3tcci-widget widefat striped">
			<tbody>
				<?php foreach ( $overview['modules'] as $key => $m ) : ?>
					<tr data-w3tcci-module="<?php echo esc_attr( $key ); ?>">
						<td>
							<strong><?php echo esc_html( $m['label'] ); ?></strong>
							<?php if ( ! $m['enabled'] ) : ?>
								<span class="w3tcci-badge is-off"><?php esc_html_e( 'Off', 'w3tc-cache-insights' ); ?></span>
							<?php endif; ?>
							<br />
							<span class="w3tcci-widget-engine"><?php echo esc_html( $m['engine_label'] ? $m['engine_label'] : '—' ); ?></span>
						</td>
						<td class="w3tcci-widget-size" style="text-align:right;">
							<?php echo $m['enabled'] ? '<span class="w3tcci-widget-dash">…</span>' : '—'; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<p class="w3tcci-widget-foot">
			<span class="w3tcci-widget-meta description"></span>
			<a href="<?php echo esc_url( $tools ); ?>"><?php esc_html_e( 'View full report →', 'w3tc-cache-insights' ); ?></a>
		</p>
		<?php
	}
}
