<?php
/**
 * Settings screen: Tools → Agent Guard (also linked from WooCommerce). Tabs: Overview, Abilities, Privacy,
 * Connect an AI, Activity, Settings. Every form posts to admin-post.php with a nonce and manage_options.
 *
 * @package Cartnorm\AgentGuard
 */

namespace Cartnorm\AgentGuard\Admin;

use Cartnorm\AgentGuard\Connect;
use Cartnorm\AgentGuard\Log;
use Cartnorm\AgentGuard\Masker;
use Cartnorm\AgentGuard\Plugin;
use Cartnorm\AgentGuard\Policy;
use Cartnorm\AgentGuard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin.
 */
final class Admin {

	const SLUG = 'cartnorm-agent-guard';
	const CAP  = 'manage_options';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_cartnorm_ag_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_cartnorm_ag_action', array( __CLASS__, 'action' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'plugins_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CARTNORM_AG_FILE ), array( __CLASS__, 'links' ) );
	}

	/**
	 * Menu: under Tools (WordPress sites) — shown in the WooCommerce menu too when WooCommerce is active.
	 */
	public static function menu() {
		add_management_page( __( 'Agent Guard', 'cartnorm-agent-guard' ), __( 'Agent Guard', 'cartnorm-agent-guard' ), self::CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Plugins screen link.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'cartnorm-agent-guard' ) . '</a>' );
		return $links;
	}

	/**
	 * Plugins screen: what is missing (only there).
	 */
	public static function plugins_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( ! function_exists( 'wp_register_ability' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Cartnorm Agent Guard needs WordPress 6.9 or newer (Abilities API).', 'cartnorm-agent-guard' ) . '</p></div>';
		}
	}

	/**
	 * Assets.
	 */
	public static function assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, self::SLUG ) ) {
			wp_enqueue_style( 'cartnorm-ag-admin', CARTNORM_AG_URL . 'assets/css/admin.css', array(), CARTNORM_AG_VERSION );
			wp_enqueue_script( 'cartnorm-ag-admin', CARTNORM_AG_URL . 'assets/js/admin.js', array(), CARTNORM_AG_VERSION, true );
			wp_add_inline_script( 'cartnorm-ag-admin', 'window.cartnormAg = ' . wp_json_encode( array( 'copied' => __( 'Copied', 'cartnorm-agent-guard' ) ) ) . ';', 'before' );
		}
	}

	/**
	 * Screen URL.
	 *
	 * @param string $tab  Tab.
	 * @param array  $args Args.
	 * @return string
	 */
	public static function url( $tab = '', array $args = array() ) {
		$q = array( 'page' => self::SLUG );
		if ( '' !== $tab ) {
			$q['tab'] = $tab;
		}
		return add_query_arg( array_merge( $q, $args ), admin_url( 'tools.php' ) );
	}

	/**
	 * Tabs.
	 *
	 * @return array
	 */
	public static function tabs() {
		$tabs = array(
			'overview'  => __( 'Overview', 'cartnorm-agent-guard' ),
			'abilities' => __( 'What AI may do', 'cartnorm-agent-guard' ),
			'privacy'   => __( 'Customer data', 'cartnorm-agent-guard' ),
			'connect'   => __( 'Connect an AI', 'cartnorm-agent-guard' ),
			'activity'  => __( 'Activity', 'cartnorm-agent-guard' ),
			'settings'  => __( 'Settings', 'cartnorm-agent-guard' ),
		);
		/**
		 * Tabs (add-ons add theirs; render with cartnorm_ag_admin_tab_{slug}).
		 *
		 * @param array $tabs Tabs.
		 */
		return (array) apply_filters( 'cartnorm_ag_admin_tabs', $tabs );
	}

	/**
	 * Remember a result text for the next screen.
	 *
	 * @param string $text Text.
	 * @param bool   $ok   Success.
	 * @param array  $data Extra data (e.g. a new password shown once).
	 */
	public static function flash( $text, $ok = true, array $data = array() ) {
		set_transient( 'cartnorm_ag_flash_' . get_current_user_id(), array( 'text' => (string) $text, 'ok' => (bool) $ok, 'data' => $data ), 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Read and clear the flash.
	 *
	 * @return array|null
	 */
	private static function take_flash() {
		$f = get_transient( 'cartnorm_ag_flash_' . get_current_user_id() );
		delete_transient( 'cartnorm_ag_flash_' . get_current_user_id() );
		return is_array( $f ) ? $f : null;
	}

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$tabs = self::tabs();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		echo '<div class="wrap cartnorm-ag"><h1>' . esc_html__( 'Agent Guard', 'cartnorm-agent-guard' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="%1$s" class="nav-tab%2$s">%3$s</a>', esc_url( self::url( $slug ) ), $slug === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</nav>';
		$flash = self::take_flash();
		if ( $flash ) {
			printf( '<div class="notice %1$s"><p>%2$s</p></div>', $flash['ok'] ? 'notice-success' : 'notice-warning', esc_html( $flash['text'] ) );
		}
		if ( ! function_exists( 'wp_register_ability' ) ) {
			echo '<div class="cartnorm-ag-card"><p>' . esc_html__( 'Agent Guard needs WordPress 6.9 or newer, where AI agents reach the site through the Abilities API. Please update WordPress.', 'cartnorm-agent-guard' ) . '</p></div></div>';
			return;
		}
		switch ( $tab ) {
			case 'abilities':
				self::tab_abilities();
				break;
			case 'privacy':
				self::tab_privacy();
				break;
			case 'connect':
				self::tab_connect( $flash );
				break;
			case 'activity':
				self::tab_activity();
				break;
			case 'settings':
				self::tab_settings();
				break;
			case 'overview':
				self::tab_overview();
				break;
			default:
				/**
				 * Render an add-on tab.
				 */
				do_action( 'cartnorm_ag_admin_tab_' . $tab );
		}
		echo '</div>';
	}

	/**
	 * Form start.
	 *
	 * @param string $tab Tab.
	 */
	private static function open( $tab ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cartnorm_ag_save" /><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
		wp_nonce_field( 'cartnorm_ag_save' );
	}

	/**
	 * Form end.
	 *
	 * @param string $label Button.
	 */
	private static function close( $label = '' ) {
		submit_button( '' !== $label ? $label : __( 'Save changes', 'cartnorm-agent-guard' ) );
		echo '</form>';
	}

	/**
	 * Action button.
	 *
	 * @param string $do     Action.
	 * @param string $label  Label.
	 * @param string $class  Class.
	 * @param array  $hidden Fields.
	 */
	public static function button( $do, $label, $class = 'button', array $hidden = array() ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cartnorm-ag-inline"><input type="hidden" name="action" value="cartnorm_ag_action" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
		foreach ( $hidden as $k => $v ) {
			echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '" />';
		}
		wp_nonce_field( 'cartnorm_ag_action' );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Health checks.
	 *
	 * @return array List of { status, title, text, tab }.
	 */
	public static function checks() {
		$out = array();
		$c   = function ( $status, $title, $text, $tab ) {
			return compact( 'status', 'title', 'text', 'tab' );
		};
		if ( Plugin::adapter_active() ) {
			/* translators: %s: version */
			$out[] = $c( 'ok', __( 'MCP Adapter', 'cartnorm-agent-guard' ), sprintf( __( 'Active (version %s). AI clients connect through it; Agent Guard checks every call.', 'cartnorm-agent-guard' ), defined( 'WP_MCP_VERSION' ) ? WP_MCP_VERSION : '?' ), 'connect' );
		} else {
			$out[] = $c( 'todo', __( 'MCP Adapter', 'cartnorm-agent-guard' ), __( 'Install and activate the official "MCP Adapter" plugin (Plugins → Add New). Without it no AI can connect.', 'cartnorm-agent-guard' ), 'connect' );
		}
		if ( ! is_ssl() && 'local' !== wp_get_environment_type() ) {
			$out[] = $c( 'warn', __( 'HTTPS', 'cartnorm-agent-guard' ), __( 'Your site does not use HTTPS. AI clients send the password with every request, so connect them only over HTTPS.', 'cartnorm-agent-guard' ), 'connect' );
		}
		$agents = Connect::agents();
		if ( $agents ) {
			/* translators: %d: number of users */
			$out[] = $c( 'ok', __( 'AI users', 'cartnorm-agent-guard' ), sprintf( _n( '%d AI user with limited rights.', '%d AI users with limited rights.', count( $agents ), 'cartnorm-agent-guard' ), count( $agents ) ), 'connect' );
		} else {
			$out[] = $c( 'todo', __( 'AI users', 'cartnorm-agent-guard' ), __( 'Create a separate user for the AI, so it never works with your administrator account.', 'cartnorm-agent-guard' ), 'connect' );
		}
		$admins = Connect::admins_with_app_passwords();
		if ( $admins ) {
			/* translators: %s: logins */
			$out[] = $c( 'warn', __( 'Administrator passwords for apps', 'cartnorm-agent-guard' ), sprintf( __( 'These administrators have application passwords: %s. If an AI uses one, it has full rights (your rules still apply). Prefer an AI user.', 'cartnorm-agent-guard' ), implode( ', ', $admins ) ), 'connect' );
		}
		$mode = Masker::mode();
		$out[] = 'off' === $mode
			? $c( 'warn', __( 'Customer data', 'cartnorm-agent-guard' ), __( 'Masking is off: names, e-mails and addresses go to the AI as they are.', 'cartnorm-agent-guard' ), 'privacy' )
			: $c( 'ok', __( 'Customer data', 'cartnorm-agent-guard' ), 'strict' === $mode ? __( 'Strict: names, e-mails, phones and addresses in known fields, cities, countries and customer notes are masked. Names typed into other free text may not be recognised.', 'cartnorm-agent-guard' ) : __( 'Names, e-mails, phones and addresses in known fields are masked; cities and countries stay for reports. Names typed into free text may not be recognised.', 'cartnorm-agent-guard' ), 'privacy' );
		$write = 0;
		foreach ( Policy::catalog() as $a ) {
			if ( ! $a['readonly'] && 'allow' === ( '' !== $a['rule'] ? $a['rule'] : $a['default'] ) ) {
				++$write;
			}
		}
		/* translators: %d: number of abilities */
		$out[] = $write ? $c( 'info', __( 'Changes by AI', 'cartnorm-agent-guard' ), sprintf( _n( 'AI may run %d action that changes data.', 'AI may run %d actions that change data.', $write, 'cartnorm-agent-guard' ), $write ), 'abilities' ) : $c( $admins ? 'warn' : 'ok', __( 'Changes by AI', 'cartnorm-agent-guard' ), $admins ? __( 'Actions that change data are blocked for AI clients connected through the MCP Adapter. An administrator application password still gives full access to the REST API outside it.', 'cartnorm-agent-guard' ) : __( 'Actions that change data are blocked for AI clients connected through the MCP Adapter until you allow them.', 'cartnorm-agent-guard' ), 'abilities' );
		if ( version_compare( get_bloginfo( 'version' ), '7.1', '<' ) ) {
			$out[] = $c( 'info', __( 'WordPress version', 'cartnorm-agent-guard' ), __( 'WordPress 7.1 adds more safety hooks for abilities. Agent Guard works on 6.9, but update when you can.', 'cartnorm-agent-guard' ), 'overview' );
		}
		return $out;
	}

	/**
	 * Overview tab.
	 */
	private static function tab_overview() {
		$labels = array(
			'ok'   => __( 'OK', 'cartnorm-agent-guard' ),
			'warn' => __( 'Check', 'cartnorm-agent-guard' ),
			'todo' => __( 'To do', 'cartnorm-agent-guard' ),
			'info' => __( 'Note', 'cartnorm-agent-guard' ),
		);
		echo '<ul class="cartnorm-ag-checks">';
		foreach ( self::checks() as $ch ) {
			printf( '<li class="is-%1$s"><span class="cartnorm-ag-badge">%2$s</span><strong>%3$s</strong> <span>%4$s</span> <a href="%5$s">%6$s</a></li>', esc_attr( $ch['status'] ), esc_html( $labels[ $ch['status'] ] ), esc_html( $ch['title'] ), esc_html( $ch['text'] ), esc_url( self::url( $ch['tab'] ) ), esc_html__( 'Open', 'cartnorm-agent-guard' ) );
		}
		echo '</ul>';
		$n = Log::counts( 7 );
		echo '<h2>' . esc_html__( 'Last 7 days', 'cartnorm-agent-guard' ) . '</h2><div class="cartnorm-ag-stats">';
		$stats = array(
			array( $n['allowed'], __( 'actions run', 'cartnorm-agent-guard' ) ),
			array( $n['blocked'] + $n['held'], __( 'stopped or waiting', 'cartnorm-agent-guard' ) ),
			array( $n['masked'], __( 'personal values hidden from the AI', 'cartnorm-agent-guard' ) ),
			array( $n['error'], __( 'errors', 'cartnorm-agent-guard' ) ),
		);
		foreach ( $stats as $s ) {
			printf( '<div><strong>%1$s</strong><span>%2$s</span></div>', esc_html( number_format_i18n( $s[0] ) ), esc_html( $s[1] ) );
		}
		echo '</div>';
		echo '<h2>' . esc_html__( 'How it works', 'cartnorm-agent-guard' ) . '</h2><ol class="cartnorm-ag-steps">';
		echo '<li>' . esc_html__( 'AI assistants (Claude, ChatGPT, Cursor …) reach your site through the official MCP Adapter, using abilities registered by WordPress, WooCommerce and other plugins.', 'cartnorm-agent-guard' ) . '</li>';
		echo '<li>' . esc_html__( 'Before an action runs, Agent Guard checks your rule for it. Actions that change data are blocked until you allow them.', 'cartnorm-agent-guard' ) . '</li>';
		echo '<li>' . esc_html__( 'Before an answer goes back, names, e-mails, phone numbers, addresses, IP addresses and payment numbers are replaced by placeholders. The AI can still use a placeholder in an action; the real value is put back on your server.', 'cartnorm-agent-guard' ) . '</li>';
		echo '<li>' . esc_html__( 'Every call is written to the activity log.', 'cartnorm-agent-guard' ) . '</li></ol>';
		/**
		 * After the overview.
		 */
		do_action( 'cartnorm_ag_admin_overview' );
	}

	/**
	 * Abilities tab.
	 */
	private static function tab_abilities() {
		$catalog = Policy::catalog();
		$names   = array(
			''      => __( 'Default', 'cartnorm-agent-guard' ),
			'allow' => __( 'Allow', 'cartnorm-agent-guard' ),
			'ask'   => __( 'Ask me first', 'cartnorm-agent-guard' ),
			'block' => __( 'Block', 'cartnorm-agent-guard' ),
		);
		$short   = array(
			'allow' => __( 'allowed', 'cartnorm-agent-guard' ),
			'ask'   => __( 'asks first', 'cartnorm-agent-guard' ),
			'block' => __( 'blocked', 'cartnorm-agent-guard' ),
		);
		echo '<p class="cartnorm-ag-lead">' . esc_html__( 'Everything an AI can do on your site, as registered by WordPress, WooCommerce and your plugins. Reading is allowed by default; anything that changes data is blocked until you allow it.', 'cartnorm-agent-guard' ) . '</p>';
		if ( ! $catalog ) {
			echo '<p>' . esc_html__( 'No abilities are open to AI agents yet. They appear here when plugins (WooCommerce, the MCP Adapter …) register them.', 'cartnorm-agent-guard' ) . '</p>';
			return;
		}
		$has_ask_handler = has_filter( 'cartnorm_ag_ask' );
		self::open( 'abilities' );
		echo '<table class="widefat striped cartnorm-ag-table"><thead><tr><th>' . esc_html__( 'Ability', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Type', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Rule', 'cartnorm-agent-guard' ) . '</th></tr></thead><tbody>';
		foreach ( $catalog as $name => $a ) {
			$type = $a['readonly'] ? array( 'read', __( 'Reads', 'cartnorm-agent-guard' ) ) : ( $a['destructive'] ? array( 'danger', __( 'Changes or deletes', 'cartnorm-agent-guard' ) ) : array( 'write', __( 'Changes', 'cartnorm-agent-guard' ) ) );
			echo '<tr><td><strong>' . esc_html( '' !== $a['label'] ? $a['label'] : $name ) . '</strong><br /><code>' . esc_html( $name ) . '</code><p class="description">' . esc_html( wp_trim_words( $a['description'], 30 ) ) . '</p></td>';
			echo '<td><span class="cartnorm-ag-tag is-' . esc_attr( $type[0] ) . '">' . esc_html( $type[1] ) . '</span></td><td><select name="rules[' . esc_attr( $name ) . ']">';
			foreach ( $names as $v => $l ) {
				if ( 'ask' === $v && ! $has_ask_handler ) {
					continue;
				}
				/* translators: %s: default decision */
				$label = '' === $v ? sprintf( __( 'Default (%s)', 'cartnorm-agent-guard' ), $short[ $a['default'] ] ) : $l;
				echo '<option value="' . esc_attr( $v ) . '"' . selected( $a['rule'], $v, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table>';
		if ( ! $has_ask_handler ) {
			echo '<p class="description">' . esc_html__( '"Ask me first" (approve each change, with undo) comes with Agent Guard Pro.', 'cartnorm-agent-guard' ) . '</p>';
		}
		self::close();
	}

	/**
	 * Privacy tab.
	 */
	private static function tab_privacy() {
		$mode = Masker::mode();
		self::open( 'privacy' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Mask customer data', 'cartnorm-agent-guard' ) . '</th><td><fieldset>';
		$opts = array(
			'standard' => array( __( 'Standard (recommended)', 'cartnorm-agent-guard' ), __( 'Names, e-mails, phone numbers, street addresses, postcodes, companies, IP addresses, IBANs and card numbers become placeholders. City and country stay, so the AI can still tell you where your customers are.', 'cartnorm-agent-guard' ) ),
			'strict'   => array( __( 'Strict', 'cartnorm-agent-guard' ), __( 'Also cities, regions, countries in addresses, customer notes and any long number that looks like a phone number.', 'cartnorm-agent-guard' ) ),
			'off'      => array( __( 'Off', 'cartnorm-agent-guard' ), __( 'Everything goes to the AI as it is. Only for an AI that runs on your own server.', 'cartnorm-agent-guard' ) ),
		);
		foreach ( $opts as $v => $o ) {
			printf( '<label class="cartnorm-ag-radio"><input type="radio" name="mask" value="%1$s"%2$s /> <strong>%3$s</strong><br /><span class="description">%4$s</span></label>', esc_attr( $v ), checked( $mode, $v, false ), esc_html( $o[0] ), esc_html( $o[1] ) );
		}
		echo '</fieldset></td></tr></table>';
		self::close();
		echo '<div class="cartnorm-ag-card"><h2>' . esc_html__( 'Try it', 'cartnorm-agent-guard' ) . '</h2><p class="description">' . esc_html__( 'Paste any text (an order, an e-mail) and see what the AI would receive. Nothing is sent anywhere. In free text, names cannot always be recognised; in order and customer fields they are always masked.', 'cartnorm-agent-guard' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cartnorm_ag_action" /><input type="hidden" name="do" value="preview" />';
		wp_nonce_field( 'cartnorm_ag_action' );
		$sample = (string) get_transient( 'cartnorm_ag_preview_in_' . get_current_user_id() );
		$result = (string) get_transient( 'cartnorm_ag_preview_out_' . get_current_user_id() );
		if ( '' === $sample ) {
			$sample = "Order #1042 from Anna Muster, anna.muster@example.com, +49 151 2345 6789.\nShip to: Hauptstrasse 5, 10115 Berlin. IBAN DE89 3704 0044 0532 0130 00.";
		}
		echo '<textarea name="sample" rows="5" class="large-text code">' . esc_textarea( $sample ) . '</textarea><p><button type="submit" class="button">' . esc_html__( 'Show what the AI sees', 'cartnorm-agent-guard' ) . '</button></p></form>';
		if ( '' !== $result ) {
			echo '<pre class="cartnorm-ag-pre">' . esc_html( $result ) . '</pre>';
		}
		echo '</div>';
	}

	/**
	 * Connect tab.
	 *
	 * @param array|null $flash Flash with a new password.
	 */
	private static function tab_connect( $flash ) {
		if ( ! Plugin::adapter_active() ) {
			echo '<div class="cartnorm-ag-card"><h2>' . esc_html__( 'Step 1: install the MCP Adapter', 'cartnorm-agent-guard' ) . '</h2><p>' . esc_html__( 'The official MCP Adapter plugin by WordPress.org lets AI clients talk to your site. Install and activate it, then come back here.', 'cartnorm-agent-guard' ) . '</p><p><a class="button button-primary" href="' . esc_url( admin_url( 'plugin-install.php?s=mcp-adapter&tab=search&type=term' ) ) . '">' . esc_html__( 'Find MCP Adapter', 'cartnorm-agent-guard' ) . '</a></p></div>';
		}
		$new = $flash && ! empty( $flash['data']['password'] ) ? $flash['data'] : null;
		if ( $new ) {
			echo '<div class="cartnorm-ag-card is-new"><h2>' . esc_html__( 'Your AI user is ready', 'cartnorm-agent-guard' ) . '</h2>';
			echo '<p>' . esc_html__( 'Copy the settings for your AI client now: the password is shown only this once.', 'cartnorm-agent-guard' ) . '</p>';
			/* translators: 1: login, 2: password */
			echo '<p>' . esc_html__( 'User', 'cartnorm-agent-guard' ) . ': <code>' . esc_html( $new['login'] ) . '</code> &nbsp; ' . esc_html__( 'Application password', 'cartnorm-agent-guard' ) . ': <code class="cartnorm-ag-secret">' . esc_html( $new['password'] ) . '</code></p>';
			self::client_blocks( $new['login'], $new['password'] );
			echo '</div>';
		}
		echo '<div class="cartnorm-ag-card"><h2>' . esc_html__( 'Create an AI user', 'cartnorm-agent-guard' ) . '</h2><p class="description">' . esc_html__( 'A separate WordPress user for each AI or person who connects one. It signs in with an application password, never with yours, and you can remove it anytime.', 'cartnorm-agent-guard' ) . '</p>';
		if ( ! Connect::app_passwords_ok() ) {
			echo '<p class="cartnorm-ag-warn">' . esc_html__( 'Application passwords are not available on this site. WordPress needs HTTPS for them, and some security plugins turn them off.', 'cartnorm-agent-guard' ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cartnorm_ag_action" /><input type="hidden" name="do" value="create_agent" />';
		wp_nonce_field( 'cartnorm_ag_action' );
		echo '<p><label>' . esc_html__( 'Name', 'cartnorm-agent-guard' ) . '<br /><input type="text" name="agent_name" value="Claude" class="regular-text" /></label></p><fieldset><legend>' . esc_html__( 'Access', 'cartnorm-agent-guard' ) . '</legend>';
		foreach ( Connect::presets() as $k => $p ) {
			printf( '<label class="cartnorm-ag-radio"><input type="radio" name="preset" value="%1$s"%2$s /> <strong>%3$s</strong> — <span class="description">%4$s</span></label>', esc_attr( $k ), checked( 'read', $k, false ), esc_html( $p['label'] ), esc_html( $p['description'] ) );
		}
		echo '</fieldset><p><button type="submit" class="button button-primary">' . esc_html__( 'Create user and password', 'cartnorm-agent-guard' ) . '</button></p></form></div>';

		$agents = Connect::agents();
		if ( $agents ) {
			echo '<div class="cartnorm-ag-card"><h2>' . esc_html__( 'AI users', 'cartnorm-agent-guard' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'User', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Access', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Last used', 'cartnorm-agent-guard' ) . '</th><th></th></tr></thead><tbody>';
			$presets = Connect::presets();
			foreach ( $agents as $u ) {
				$meta = (array) get_user_meta( $u->ID, Connect::USER_META, true );
				$last = 0;
				foreach ( (array) \WP_Application_Passwords::get_user_application_passwords( $u->ID ) as $item ) {
					$last = max( $last, (int) ( isset( $item['last_used'] ) ? $item['last_used'] : 0 ) );
				}
				echo '<tr><td>' . esc_html( $u->display_name ) . '</td><td><code>' . esc_html( $u->user_login ) . '</code></td><td>' . esc_html( isset( $meta['preset'], $presets[ $meta['preset'] ] ) ? $presets[ $meta['preset'] ]['label'] : '' ) . '</td><td>' . esc_html( $last ? human_time_diff( $last ) . ' ' . __( 'ago', 'cartnorm-agent-guard' ) : __( 'never', 'cartnorm-agent-guard' ) ) . '</td><td>';
				self::button( 'new_password', __( 'New password', 'cartnorm-agent-guard' ), 'button-link', array( 'user_id' => (string) $u->ID ) );
				self::button( 'remove_agent', __( 'Remove', 'cartnorm-agent-guard' ), 'button-link cartnorm-ag-danger-link', array( 'user_id' => (string) $u->ID ) );
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '<div class="cartnorm-ag-card"><h2>' . esc_html__( 'Connection details', 'cartnorm-agent-guard' ) . '</h2><p>' . esc_html__( 'Server address (MCP endpoint)', 'cartnorm-agent-guard' ) . ': <code>' . esc_html( Connect::endpoint() ) . '</code></p>';
		echo '<details class="cartnorm-ag-templates"' . ( $new || $agents ? '' : ' open' ) . '><summary>' . esc_html__( 'Settings templates for AI clients', 'cartnorm-agent-guard' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'For an AI user you already have: replace AI-USER-LOGIN with its user name and APPLICATION-PASSWORD with its application password (click "New password" above if you no longer have it).', 'cartnorm-agent-guard' ) . '</p>';
		self::client_blocks( '', '' );
		echo '</details></div>';
	}

	/**
	 * Client configuration blocks with copy buttons.
	 *
	 * @param string $login    Login.
	 * @param string $password Password.
	 */
	private static function client_blocks( $login, $password ) {
		foreach ( Connect::client_configs( $login, $password ) as $k => $c ) {
			echo '<div class="cartnorm-ag-client"><h3>' . esc_html( $c['label'] ) . '</h3><p class="description">' . esc_html( $c['how'] ) . '</p><div class="cartnorm-ag-codewrap"><pre class="cartnorm-ag-pre" id="cartnorm-ag-' . esc_attr( $k . ( '' !== $password ? '-new' : '' ) ) . '">' . esc_html( $c['code'] ) . '</pre><button type="button" class="button cartnorm-ag-copy" data-target="cartnorm-ag-' . esc_attr( $k . ( '' !== $password ? '-new' : '' ) ) . '">' . esc_html__( 'Copy', 'cartnorm-agent-guard' ) . '</button></div></div>';
		}
	}

	/**
	 * Activity tab.
	 */
	private static function tab_activity() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters.
		$decision = isset( $_GET['decision'] ) ? sanitize_key( wp_unslash( $_GET['decision'] ) ) : '';
		$page     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable
		$labels = array(
			''        => __( 'All', 'cartnorm-agent-guard' ),
			'allowed' => __( 'Ran', 'cartnorm-agent-guard' ),
			'blocked' => __( 'Stopped', 'cartnorm-agent-guard' ),
			'held'    => __( 'Waiting for approval', 'cartnorm-agent-guard' ),
			'error'   => __( 'Error', 'cartnorm-agent-guard' ),
		);
		echo '<ul class="subsubsub">';
		$i = 0;
		foreach ( $labels as $k => $l ) {
			echo ( $i++ ? ' | ' : '' ) . '<li><a href="' . esc_url( self::url( 'activity', '' !== $k ? array( 'decision' => $k ) : array() ) ) . '"' . ( $decision === $k ? ' class="current"' : '' ) . '>' . esc_html( $l ) . '</a></li>';
		}
		echo '</ul><br class="clear" />';
		$rows = Log::recent( array( 'limit' => 50, 'offset' => ( $page - 1 ) * 50, 'decision' => isset( $labels[ $decision ] ) ? $decision : '' ) );
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No AI activity yet.', 'cartnorm-agent-guard' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped cartnorm-ag-table"><thead><tr><th>' . esc_html__( 'Time', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'User', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Ability', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Result', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Hidden', 'cartnorm-agent-guard' ) . '</th><th>' . esc_html__( 'Details', 'cartnorm-agent-guard' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$user = $r->user_id ? get_userdata( (int) $r->user_id ) : null;
			echo '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r->created_at ) ) . '</td>';
			echo '<td>' . esc_html( $user ? $user->display_name : '—' ) . '<br /><span class="description">' . esc_html( mb_substr( $r->client, 0, 40 ) ) . '</span></td>';
			echo '<td><code>' . esc_html( '' !== $r->ability ? $r->ability : $r->tool ) . '</code></td>';
			echo '<td><span class="cartnorm-ag-tag is-' . esc_attr( $r->decision ) . '">' . esc_html( isset( $labels[ $r->decision ] ) ? $labels[ $r->decision ] : $r->decision ) . '</span><br /><span class="description">' . esc_html( $r->note ) . '</span></td>';
			echo '<td>' . (int) $r->masked . '</td><td>';
			if ( '' !== $r->input && '[]' !== $r->input && 'null' !== $r->input ) {
				echo '<details><summary>' . esc_html__( 'Input', 'cartnorm-agent-guard' ) . '</summary><pre class="cartnorm-ag-pre">' . esc_html( $r->input ) . '</pre></details>';
			}
			/**
			 * Extra controls for a log row (Pro: undo, approve).
			 *
			 * @param object $r Row.
			 */
			do_action( 'cartnorm_ag_activity_row_actions', $r );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( 50 === count( $rows ) ) {
			echo '<p><a class="button" href="' . esc_url( self::url( 'activity', array( 'decision' => $decision, 'paged' => $page + 1 ) ) ) . '">' . esc_html__( 'Older', 'cartnorm-agent-guard' ) . '</a></p>';
		}
	}

	/**
	 * Settings tab.
	 */
	private static function tab_settings() {
		$s = Settings::all();
		self::open( 'settings' );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Actions that change data', 'cartnorm-agent-guard' ) . '</th><td><select name="default_write">';
		$opts = array(
			'block' => __( 'Block until I allow them one by one (recommended)', 'cartnorm-agent-guard' ),
			'allow' => __( 'Allow (only for a test site)', 'cartnorm-agent-guard' ),
		);
		if ( has_filter( 'cartnorm_ag_ask' ) ) {
			$opts = array( 'block' => $opts['block'], 'ask' => __( 'Ask me first', 'cartnorm-agent-guard' ), 'allow' => $opts['allow'] );
		}
		foreach ( $opts as $v => $l ) {
			echo '<option value="' . esc_attr( $v ) . '"' . selected( $s['default_write'], $v, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'For abilities without their own rule. Reading is always allowed by default.', 'cartnorm-agent-guard' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Discovery', 'cartnorm-agent-guard' ) . '</th><td><label><input type="hidden" name="hide_blocked" value="no" /><input type="checkbox" name="hide_blocked" value="yes"' . checked( 'yes', $s['hide_blocked'], false ) . ' /> ' . esc_html__( 'Do not show blocked abilities to the AI', 'cartnorm-agent-guard' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Activity log', 'cartnorm-agent-guard' ) . '</th><td><label>' . esc_html__( 'Keep for', 'cartnorm-agent-guard' ) . ' <input type="number" min="1" max="365" class="small-text" name="log_days" value="' . (int) $s['log_days'] . '" /> ' . esc_html__( 'days', 'cartnorm-agent-guard' ) . '</label><br /><label><input type="hidden" name="log_inputs" value="no" /><input type="checkbox" name="log_inputs" value="yes"' . checked( 'yes', $s['log_inputs'], false ) . ' /> ' . esc_html__( 'Store what the AI asked for (masked, shortened)', 'cartnorm-agent-guard' ) . '</label></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'On uninstall', 'cartnorm-agent-guard' ) . '</th><td><label><input type="hidden" name="remove_data" value="no" /><input type="checkbox" name="remove_data" value="yes"' . checked( 'yes', $s['remove_data'], false ) . ' /> ' . esc_html__( 'Delete settings, the activity log and AI users created here', 'cartnorm-agent-guard' ) . '</label></td></tr>';
		echo '</table>';
		self::close();
	}

	/**
	 * Save a tab.
	 */
	public static function save() {
		check_admin_referer( 'cartnorm_ag_save' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cartnorm-agent-guard' ) );
		}
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		switch ( $tab ) {
			case 'abilities':
				// Rules of abilities not registered right now (plugin turned off for a moment) are kept.
				$rules = array();
				foreach ( (array) Settings::get( 'rules' ) as $name => $rule ) {
					if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
						$rules[ $name ] = $rule;
					}
				}
				$raw = isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? map_deep( wp_unslash( $_POST['rules'] ), 'sanitize_key' ) : array();
				foreach ( $raw as $name => $rule ) {
					$name = (string) $name;
					if ( preg_match( '#^[a-z0-9\-]+/[a-z0-9\-/]+$#', $name ) && in_array( $rule, array( 'allow', 'ask', 'block' ), true ) ) {
						$rules[ $name ] = $rule;
					}
				}
				Settings::update( array( 'rules' => $rules ) );
				break;
			case 'privacy':
				$mode = isset( $_POST['mask'] ) ? sanitize_key( wp_unslash( $_POST['mask'] ) ) : 'standard';
				Settings::update( array( 'mask' => in_array( $mode, array( 'strict', 'standard', 'off' ), true ) ? $mode : 'standard' ) );
				break;
			case 'settings':
				$dw = isset( $_POST['default_write'] ) ? sanitize_key( wp_unslash( $_POST['default_write'] ) ) : 'block';
				Settings::update(
					array(
						'default_write' => in_array( $dw, array( 'block', 'ask', 'allow' ), true ) ? $dw : 'block',
						'hide_blocked'  => isset( $_POST['hide_blocked'] ) && 'yes' === $_POST['hide_blocked'] ? 'yes' : 'no',
						'log_days'      => isset( $_POST['log_days'] ) ? min( 365, max( 1, absint( $_POST['log_days'] ) ) ) : 30,
						'log_inputs'    => isset( $_POST['log_inputs'] ) && 'yes' === $_POST['log_inputs'] ? 'yes' : 'no',
						'remove_data'   => isset( $_POST['remove_data'] ) && 'yes' === $_POST['remove_data'] ? 'yes' : 'no',
					)
				);
				break;
			default:
				/**
				 * Save an add-on tab (the "cartnorm_ag_save" nonce and the capability were checked).
				 *
				 * @param string $tab Tab.
				 */
				do_action( 'cartnorm_ag_save_tab', $tab );
		}
		self::flash( __( 'Settings saved.', 'cartnorm-agent-guard' ) );
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * Buttons.
	 */
	public static function action() {
		check_admin_referer( 'cartnorm_ag_action' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'cartnorm-agent-guard' ) );
		}
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$tab = 'connect';
		switch ( $do ) {
			case 'create_agent':
				if ( ! current_user_can( 'create_users' ) || ! current_user_can( 'promote_users' ) ) {
					self::flash( __( 'You need the right to create users.', 'cartnorm-agent-guard' ), false );
					break;
				}
				$name   = isset( $_POST['agent_name'] ) ? sanitize_text_field( wp_unslash( $_POST['agent_name'] ) ) : 'AI agent';
				$preset = isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( $_POST['preset'] ) ) : 'read';
				$res    = Connect::create( $name, $preset );
				if ( is_wp_error( $res ) ) {
					self::flash( $res->get_error_message(), false );
				} else {
					self::flash( __( 'AI user created.', 'cartnorm-agent-guard' ), true, array( 'login' => $res['login'], 'password' => $res['password'] ) );
				}
				break;
			case 'new_password':
				$uid = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
				$u   = get_userdata( $uid );
				if ( ! $u || ! get_user_meta( $uid, Connect::USER_META, true ) || ! current_user_can( 'edit_user', $uid ) ) {
					self::flash( __( 'Not an AI user.', 'cartnorm-agent-guard' ), false );
					break;
				}
				$pw = Connect::new_password( $uid, $u->display_name );
				if ( is_wp_error( $pw ) ) {
					self::flash( $pw->get_error_message(), false );
				} else {
					self::flash( __( 'New application password created. Older passwords of this user still work until you remove them in the user\'s profile.', 'cartnorm-agent-guard' ), true, array( 'login' => $u->user_login, 'password' => $pw ) );
				}
				break;
			case 'remove_agent':
				$uid = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
				$ok  = current_user_can( 'delete_user', $uid ) && Connect::remove( $uid );
				self::flash( $ok ? __( 'AI user removed. Its passwords no longer work.', 'cartnorm-agent-guard' ) : __( 'The user could not be removed.', 'cartnorm-agent-guard' ), $ok );
				break;
			case 'preview':
				$tab    = 'privacy';
				$sample = isset( $_POST['sample'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['sample'] ) ), 0, 5000 ) : '';
				$out    = Masker::mask( array( 'text' => $sample ) );
				\Cartnorm\AgentGuard\Tokens::discard(); // A preview creates no placeholders.
				set_transient( 'cartnorm_ag_preview_in_' . get_current_user_id(), $sample, 10 * MINUTE_IN_SECONDS );
				set_transient( 'cartnorm_ag_preview_out_' . get_current_user_id(), (string) $out['text'], 10 * MINUTE_IN_SECONDS );
				break;
			default:
				/**
				 * Add-on action (the "cartnorm_ag_action" nonce and the capability were checked).
				 *
				 * @param string $do Action.
				 */
				do_action( 'cartnorm_ag_admin_action', $do );
				$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'activity';
		}
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}
}
