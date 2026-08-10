<?php
/**
 * Admin page under Tools → Cache Insights.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the menu, enqueues assets and renders the container the JS fills.
 */
class Admin {

	const SLUG = 'w3tc-cache-insights';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Add the Tools submenu.
	 *
	 * @return void
	 */
	public function menu() {
		$this->hook_suffix = add_management_page(
			__( 'Cache Insights', 'w3tc-cache-insights' ),
			__( 'Cache Insights', 'w3tc-cache-insights' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Screen hook suffix, so we only load assets on our page.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Enqueue CSS/JS only on our screen.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			self::SLUG,
			W3TCCI_URL . 'assets/admin.css',
			array(),
			Plugin::asset_ver( 'assets/admin.css' )
		);

		wp_enqueue_script(
			self::SLUG,
			W3TCCI_URL . 'assets/admin.js',
			array( 'wp-api-fetch', 'wp-i18n' ),
			Plugin::asset_ver( 'assets/admin.js' ),
			true
		);

		wp_localize_script(
			self::SLUG,
			'W3TCCI',
			array(
				'namespace' => REST::NS,
			)
		);
	}

	/**
	 * Render the page shell. All data is fetched client-side via REST.
	 *
	 * @return void
	 */
	public function render() {
		?>
		<div class="wrap w3tcci-wrap">
			<h1>
				<?php esc_html_e( 'Cache Insights', 'w3tc-cache-insights' ); ?>
				<button type="button" class="button" id="w3tcci-refresh">
					<?php esc_html_e( 'Refresh', 'w3tc-cache-insights' ); ?>
				</button>
			</h1>
			<p class="description">
				<?php esc_html_e( 'An overview of what W3 Total Cache is currently storing. Sizes are measured on demand and cached briefly to stay light. The explorer can also clear leftover _old regeneration copies, and the opt-in primer keeps the page cache warm.', 'w3tc-cache-insights' ); ?>
			</p>

			<div id="w3tcci-app" aria-live="polite">
				<p class="w3tcci-loading"><?php esc_html_e( 'Loading…', 'w3tc-cache-insights' ); ?></p>
			</div>
		</div>
		<?php
	}
}
