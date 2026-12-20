<?php
/**
 * Activity log: one row per AI tool call (who, which client, which ability, decision, how many values were
 * masked, how long it took). Inputs are stored masked and shortened. Old rows are removed daily.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Log.
 */
final class Log {

	/**
	 * Add a row.
	 *
	 * @param array $row tool, ability, decision, masked, duration_ms, input, note, extra.
	 * @return int Row ID.
	 */
	public static function add( array $row ) {
		global $wpdb;
		$input = '';
		if ( 'yes' === Settings::get( 'log_inputs' ) && isset( $row['input'] ) ) {
			$before        = Masker::$count;
			$input         = (string) wp_json_encode( Masker::mask( $row['input'] ) );
			Masker::$count = $before; // Masking for the log does not count as masking for the AI.
			$input         = mb_substr( $input, 0, 2000 );
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : ( defined( 'WP_CLI' ) && WP_CLI ? 'WP-CLI (STDIO)' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->insert(
			Install::log_table(),
			array(
				'created_at'  => time(),
				'user_id'     => get_current_user_id(),
				'client'      => mb_substr( isset( $row['client'] ) ? (string) $row['client'] : $ua, 0, 120 ),
				'tool'        => mb_substr( (string) ( isset( $row['tool'] ) ? $row['tool'] : '' ), 0, 191 ),
				'ability'     => mb_substr( (string) ( isset( $row['ability'] ) ? $row['ability'] : '' ), 0, 191 ),
				'decision'    => (string) ( isset( $row['decision'] ) ? $row['decision'] : '' ),
				'masked'      => (int) ( isset( $row['masked'] ) ? $row['masked'] : 0 ),
				'duration_ms' => (int) ( isset( $row['duration_ms'] ) ? $row['duration_ms'] : 0 ),
				'input'       => $input,
				'note'        => mb_substr( (string) ( isset( $row['note'] ) ? $row['note'] : '' ), 0, 255 ),
				'extra'       => isset( $row['extra'] ) ? (string) wp_json_encode( $row['extra'] ) : '',
			)
		);
		$id = (int) $wpdb->insert_id;
		/**
		 * A row was added to the activity log.
		 *
		 * @param int   $id  Row ID.
		 * @param array $row tool, ability, decision, masked, duration_ms, input, note, extra.
		 */
		do_action( 'cartnorm_ag_logged', $id, $row );
		return $id;
	}

	/**
	 * Update a row's extra data (e.g. undo snapshot, approval state).
	 *
	 * @param int   $id    Row.
	 * @param array $extra Extra.
	 */
	public static function set_extra( $id, array $extra ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->update( Install::log_table(), array( 'extra' => (string) wp_json_encode( $extra ) ), array( 'id' => (int) $id ) );
	}

	/**
	 * Recent rows.
	 *
	 * @param array $args limit, offset, decision, ability.
	 * @return array
	 */
	public static function recent( array $args = array() ) {
		global $wpdb;
		$args  = wp_parse_args( $args, array( 'limit' => 50, 'offset' => 0, 'decision' => '', 'ability' => '' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( %s = '' OR decision = %s ) AND ( %s = '' OR ability = %s ) ORDER BY id DESC LIMIT %d OFFSET %d",
				Install::log_table(),
				(string) $args['decision'],
				(string) $args['decision'],
				(string) $args['ability'],
				(string) $args['ability'],
				(int) $args['limit'],
				(int) $args['offset']
			)
		);
	}

	/**
	 * One row.
	 *
	 * @param int $id Row.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Install::log_table(), (int) $id ) );
	}

	/**
	 * Counts per decision for the last N days.
	 *
	 * @param int $days Days.
	 * @return array decision => count
	 */
	public static function counts( $days = 7 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table, small grouped query.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT decision, COUNT(*) AS n, SUM(masked) AS m FROM %i WHERE created_at > %d GROUP BY decision', Install::log_table(), time() - $days * DAY_IN_SECONDS ) );
		$out  = array( 'allowed' => 0, 'blocked' => 0, 'held' => 0, 'error' => 0, 'masked' => 0 );
		foreach ( (array) $rows as $r ) {
			$out[ $r->decision ] = (int) $r->n;
			$out['masked']      += (int) $r->m;
		}
		return $out;
	}

	/**
	 * Delete rows older than the setting.
	 */
	public static function cleanup() {
		global $wpdb;
		$days = max( 1, (int) Settings::get( 'log_days' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %d', Install::log_table(), time() - $days * DAY_IN_SECONDS ) );
	}
}
