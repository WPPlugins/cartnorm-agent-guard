<?php
/**
 * Install: activity log and token tables, daily cleanup.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Install.
 */
final class Install {

	const OPTION_DB = 'cartnorm_ag_db_version';
	const OPTION_ERROR    = 'cartnorm_ag_install_error';
	const RETRY_TRANSIENT = 'cartnorm_ag_install_retry';
	const RETRY_EVERY     = 600;
	const RETRY_ACTION    = 'cartnorm_ag_install_retry';
	const CRON      = 'cartnorm_ag_cleanup';

	/**
	 * Activation.
	 *
	 * @param bool $network Network-wide.
	 */
	public static function activate( $network = false ) {
		if ( is_multisite() && $network ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog ) {
				switch_to_blog( $blog );
				self::install();
				restore_current_blog();
			}
			return;
		}
		self::install();
	}

	/**
	 * Deactivation: stop the cleanup job (data stays).
	 *
	 * @param bool $network Network-wide.
	 */
	public static function deactivate( $network = false ) {
		if ( is_multisite() && $network ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $blog ) {
				switch_to_blog( $blog );
				wp_clear_scheduled_hook( self::CRON );
				self::reduce_agent_roles();
				restore_current_blog();
			}
			return;
		}
		wp_clear_scheduled_hook( self::CRON );
		self::reduce_agent_roles();
	}

	/**
	 * While Agent Guard is not active nothing checks what AI users do, so their roles may only read.
	 * Activation restores the presets (Connect::maybe_sync_roles).
	 */
	public static function reduce_agent_roles() {
		foreach ( array( 'read', 'content', 'shop' ) as $preset ) {
			$role = get_role( 'cartnorm_ai_agent_' . $preset );
			if ( ! $role ) {
				continue;
			}
			foreach ( array_keys( $role->capabilities ) as $cap ) {
				if ( 'read' !== $cap ) {
					$role->remove_cap( $cap );
				}
			}
		}
		delete_option( 'cartnorm_ag_roles_version' );
	}

	/**
	 * Hook for the retry button. The notice itself is added by maybe_upgrade() only while tables are missing.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::RETRY_ACTION, array( __CLASS__, 'handle_retry' ) );
	}

	/**
	 * Whether the tables are installed and current.
	 *
	 * @return bool
	 */
	public static function ready() {
		return (int) get_option( self::OPTION_DB, 0 ) >= CARTNORM_AG_DB_VERSION;
	}

	/**
	 * Install or upgrade when the stored DB version is behind. After a failure, retried at most every
	 * RETRY_EVERY seconds so a database that refuses CREATE is not hit on every request.
	 *
	 * @return bool Whether the tables are ready.
	 */
	public static function maybe_upgrade() {
		if ( self::ready() ) {
			return true;
		}
		// Only while the tables are missing does the plugin add an admin notice.
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		if ( get_transient( self::RETRY_TRANSIENT ) ) {
			return false;
		}
		return self::install();
	}

	/**
	 * Log table.
	 *
	 * @return string
	 */
	public static function log_table() {
		global $wpdb;
		return $wpdb->prefix . 'cartnorm_ag_log';
	}

	/**
	 * Token table.
	 *
	 * @return string
	 */
	public static function token_table() {
		global $wpdb;
		return $wpdb->prefix . 'cartnorm_ag_tokens';
	}

	/**
	 * Create / update tables, then verify them. The DB version is stored only when every table and column
	 * exists, so a failed creation is retried instead of being taken for done.
	 *
	 * @return bool Whether every table and column exists afterwards.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$log     = self::log_table();
		$tok     = self::token_table();
		if ( (int) get_option( self::OPTION_DB, 0 ) < 2 ) {
			// Placeholders of version 1 (shorter, other key) are short-lived: start the table fresh.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- own table.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $tok ) );
		}
		dbDelta(
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  client varchar(120) NOT NULL DEFAULT '',
  tool varchar(191) NOT NULL DEFAULT '',
  ability varchar(191) NOT NULL DEFAULT '',
  decision varchar(20) NOT NULL DEFAULT '',
  masked int(10) unsigned NOT NULL DEFAULT 0,
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  input longtext NOT NULL,
  note varchar(255) NOT NULL DEFAULT '',
  extra longtext NOT NULL,
  PRIMARY KEY  (id),
  KEY created (created_at),
  KEY ability (ability(100)),
  KEY decision (decision)
) {$charset};
CREATE TABLE {$tok} (
  token varchar(30) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(20) NOT NULL DEFAULT '',
  value text NOT NULL,
  hash char(64) NOT NULL DEFAULT '',
  expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (user_id,token),
  KEY expires (expires_at)
) {$charset};"
		);
		$db_error = (string) $wpdb->last_error; // Before verify() runs its own queries.
		$missing  = self::verify();
		if ( $missing ) {
			update_option(
				self::OPTION_ERROR,
				array(
					'missing' => $missing,
					'db'      => sanitize_text_field( $db_error ),
					'time'    => time(),
				),
				false
			);
			set_transient( self::RETRY_TRANSIENT, 1, self::RETRY_EVERY );
			return false;
		}
		delete_option( self::OPTION_ERROR );
		delete_transient( self::RETRY_TRANSIENT );
		update_option( self::OPTION_DB, CARTNORM_AG_DB_VERSION, true ); // Autoloaded: read on every request.
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
		return true;
	}

	/**
	 * Expected tables and the columns each must have.
	 *
	 * @return array<string, string[]> Full table name => column names.
	 */
	public static function schema() {
		return array(
			self::log_table()   => array( 'id', 'created_at', 'user_id', 'client', 'tool', 'ability', 'decision', 'masked', 'duration_ms', 'input', 'note', 'extra' ),
			self::token_table() => array( 'token', 'user_id', 'kind', 'value', 'hash', 'expires_at' ),
		);
	}

	/**
	 * Check that every table and column exists.
	 *
	 * @return string[] Missing items ("table" or "table.column"); empty when complete.
	 */
	public static function verify() {
		global $wpdb;
		$missing = array();
		foreach ( self::schema() as $table => $columns ) {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check during install.
			if ( $exists !== $table ) {
				$missing[] = $table;
				continue;
			}
			$have = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check during install.
			foreach ( array_diff( $columns, (array) $have ) as $column ) {
				$missing[] = $table . '.' . $column;
			}
		}
		return $missing;
	}

	/**
	 * Notice for administrators while the tables are missing: Plugins screen, dashboard and our screen.
	 */
	public static function notice() {
		if ( self::ready() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! ( in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) || false !== strpos( (string) $screen->id, 'cartnorm-agent-guard' ) ) ) {
			return;
		}
		$error   = get_option( self::OPTION_ERROR );
		$missing = is_array( $error ) && ! empty( $error['missing'] ) ? implode( ', ', array_map( 'strval', (array) $error['missing'] ) ) : '';
		$db      = is_array( $error ) && ! empty( $error['db'] ) ? (string) $error['db'] : '';
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Cartnorm Agent Guard could not create its database tables.', 'cartnorm-agent-guard' ) . '</strong> ';
		echo esc_html__( 'AI agents can only read until the tables exist. Please make sure the database user is allowed to create and alter tables, then try again.', 'cartnorm-agent-guard' ) . '</p>';
		if ( '' !== $missing ) {
			/* translators: %s: list of missing database tables or columns. */
			echo '<p>' . esc_html( sprintf( __( 'Missing: %s', 'cartnorm-agent-guard' ), $missing ) ) . '</p>';
		}
		if ( '' !== $db ) {
			/* translators: %s: database error message. */
			echo '<p>' . esc_html( sprintf( __( 'Database error: %s', 'cartnorm-agent-guard' ), $db ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::RETRY_ACTION ) . '" />';
		wp_nonce_field( self::RETRY_ACTION );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Try again', 'cartnorm-agent-guard' ) . '</button></p></form></div>';
	}

	/**
	 * "Try again" button.
	 */
	public static function handle_retry() {
		check_admin_referer( self::RETRY_ACTION );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cartnorm-agent-guard' ) );
		}
		self::install();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'plugins.php' ) );
		exit;
	}
}
