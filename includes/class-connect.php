<?php
/**
 * "Connect an AI": a dedicated WordPress user with a limited role for the AI, an application password
 * (shown once, stored by WordPress as a hash) and ready-made settings for MCP clients.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Connect.
 */
final class Connect {

	const ROLE      = 'cartnorm_ai_agent';
	const USER_META = '_cartnorm_ag_agent';

	/**
	 * Role presets.
	 *
	 * @return array key => { label, description, caps }
	 */
	public static function presets() {
		$read = array(
			'read'                     => true,
			'read_private_posts'       => true,
			'read_private_pages'       => true,
			'read_private_products'    => true,
			'read_private_shop_orders' => true,
			'read_shop_order'          => true,
			'read_product'             => true,
			'view_woocommerce_reports' => true,
			'list_users'               => false,
		);
		$editor = get_role( 'editor' );
		$shop   = get_role( 'shop_manager' );
		return array(
			'read'    => array(
				'label'       => __( 'Look only', 'cartnorm-agent-guard' ),
				'description' => __( 'Can read content, products, orders and reports. Cannot change anything.', 'cartnorm-agent-guard' ),
				'caps'        => $read,
			),
			'content' => array(
				'label'       => __( 'Content', 'cartnorm-agent-guard' ),
				'description' => __( 'Like an editor: writes and edits posts and pages. No orders.', 'cartnorm-agent-guard' ),
				'caps'        => self::safe_caps( $editor ? array_merge( $editor->capabilities, array( 'view_woocommerce_reports' => false ) ) : $read ),
			),
			'shop'    => array(
				'label'       => __( 'Shop', 'cartnorm-agent-guard' ),
				'description' => __( 'Like a shop manager: products, orders, reports. Your rules still decide what it may change.', 'cartnorm-agent-guard' ),
				'caps'        => self::safe_caps( $shop ? $shop->capabilities : $read ),
			),
		);
	}

	/**
	 * Capabilities an AI user never gets: site administration, users, raw HTML and script, files, import
	 * and export, shop settings.
	 *
	 * @param array $caps Capabilities.
	 * @return array
	 */
	public static function safe_caps( array $caps ) {
		$never = array( 'unfiltered_html', 'unfiltered_upload', 'manage_options', 'manage_woocommerce', 'export', 'import', 'edit_theme_options', 'switch_themes', 'edit_themes', 'install_themes', 'delete_themes', 'update_themes', 'activate_plugins', 'edit_plugins', 'install_plugins', 'delete_plugins', 'update_plugins', 'update_core', 'edit_files', 'list_users', 'edit_users', 'create_users', 'delete_users', 'promote_users', 'remove_users', 'manage_network', 'manage_sites', 'manage_network_users', 'manage_network_plugins', 'manage_network_themes', 'manage_network_options' );
		foreach ( $never as $cap ) {
			unset( $caps[ $cap ] );
		}
		return array_filter( $caps );
	}

	/**
	 * Keep the agent roles in line with the presets of this version.
	 */
	public static function maybe_sync_roles() {
		if ( CARTNORM_AG_VERSION === get_option( 'cartnorm_ag_roles_version' ) ) {
			return;
		}
		foreach ( self::presets() as $key => $p ) {
			$role = get_role( self::ROLE . '_' . $key );
			if ( ! $role ) {
				continue;
			}
			foreach ( array_keys( $role->capabilities ) as $cap ) {
				$role->remove_cap( $cap );
			}
			foreach ( array_keys( array_filter( $p['caps'] ) ) as $cap ) {
				$role->add_cap( $cap );
			}
		}
		update_option( 'cartnorm_ag_roles_version', CARTNORM_AG_VERSION, false );
	}

	/**
	 * Agent users created here.
	 *
	 * @return \WP_User[]
	 */
	public static function agents() {
		return get_users(
			array(
				'meta_key' => self::USER_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- few users.
				'number'   => 50,
			)
		);
	}

	/**
	 * Create (or reuse) an agent user with a role preset and a new application password.
	 *
	 * @param string $name   Display name (e.g. "Claude").
	 * @param string $preset read | content | shop.
	 * @return array|\WP_Error { user_id, login, password, endpoint }
	 */
	public static function create( $name, $preset ) {
		$presets = self::presets();
		if ( ! isset( $presets[ $preset ] ) ) {
			return new \WP_Error( 'cartnorm_ag_preset', __( 'Unknown access level.', 'cartnorm-agent-guard' ) );
		}
		if ( ! self::app_passwords_ok() ) {
			return new \WP_Error( 'cartnorm_ag_app_passwords', __( 'Application passwords are not available on this site (they need HTTPS, or are turned off by a security plugin).', 'cartnorm-agent-guard' ) );
		}
		$name  = '' !== trim( $name ) ? mb_substr( sanitize_text_field( $name ), 0, 40 ) : 'AI agent';
		$role  = self::ROLE . '_' . $preset;
		if ( ! get_role( $role ) ) {
			/* translators: %s: access level */
			add_role( $role, sprintf( __( 'AI agent (%s)', 'cartnorm-agent-guard' ), $presets[ $preset ]['label'] ), array_filter( $presets[ $preset ]['caps'] ) );
		}
		$base  = 'ai-' . sanitize_user( strtolower( preg_replace( '/[^A-Za-z0-9]+/', '-', $name ) ), true );
		$login = $base;
		$i     = 2;
		while ( username_exists( $login ) ) {
			$login = $base . '-' . $i;
			++$i;
		}
		$host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_pass'    => wp_generate_password( 32, true, true ), // Never used: the AI signs in with the application password.
				'user_email'   => $login . '@agents.invalid',
				'display_name' => $name,
				'role'         => $role,
				'description'  => sprintf( 'AI agent created by Cartnorm Agent Guard for %s', $host ),
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		update_user_meta( $user_id, self::USER_META, array( 'preset' => $preset, 'created' => time(), 'by' => get_current_user_id() ) );
		$pw = self::new_password( $user_id, $name );
		if ( is_wp_error( $pw ) ) {
			return $pw;
		}
		return array(
			'user_id'  => $user_id,
			'login'    => $login,
			'password' => $pw,
			'endpoint' => self::endpoint(),
		);
	}

	/**
	 * New application password for an agent user.
	 *
	 * @param int    $user_id User.
	 * @param string $label   Label.
	 * @return string|\WP_Error Password (shown once).
	 */
	public static function new_password( $user_id, $label ) {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return new \WP_Error( 'cartnorm_ag_app_passwords', __( 'Application passwords are not available.', 'cartnorm-agent-guard' ) );
		}
		$res = \WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => 'Agent Guard – ' . $label . ' – ' . wp_date( 'Y-m-d' ) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return \WP_Application_Passwords::chunk_password( $res[0] );
	}

	/**
	 * Remove an agent user and its passwords.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function remove( $user_id ) {
		if ( ! get_user_meta( $user_id, self::USER_META, true ) ) {
			return false; // Only users created here.
		}
		// Content written by the AI user goes to the person removing it, nothing is deleted.
		$ok = (bool) wp_delete_user( $user_id, get_current_user_id() );
		if ( $ok && is_multisite() && function_exists( 'wpmu_delete_user' ) && ! get_blogs_of_user( $user_id ) ) {
			wpmu_delete_user( $user_id );
		}
		return $ok;
	}

	/**
	 * MCP endpoint of the default server.
	 *
	 * @return string
	 */
	public static function endpoint() {
		return rest_url( 'mcp/mcp-adapter-default-server' );
	}

	/**
	 * Can application passwords be used here?
	 *
	 * @return bool
	 */
	public static function app_passwords_ok() {
		return function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available();
	}

	/**
	 * Client settings for a login/password.
	 *
	 * @param string $login    Login.
	 * @param string $password Application password ('' gives a template with placeholders for login and password).
	 * @return array client => { label, how, code }
	 */
	public static function client_configs( $login, $password = '' ) {
		$template = '' === $password;
		$pw       = $template ? 'APPLICATION-PASSWORD' : $password;
		$login    = $template ? 'AI-USER-LOGIN' : $login;
		$name = sanitize_title( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$name = '' !== $name ? $name : 'my-shop';
		$json = array(
			'mcpServers' => array(
				$name => array(
					'command' => 'npx',
					'args'    => array( '-y', '@automattic/mcp-wordpress-remote@latest' ),
					'env'     => array(
						'WP_API_URL'      => self::endpoint(),
						'WP_API_USERNAME' => $login,
						'WP_API_PASSWORD' => $pw,
					),
				),
			),
		);
		// Template: let the shell encode the header once the real values are filled in.
		$basic = $template ? "$(printf '%s' '" . $login . ':' . $pw . "' | base64)" : base64_encode( $login . ':' . str_replace( ' ', '', $pw ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth header for the user's own client.
		return array(
			'claude_desktop' => array(
				'label' => 'Claude Desktop',
				'how'   => __( 'Claude Desktop → Settings → Developer → Edit config. Paste this into claude_desktop_config.json and restart Claude. Needs Node.js.', 'cartnorm-agent-guard' ),
				'code'  => (string) wp_json_encode( $json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
			),
			'claude_code'    => array(
				'label' => 'Claude Code',
				'how'   => __( 'Run this in a terminal.', 'cartnorm-agent-guard' ),
				'code'  => 'claude mcp add --transport http ' . $name . ' ' . self::endpoint() . ' --header "Authorization: Basic ' . $basic . '"',
			),
			'cursor'         => array(
				'label' => 'Cursor / VS Code',
				'how'   => __( 'Cursor: Settings → MCP → Add server (mcp.json). VS Code: .vscode/mcp.json. Same content as for Claude Desktop.', 'cartnorm-agent-guard' ),
				'code'  => (string) wp_json_encode( $json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
			),
		);
	}

	/**
	 * Administrators with application passwords (an AI connected as admin can do everything).
	 *
	 * @return array List of logins.
	 */
	public static function admins_with_app_passwords() {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return array();
		}
		$out = array();
		foreach ( get_users( array( 'role' => 'administrator', 'number' => 50, 'fields' => array( 'ID', 'user_login' ) ) ) as $u ) {
			if ( \WP_Application_Passwords::get_user_application_passwords( $u->ID ) ) {
				$out[] = $u->user_login;
			}
		}
		return $out;
	}
}
