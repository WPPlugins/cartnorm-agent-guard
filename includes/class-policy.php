<?php
/**
 * Rules: what an AI may run. Each ability is allowed, needs approval ("ask") or is blocked. Without an own
 * rule, abilities marked read-only are allowed and everything that changes data follows the default
 * (blocked until the owner decides).
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Policy.
 */
final class Policy {

	/**
	 * Abilities of the MCP Adapter itself (discovery / info): always allowed; the real check happens on the
	 * ability that execute-ability runs.
	 */
	const META = array( 'mcp-adapter/discover-abilities', 'mcp-adapter/get-ability-info', 'mcp-adapter/execute-ability' );

	/**
	 * Annotations of an ability (readonly / destructive / idempotent).
	 *
	 * @param string $name Ability.
	 * @return array
	 */
	public static function annotations( $name ) {
		$ability = function_exists( 'wp_get_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( ! $ability ) {
			return array();
		}
		$meta = (array) $ability->get_meta();
		return isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
	}

	/**
	 * Does the ability only read?
	 *
	 * @param string $name Ability.
	 * @return bool
	 */
	public static function is_readonly( $name ) {
		$a = self::annotations( $name );
		return ! empty( $a['readonly'] );
	}

	/**
	 * Is the ability marked destructive (deletes, changes status, overwrites)?
	 *
	 * @param string $name Ability.
	 * @return bool
	 */
	public static function is_destructive( $name ) {
		$a = self::annotations( $name );
		return ! empty( $a['destructive'] );
	}

	/**
	 * The rule that applies when the owner set none.
	 *
	 * @param string $name Ability.
	 * @return string allow | ask | block
	 */
	public static function default_for( $name ) {
		if ( in_array( $name, self::META, true ) || self::is_readonly( $name ) ) {
			return 'allow';
		}
		$d = (string) Settings::get( 'default_write' );
		return in_array( $d, array( 'allow', 'ask', 'block' ), true ) ? $d : 'block';
	}

	/**
	 * Decision for an ability.
	 *
	 * @param string $name Ability.
	 * @return string allow | ask | block
	 */
	public static function decide( $name ) {
		if ( in_array( $name, self::META, true ) ) {
			return 'allow';
		}
		$rules = (array) Settings::get( 'rules' );
		$rule  = isset( $rules[ $name ] ) && in_array( $rules[ $name ], array( 'allow', 'ask', 'block' ), true ) ? $rules[ $name ] : self::default_for( $name );
		/**
		 * Decision for an ability called by an AI agent.
		 *
		 * @param string $rule allow | ask | block.
		 * @param string $name Ability.
		 */
		$rule = (string) apply_filters( 'cartnorm_ag_decision', $rule, $name );
		return in_array( $rule, array( 'allow', 'ask', 'block' ), true ) ? $rule : 'block';
	}

	/**
	 * All abilities an AI could reach through MCP (public for the default server), for the rules screen.
	 *
	 * @return array name => { label, description, readonly, destructive, category, rule, default }
	 */
	public static function catalog() {
		$out = array();
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return $out;
		}
		foreach ( wp_get_abilities() as $ability ) {
			$name = $ability->get_name();
			if ( in_array( $name, self::META, true ) ) {
				continue;
			}
			$meta = (array) $ability->get_meta();
			$mcp  = isset( $meta['mcp'] ) && is_array( $meta['mcp'] ) ? $meta['mcp'] : array();
			$pub  = array_key_exists( 'public', $mcp ) && null !== $mcp['public'] ? (bool) $mcp['public'] : ! empty( $meta['public'] );
			if ( ! $pub ) {
				continue;
			}
			$ann          = isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ? $meta['annotations'] : array();
			$rules        = (array) Settings::get( 'rules' );
			$out[ $name ] = array(
				'label'       => (string) $ability->get_label(),
				'description' => (string) $ability->get_description(),
				'readonly'    => ! empty( $ann['readonly'] ),
				'destructive' => ! empty( $ann['destructive'] ),
				'category'    => method_exists( $ability, 'get_category' ) ? (string) $ability->get_category() : '',
				'rule'        => isset( $rules[ $name ] ) ? (string) $rules[ $name ] : '',
				'default'     => self::default_for( $name ),
			);
		}
		ksort( $out );
		return $out;
	}
}
