<?php
/**
 * Settings (one option) with safe defaults: read-only until the owner allows more.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
final class Settings {

	const OPTION = 'cartnorm_ag_settings';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'rules'         => array(),     // ability name => allow | ask | block (missing = default by annotations).
			'default_write' => 'block',     // Abilities that change something and have no own rule: block | allow | ask.
			'mask'          => 'standard',  // strict | standard | off.
			'mask_keep'     => array( 'city', 'country', 'state' ), // Keys kept in standard mode.
			'log_days'      => 30,
			'log_inputs'    => 'yes',       // Store masked inputs in the activity log.
			'hide_blocked'  => 'yes',       // Hide blocked abilities from the AI's discovery.
			'remove_data'   => 'no',
		);
	}

	/**
	 * All settings.
	 *
	 * @return array
	 */
	public static function all() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		/**
		 * Filter a setting.
		 *
		 * @param mixed  $value Value.
		 * @param string $key   Key.
		 */
		return apply_filters( 'cartnorm_ag_setting', isset( $all[ $key ] ) ? $all[ $key ] : null, $key );
	}

	/**
	 * Save some settings.
	 *
	 * @param array $values Clean values.
	 */
	public static function update( array $values ) {
		update_option( self::OPTION, array_merge( (array) get_option( self::OPTION, array() ), $values ), false );
	}
}
