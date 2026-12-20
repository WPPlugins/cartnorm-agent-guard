<?php
/**
 * Reversible placeholders for personal data: the AI sees [[email_3f9a1c0b2d7e4a91]] instead of the address.
 * The same value gets the same placeholder for the same user, so the AI can still tell customers apart.
 * When the AI uses a placeholder in an action (e.g. a note to that customer), the real value is put back
 * on the server. Placeholders belong to the WordPress user the AI connects as and expire after 24 hours.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Tokens.
 */
final class Tokens {

	const TTL     = DAY_IN_SECONDS;
	const PATTERN = '/\[\[([a-z]{2,8})_([a-f0-9]{16})\]\]/';

	/**
	 * Placeholders created in this request (written in one go at the end).
	 *
	 * @var array token => row
	 */
	private static $pending = array();

	/**
	 * Placeholder for a value.
	 *
	 * @param string $kind  email | phone | name | address | postcode | company | ip | iban | card | text.
	 * @param string $value Value.
	 * @return string "[[kind_hex]]"
	 */
	public static function for_value( $kind, $value ) {
		$value = (string) $value;
		$user  = get_current_user_id();
		$hash  = hash_hmac( 'sha256', $kind . '|' . $value, wp_salt( 'auth' ) . '|' . $user );
		$token = $kind . '_' . substr( $hash, 0, 16 );
		if ( ! isset( self::$pending[ $user . '|' . $token ] ) ) {
			self::$pending[ $user . '|' . $token ] = array(
				'token'      => $token,
				'user_id'    => $user,
				'kind'       => $kind,
				'value'      => $value,
				'hash'       => $hash,
				'expires_at' => time() + self::TTL,
			);
		}
		return '[[' . $token . ']]';
	}

	/**
	 * Store the placeholders of this request.
	 */
	public static function flush() {
		global $wpdb;
		if ( ! self::$pending ) {
			return;
		}
		$table = Install::token_table();
		foreach ( self::$pending as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, upsert.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (token, user_id, kind, value, hash, expires_at) VALUES (%s, %d, %s, %s, %s, %d) ON DUPLICATE KEY UPDATE expires_at = VALUES(expires_at)', $table, $row['token'], $row['user_id'], $row['kind'], $row['value'], $row['hash'], $row['expires_at'] ) );
		}
		self::$pending = array();
	}

	/**
	 * Real value of a placeholder (only for the user it was made for, while valid).
	 *
	 * @param string $token Token without brackets.
	 * @return string|null
	 */
	public static function resolve( $token ) {
		global $wpdb;
		$user = get_current_user_id();
		if ( isset( self::$pending[ $user . '|' . $token ] ) ) {
			return self::$pending[ $user . '|' . $token ]['value'];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, primary key lookup.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT kind, value, hash FROM %i WHERE user_id = %d AND token = %s AND expires_at > %d', Install::token_table(), $user, $token, time() ) );
		if ( ! $row ) {
			return null;
		}
		// The stored value must still produce this placeholder (integrity, and no mix-up between values).
		$hash = hash_hmac( 'sha256', $row->kind . '|' . $row->value, wp_salt( 'auth' ) . '|' . $user );
		return hash_equals( (string) $row->hash, $hash ) && 0 === strpos( $token, $row->kind . '_' . substr( $hash, 0, 16 ) ) ? (string) $row->value : null;
	}

	/**
	 * Put real values back into input data.
	 *
	 * @param mixed $data   Data.
	 * @param int   $count  Replacements (by reference).
	 * @param array $failed Unknown or expired placeholders (by reference).
	 * @param array $map    Real value => placeholder for every restored value (by reference).
	 * @return mixed
	 */
	public static function restore( $data, &$count = 0, &$failed = array(), &$map = array() ) {
		if ( is_string( $data ) ) {
			return preg_replace_callback(
				self::PATTERN,
				function ( $m ) use ( &$count, &$failed, &$map ) {
					$v = self::resolve( $m[1] . '_' . $m[2] );
					if ( null === $v ) {
						$failed[] = $m[0];
						return $m[0];
					}
					++$count;
					$map[ $v ] = $m[0];
					return $v;
				},
				$data
			);
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = self::restore( $v, $count, $failed, $map );
			}
			return $data;
		}
		if ( $data instanceof \stdClass ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = self::restore( $v, $count, $failed, $map );
			}
		}
		return $data;
	}

	/**
	 * Every value the current AI user has seen as a placeholder (still valid), as value => placeholder.
	 * Used to keep those values out of later answers too.
	 *
	 * @param int $limit Most recent N.
	 * @return array
	 */
	public static function known( $limit = 3000 ) {
		global $wpdb;
		$user = get_current_user_id();
		$out  = array();
		if ( ! $user ) {
			return $out;
		}
		static $cache = array();
		if ( ! isset( $cache[ $user ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
			$rows           = $wpdb->get_results( $wpdb->prepare( 'SELECT token, value FROM %i WHERE user_id = %d AND expires_at > %d ORDER BY expires_at DESC LIMIT %d', Install::token_table(), $user, time(), (int) $limit ) );
			$cache[ $user ] = array();
			foreach ( $rows as $r ) {
				$cache[ $user ][ (string) $r->value ] = '[[' . $r->token . ']]';
			}
		}
		$out = $cache[ $user ];
		foreach ( self::$pending as $row ) {
			if ( (int) $row['user_id'] === $user ) {
				$out[ (string) $row['value'] ] = '[[' . $row['token'] . ']]';
			}
		}
		return $out;
	}

	/**
	 * Forget placeholders made in this request without storing them (previews in the admin).
	 */
	public static function discard() {
		self::$pending = array();
	}

	/**
	 * Delete expired placeholders.
	 */
	public static function cleanup() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d', Install::token_table(), time() ) );
	}
}
