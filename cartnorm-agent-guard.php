<?php
/**
 * Plugin Name:       Cartnorm Agent Guard
 * Plugin URI:        https://cartnorm.com/agent-guard/
 * Description:       Let AI assistants (Claude, ChatGPT, Cursor) work with your WordPress and WooCommerce site safely: customer data is masked before it reaches the AI, risky actions are blocked until you allow them, and every action is logged.
 * Version:           1.0.0
 * Requires at least: 6.9
 * Requires PHP:      7.4
 * Requires Plugins:  mcp-adapter
 * Author:            Cartnorm
 * Author URI:        https://cartnorm.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cartnorm-agent-guard
 * WC tested up to:   11.3
 *
 * @package Cartnorm\AgentGuard
 */

defined( 'ABSPATH' ) || exit;

define( 'CARTNORM_AG_VERSION', '1.0.0' );
define( 'CARTNORM_AG_DB_VERSION', 2 );
define( 'CARTNORM_AG_FILE', __FILE__ );
define( 'CARTNORM_AG_DIR', plugin_dir_path( __FILE__ ) );
define( 'CARTNORM_AG_URL', plugin_dir_url( __FILE__ ) );

require_once CARTNORM_AG_DIR . 'includes/class-autoloader.php';
\Cartnorm\AgentGuard\Autoloader::register();

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CARTNORM_AG_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CARTNORM_AG_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( '\Cartnorm\AgentGuard\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\Cartnorm\AgentGuard\Install', 'deactivate' ) );

add_action( 'plugins_loaded', array( '\Cartnorm\AgentGuard\Plugin', 'boot' ), 20 );
