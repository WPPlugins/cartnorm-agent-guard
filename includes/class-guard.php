<?php
/**
 * The guard between AI agents and the site. Hooks into the official MCP Adapter: before a tool, resource or
 * prompt runs it finds the ability behind it, applies the rule (allow / ask / block) and puts real values
 * back for placeholders; after it runs it masks personal data in the result and logs the call. Requests
 * that do not come through MCP (admin screens) are not touched; AI users created by Agent Guard can only
 * use MCP (see Lockdown).
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Guard.
 */
final class Guard {

	const EXECUTE  = 'mcp-adapter/execute-ability';
	const INFO     = 'mcp-adapter/get-ability-info';
	const DISCOVER = 'mcp-adapter/discover-abilities';

	/**
	 * Current call (null outside MCP calls).
	 *
	 * @var array|null
	 */
	public static $call = null;

	/**
	 * Call checked at the entry of the current request: array( kind, name ).
	 *
	 * @var array|null
	 */
	private static $entry = null;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'mcp_adapter_pre_tool_call', array( __CLASS__, 'before' ), 5, 4 );
		add_filter( 'mcp_adapter_tool_call_result', array( __CLASS__, 'after' ), 99, 5 );
		add_filter( 'mcp_adapter_pre_resource_read', array( __CLASS__, 'before_resource' ), 5, 4 );
		add_filter( 'mcp_adapter_resource_read_result', array( __CLASS__, 'after_resource' ), 99, 5 );
		add_filter( 'mcp_adapter_pre_prompt_get', array( __CLASS__, 'before_prompt' ), 5, 4 );
		add_filter( 'mcp_adapter_prompt_get_result', array( __CLASS__, 'after_prompt' ), 99, 5 );
		add_filter( 'mcp_adapter_tools_list', array( __CLASS__, 'list_tools' ), 99, 2 );
		add_filter( 'mcp_adapter_resources_list', array( __CLASS__, 'list_resources' ), 99, 2 );
		add_filter( 'mcp_adapter_prompts_list', array( __CLASS__, 'list_prompts' ), 99, 2 );
		add_filter( 'wp_get_abilities_item_include', array( __CLASS__, 'hide_blocked' ), 10, 2 );
		add_action( 'shutdown', array( Tokens::class, 'flush' ) );
		// MCP Adapter 0.7+ checks the ability's permission and input before mcp_adapter_pre_tool_call, with
		// the AI's placeholders still in it. So rules and placeholders are handled at the entry of the request.
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'entry' ), 5, 4 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'leave' ), 5, 3 );
	}

	/**
	 * The MCP server a REST route belongs to.
	 *
	 * @param string $route Route.
	 * @return object|null
	 */
	private static function mcp_server( $route ) {
		if ( ! class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) || ! method_exists( '\\WP\\MCP\\Core\\McpAdapter', 'instance' ) ) {
			return null;
		}
		$route = strtolower( untrailingslashit( (string) $route ) );
		foreach ( (array) \WP\MCP\Core\McpAdapter::instance()->get_servers() as $server ) {
			if ( ! is_object( $server ) || ! method_exists( $server, 'get_server_route_namespace' ) ) {
				continue;
			}
			$own = '/' . trim( (string) $server->get_server_route_namespace(), '/' ) . '/' . trim( (string) $server->get_server_route(), '/' );
			if ( strtolower( $own ) === $route ) {
				return $server;
			}
		}
		return null;
	}

	/**
	 * A JSON value as PHP arrays.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function to_array( $value ) {
		return json_decode( (string) wp_json_encode( $value ), true );
	}

	/**
	 * Entry of an MCP request: apply the rules and put the real values in place of placeholders before
	 * the MCP Adapter checks permissions and input. A refused call is answered here.
	 *
	 * @param mixed            $result  Result so far.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $route   Route.
	 * @param array            $handler Handler.
	 * @return mixed
	 */
	public static function entry( $result, $request = null, $route = '', $handler = array() ) {
		if ( null !== $result || ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
			return $result;
		}
		$server = self::mcp_server( $route );
		if ( null === $server ) {
			return $result; // Also internal requests an ability makes during a call.
		}
		self::$entry = null;
		$body = json_decode( (string) $request->get_body(), false );
		if ( ! $body instanceof \stdClass || ! isset( $body->method, $body->params ) || ! is_string( $body->method ) || ! $body->params instanceof \stdClass ) {
			return $result;
		}
		$id     = isset( $body->id ) && ( is_string( $body->id ) || is_int( $body->id ) ) ? $body->id : null;
		$params = $body->params;
		$name   = isset( $params->name ) && is_string( $params->name ) ? $params->name : '';
		$args   = isset( $params->arguments ) && $params->arguments instanceof \stdClass ? $params->arguments : new \stdClass();

		if ( 'tools/call' === $body->method ) {
			$tool = '' !== $name && method_exists( $server, 'get_mcp_tool' ) ? $server->get_mcp_tool( $name ) : null;
			if ( ! $tool ) {
				return $result; // The adapter answers "not found".
			}
			$out = self::before( self::to_array( $args ), $name, $tool, $server );
			if ( is_wp_error( $out ) ) {
				return self::refuse( $id, $out, true );
			}
			self::$entry = array( 'tool', $name );
		} elseif ( 'prompts/get' === $body->method ) {
			$prompt = '' !== $name && method_exists( $server, 'get_mcp_prompt' ) ? $server->get_mcp_prompt( $name ) : null;
			if ( ! $prompt ) {
				return $result;
			}
			$out = self::before_prompt( self::to_array( $args ), $name, $prompt, $server );
			if ( is_wp_error( $out ) ) {
				return self::refuse( $id, $out, false );
			}
			self::$entry = array( 'prompt', $name );
		} elseif ( 'resources/read' === $body->method ) {
			$uri      = isset( $params->uri ) && is_string( $params->uri ) ? $params->uri : '';
			$resource = '' !== $uri && method_exists( $server, 'get_mcp_resource' ) ? $server->get_mcp_resource( $uri ) : null;
			if ( ! $resource ) {
				return $result;
			}
			$out = self::before_resource( array( 'uri' => $uri ), $uri, $resource, $server );
			if ( is_wp_error( $out ) ) {
				return self::refuse( $id, $out, false );
			}
			self::$entry = array( 'resource', $uri );
			return $result;
		} else {
			return $result;
		}

		if ( null !== self::$call ) {
			self::$call['entry'] = true;
		}
		// Real values for the adapter's checks and the ability.
		$restored = 0;
		$failed   = array();
		$real     = Tokens::restore( $args, $restored, $failed );
		if ( $restored > 0 ) {
			$body->params->arguments = $real;
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return $result;
	}

	/**
	 * Answer a refused call the way the MCP Adapter answers a refusal.
	 *
	 * @param string|int|null $id    JSON-RPC id.
	 * @param \WP_Error       $error Why.
	 * @param bool            $tool  Tool call (a tool result with isError) or resource/prompt (an error).
	 * @return \WP_REST_Response
	 */
	private static function refuse( $id, $error, $tool ) {
		$message = $error->get_error_message();
		if ( $tool ) {
			$data = array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => $message,
						),
					),
					'isError' => true,
				),
			);
			return new \WP_REST_Response( $data, 200 );
		}
		$data = array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array(
				'code'    => -32008,
				'message' => $message,
			),
		);
		$status = 403;
		if ( class_exists( '\\WP\\MCP\\Infrastructure\\ErrorHandling\\McpErrorFactory' ) ) {
			$status = (int) \WP\MCP\Infrastructure\ErrorHandling\McpErrorFactory::get_http_status_for_error( $data );
		}
		return new \WP_REST_Response( $data, $status );
	}

	/**
	 * End of an MCP request: a call the adapter stopped by itself (its own permission or input check) has
	 * not been logged or masked yet.
	 *
	 * @param mixed            $response Response.
	 * @param mixed            $server   Server.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function leave( $response, $server = null, $request = null ) {
		if ( null === self::$call || empty( self::$call['entry'] ) || ! $request instanceof \WP_REST_Request || null === self::mcp_server( $request->get_route() ) ) {
			return $response;
		}
		self::$entry = null;
		if ( ! $response instanceof \WP_REST_Response ) {
			self::finish( new \WP_Error( 'cartnorm_ag_stopped', __( 'Stopped by the site', 'cartnorm-agent-guard' ) ) );
			return $response;
		}
		$data = $response->get_data();
		$part = null;
		if ( is_array( $data ) && isset( $data['result'] ) ) {
			$part = $data['result'];
		} elseif ( is_array( $data ) && isset( $data['error'] ) ) {
			$part = $data['error'];
		}
		$note = '';
		if ( is_array( $part ) && isset( $part['message'] ) && is_string( $part['message'] ) ) {
			$note = $part['message'];
		} elseif ( is_array( $part ) && isset( $part['content'][0]['text'] ) && is_string( $part['content'][0]['text'] ) ) {
			$note = $part['content'][0]['text'];
		}
		$masked = self::finish( new \WP_Error( 'cartnorm_ag_stopped', '' !== $note ? $note : __( 'Stopped by the site', 'cartnorm-agent-guard' ) ), $part );
		if ( null !== $part && is_array( $data ) ) {
			$data[ isset( $data['result'] ) ? 'result' : 'error' ] = $masked;
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Was this call already checked at the entry of the request?
	 *
	 * @param string $kind tool | resource | prompt.
	 * @param string $name Name or URI.
	 * @return bool
	 */
	private static function checked_at_entry( $kind, $name ) {
		$hit = null !== self::$entry && null !== self::$call && array( $kind, (string) $name ) === self::$entry;
		self::$entry = null;
		return $hit;
	}

	/**
	 * Ability behind an MCP component (tool, resource or prompt).
	 *
	 * @param mixed $component Component.
	 * @return string Ability name or ''.
	 */
	private static function ability_of( $component ) {
		if ( is_object( $component ) && method_exists( $component, 'get_adapter_meta' ) ) {
			$meta = (array) $component->get_adapter_meta();
			if ( ! empty( $meta['ability'] ) && is_string( $meta['ability'] ) ) {
				return $meta['ability'];
			}
		}
		return '';
	}

	/**
	 * Is this the execute meta-tool (input is in "parameters")? Recognised by the ability behind it, so a
	 * renamed tool is still recognised.
	 *
	 * @param string $tool_name Tool.
	 * @param mixed  $mcp_tool  Tool.
	 * @return bool
	 */
	private static function is_execute( $tool_name, $mcp_tool ) {
		return self::EXECUTE === self::ability_of( $mcp_tool ) || in_array( $tool_name, array( 'mcp-adapter-execute-ability', self::EXECUTE ), true );
	}

	/**
	 * Ability behind a tool call.
	 *
	 * @param array  $args      Arguments.
	 * @param string $tool_name Tool.
	 * @param mixed  $mcp_tool  Tool object.
	 * @return string Ability name or ''.
	 */
	public static function target( $args, $tool_name, $mcp_tool ) {
		if ( self::is_execute( $tool_name, $mcp_tool ) ) {
			return is_array( $args ) && isset( $args['ability_name'] ) && is_string( $args['ability_name'] ) ? $args['ability_name'] : '';
		}
		$a = self::ability_of( $mcp_tool );
		return '' !== $a ? $a : (string) $tool_name;
	}

	/**
	 * Start a call.
	 *
	 * @param string $kind    tool | resource | prompt.
	 * @param string $tool    Tool, resource URI or prompt name.
	 * @param string $ability Ability.
	 * @param mixed  $input   Input.
	 */
	private static function start( $kind, $tool, $ability, $input ) {
		self::$call    = array(
			't0'       => microtime( true ),
			'kind'     => $kind,
			'tool'     => (string) $tool,
			'ability'  => (string) $ability,
			'input'    => $input,
			'real'     => $input,
			'restored' => array(),
		);
		Masker::$count = 0;
	}

	/**
	 * Rule, placeholders, approvals and last checks for a call. Shared by tools, resources and prompts.
	 *
	 * @param string $ability Ability.
	 * @param mixed  $input   Input.
	 * @return mixed|\WP_Error Input with real values, or an error that stops the call.
	 */
	private static function check( $ability, $input ) {
		$decision = Policy::decide( $ability );
		if ( 'block' === $decision ) {
			self::log_now( 'blocked', __( 'Blocked by a rule', 'cartnorm-agent-guard' ) );
			/* translators: %s: ability name */
			return new \WP_Error( 'cartnorm_ag_blocked', sprintf( __( 'Agent Guard: the shop owner has not allowed "%s" for AI agents. Ask them to allow it in Tools → Agent Guard → What AI may do, or to do it in the admin.', 'cartnorm-agent-guard' ), $ability ) );
		}
		// Real values for placeholders the AI used.
		$restored = 0;
		$failed   = array();
		$map      = array();
		$input    = Tokens::restore( $input, $restored, $failed, $map );
		if ( $failed ) {
			self::log_now( 'error', __( 'Unknown or expired placeholder', 'cartnorm-agent-guard' ) );
			/* translators: %s: placeholder */
			return new \WP_Error( 'cartnorm_ag_token', sprintf( __( 'Agent Guard: the placeholder %s is unknown or expired (placeholders last 24 hours). Look the record up again to get a fresh one.', 'cartnorm-agent-guard' ), $failed[0] ) );
		}
		self::$call['restored'] = $map;
		self::$call['real']     = $input;
		if ( 'ask' === $decision ) {
			/**
			 * An action needs the owner's approval (Agent Guard Pro queues it).
			 *
			 * @param string|\WP_Error|null $held    Message for the AI when queued, WP_Error to refuse, null if nobody handles approvals.
			 * @param string                $ability Ability.
			 * @param mixed                 $input   Input with real values.
			 */
			$held = apply_filters( 'cartnorm_ag_ask', null, $ability, $input );
			if ( is_string( $held ) ) {
				self::log_now( 'held', __( 'Waiting for approval', 'cartnorm-agent-guard' ) );
				return new \WP_Error( 'cartnorm_ag_held', $held );
			}
			if ( is_wp_error( $held ) ) {
				self::log_now( 'blocked', $held->get_error_message() );
				return $held;
			}
			self::log_now( 'blocked', __( 'Needs approval, no approval queue', 'cartnorm-agent-guard' ) );
			/* translators: %s: ability name */
			return new \WP_Error( 'cartnorm_ag_ask', sprintf( __( 'Agent Guard: "%s" needs the shop owner\'s approval and cannot run automatically. Ask the owner to do it in the admin.', 'cartnorm-agent-guard' ), $ability ) );
		}
		/**
		 * Last check before an allowed call runs (limits, snapshots for undo). Return a WP_Error to stop it.
		 *
		 * @param true|\WP_Error $ok      OK.
		 * @param string         $ability Ability.
		 * @param mixed          $input   Input with real values.
		 */
		$ok = apply_filters( 'cartnorm_ag_before_run', true, $ability, $input );
		if ( is_wp_error( $ok ) ) {
			self::log_now( 'blocked', $ok->get_error_message() );
			return $ok;
		}
		return $input;
	}

	/**
	 * Before a tool runs.
	 *
	 * @param array|\WP_Error $args      Arguments.
	 * @param string          $tool_name Tool.
	 * @param mixed           $mcp_tool  Tool.
	 * @param mixed           $server    Server.
	 * @return array|\WP_Error
	 */
	public static function before( $args, $tool_name, $mcp_tool = null, $server = null ) {
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		if ( self::checked_at_entry( 'tool', $tool_name ) ) {
			return $args; // Rules applied and real values in place already.
		}
		$execute = self::is_execute( $tool_name, $mcp_tool );
		$ability = self::target( $args, $tool_name, $mcp_tool );
		$input   = $execute ? ( is_array( $args ) && isset( $args['parameters'] ) ? $args['parameters'] : null ) : $args;
		self::start( 'tool', $tool_name, $ability, $input );
		if ( '' === $ability ) {
			self::log_now( 'blocked', __( 'Unknown ability', 'cartnorm-agent-guard' ) );
			return new \WP_Error( 'cartnorm_ag_unknown', __( 'Agent Guard: say which ability to run (ability_name).', 'cartnorm-agent-guard' ) );
		}
		// Asking about an ability is answered only for abilities the AI may use.
		if ( self::INFO === $ability && is_array( $args ) && isset( $args['ability_name'] ) && is_string( $args['ability_name'] ) && 'block' === Policy::decide( $args['ability_name'] ) && 'yes' === Settings::get( 'hide_blocked' ) ) {
			self::log_now( 'blocked', __( 'Asked about a blocked ability', 'cartnorm-agent-guard' ) );
			return new \WP_Error( 'cartnorm_ag_blocked', __( 'Agent Guard: this ability is not available to AI agents on this site.', 'cartnorm-agent-guard' ) );
		}
		$real = self::check( $ability, $input );
		if ( is_wp_error( $real ) ) {
			return $real;
		}
		if ( $execute ) {
			$args['parameters'] = $real;
			return $args;
		}
		return $real;
	}

	/**
	 * After a tool ran: mask, log.
	 *
	 * @param mixed  $result    Result.
	 * @param array  $args      Arguments.
	 * @param string $tool_name Tool.
	 * @param mixed  $mcp_tool  Tool.
	 * @param mixed  $server    Server.
	 * @return mixed
	 */
	public static function after( $result, $args = array(), $tool_name = '', $mcp_tool = null, $server = null ) {
		if ( null === self::$call ) {
			self::start( 'tool', $tool_name, self::target( $args, $tool_name, $mcp_tool ), $args );
		}
		return self::finish( $result );
	}

	/**
	 * Mask a result, log the call, fire the after-run action.
	 *
	 * @param mixed $result Result.
	 * @param mixed $answer What goes back to the AI, when it is not the result itself (masked and returned).
	 * @return mixed
	 */
	private static function finish( $result, $answer = null ) {
		$masked = self::mask_result( $result );
		$error  = is_wp_error( $result ) || ( is_array( $result ) && ( ! empty( $result['isError'] ) || ( isset( $result['success'] ) && false === $result['success'] ) ) );
		$note   = is_wp_error( $masked ) ? $masked->get_error_message() : ( $error && is_array( $masked ) && isset( $masked['error'] ) && is_string( $masked['error'] ) ? $masked['error'] : '' );
		$call   = self::$call;
		$id     = Log::add(
			array(
				'tool'        => $call['tool'],
				'ability'     => $call['ability'],
				'decision'    => $error ? 'error' : 'allowed',
				'masked'      => Masker::$count,
				'duration_ms' => (int) round( ( microtime( true ) - $call['t0'] ) * 1000 ),
				'input'       => $call['input'],
				'note'        => $note,
			)
		);
		self::$call = null;
		/**
		 * After an AI call ran and was logged.
		 *
		 * @param int    $log_id  Log row.
		 * @param string $ability Ability.
		 * @param mixed  $input   Input with real values.
		 * @param mixed  $result  Raw result.
		 */
		do_action( 'cartnorm_ag_after_run', $id, $call['ability'], $call['real'], $result );
		if ( null !== $answer ) {
			self::$call = $call;
			$masked     = self::mask_result( $answer );
			self::$call = null;
		}
		Tokens::flush();
		return $masked;
	}

	/**
	 * Mask a result: restored real values back to their placeholders first (so an AI cannot use a
	 * placeholder to make the site echo the real value), then personal data by field and pattern.
	 *
	 * @param mixed $result Result.
	 * @return mixed
	 */
	private static function mask_result( $result ) {
		if ( 'off' === Masker::mode() ) {
			return $result;
		}
		// Every value this AI user knows only as a placeholder stays a placeholder, in this answer and
		// all later ones (e.g. a name it wrote into a product with a placeholder).
		$map = Tokens::known();
		if ( null !== self::$call ) {
			$map = array_merge( $map, (array) self::$call['restored'] );
		}
		$map = self::variants( $map );
		if ( is_wp_error( $result ) ) {
			$msg = self::remask_string( $result->get_error_message(), $map );
			return new \WP_Error( $result->get_error_code(), Masker::mask_text( $msg, 'strict' === Masker::mode() ) );
		}
		if ( $map ) {
			$result = self::remask( $result, $map );
		}
		return Masker::mask( $result );
	}

	/**
	 * Add the forms a value takes on the site: without accents, as a URL slug, HTML-escaped. Longest first.
	 *
	 * @param array $map value => placeholder.
	 * @return array
	 */
	private static function variants( array $map ) {
		$out = array();
		foreach ( $map as $value => $token ) {
			$value = trim( (string) $value );
			if ( mb_strlen( $value ) < 2 ) {
				continue;
			}
			$out[ $value ] = $token;
			if ( mb_strlen( $value ) >= 4 ) {
				foreach ( array( remove_accents( $value ), sanitize_title( $value ), esc_html( $value ), (string) wp_json_encode( $value ) ) as $v ) {
					$v = trim( $v, '"' );
					if ( mb_strlen( $v ) >= 4 && ! isset( $out[ $v ] ) ) {
						$out[ $v ] = $token;
					}
				}
			}
		}
		uksort(
			$out,
			function ( $a, $b ) {
				return strlen( (string) $b ) - strlen( (string) $a );
			}
		);
		return $out;
	}

	/**
	 * Replace restored values with their placeholders everywhere in a value.
	 *
	 * @param mixed $data Data.
	 * @param array $map  value => placeholder.
	 * @return mixed
	 */
	private static function remask( $data, array $map ) {
		if ( is_string( $data ) ) {
			return self::remask_string( $data, $map );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = self::remask( $v, $map );
			}
			return $data;
		}
		if ( $data instanceof \stdClass ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = self::remask( $v, $map );
			}
			return $data;
		}
		if ( is_object( $data ) && ! $data instanceof \WP_Error && 0 !== strpos( get_class( $data ), 'WP\\MCP\\' ) ) {
			return self::remask( json_decode( (string) wp_json_encode( $data ), true ), $map );
		}
		return $data;
	}

	/**
	 * Replace restored values in a string (longest first).
	 *
	 * @param string $s   String.
	 * @param array  $map value => placeholder.
	 * @return string
	 */
	private static function remask_string( $s, array $map ) {
		if ( ! $map || '' === $s ) {
			return $s;
		}
		foreach ( $map as $value => $token ) {
			$value = (string) $value;
			if ( false === stripos( $s, $value ) ) {
				continue;
			}
			if ( mb_strlen( $value ) >= 4 ) {
				// Anywhere, also inside other words ("x" . value . "x").
				$n = 0;
				$s = str_ireplace( $value, $token, $s, $n );
				Masker::$count += $n;
				continue;
			}
			// Short values only as whole words, so "Al" does not change "total".
			$n = 0;
			$r = preg_replace( '/(?<![\p{L}\p{N}])' . preg_quote( $value, '/' ) . '(?![\p{L}\p{N}])/iu', $token, $s, -1, $n );
			if ( null !== $r && $n ) {
				Masker::$count += $n;
				$s = $r;
			}
		}
		return $s;
	}

	/**
	 * Before a resource is read.
	 *
	 * @param array|\WP_Error $params   Parameters.
	 * @param string          $uri      URI.
	 * @param mixed           $resource Resource.
	 * @param mixed           $server   Server.
	 * @return array|\WP_Error
	 */
	public static function before_resource( $params, $uri = '', $resource = null, $server = null ) {
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		if ( self::checked_at_entry( 'resource', $uri ) ) {
			return $params;
		}
		$ability = self::ability_of( $resource );
		self::start( 'resource', $uri, '' !== $ability ? $ability : (string) $uri, $params );
		return self::check( self::$call['ability'], $params );
	}

	/**
	 * After a resource was read.
	 *
	 * @param mixed $contents Contents.
	 * @return mixed
	 */
	public static function after_resource( $contents ) {
		if ( null === self::$call ) {
			self::start( 'resource', '', '', null );
		}
		return self::finish( $contents );
	}

	/**
	 * Before a prompt is built.
	 *
	 * @param array|\WP_Error $arguments Arguments.
	 * @param string          $name      Prompt.
	 * @param mixed           $prompt    Prompt.
	 * @param mixed           $server    Server.
	 * @return array|\WP_Error
	 */
	public static function before_prompt( $arguments, $name = '', $prompt = null, $server = null ) {
		if ( is_wp_error( $arguments ) ) {
			return $arguments;
		}
		if ( self::checked_at_entry( 'prompt', $name ) ) {
			return $arguments;
		}
		$ability = self::ability_of( $prompt );
		self::start( 'prompt', $name, '' !== $ability ? $ability : (string) $name, $arguments );
		return self::check( self::$call['ability'], $arguments );
	}

	/**
	 * After a prompt was built.
	 *
	 * @param mixed $result Result.
	 * @return mixed
	 */
	public static function after_prompt( $result ) {
		if ( null === self::$call ) {
			self::start( 'prompt', '', '', null );
		}
		return self::finish( $result );
	}

	/**
	 * Hide blocked abilities in tools/list, resources/list and prompts/list.
	 *
	 * @param array  $items  Records.
	 * @param mixed  $server Server.
	 * @param string $kind   tool | resource | prompt.
	 * @return array
	 */
	private static function filter_list( $items, $server, $kind ) {
		if ( ! is_array( $items ) || 'yes' !== Settings::get( 'hide_blocked' ) || ! is_object( $server ) ) {
			return $items;
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				$out[] = $item;
				continue;
			}
			$component = null;
			if ( 'tool' === $kind && method_exists( $item, 'getName' ) && method_exists( $server, 'get_mcp_tool' ) ) {
				$component = $server->get_mcp_tool( $item->getName() );
			} elseif ( 'resource' === $kind && method_exists( $item, 'getUri' ) && method_exists( $server, 'get_mcp_resource' ) ) {
				$component = $server->get_mcp_resource( $item->getUri() );
			} elseif ( 'prompt' === $kind && method_exists( $item, 'getName' ) && method_exists( $server, 'get_mcp_prompt' ) ) {
				$component = $server->get_mcp_prompt( $item->getName() );
			}
			$ability = self::ability_of( $component );
			if ( '' !== $ability && 'block' === Policy::decide( $ability ) ) {
				continue;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Tools list.
	 *
	 * @param array $items  Records.
	 * @param mixed $server Server.
	 * @return array
	 */
	public static function list_tools( $items, $server = null ) {
		return self::filter_list( $items, $server, 'tool' );
	}

	/**
	 * Resources list.
	 *
	 * @param array $items  Records.
	 * @param mixed $server Server.
	 * @return array
	 */
	public static function list_resources( $items, $server = null ) {
		return self::filter_list( $items, $server, 'resource' );
	}

	/**
	 * Prompts list.
	 *
	 * @param array $items  Records.
	 * @param mixed $server Server.
	 * @return array
	 */
	public static function list_prompts( $items, $server = null ) {
		return self::filter_list( $items, $server, 'prompt' );
	}

	/**
	 * Don't show blocked abilities to the AI when it discovers what it can do.
	 *
	 * @param bool        $include Include.
	 * @param \WP_Ability $ability Ability.
	 * @return bool
	 */
	public static function hide_blocked( $include, $ability ) {
		if ( ! $include || null === self::$call || 'yes' !== Settings::get( 'hide_blocked' ) ) {
			return $include;
		}
		if ( self::DISCOVER !== self::$call['ability'] && false === strpos( self::$call['tool'], 'discover' ) ) {
			return $include;
		}
		return 'block' !== Policy::decide( $ability->get_name() );
	}

	/**
	 * Log a call that ends before running.
	 *
	 * @param string $decision Decision.
	 * @param string $note     Note.
	 */
	private static function log_now( $decision, $note ) {
		if ( null === self::$call ) {
			return;
		}
		Log::add(
			array(
				'tool'        => self::$call['tool'],
				'ability'     => self::$call['ability'],
				'decision'    => $decision,
				'masked'      => 0,
				'duration_ms' => (int) round( ( microtime( true ) - self::$call['t0'] ) * 1000 ),
				'input'       => self::$call['input'],
				'note'        => $note,
			)
		);
		self::$call = null;
	}
}
