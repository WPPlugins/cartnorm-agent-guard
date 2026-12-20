<?php
/**
 * Boot: needs the Abilities API (WordPress 6.9+) and the MCP Adapter plugin.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
final class Plugin {

	/**
	 * Start.
	 */
	public static function boot() {
		Install::init();
		if ( ! Install::maybe_upgrade() ) {
			// Tables missing: nothing could log or check what AI users do, so, as while the plugin is
			// inactive, their roles may only read. The presets come back once the tables exist.
			if ( get_option( 'cartnorm_ag_roles_version' ) ) {
				Install::reduce_agent_roles();
			}
			Lockdown::init();
			return;
		}
		add_action( Install::CRON, array( __CLASS__, 'cleanup' ) );
		Lockdown::init();
		add_action( 'init', array( Connect::class, 'maybe_sync_roles' ) );
		if ( is_admin() ) {
			Admin\Admin::init();
		}
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return; // WordPress older than 6.9: the admin screen explains.
		}
		Abilities::init();
		Guard::init();
		/**
		 * Fires when Cartnorm Agent Guard is loaded (add-ons hook in here).
		 */
		do_action( 'cartnorm_ag_loaded' );
	}

	/**
	 * Is the MCP Adapter active?
	 *
	 * @return bool
	 */
	public static function adapter_active() {
		return class_exists( 'WP\MCP\Core\McpAdapter' ) || defined( 'WP_MCP_VERSION' );
	}

	/**
	 * Daily cleanup.
	 */
	public static function cleanup() {
		Log::cleanup();
		Tokens::cleanup();
	}
}
