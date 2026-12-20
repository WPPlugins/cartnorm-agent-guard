<?php
/**
 * AI users created by Agent Guard can only use the MCP endpoint, where the guard checks every call. Their
 * application password does not open the rest of the REST API (wc/v3, wp/v2, the Abilities API routes),
 * XML-RPC or the login screen.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Lockdown.
 */
final class Lockdown {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest' ), 1, 3 );
		add_filter( 'authenticate', array( __CLASS__, 'login' ), 100, 1 );
	}

	/**
	 * Is this user an AI user created by Agent Guard?
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function is_agent( $user_id ) {
		return $user_id > 0 && (bool) get_user_meta( $user_id, Connect::USER_META, true );
	}

	/**
	 * REST routes an AI user may use: the MCP Adapter's servers.
	 *
	 * @param string $route Route.
	 * @return bool
	 */
	public static function route_allowed( $route ) {
		$route   = strtolower( (string) $route );
		$allowed = 0 === strpos( $route, '/mcp/' ) || 0 === strpos( $route, '/woocommerce/mcp' ); // MCP Adapter servers (also WooCommerce's), checked by the guard.
		/**
		 * May an AI user created by Agent Guard use this REST route? Only MCP routes by default, because
		 * only those are checked by Agent Guard.
		 *
		 * @param bool   $allowed Allowed.
		 * @param string $route   Route.
		 */
		return (bool) apply_filters( 'cartnorm_ag_agent_route_allowed', $allowed, $route );
	}

	/**
	 * Refuse other REST routes for AI users.
	 *
	 * @param mixed            $result  Result so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function rest( $result, $server, $request ) {
		if ( null !== $result || ! self::is_agent( get_current_user_id() ) ) {
			return $result;
		}
		if ( self::route_allowed( $request->get_route() ) ) {
			return $result;
		}
		// Internal requests made by an ability during a guarded MCP call (WooCommerce's REST-based abilities).
		if ( null !== Guard::$call ) {
			return $result;
		}
		return new \WP_Error( 'cartnorm_ag_agent_rest', __( 'Agent Guard: AI users can only use the MCP endpoint of this site.', 'cartnorm-agent-guard' ), array( 'status' => 403 ) );
	}

	/**
	 * No sign-in for AI users outside the REST API (login screen, XML-RPC).
	 *
	 * @param \WP_User|\WP_Error|null $user User.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function login( $user ) {
		if ( $user instanceof \WP_User && self::is_agent( $user->ID ) ) {
			return new \WP_Error( 'cartnorm_ag_agent_login', __( 'This is an AI user. It can only connect through MCP with an application password.', 'cartnorm-agent-guard' ) );
		}
		return $user;
	}
}
