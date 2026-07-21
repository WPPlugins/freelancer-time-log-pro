<?php
/**
 * Plugin Name: TimeGuard - Freelancer Time Log Pro
 * Plugin URI:  https://www.alentejowebdesign.nl/
 * Description: A lightweight and efficient time tracker for freelancers to log, manage, and review working hours, rates and earnings.
 * Version:     1.1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:      Fred van der Meijde - Alentejo Webdesign
 * Author URI:  https://www.alentejowebdesign.nl/#about-us
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: freelancer-time-log-pro
 * Domain Path: /languages
 *
 * @package freelancer-time-log-pro
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'FRTLP_VERSION' ) ) {
	define( 'FRTLP_VERSION', '1.1.0' );
}

if ( ! defined( 'FRTLP_FILE' ) ) {
	define( 'FRTLP_FILE', __FILE__ );
}

/*
 * The class is declared conditionally on purpose.
 *
 * On some hosting stacks this file is executed twice in a single request --
 * for example when the plugin file is part of an OPcache preload script, or
 * when a snippet/loader plugin includes it with require() instead of
 * require_once(). PHP then fatals on the duplicate class declaration.
 *
 * Declaring conditionally and booting through a single global makes the file
 * safe to execute any number of times: the second pass reuses the class that
 * is already in memory and simply does not boot a second instance.
 */
if ( ! class_exists( 'FRTLP_Time_Tracker', false ) ) {

/**
 * Main plugin class.
 */
class FRTLP_Time_Tracker {

	const DB_VERSION               = '1.2.0';
	const DB_VERSION_OPTION        = 'frtlp_tlog_db_version';
	const OPTION_PROJECTS          = 'frtlp_tlog_projects';
	const OPTION_SETTINGS          = 'frtlp_tlog_settings_opts';
	const USERMETA_RUNNING         = 'frtlp_tlog_running';
	const LEGACY_DB_VERSION_OPTION = 'awd_ttt_db_version';
	const LEGACY_OPTION_PROJECTS   = 'awd_ttt_projects';
	const LEGACY_USERMETA_RUNNING  = 'awd_ttt_running';

	const PER_PAGE = 20;

	/**
	 * Admin page hook suffixes, filled by admin_menu().
	 *
	 * @var array<string,string>
	 */
	private $hooks = array(
		'entries'  => '',
		'projects' => '',
	);

	/**
	 * Bootstrap.
	 */
	public function __construct() {
		register_activation_hook( FRTLP_FILE, array( $this, 'activate' ) );

		add_action( 'admin_init', array( $this, 'maybe_update_db' ) );

		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 200 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// AJAX.
		add_action( 'wp_ajax_frtlp_tlog_get_state', array( $this, 'ajax_get_state' ) );
		add_action( 'wp_ajax_frtlp_tlog_start', array( $this, 'ajax_start' ) );
		add_action( 'wp_ajax_frtlp_tlog_pause', array( $this, 'ajax_pause' ) );
		add_action( 'wp_ajax_frtlp_tlog_resume', array( $this, 'ajax_resume' ) );
		add_action( 'wp_ajax_frtlp_tlog_finalize', array( $this, 'ajax_finalize' ) );
		add_action( 'wp_ajax_frtlp_tlog_discard', array( $this, 'ajax_discard' ) );
		add_action( 'wp_ajax_frtlp_tlog_reopen', array( $this, 'ajax_reopen' ) );
		add_action( 'wp_ajax_frtlp_tlog_manual_entry', array( $this, 'ajax_manual_entry' ) );
		add_action( 'wp_ajax_frtlp_tlog_toggle_billable', array( $this, 'ajax_toggle_billable' ) );
		add_action( 'wp_ajax_frtlp_tlog_delete_entry', array( $this, 'ajax_delete_entry' ) );
		add_action( 'wp_ajax_frtlp_tlog_delete_all', array( $this, 'ajax_delete_all' ) );
		add_action( 'wp_ajax_frtlp_tlog_delete_project', array( $this, 'ajax_delete_project' ) );

		// CSV export.
		add_action( 'admin_post_frtlp_tlog_export_csv', array( $this, 'export_csv' ) );
		add_action( 'admin_post_frtlp_tlog_restore_projects', array( $this, 'handle_restore_projects' ) );
		add_action( 'admin_post_frtlp_tlog_apply_rates', array( $this, 'handle_apply_rates' ) );
	}

	/* =========================================================
	 * Capabilities / helpers
	 * ======================================================= */

	/**
	 * Can the current user use the tracker.
	 */
	private function can_use(): bool {
		return is_user_logged_in() && current_user_can( 'read' );
	}

	/**
	 * Can the current user manage projects and settings.
	 */
	private function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Entries table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'frtlp_time_entries';
	}

	/**
	 * Legacy table name.
	 */
	private function legacy_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'awd_time_entries';
	}

	/**
	 * Plugin settings with defaults.
	 */
	private function get_settings(): array {
		$defaults = array(
			'currency'     => '&euro;',
			'default_rate' => 0.0,
		);

		$opts = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $opts ) ) {
			$opts = array();
		}

		return wp_parse_args( $opts, $defaults );
	}

	/**
	 * Currency symbol, decoded for display.
	 */
	private function currency(): string {
		$s = $this->get_settings();
		return html_entity_decode( (string) $s['currency'], ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Format a money amount.
	 *
	 * @param float $amount Amount.
	 */
	private function fmt_money( float $amount ): string {
		return $this->currency() . number_format_i18n( $amount, 2 );
	}

	/**
	 * Format seconds as "0h 00m".
	 *
	 * @param int $seconds Seconds.
	 */
	private function fmt_hm( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$h       = (int) floor( $seconds / 3600 );
		$m       = (int) floor( ( $seconds % 3600 ) / 60 );

		return sprintf( '%dh %02dm', $h, $m );
	}

	/**
	 * Format seconds as HH:MM:SS.
	 *
	 * @param int $seconds Seconds.
	 */
	private function fmt_duration( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$h       = (int) floor( $seconds / 3600 );
		$m       = (int) floor( ( $seconds % 3600 ) / 60 );
		$s       = (int) ( $seconds % 60 );

		return sprintf( '%02d:%02d:%02d', $h, $m, $s );
	}

	/**
	 * Site GMT offset in seconds.
	 */
	private function gmt_offset(): int {
		return (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
	}

	/**
	 * Resolve a period slug into array( start_gmt, end_gmt, label ).
	 *
	 * @param string $period week|month|all.
	 */
	private function period_bounds( string $period ): array {
		$offset    = $this->gmt_offset();
		$local_now = time() + $offset;
		$day_start = $local_now - ( $local_now % DAY_IN_SECONDS );

		if ( 'all' === $period ) {
			return array( 0, PHP_INT_MAX, __( 'All time', 'freelancer-time-log-pro' ) );
		}

		if ( 'month' === $period ) {
			$day_of_month = (int) gmdate( 'j', $local_now );
			$start_local  = $day_start - ( ( $day_of_month - 1 ) * DAY_IN_SECONDS );
			$days         = (int) gmdate( 't', $local_now );
			$end_local    = $start_local + ( $days * DAY_IN_SECONDS );
		} else {
			$dow         = (int) gmdate( 'w', $local_now );
			$sow         = (int) get_option( 'start_of_week', 1 );
			$diff        = ( $dow - $sow + 7 ) % 7;
			$start_local = $day_start - ( $diff * DAY_IN_SECONDS );
			$end_local   = $start_local + ( 7 * DAY_IN_SECONDS );
		}

		$label = sprintf(
			/* translators: 1: start date, 2: end date */
			__( '%1$s to %2$s', 'freelancer-time-log-pro' ),
			date_i18n( 'M j', $start_local ),
			date_i18n( 'M j, Y', $end_local - DAY_IN_SECONDS )
		);

		return array( $start_local - $offset, $end_local - $offset, $label );
	}

	/**
	 * Read the running timer state for a user (with legacy fallback).
	 *
	 * @param int $user_id User ID.
	 */
	private function get_running_state( int $user_id ): array {
		$state = get_user_meta( $user_id, self::USERMETA_RUNNING, true );

		if ( empty( $state ) ) {
			$state = get_user_meta( $user_id, self::LEGACY_USERMETA_RUNNING, true );

			if ( ! empty( $state ) ) {
				update_user_meta( $user_id, self::USERMETA_RUNNING, $state );
			}
		}

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Persist running state.
	 *
	 * @param int   $user_id User ID.
	 * @param array $state   State.
	 */
	private function set_running_state( int $user_id, array $state ): void {
		update_user_meta( $user_id, self::USERMETA_RUNNING, $state );
	}

	/**
	 * Clear running state.
	 *
	 * @param int $user_id User ID.
	 */
	private function clear_running_state( int $user_id ): void {
		delete_user_meta( $user_id, self::USERMETA_RUNNING );
		delete_user_meta( $user_id, self::LEGACY_USERMETA_RUNNING );
	}

	/**
	 * Derive a status string from a state array.
	 *
	 * @param array $state State.
	 */
	private function state_status( array $state ): string {
		if ( isset( $state['status'] ) && in_array( $state['status'], array( 'running', 'paused', 'idle' ), true ) ) {
			return (string) $state['status'];
		}

		if ( ! empty( $state['started_at_gmt'] ) ) {
			return 'running';
		}

		if ( ! empty( $state['accumulated_seconds'] ) ) {
			return 'paused';
		}

		return 'idle';
	}

	/* =========================================================
	 * DB / schema
	 * ======================================================= */

	/**
	 * Create/upgrade schema and seed defaults.
	 */
	public function activate() {
		global $wpdb;

		$table   = $this->table();
		$charset = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			client_user_id BIGINT UNSIGNED NOT NULL,
			project VARCHAR(190) NOT NULL,
			project_label VARCHAR(190) NOT NULL,
			ticket VARCHAR(190) NULL,
			description TEXT NULL,
			tag VARCHAR(60) NULL,
			billable TINYINT(1) NOT NULL DEFAULT 1,
			hourly_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
			started_at_gmt BIGINT UNSIGNED NOT NULL,
			ended_at_gmt BIGINT UNSIGNED NOT NULL,
			duration_seconds BIGINT UNSIGNED NOT NULL,
			created_at_gmt BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY client_user_id (client_user_id),
			KEY created_at_gmt (created_at_gmt),
			KEY user_created (user_id, created_at_gmt)
		) {$charset};";

		dbDelta( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );

		if ( null === get_option( self::OPTION_PROJECTS, null ) ) {
			$legacy_projects = get_option( self::LEGACY_OPTION_PROJECTS, null );

			if ( is_array( $legacy_projects ) && ! empty( $legacy_projects ) ) {
				add_option( self::OPTION_PROJECTS, $legacy_projects );
			} else {
				$admins         = get_users(
					array(
						'role'   => 'administrator',
						'number' => 1,
						'fields' => array( 'ID' ),
					)
				);
				$default_client = ! empty( $admins ) ? (int) $admins[0]->ID : 1;

				add_option(
					self::OPTION_PROJECTS,
					array(
						array(
							'client_user_id' => $default_client,
							'project'        => 'General',
							'rate'           => 0,
						),
					)
				);
			}
		}

		$this->maybe_migrate_legacy_table();
		$this->backfill_rates();
	}

	/**
	 * One-time copy of rows from the pre-1.0 table.
	 */
	private function maybe_migrate_legacy_table(): void {
		global $wpdb;

		$new_table    = $this->table();
		$legacy_table = $this->legacy_table();

		if ( $new_table === $legacy_table ) {
			return;
		}

		$new_exists    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $new_table ) );
		$legacy_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy_table ) );

		if ( $new_exists !== $new_table || $legacy_exists !== $legacy_table ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$new_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$new_table}" );

		if ( $new_count > 0 ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"INSERT INTO {$new_table} (id, user_id, client_user_id, project, project_label, ticket, description, started_at_gmt, ended_at_gmt, duration_seconds, created_at_gmt)
			 SELECT id, user_id, client_user_id, project, project_label, ticket, description, started_at_gmt, ended_at_gmt, duration_seconds, created_at_gmt
			 FROM {$legacy_table}"
		);
	}

	/**
	 * Give historic rows the rate that is configured for their project.
	 */
	private function backfill_rates(): int {
		global $wpdb;

		$table   = $this->table();
		$updated = 0;

		foreach ( $this->get_projects() as $p ) {
			$rate = (float) ( $p['rate'] ?? 0 );
			if ( $rate <= 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET hourly_rate = %f WHERE hourly_rate = 0 AND client_user_id = %d AND project = %s",
					$rate,
					(int) ( $p['client_user_id'] ?? 0 ),
					(string) ( $p['project'] ?? '' )
				)
			);

			if ( is_int( $result ) ) {
				$updated += $result;
			}
		}

		return $updated;
	}

	/**
	 * Projects that appear in logged entries but are missing from the project list.
	 *
	 * Used to recover after the project list has been emptied: every entry still
	 * carries its own client and project name, so the list can be rebuilt.
	 */
	private function orphan_projects(): array {
		global $wpdb;

		$table = $this->table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT client_user_id, project, COUNT(*) AS entries, SUM(duration_seconds) AS seconds
				 FROM {$table}
				 WHERE user_id = %d
				 GROUP BY client_user_id, project",
				get_current_user_id()
			),
			ARRAY_A
		);

		$known = array();
		foreach ( $this->get_projects() as $p ) {
			$known[ $this->make_project_key( (int) ( $p['client_user_id'] ?? 0 ), (string) ( $p['project'] ?? '' ) ) ] = true;
		}

		$orphans = array();
		foreach ( (array) $rows as $r ) {
			$cid  = (int) $r['client_user_id'];
			$name = (string) $r['project'];

			if ( $cid <= 0 || '' === $name ) {
				continue;
			}

			if ( isset( $known[ $this->make_project_key( $cid, $name ) ] ) ) {
				continue;
			}

			$orphans[] = array(
				'client_user_id' => $cid,
				'project'        => $name,
				'entries'        => (int) $r['entries'],
				'seconds'        => (int) $r['seconds'],
				'client_exists'  => (bool) get_userdata( $cid ),
			);
		}

		return $orphans;
	}

	/**
	 * Rebuild the project list from the projects found in logged entries.
	 */
	public function handle_restore_projects() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		check_admin_referer( 'frtlp_tlog_restore_projects' );

		$projects = $this->get_projects();
		$settings = $this->get_settings();
		$rate     = (float) $settings['default_rate'];

		$added   = 0;
		$skipped = 0;

		foreach ( $this->orphan_projects() as $o ) {
			if ( ! $o['client_exists'] ) {
				++$skipped;
				continue;
			}

			$projects[] = array(
				'client_user_id' => (int) $o['client_user_id'],
				'project'        => (string) $o['project'],
				'rate'           => max( 0, round( $rate, 2 ) ),
			);
			++$added;
		}

		update_option( self::OPTION_PROJECTS, array_values( $projects ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => 'frtlp-tlog-projects',
					'frtlp_restored' => $added,
					'frtlp_skipped'  => $skipped,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Write the configured project rates onto entries that still have no rate.
	 */
	public function handle_apply_rates() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		check_admin_referer( 'frtlp_tlog_apply_rates' );

		$updated = $this->backfill_rates();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'frtlp-tlog-projects',
					'frtlp_rated' => $updated,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Run the upgrade routine when the stored DB version is behind.
	 */
	public function maybe_update_db() {
		$ver = (string) get_option( self::DB_VERSION_OPTION, '' );
		if ( '' === $ver ) {
			$ver = (string) get_option( self::LEGACY_DB_VERSION_OPTION, '' );
		}

		if ( self::DB_VERSION === $ver ) {
			return;
		}

		/*
		 * Deliberately not gated on manage_options.
		 *
		 * The schema upgrade must happen for whoever opens wp-admin first. If it
		 * only ran for administrators, an editor or subscriber could reach the
		 * Entries screen before any admin had logged in, and every query would
		 * then reference columns that do not exist yet.
		 *
		 * A short-lived lock keeps concurrent requests from running dbDelta at
		 * the same time.
		 */
		if ( get_transient( 'frtlp_tlog_upgrading' ) ) {
			return;
		}

		set_transient( 'frtlp_tlog_upgrading', 1, MINUTE_IN_SECONDS );

		$this->activate();

		delete_transient( 'frtlp_tlog_upgrading' );
	}

	/* =========================================================
	 * Assets
	 * ======================================================= */

	/**
	 * Enqueue admin CSS/JS.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook ) {
		if ( ! $this->can_use() ) {
			return;
		}

		$on_plugin_page = in_array( $hook, array_filter( $this->hooks ), true );

		wp_enqueue_style(
			'frtlp-tlog-admin',
			plugin_dir_url( FRTLP_FILE ) . 'assets/admin.css',
			array( 'dashicons' ),
			FRTLP_VERSION
		);

		wp_enqueue_script(
			'frtlp-tlog-admin',
			plugin_dir_url( FRTLP_FILE ) . 'assets/admin.js',
			array( 'jquery' ),
			FRTLP_VERSION,
			true
		);

		$settings = $this->get_settings();

		$localized = array(
			'ajaxurl'        => admin_url( 'admin-ajax.php' ),
			'nonce'          => wp_create_nonce( 'frtlp_tlog_nonce' ),
			'entriesUserId'  => get_current_user_id(),
			'projectsOption' => self::OPTION_PROJECTS,
			'currency'       => $this->currency(),
			'defaultRate'    => (float) $settings['default_rate'],
			'onPluginPage'   => $on_plugin_page ? 1 : 0,
			'projectUsers'   => array(),
			'i18n'           => array(
				'start'                  => __( 'Start', 'freelancer-time-log-pro' ),
				'stop'                   => __( 'Stop', 'freelancer-time-log-pro' ),
				'resume'                 => __( 'Resume', 'freelancer-time-log-pro' ),
				'finalize'               => __( 'Finalize', 'freelancer-time-log-pro' ),
				'save'                   => __( 'Save', 'freelancer-time-log-pro' ),
				'save_entry'             => __( 'Save entry', 'freelancer-time-log-pro' ),
				'cancel'                 => __( 'Cancel', 'freelancer-time-log-pro' ),
				'close'                  => __( 'Close', 'freelancer-time-log-pro' ),
				'saving'                 => __( 'Saving...', 'freelancer-time-log-pro' ),
				'select_client'          => __( '- Select client -', 'freelancer-time-log-pro' ),
				'remove'                 => __( 'Remove project', 'freelancer-time-log-pro' ),
				'project_placeholder'    => __( 'e.g. Website Build', 'freelancer-time-log-pro' ),
				'generic_error'          => __( 'Something went wrong. Please try again.', 'freelancer-time-log-pro' ),
				'no_users'               => __( 'The client list could not be loaded. Please reload this page and try again.', 'freelancer-time-log-pro' ),
				'confirm_delete'         => __( 'Delete this entry?', 'freelancer-time-log-pro' ),
				'confirm_delete_all'     => __( 'Delete ALL entries for this user? This cannot be undone.', 'freelancer-time-log-pro' ),
				'confirm_delete_project' => __( 'Delete all logged time for this project? This cannot be undone.', 'freelancer-time-log-pro' ),
				'confirm_discard'        => __( 'Discard the tracked time without saving?', 'freelancer-time-log-pro' ),
				'invalid_duration'       => __( 'Please enter a duration greater than zero.', 'freelancer-time-log-pro' ),
				'unsaved'                => __( 'You have unsaved project changes.', 'freelancer-time-log-pro' ),
			),
		);

		// Only the Projects screen needs the user list, and only for users who may manage it.
		if ( '' !== $this->hooks['projects'] && $hook === $this->hooks['projects'] && $this->can_manage() ) {
			$users = get_users(
				array(
					'orderby' => 'display_name',
					'number'  => 500,
					'fields'  => array( 'ID', 'display_name' ),
				)
			);

			foreach ( $users as $user ) {
				$localized['projectUsers'][] = array(
					'id'   => (int) $user->ID,
					'name' => (string) $user->display_name,
				);
			}
		}

		wp_localize_script( 'frtlp-tlog-admin', 'FRTLP_TLOG', $localized );
	}

	/* =========================================================
	 * Admin menus
	 * ======================================================= */

	/**
	 * Register menu pages.
	 */
	public function admin_menu() {
		$this->hooks['entries'] = add_menu_page(
			__( 'TimeGuard', 'freelancer-time-log-pro' ),
			__( 'TimeGuard', 'freelancer-time-log-pro' ),
			'read',
			'frtlp-tlog',
			array( $this, 'entries_page' ),
			'dashicons-clock',
			58
		);

		add_submenu_page(
			'frtlp-tlog',
			__( 'Entries', 'freelancer-time-log-pro' ),
			__( 'Entries', 'freelancer-time-log-pro' ),
			'read',
			'frtlp-tlog',
			array( $this, 'entries_page' )
		);

		$this->hooks['projects'] = add_submenu_page(
			'frtlp-tlog',
			__( 'Projects', 'freelancer-time-log-pro' ),
			__( 'Projects', 'freelancer-time-log-pro' ),
			'manage_options',
			'frtlp-tlog-projects',
			array( $this, 'projects_page' )
		);
	}

	/**
	 * Register the settings that back the Projects screen.
	 */
	public function register_settings() {
		register_setting(
			'frtlp_tlog_settings',
			self::OPTION_PROJECTS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_projects' ),
				'default'           => array(),
			)
		);

		register_setting(
			'frtlp_tlog_settings',
			self::OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize the plugin settings array.
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_settings( $value ): array {
		$value = is_array( $value ) ? $value : array();

		$currency = isset( $value['currency'] ) ? sanitize_text_field( $value['currency'] ) : '&euro;';
		$currency = '' === trim( $currency ) ? '&euro;' : mb_substr( $currency, 0, 5 );

		return array(
			'currency'     => $currency,
			'default_rate' => isset( $value['default_rate'] ) ? max( 0, (float) $value['default_rate'] ) : 0.0,
		);
	}

	/**
	 * Sanitize the projects array. Invalid rows are dropped, duplicates collapsed,
	 * and the user is told what happened instead of losing input silently.
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_projects( $value ): array {
		$out  = array();
		$seen = array();

		if ( ! is_array( $value ) ) {
			return $out;
		}

		$dropped = 0;

		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$client_user_id = isset( $row['client_user_id'] ) ? (int) $row['client_user_id'] : 0;
			$project        = isset( $row['project'] ) ? trim( sanitize_text_field( $row['project'] ) ) : '';
			$rate           = isset( $row['rate'] ) ? (float) str_replace( ',', '.', (string) $row['rate'] ) : 0.0;

			// A completely empty row was never filled in: ignore it silently.
			if ( $client_user_id <= 0 && '' === $project ) {
				continue;
			}

			if ( $client_user_id <= 0 || '' === $project || ! get_userdata( $client_user_id ) ) {
				++$dropped;
				continue;
			}

			$key = $this->make_project_key( $client_user_id, $project );
			if ( isset( $seen[ $key ] ) ) {
				++$dropped;
				continue;
			}
			$seen[ $key ] = true;

			$out[] = array(
				'client_user_id' => $client_user_id,
				'project'        => $project,
				'rate'           => max( 0, round( $rate, 2 ) ),
			);
		}

		if ( $dropped > 0 ) {
			add_settings_error(
				self::OPTION_PROJECTS,
				'frtlp_rows_dropped',
				sprintf(
					/* translators: %d: number of skipped rows */
					_n(
						'%d project row was skipped: choose a client, enter a project name, and avoid duplicates.',
						'%d project rows were skipped: choose a client, enter a project name, and avoid duplicates.',
						$dropped,
						'freelancer-time-log-pro'
					),
					$dropped
				),
				'warning'
			);
		}

		return array_values( $out );
	}

	/**
	 * Configured projects.
	 */
	private function get_projects(): array {
		$projects = get_option( self::OPTION_PROJECTS, array() );
		return is_array( $projects ) ? $projects : array();
	}

	/**
	 * Build the stable key used in the project dropdown.
	 *
	 * Uses a hash rather than sanitize_key() so that "Website Build" and
	 * "website-build" cannot collide into the same project.
	 *
	 * @param int    $client_user_id Client user ID.
	 * @param string $project        Project name.
	 */
	private function make_project_key( int $client_user_id, string $project ): string {
		return $client_user_id . '|' . md5( strtolower( trim( $project ) ) );
	}

	/**
	 * Resolve a project key back into its full record.
	 *
	 * @param string $key Project key.
	 * @return array|null
	 */
	private function find_project_by_key( string $key ) {
		if ( '' === $key || false === strpos( $key, '|' ) ) {
			return null;
		}

		foreach ( $this->get_projects() as $p ) {
			$cid  = (int) ( $p['client_user_id'] ?? 0 );
			$name = (string) ( $p['project'] ?? '' );

			if ( $this->make_project_key( $cid, $name ) !== $key ) {
				continue;
			}

			$u           = get_userdata( $cid );
			$client_name = $u ? $u->display_name : __( 'Unknown', 'freelancer-time-log-pro' );

			return array(
				'client_user_id' => $cid,
				'client_name'    => $client_name,
				'project'        => $name,
				'rate'           => (float) ( $p['rate'] ?? 0 ),
				'label'          => $client_name . ' - ' . $name,
			);
		}

		return null;
	}

	/* =========================================================
	 * Admin bar + modal + floating timer
	 * ======================================================= */

	/**
	 * Add the timer control to the admin bar.
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Admin bar.
	 */
	public function admin_bar( $wp_admin_bar ) {
		if ( ! $this->can_use() || ! is_admin() ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => 'frtlp-tlog',
				'title' => '<span id="awd-ttt-wrap" class="awd-ttt-wrap">'
					. '<span id="awd-ttt-btn" class="awd-ttt-btn awd-ttt-start" role="button" tabindex="0">' . esc_html__( 'Start', 'freelancer-time-log-pro' ) . '</span>'
					. '<span id="awd-ttt-timer" class="awd-ttt-timer">00:00:00</span>'
					. '</span>',
				'href'  => false,
				'meta'  => array( 'title' => __( 'TimeGuard', 'freelancer-time-log-pro' ) ),
			)
		);

		add_action( 'admin_footer', array( $this, 'render_modal' ) );
		add_action( 'admin_footer', array( $this, 'render_floating_timer' ) );
	}

	/**
	 * Render the project option list.
	 *
	 * @param string $selected Selected key.
	 */
	private function project_options( string $selected = '' ): string {
		$html = '';

		foreach ( $this->get_projects() as $p ) {
			$cid         = (int) ( $p['client_user_id'] ?? 0 );
			$u           = $cid ? get_userdata( $cid ) : null;
			$client_name = $u ? $u->display_name : __( 'Unknown', 'freelancer-time-log-pro' );
			$proj        = (string) ( $p['project'] ?? '' );
			$value       = $this->make_project_key( $cid, $proj );

			$html .= '<option value="' . esc_attr( $value ) . '"'
				. selected( $selected, $value, false )
				. ' data-rate="' . esc_attr( (string) ( (float) ( $p['rate'] ?? 0 ) ) ) . '">'
				. esc_html( $client_name . ' - ' . $proj )
				. '</option>';
		}

		if ( '' === $html ) {
			$html = '<option value="">' . esc_html__( 'No projects configured yet', 'freelancer-time-log-pro' ) . '</option>';
		}

		return $html;
	}

	/**
	 * The stop/save modal.
	 */
	public function render_modal() {
		if ( ! $this->can_use() ) {
			return;
		}
		?>
		<div id="awd-ttt-modal-backdrop" class="awd-ttt-hidden"></div>
		<div id="awd-ttt-modal" class="awd-ttt-hidden" role="dialog" aria-modal="true" aria-labelledby="awd-ttt-modal-title">
			<div class="awd-ttt-modal-inner">
				<div class="awd-ttt-modal-header">
					<h2 id="awd-ttt-modal-title"><?php esc_html_e( 'Save time entry', 'freelancer-time-log-pro' ); ?></h2>
					<button type="button" class="awd-ttt-x" id="awd-ttt-modal-close" aria-label="<?php esc_attr_e( 'Close', 'freelancer-time-log-pro' ); ?>">&times;</button>
				</div>

				<div class="awd-ttt-modal-body">
					<div id="awd-ttt-choice" class="awd-ttt-hidden">
						<p class="tg-choice-lead"><?php esc_html_e( 'Timer paused.', 'freelancer-time-log-pro' ); ?></p>
						<p class="tg-choice-sub"><?php esc_html_e( 'Finalize this entry now, or resume to keep tracking.', 'freelancer-time-log-pro' ); ?></p>
						<p class="tg-choice-actions">
							<button type="button" class="tg-btn tg-btn-primary" id="awd-ttt-choice-finalize"><?php esc_html_e( 'Finalize', 'freelancer-time-log-pro' ); ?></button>
							<button type="button" class="tg-btn tg-btn-ghost" id="awd-ttt-choice-resume"><?php esc_html_e( 'Resume', 'freelancer-time-log-pro' ); ?></button>
							<button type="button" class="tg-btn tg-btn-danger-link" id="awd-ttt-choice-discard"><?php esc_html_e( 'Discard', 'freelancer-time-log-pro' ); ?></button>
						</p>
					</div>

					<div id="awd-ttt-form">
						<p class="awd-ttt-meta">
							<strong><?php esc_html_e( 'Date', 'freelancer-time-log-pro' ); ?>:</strong>
							<span id="awd-ttt-date"><?php echo esc_html( date_i18n( get_option( 'date_format' ) ) ); ?></span>
							<span class="awd-ttt-meta-sep">&bull;</span>
							<strong><?php esc_html_e( 'Duration', 'freelancer-time-log-pro' ); ?>:</strong>
							<span id="awd-ttt-duration">00:00:00</span>
						</p>

						<label class="awd-ttt-label" for="awd-ttt-project"><?php esc_html_e( 'Project', 'freelancer-time-log-pro' ); ?></label>
						<select id="awd-ttt-project" class="awd-ttt-field"><?php echo $this->project_options(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></select>

						<div class="tg-grid-2">
							<div>
								<label class="awd-ttt-label" for="awd-ttt-ticket"><?php esc_html_e( 'Ticket #', 'freelancer-time-log-pro' ); ?></label>
								<input id="awd-ttt-ticket" class="awd-ttt-field" type="text" placeholder="<?php esc_attr_e( 'e.g. #743', 'freelancer-time-log-pro' ); ?>" />
							</div>
							<div>
								<label class="awd-ttt-label" for="awd-ttt-tag"><?php esc_html_e( 'Tag', 'freelancer-time-log-pro' ); ?></label>
								<input id="awd-ttt-tag" class="awd-ttt-field" type="text" list="awd-ttt-taglist" placeholder="<?php esc_attr_e( 'e.g. Development', 'freelancer-time-log-pro' ); ?>" />
								<datalist id="awd-ttt-taglist">
									<option value="Design"></option>
									<option value="Development"></option>
									<option value="Content"></option>
									<option value="Support"></option>
									<option value="Meeting"></option>
								</datalist>
							</div>
						</div>

						<label class="awd-ttt-label" for="awd-ttt-desc"><?php esc_html_e( 'Description', 'freelancer-time-log-pro' ); ?></label>
						<textarea id="awd-ttt-desc" class="awd-ttt-field" rows="3" placeholder="<?php esc_attr_e( 'What did you do?', 'freelancer-time-log-pro' ); ?>"></textarea>

						<label class="tg-check">
							<input type="checkbox" id="awd-ttt-billable" checked />
							<span><?php esc_html_e( 'Billable', 'freelancer-time-log-pro' ); ?></span>
						</label>
					</div>
				</div>

				<div class="awd-ttt-modal-footer">
					<button type="button" class="tg-btn tg-btn-ghost" id="awd-ttt-cancel"><?php esc_html_e( 'Cancel', 'freelancer-time-log-pro' ); ?></button>
					<button type="button" class="tg-btn tg-btn-primary" id="awd-ttt-save"><?php esc_html_e( 'Save', 'freelancer-time-log-pro' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * The draggable floating timer.
	 */
	public function render_floating_timer() {
		if ( ! $this->can_use() ) {
			return;
		}
		?>
		<div id="awd-ttt-float" class="awd-ttt-float awd-ttt-hidden" aria-live="polite">
			<div class="awd-ttt-float-handle" id="awd-ttt-float-handle" title="<?php esc_attr_e( 'Drag', 'freelancer-time-log-pro' ); ?>">
				<span class="dashicons dashicons-shield-alt"></span>
				<strong><?php esc_html_e( 'TimeGuard', 'freelancer-time-log-pro' ); ?></strong>
			</div>
			<div class="awd-ttt-float-body">
				<div class="awd-ttt-float-time" id="awd-ttt-float-time">00:00:00</div>
				<div class="awd-ttt-float-actions">
					<button type="button" class="tg-btn tg-btn-ghost tg-btn-sm" id="awd-ttt-float-stop"><?php esc_html_e( 'Stop', 'freelancer-time-log-pro' ); ?></button>
					<button type="button" class="tg-link" id="awd-ttt-float-hide"><?php esc_html_e( 'Hide', 'freelancer-time-log-pro' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/* =========================================================
	 * AJAX
	 * ======================================================= */

	/**
	 * Shared guard for all AJAX handlers.
	 */
	private function ajax_check() {
		if ( ! $this->can_use() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed', 'freelancer-time-log-pro' ) ), 403 );
		}

		check_ajax_referer( 'frtlp_tlog_nonce', 'nonce' );
	}

	/**
	 * Current timer state.
	 */
	public function ajax_get_state() {
		$this->ajax_check();

		$user_id = get_current_user_id();
		$state   = $this->get_running_state( $user_id );
		$status  = $this->state_status( $state );

		$acc     = (int) ( $state['accumulated_seconds'] ?? 0 );
		$started = (int) ( $state['started_at_gmt'] ?? 0 );
		$now     = time();
		$elapsed = $acc + ( ( 'running' === $status && $started ) ? max( 0, $now - $started ) : 0 );

		wp_send_json_success(
			array(
				'status'              => $status,
				'running'             => ( 'running' === $status ),
				'started_at_gmt'      => $started,
				'accumulated_seconds' => $acc,
				'elapsed_seconds'     => $elapsed,
				'reopen_id'           => (int) ( $state['reopen_id'] ?? 0 ),
				'prefill'             => array(
					'project_key' => (string) ( $state['project_key'] ?? '' ),
					'ticket'      => (string) ( $state['ticket'] ?? '' ),
					'tag'         => (string) ( $state['tag'] ?? '' ),
					'description' => (string) ( $state['description'] ?? '' ),
				),
				'server_gmt'          => $now,
			)
		);
	}

	/**
	 * Start the timer.
	 */
	public function ajax_start() {
		$this->ajax_check();

		$user_id = get_current_user_id();
		$state   = $this->get_running_state( $user_id );

		if ( 'idle' !== $this->state_status( $state ) ) {
			wp_send_json_error( array( 'message' => __( 'A timer is already running.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$now_gmt = time();

		$this->set_running_state(
			$user_id,
			array(
				'status'              => 'running',
				'started_at_gmt'      => $now_gmt,
				'started_at_local'    => (int) current_time( 'timestamp' ),
				'accumulated_seconds' => 0,
			)
		);

		wp_send_json_success(
			array(
				'status'          => 'running',
				'started_at_gmt'  => $now_gmt,
				'elapsed_seconds' => 0,
				'server_gmt'      => $now_gmt,
			)
		);
	}

	/**
	 * Pause the timer.
	 */
	public function ajax_pause() {
		$this->ajax_check();

		$user_id = get_current_user_id();
		$state   = $this->get_running_state( $user_id );

		if ( 'running' !== $this->state_status( $state ) || empty( $state['started_at_gmt'] ) ) {
			wp_send_json_error( array( 'message' => __( 'The timer is not running.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$now  = time();
		$acc  = (int) ( $state['accumulated_seconds'] ?? 0 );
		$acc += max( 0, $now - (int) $state['started_at_gmt'] );

		$state['status']              = 'paused';
		$state['accumulated_seconds'] = $acc;
		unset( $state['started_at_gmt'], $state['started_at_local'] );

		$this->set_running_state( $user_id, $state );

		wp_send_json_success(
			array(
				'status'              => 'paused',
				'elapsed_seconds'     => $acc,
				'accumulated_seconds' => $acc,
				'server_gmt'          => $now,
			)
		);
	}

	/**
	 * Resume a paused timer.
	 */
	public function ajax_resume() {
		$this->ajax_check();

		$user_id = get_current_user_id();
		$state   = $this->get_running_state( $user_id );

		if ( 'paused' !== $this->state_status( $state ) ) {
			wp_send_json_error( array( 'message' => __( 'The timer is not paused.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$now_gmt = time();

		$state['status']           = 'running';
		$state['started_at_gmt']   = $now_gmt;
		$state['started_at_local'] = (int) current_time( 'timestamp' );

		$this->set_running_state( $user_id, $state );

		wp_send_json_success(
			array(
				'status'              => 'running',
				'started_at_gmt'      => $now_gmt,
				'accumulated_seconds' => (int) ( $state['accumulated_seconds'] ?? 0 ),
				'elapsed_seconds'     => (int) ( $state['accumulated_seconds'] ?? 0 ),
				'server_gmt'          => $now_gmt,
			)
		);
	}

	/**
	 * Throw away the running/paused timer without writing an entry.
	 */
	public function ajax_discard() {
		$this->ajax_check();

		$this->clear_running_state( get_current_user_id() );
		wp_send_json_success();
	}

	/**
	 * Write the tracked time to the database.
	 */
	public function ajax_finalize() {
		$this->ajax_check();

		global $wpdb;

		$user_id = get_current_user_id();
		$state   = $this->get_running_state( $user_id );
		$status  = $this->state_status( $state );

		if ( 'idle' === $status ) {
			wp_send_json_error( array( 'message' => __( 'There is nothing to finalize.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$project_key = isset( $_POST['project_key'] ) ? sanitize_text_field( wp_unslash( $_POST['project_key'] ) ) : '';
		$ticket      = isset( $_POST['ticket'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket'] ) ) : '';
		$tag         = isset( $_POST['tag'] ) ? sanitize_text_field( wp_unslash( $_POST['tag'] ) ) : '';
		$desc        = isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '';
		$billable    = ! empty( $_POST['billable'] ) ? 1 : 0;

		$proj = $this->find_project_by_key( $project_key );
		if ( ! $proj ) {
			wp_send_json_error( array( 'message' => __( 'Please choose a valid project.', 'freelancer-time-log-pro' ) ), 400 );
		}

		// The duration is computed server-side only; the browser cannot inflate it.
		$now = time();
		$acc = (int) ( $state['accumulated_seconds'] ?? 0 );
		if ( 'running' === $status && ! empty( $state['started_at_gmt'] ) ) {
			$acc += max( 0, $now - (int) $state['started_at_gmt'] );
		}

		$duration       = max( 1, $acc );
		$ended_at_gmt   = $now;
		$started_at_gmt = $ended_at_gmt - $duration;

		$table     = $this->table();
		$reopen_id = (int) ( $state['reopen_id'] ?? 0 );
		$rate      = (float) $proj['rate'];

		if ( $reopen_id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND user_id = %d", $reopen_id, $user_id ), ARRAY_A );

			if ( ! $row ) {
				wp_send_json_error( array( 'message' => __( 'The entry you reopened no longer exists. Your timer has been kept.', 'freelancer-time-log-pro' ) ), 404 );
			}

			$data    = array(
				'duration_seconds' => (int) $row['duration_seconds'] + $duration,
				'ended_at_gmt'     => $ended_at_gmt,
				'billable'         => $billable,
			);
			$formats = array( '%d', '%d', '%d' );

			if ( '' !== $ticket ) {
				$data['ticket'] = $ticket;
				$formats[]      = '%s';
			}
			if ( '' !== $desc ) {
				$data['description'] = $desc;
				$formats[]           = '%s';
			}
			if ( '' !== $tag ) {
				$data['tag'] = $tag;
				$formats[]   = '%s';
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->update( $table, $data, array( 'id' => $reopen_id ), $formats, array( '%d' ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = $wpdb->insert(
				$table,
				array(
					'user_id'          => $user_id,
					'client_user_id'   => (int) $proj['client_user_id'],
					'project'          => (string) $proj['project'],
					'project_label'    => (string) $proj['label'],
					'ticket'           => $ticket,
					'description'      => $desc,
					'tag'              => $tag,
					'billable'         => $billable,
					'hourly_rate'      => $rate,
					'started_at_gmt'   => $started_at_gmt,
					'ended_at_gmt'     => $ended_at_gmt,
					'duration_seconds' => $duration,
					'created_at_gmt'   => $ended_at_gmt,
				),
				array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%f', '%d', '%d', '%d', '%d' )
			);
		}

		// Only clear the timer once the write is confirmed, otherwise the tracked
		// time would be lost for good on a failed query.
		if ( false === $ok ) {
			$err = $wpdb->last_error ? $wpdb->last_error : __( 'Database write failed. Your timer has been kept.', 'freelancer-time-log-pro' );
			wp_send_json_error( array( 'message' => $err ), 500 );
		}

		$this->clear_running_state( $user_id );

		wp_send_json_success(
			array(
				'duration_seconds' => $duration,
				'amount'           => $billable ? round( ( $duration / 3600 ) * $rate, 2 ) : 0,
			)
		);
	}

	/**
	 * Restart the timer against an existing entry.
	 */
	public function ajax_reopen() {
		$this->ajax_check();

		global $wpdb;

		$user_id = get_current_user_id();
		$id      = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;

		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid entry.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND user_id = %d", $id, $user_id ), ARRAY_A );

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Entry not found.', 'freelancer-time-log-pro' ) ), 404 );
		}

		$existing = $this->get_running_state( $user_id );
		if ( 'idle' !== $this->state_status( $existing ) ) {
			wp_send_json_error( array( 'message' => __( 'Stop the running timer before reopening an entry.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$now_gmt     = time();
		$project_key = $this->make_project_key( (int) $row['client_user_id'], (string) $row['project'] );

		$this->set_running_state(
			$user_id,
			array(
				'status'              => 'running',
				'started_at_gmt'      => $now_gmt,
				'started_at_local'    => (int) current_time( 'timestamp' ),
				'accumulated_seconds' => 0,
				'reopen_id'           => $id,
				'project_key'         => $project_key,
				'ticket'              => (string) ( $row['ticket'] ?? '' ),
				'tag'                 => (string) ( $row['tag'] ?? '' ),
				'description'         => (string) ( $row['description'] ?? '' ),
			)
		);

		wp_send_json_success(
			array(
				'status'          => 'running',
				'started_at_gmt'  => $now_gmt,
				'elapsed_seconds' => 0,
				'prefill'         => array(
					'project_key' => $project_key,
					'ticket'      => (string) ( $row['ticket'] ?? '' ),
					'tag'         => (string) ( $row['tag'] ?? '' ),
					'description' => (string) ( $row['description'] ?? '' ),
				),
			)
		);
	}

	/**
	 * Create an entry by hand (no timer).
	 */
	public function ajax_manual_entry() {
		$this->ajax_check();

		global $wpdb;

		$user_id = get_current_user_id();

		$project_key = isset( $_POST['project_key'] ) ? sanitize_text_field( wp_unslash( $_POST['project_key'] ) ) : '';
		$ticket      = isset( $_POST['ticket'] ) ? sanitize_text_field( wp_unslash( $_POST['ticket'] ) ) : '';
		$tag         = isset( $_POST['tag'] ) ? sanitize_text_field( wp_unslash( $_POST['tag'] ) ) : '';
		$desc        = isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '';
		$billable    = ! empty( $_POST['billable'] ) ? 1 : 0;
		$hours       = isset( $_POST['hours'] ) ? absint( wp_unslash( $_POST['hours'] ) ) : 0;
		$minutes     = isset( $_POST['minutes'] ) ? absint( wp_unslash( $_POST['minutes'] ) ) : 0;
		$date        = isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';

		$proj = $this->find_project_by_key( $project_key );
		if ( ! $proj ) {
			wp_send_json_error( array( 'message' => __( 'Please choose a valid project.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$hours    = min( 24, $hours );
		$minutes  = min( 59, $minutes );
		$duration = ( $hours * HOUR_IN_SECONDS ) + ( $minutes * MINUTE_IN_SECONDS );

		if ( $duration < 1 ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a duration greater than zero.', 'freelancer-time-log-pro' ) ), 400 );
		}

		// Interpret the submitted Y-m-d as local noon, then convert to GMT.
		$ended_at_gmt = time();
		if ( preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date ) ) {
			$parts = array_map( 'intval', explode( '-', $date ) );
			$local = gmmktime( 12, 0, 0, $parts[1], $parts[2], $parts[0] );

			if ( false !== $local ) {
				$ended_at_gmt = $local - $this->gmt_offset();
			}
		}

		$rate = (float) $proj['rate'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert(
			$this->table(),
			array(
				'user_id'          => $user_id,
				'client_user_id'   => (int) $proj['client_user_id'],
				'project'          => (string) $proj['project'],
				'project_label'    => (string) $proj['label'],
				'ticket'           => $ticket,
				'description'      => $desc,
				'tag'              => $tag,
				'billable'         => $billable,
				'hourly_rate'      => $rate,
				'started_at_gmt'   => $ended_at_gmt - $duration,
				'ended_at_gmt'     => $ended_at_gmt,
				'duration_seconds' => $duration,
				'created_at_gmt'   => $ended_at_gmt,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%f', '%d', '%d', '%d', '%d' )
		);

		if ( false === $ok ) {
			$err = $wpdb->last_error ? $wpdb->last_error : __( 'Database write failed.', 'freelancer-time-log-pro' );
			wp_send_json_error( array( 'message' => $err ), 500 );
		}

		wp_send_json_success( array( 'duration_seconds' => $duration ) );
	}

	/**
	 * Flip the billable flag on an entry.
	 */
	public function ajax_toggle_billable() {
		$this->ajax_check();

		global $wpdb;

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid entry.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id, billable FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Entry not found.', 'freelancer-time-log-pro' ) ), 404 );
		}

		if ( ! $this->can_manage() && (int) $row['user_id'] !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed', 'freelancer-time-log-pro' ) ), 403 );
		}

		$new = (int) $row['billable'] ? 0 : 1;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $table, array( 'billable' => $new ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );

		wp_send_json_success( array( 'billable' => $new ) );
	}

	/**
	 * Delete a single entry.
	 */
	public function ajax_delete_entry() {
		$this->ajax_check();

		global $wpdb;

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid entry.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$table = $this->table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Entry not found.', 'freelancer-time-log-pro' ) ), 404 );
		}

		if ( ! $this->can_manage() && (int) $row['user_id'] !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed', 'freelancer-time-log-pro' ) ), 403 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		wp_send_json_success();
	}

	/**
	 * Delete every entry for a user.
	 */
	public function ajax_delete_all() {
		$this->ajax_check();

		global $wpdb;

		$target_user = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		if ( $target_user <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid user.', 'freelancer-time-log-pro' ) ), 400 );
		}

		if ( ! $this->can_manage() && $target_user !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed', 'freelancer-time-log-pro' ) ), 403 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $this->table(), array( 'user_id' => $target_user ), array( '%d' ) );

		wp_send_json_success();
	}

	/**
	 * Delete every entry of one project, for the current user.
	 */
	public function ajax_delete_project() {
		$this->ajax_check();

		global $wpdb;

		$user_id       = get_current_user_id();
		$project_label = isset( $_POST['project_label'] ) ? sanitize_text_field( wp_unslash( $_POST['project_label'] ) ) : '';

		if ( '' === $project_label ) {
			wp_send_json_error( array( 'message' => __( 'Invalid project.', 'freelancer-time-log-pro' ) ), 400 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$this->table(),
			array(
				'user_id'       => $user_id,
				'project_label' => $project_label,
			),
			array( '%d', '%s' )
		);

		wp_send_json_success();
	}

	/* =========================================================
	 * CSV export
	 * ======================================================= */

	/**
	 * Stream a CSV of the current user's entries.
	 */
	public function export_csv() {
		if ( ! $this->can_use() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'frtlp_tlog_export_csv' ) ) {
			wp_die( esc_html__( 'Invalid or expired link. Please reload the page and try again.', 'freelancer-time-log-pro' ) );
		}

		global $wpdb;

		$user_id = get_current_user_id();
		$table   = $this->table();

		$scope = isset( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : 'all';
		$val   = isset( $_GET['value'] ) ? sanitize_text_field( wp_unslash( $_GET['value'] ) ) : '';

		$rows          = array();
		$filename_part = 'all';

		if ( 'project' === $scope && '' !== $val ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows          = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND project_label = %s ORDER BY created_at_gmt ASC", $user_id, $val ), ARRAY_A );
			$filename_part = 'project-' . sanitize_key( $val );
		} elseif ( 'client' === $scope && absint( $val ) > 0 ) {
			$client_user_id = absint( $val );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND client_user_id = %d ORDER BY created_at_gmt ASC", $user_id, $client_user_id ), ARRAY_A );

			$u             = get_userdata( $client_user_id );
			$filename_part = 'client-' . sanitize_key( $u ? $u->display_name : (string) $client_user_id );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at_gmt ASC", $user_id ), ARRAY_A );
		}

		$filename = 'timeguard-' . $filename_part . '-' . gmdate( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		fputcsv(
			$out,
			array(
				__( 'Date', 'freelancer-time-log-pro' ),
				__( 'Client', 'freelancer-time-log-pro' ),
				__( 'Project', 'freelancer-time-log-pro' ),
				__( 'Tag', 'freelancer-time-log-pro' ),
				__( 'Ticket', 'freelancer-time-log-pro' ),
				__( 'Description', 'freelancer-time-log-pro' ),
				__( 'Duration (HH:MM:SS)', 'freelancer-time-log-pro' ),
				__( 'Duration (seconds)', 'freelancer-time-log-pro' ),
				__( 'Billable', 'freelancer-time-log-pro' ),
				__( 'Hourly rate', 'freelancer-time-log-pro' ),
				__( 'Amount', 'freelancer-time-log-pro' ),
				__( 'Started (UTC)', 'freelancer-time-log-pro' ),
				__( 'Ended (UTC)', 'freelancer-time-log-pro' ),
			)
		);

		foreach ( $rows as $r ) {
			$client_name = '';
			if ( ! empty( $r['client_user_id'] ) ) {
				$u           = get_userdata( (int) $r['client_user_id'] );
				$client_name = $u ? $u->display_name : '';
			}

			$seconds  = (int) $r['duration_seconds'];
			$rate     = (float) ( $r['hourly_rate'] ?? 0 );
			$billable = ! isset( $r['billable'] ) || (int) $r['billable'];
			$amount   = $billable ? round( ( $seconds / 3600 ) * $rate, 2 ) : 0;

			fputcsv(
				$out,
				array(
					get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $r['created_at_gmt'] ), 'Y-m-d' ),
					$client_name,
					(string) ( $r['project'] ?? '' ),
					(string) ( $r['tag'] ?? '' ),
					(string) ( $r['ticket'] ?? '' ),
					(string) ( $r['description'] ?? '' ),
					$this->fmt_duration( $seconds ),
					$seconds,
					$billable ? 'yes' : 'no',
					number_format( $rate, 2, '.', '' ),
					number_format( $amount, 2, '.', '' ),
					gmdate( 'Y-m-d H:i:s', (int) $r['started_at_gmt'] ),
					gmdate( 'Y-m-d H:i:s', (int) $r['ended_at_gmt'] ),
				)
			);
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* =========================================================
	 * Admin pages
	 * ======================================================= */

	/**
	 * Shared page header.
	 *
	 * @param string $icon     Dashicon slug.
	 * @param string $title    Title.
	 * @param string $subtitle Subtitle.
	 * @param string $action   Right-hand action HTML.
	 */
	private function page_header( string $icon, string $title, string $subtitle, string $action = '' ): void {
		echo '<div class="tg-page-head">';
		echo '<div class="tg-page-head-left">';
		echo '<span class="tg-page-icon dashicons ' . esc_attr( $icon ) . '"></span>';
		echo '<div><h1 class="tg-page-title">' . esc_html( $title ) . '</h1>';
		echo '<p class="tg-page-sub">' . esc_html( $subtitle ) . '</p></div>';
		echo '</div>';

		if ( '' !== $action ) {
			echo '<div class="tg-page-head-right">' . wp_kses_post( $action ) . '</div>';
		}

		echo '</div>';
	}

	/**
	 * A stable colour bucket derived from a string.
	 *
	 * @param string $seed Seed string.
	 */
	private function color_for( string $seed ): string {
		$colors = array( 'blue', 'green', 'amber', 'purple', 'rose', 'teal' );
		$idx    = hexdec( substr( md5( $seed ), 0, 2 ) ) % count( $colors );

		return $colors[ $idx ];
	}

	/**
	 * Entries screen.
	 */
	public function entries_page() {
		if ( ! $this->can_use() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		global $wpdb;

		$user_id = get_current_user_id();
		$table   = $this->table();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		$period = isset( $_GET['period'] ) ? sanitize_key( wp_unslash( $_GET['period'] ) ) : 'week';
		if ( ! in_array( $period, array( 'week', 'month', 'all' ), true ) ) {
			$period = 'week';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;

		list( $start_gmt, $end_gmt, $period_label ) = $this->period_bounds( $period );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$totals = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS entry_count,
					COALESCE(SUM(duration_seconds), 0) AS total_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds ELSE 0 END), 0) AS billable_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds * hourly_rate / 3600 ELSE 0 END), 0) AS earnings
				 FROM {$table}
				 WHERE user_id = %d AND created_at_gmt >= %d AND created_at_gmt < %d",
				$user_id,
				$start_gmt,
				$end_gmt
			),
			ARRAY_A
		);

		$total_seconds    = (int) ( $totals['total_seconds'] ?? 0 );
		$billable_seconds = (int) ( $totals['billable_seconds'] ?? 0 );
		$earnings         = (float) ( $totals['earnings'] ?? 0 );
		$entry_count      = (int) ( $totals['entry_count'] ?? 0 );
		$billable_pct     = $total_seconds > 0 ? (int) round( ( $billable_seconds / $total_seconds ) * 100 ) : 0;

		$offset = ( $paged - 1 ) * self::PER_PAGE;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE user_id = %d AND created_at_gmt >= %d AND created_at_gmt < %d
				 ORDER BY created_at_gmt DESC
				 LIMIT %d OFFSET %d",
				$user_id,
				$start_gmt,
				$end_gmt,
				self::PER_PAGE,
				$offset
			),
			ARRAY_A
		);

		$total_pages = (int) ceil( max( 1, $entry_count ) / self::PER_PAGE );

		$period_labels = array(
			'week'  => __( 'This week', 'freelancer-time-log-pro' ),
			'month' => __( 'This month', 'freelancer-time-log-pro' ),
			'all'   => __( 'All time', 'freelancer-time-log-pro' ),
		);

		$new_entry_btn = '<button type="button" class="tg-btn tg-btn-primary" id="tg-new-entry"><span class="dashicons dashicons-plus-alt2"></span>' . esc_html__( 'New Entry', 'freelancer-time-log-pro' ) . '</button>';

		echo '<div class="wrap tg-wrap">';
		settings_errors( self::OPTION_PROJECTS );

		$this->page_header(
			'dashicons-clock',
			__( 'Entries', 'freelancer-time-log-pro' ),
			__( 'Log, manage and review your working hours.', 'freelancer-time-log-pro' ),
			$new_entry_btn
		);

		echo '<div class="tg-periodbar"><div class="tg-period">';
		echo '<span class="dashicons dashicons-calendar-alt"></span>';
		echo '<span class="tg-period-label">' . esc_html( 'all' === $period ? $period_labels['all'] : $period_label ) . '</span>';
		echo '</div><div class="tg-period-tabs">';

		foreach ( $period_labels as $slug => $label ) {
			$url = add_query_arg(
				array(
					'page'   => 'frtlp-tlog',
					'period' => $slug,
				),
				admin_url( 'admin.php' )
			);

			printf(
				'<a class="tg-period-tab%s" href="%s">%s</a>',
				$slug === $period ? ' is-active' : '',
				esc_url( $url ),
				esc_html( $label )
			);
		}

		echo '</div></div>';

		$cards = array(
			array(
				'icon'  => 'dashicons-clock',
				'tone'  => 'blue',
				'label' => __( 'Total Time', 'freelancer-time-log-pro' ),
				'value' => $this->fmt_hm( $total_seconds ),
				'sub'   => $period_labels[ $period ],
			),
			array(
				'icon'  => 'dashicons-yes-alt',
				'tone'  => 'green',
				'label' => __( 'Billable Time', 'freelancer-time-log-pro' ),
				'value' => $this->fmt_hm( $billable_seconds ),
				/* translators: %d: percentage of total time that is billable */
				'sub'   => sprintf( __( '%d%% of total', 'freelancer-time-log-pro' ), $billable_pct ),
			),
			array(
				'icon'  => 'dashicons-money-alt',
				'tone'  => 'amber',
				'label' => __( 'Earnings', 'freelancer-time-log-pro' ),
				'value' => $this->fmt_money( $earnings ),
				'sub'   => $period_labels[ $period ],
			),
			array(
				'icon'  => 'dashicons-chart-pie',
				'tone'  => 'purple',
				'label' => __( 'Entries', 'freelancer-time-log-pro' ),
				'value' => (string) $entry_count,
				'sub'   => $period_labels[ $period ],
			),
		);

		echo '<div class="tg-stats">';
		foreach ( $cards as $c ) {
			echo '<div class="tg-stat">';
			echo '<span class="tg-stat-icon tg-tone-' . esc_attr( $c['tone'] ) . ' dashicons ' . esc_attr( $c['icon'] ) . '"></span>';
			echo '<div class="tg-stat-body">';
			echo '<div class="tg-stat-label">' . esc_html( $c['label'] ) . '</div>';
			echo '<div class="tg-stat-value">' . esc_html( $c['value'] ) . '</div>';
			echo '<div class="tg-stat-sub">' . esc_html( $c['sub'] ) . '</div>';
			echo '</div></div>';
		}
		echo '</div>';

		echo '<div class="tg-card">';

		if ( empty( $rows ) ) {
			echo '<div class="tg-empty">';
			echo '<span class="dashicons dashicons-clock"></span>';
			echo '<h3>' . esc_html__( 'No entries in this period', 'freelancer-time-log-pro' ) . '</h3>';
			echo '<p>' . esc_html__( 'Press Start in the toolbar, or add an entry manually.', 'freelancer-time-log-pro' ) . '</p>';
			echo '</div>';
		} else {
			echo '<div class="tg-table-scroll"><table class="tg-table"><thead><tr>'
				. '<th>' . esc_html__( 'Date', 'freelancer-time-log-pro' ) . '</th>'
				. '<th>' . esc_html__( 'Project', 'freelancer-time-log-pro' ) . '</th>'
				. '<th>' . esc_html__( 'Description', 'freelancer-time-log-pro' ) . '</th>'
				. '<th>' . esc_html__( 'Tag', 'freelancer-time-log-pro' ) . '</th>'
				. '<th class="tg-num">' . esc_html__( 'Time', 'freelancer-time-log-pro' ) . '</th>'
				. '<th class="tg-center">' . esc_html__( 'Billable', 'freelancer-time-log-pro' ) . '</th>'
				. '<th class="tg-num">' . esc_html__( 'Rate', 'freelancer-time-log-pro' ) . '</th>'
				. '<th class="tg-num">' . esc_html__( 'Amount', 'freelancer-time-log-pro' ) . '</th>'
				. '<th class="tg-actions-col"></th>'
				. '</tr></thead><tbody>';

			foreach ( $rows as $r ) {
				$seconds  = (int) $r['duration_seconds'];
				$rate     = (float) ( $r['hourly_rate'] ?? 0 );
				$billable = ! isset( $r['billable'] ) || (int) $r['billable'];
				$amount   = $billable ? ( $seconds / 3600 ) * $rate : 0;
				$project  = (string) $r['project'];
				$tone     = $this->color_for( $project );

				echo '<tr>';
				echo '<td class="tg-muted tg-nowrap">' . esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $r['created_at_gmt'] ), get_option( 'date_format' ) ) ) . '</td>';

				echo '<td><span class="tg-proj">'
					. '<span class="tg-proj-dot tg-tone-' . esc_attr( $tone ) . '"></span>'
					. '<span class="tg-proj-name">' . esc_html( $project ) . '</span>'
					. '</span></td>';

				echo '<td>' . esc_html( (string) ( $r['description'] ?? '' ) );
				if ( ! empty( $r['ticket'] ) ) {
					echo ' <span class="tg-ticket">' . esc_html( (string) $r['ticket'] ) . '</span>';
				}
				echo '</td>';

				echo '<td>';
				if ( ! empty( $r['tag'] ) ) {
					echo '<span class="tg-badge tg-tone-' . esc_attr( $this->color_for( (string) $r['tag'] ) ) . '">' . esc_html( (string) $r['tag'] ) . '</span>';
				}
				echo '</td>';

				echo '<td class="tg-num tg-mono">' . esc_html( $this->fmt_hm( $seconds ) ) . '</td>';

				echo '<td class="tg-center">'
					. '<button type="button" class="tg-billable' . ( $billable ? ' is-on' : '' ) . ' tg-toggle-billable" data-id="' . esc_attr( (string) $r['id'] ) . '" aria-label="' . esc_attr__( 'Toggle billable', 'freelancer-time-log-pro' ) . '">'
					. '<span class="dashicons ' . ( $billable ? 'dashicons-yes-alt' : 'dashicons-marker' ) . '"></span>'
					. '</button></td>';

				echo '<td class="tg-num tg-muted">' . esc_html( $this->fmt_money( $rate ) ) . '</td>';
				echo '<td class="tg-num tg-strong">' . esc_html( $this->fmt_money( $amount ) ) . '</td>';

				echo '<td class="tg-actions-col"><div class="tg-rowmenu">'
					. '<button type="button" class="tg-rowmenu-btn" aria-haspopup="true" aria-expanded="false"><span class="dashicons dashicons-ellipsis"></span></button>'
					. '<div class="tg-rowmenu-list">'
					. '<button type="button" class="awd-ttt-reopen" data-id="' . esc_attr( (string) $r['id'] ) . '">' . esc_html__( 'Resume this entry', 'freelancer-time-log-pro' ) . '</button>'
					. '<button type="button" class="awd-ttt-del tg-danger" data-id="' . esc_attr( (string) $r['id'] ) . '">' . esc_html__( 'Delete', 'freelancer-time-log-pro' ) . '</button>'
					. '</div></div></td>';

				echo '</tr>';
			}

			echo '</tbody></table></div>';

			$first = $offset + 1;
			$last  = min( $offset + self::PER_PAGE, $entry_count );

			echo '<div class="tg-tablefoot">';
			printf(
				'<span class="tg-muted">%s</span>',
				esc_html(
					sprintf(
						/* translators: 1: first row number, 2: last row number, 3: total rows */
						__( 'Showing %1$d to %2$d of %3$d entries', 'freelancer-time-log-pro' ),
						$first,
						$last,
						$entry_count
					)
				)
			);

			if ( $total_pages > 1 ) {
				echo '<div class="tg-pager">';
				for ( $i = 1; $i <= $total_pages; $i++ ) {
					$url = add_query_arg(
						array(
							'page'   => 'frtlp-tlog',
							'period' => $period,
							'paged'  => $i,
						),
						admin_url( 'admin.php' )
					);
					printf(
						'<a class="tg-page%s" href="%s">%d</a>',
						$i === $paged ? ' is-active' : '',
						esc_url( $url ),
						(int) $i
					);
				}
				echo '</div>';
			}

			echo '</div>';
		}

		echo '</div>';

		echo '<div class="tg-bulkbar">';
		echo '<a class="tg-btn tg-btn-ghost" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=frtlp_tlog_export_csv&scope=all' ), 'frtlp_tlog_export_csv' ) ) . '"><span class="dashicons dashicons-download"></span>' . esc_html__( 'Export CSV (all)', 'freelancer-time-log-pro' ) . '</a>';
		echo '<button type="button" class="tg-btn tg-btn-danger-link" id="awd-ttt-delete-all" data-user="' . esc_attr( (string) $user_id ) . '">' . esc_html__( 'Delete all entries', 'freelancer-time-log-pro' ) . '</button>';
		echo '</div>';

		$this->render_manual_entry_modal();

		echo '</div>';
	}

	/**
	 * Modal used by the "New Entry" button.
	 */
	private function render_manual_entry_modal(): void {
		?>
		<div id="tg-manual-backdrop" class="awd-ttt-hidden"></div>
		<div id="tg-manual-modal" class="awd-ttt-hidden" role="dialog" aria-modal="true" aria-labelledby="tg-manual-title">
			<div class="awd-ttt-modal-inner">
				<div class="awd-ttt-modal-header">
					<h2 id="tg-manual-title"><?php esc_html_e( 'New time entry', 'freelancer-time-log-pro' ); ?></h2>
					<button type="button" class="awd-ttt-x" id="tg-manual-close" aria-label="<?php esc_attr_e( 'Close', 'freelancer-time-log-pro' ); ?>">&times;</button>
				</div>

				<div class="awd-ttt-modal-body">
					<label class="awd-ttt-label" for="tg-manual-project"><?php esc_html_e( 'Project', 'freelancer-time-log-pro' ); ?></label>
					<select id="tg-manual-project" class="awd-ttt-field"><?php echo $this->project_options(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></select>

					<div class="tg-grid-2">
						<div>
							<label class="awd-ttt-label" for="tg-manual-date"><?php esc_html_e( 'Date', 'freelancer-time-log-pro' ); ?></label>
							<input type="date" id="tg-manual-date" class="awd-ttt-field" value="<?php echo esc_attr( date_i18n( 'Y-m-d' ) ); ?>" />
						</div>
						<div>
							<label class="awd-ttt-label"><?php esc_html_e( 'Duration', 'freelancer-time-log-pro' ); ?></label>
							<div class="tg-duration">
								<input type="number" id="tg-manual-hours" min="0" max="24" step="1" value="1" />
								<span><?php esc_html_e( 'h', 'freelancer-time-log-pro' ); ?></span>
								<input type="number" id="tg-manual-minutes" min="0" max="59" step="5" value="0" />
								<span><?php esc_html_e( 'm', 'freelancer-time-log-pro' ); ?></span>
							</div>
						</div>
					</div>

					<div class="tg-grid-2">
						<div>
							<label class="awd-ttt-label" for="tg-manual-ticket"><?php esc_html_e( 'Ticket #', 'freelancer-time-log-pro' ); ?></label>
							<input type="text" id="tg-manual-ticket" class="awd-ttt-field" placeholder="<?php esc_attr_e( 'e.g. #743', 'freelancer-time-log-pro' ); ?>" />
						</div>
						<div>
							<label class="awd-ttt-label" for="tg-manual-tag"><?php esc_html_e( 'Tag', 'freelancer-time-log-pro' ); ?></label>
							<input type="text" id="tg-manual-tag" class="awd-ttt-field" list="awd-ttt-taglist" placeholder="<?php esc_attr_e( 'e.g. Development', 'freelancer-time-log-pro' ); ?>" />
						</div>
					</div>

					<label class="awd-ttt-label" for="tg-manual-desc"><?php esc_html_e( 'Description', 'freelancer-time-log-pro' ); ?></label>
					<textarea id="tg-manual-desc" class="awd-ttt-field" rows="3" placeholder="<?php esc_attr_e( 'What did you do?', 'freelancer-time-log-pro' ); ?>"></textarea>

					<label class="tg-check">
						<input type="checkbox" id="tg-manual-billable" checked />
						<span><?php esc_html_e( 'Billable', 'freelancer-time-log-pro' ); ?></span>
					</label>
				</div>

				<div class="awd-ttt-modal-footer">
					<button type="button" class="tg-btn tg-btn-ghost" id="tg-manual-cancel"><?php esc_html_e( 'Cancel', 'freelancer-time-log-pro' ); ?></button>
					<button type="button" class="tg-btn tg-btn-primary" id="tg-manual-save"><?php esc_html_e( 'Save entry', 'freelancer-time-log-pro' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Result notices plus the "rebuild from entries" panel.
	 *
	 * Every entry stores its own client and project name, so an emptied project
	 * list can always be reconstructed from the logged time.
	 */
	private function render_recovery_panel(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only result messages after a nonce-checked redirect.
		if ( isset( $_GET['frtlp_restored'] ) ) {
			$restored = absint( wp_unslash( $_GET['frtlp_restored'] ) );
			$skipped  = isset( $_GET['frtlp_skipped'] ) ? absint( wp_unslash( $_GET['frtlp_skipped'] ) ) : 0;

			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: number of restored projects, 2: number of skipped projects */
						_n(
							'%1$d project restored from your logged entries. %2$d skipped.',
							'%1$d projects restored from your logged entries. %2$d skipped.',
							$restored,
							'freelancer-time-log-pro'
						),
						$restored,
						$skipped
					)
				)
			);
		}

		if ( isset( $_GET['frtlp_rated'] ) ) {
			$rated = absint( wp_unslash( $_GET['frtlp_rated'] ) );

			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of updated entries */
						_n(
							'%d entry updated with its project rate.',
							'%d entries updated with their project rate.',
							$rated,
							'freelancer-time-log-pro'
						),
						$rated
					)
				)
			);
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$orphans = $this->orphan_projects();

		if ( empty( $orphans ) ) {
			return;
		}

		$total_entries = 0;
		$total_seconds = 0;
		foreach ( $orphans as $o ) {
			$total_entries += $o['entries'];
			$total_seconds += $o['seconds'];
		}

		echo '<div class="tg-card tg-card-pad tg-recover">';
		echo '<h2 class="tg-section-title">' . esc_html__( 'Projects found in your entries', 'freelancer-time-log-pro' ) . '</h2>';

		printf(
			'<p class="tg-muted">%s</p>',
			esc_html(
				sprintf(
					/* translators: 1: number of projects, 2: number of entries, 3: total time */
					__( '%1$d project(s) appear in %2$d logged entries (%3$s) but are missing from your project list. Restore them to get rates and earnings back.', 'freelancer-time-log-pro' ),
					count( $orphans ),
					$total_entries,
					$this->fmt_hm( $total_seconds )
				)
			)
		);

		echo '<ul class="tg-recover-list">';
		foreach ( $orphans as $o ) {
			$u = get_userdata( (int) $o['client_user_id'] );

			printf(
				'<li><strong>%1$s</strong> &mdash; %2$s &mdash; %3$s%4$s</li>',
				esc_html( $o['project'] ),
				esc_html( $u ? $u->display_name : sprintf( /* translators: %d: user ID */ __( 'deleted user #%d', 'freelancer-time-log-pro' ), (int) $o['client_user_id'] ) ),
				esc_html( $this->fmt_hm( (int) $o['seconds'] ) ),
				$o['client_exists'] ? '' : ' <em>' . esc_html__( '(cannot be restored: the client account no longer exists)', 'freelancer-time-log-pro' ) . '</em>'
			);
		}
		echo '</ul>';

		printf(
			'<p><a class="tg-btn tg-btn-primary" href="%s">%s</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=frtlp_tlog_restore_projects' ), 'frtlp_tlog_restore_projects' ) ),
			esc_html__( 'Restore these projects', 'freelancer-time-log-pro' )
		);

		echo '</div>';
	}

	/**
	 * Projects screen.
	 */
	public function projects_page() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		global $wpdb;

		$user_id  = get_current_user_id();
		$table    = $this->table();
		$projects = $this->get_projects();
		$settings = $this->get_settings();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$stats = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT client_user_id, project, project_label,
					COALESCE(SUM(duration_seconds), 0) AS total_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds ELSE 0 END), 0) AS billable_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds * hourly_rate / 3600 ELSE 0 END), 0) AS earnings
				 FROM {$table}
				 WHERE user_id = %d
				 GROUP BY client_user_id, project, project_label",
				$user_id
			),
			ARRAY_A
		);

		$by_key = array();
		foreach ( (array) $stats as $s ) {
			$by_key[ $this->make_project_key( (int) $s['client_user_id'], (string) $s['project'] ) ] = $s;
		}

		$add_btn = '<button type="button" class="tg-btn tg-btn-primary" id="awd-ttt-add-project"><span class="dashicons dashicons-plus-alt2"></span>' . esc_html__( 'New Project', 'freelancer-time-log-pro' ) . '</button>';

		echo '<div class="wrap tg-wrap">';
		settings_errors( self::OPTION_PROJECTS );

		$this->page_header(
			'dashicons-portfolio',
			__( 'Projects', 'freelancer-time-log-pro' ),
			__( 'Manage your projects and track time across different clients.', 'freelancer-time-log-pro' ),
			$add_btn
		);

		$this->render_recovery_panel();
		?>

		<form method="post" action="options.php" id="tg-projects-form">
			<?php settings_fields( 'frtlp_tlog_settings' ); ?>

			<div class="tg-card">
				<div class="tg-table-scroll">
					<table class="tg-table tg-table-projects" id="awd-ttt-projects-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Project', 'freelancer-time-log-pro' ); ?></th>
								<th><?php esc_html_e( 'Client', 'freelancer-time-log-pro' ); ?></th>
								<th class="tg-num"><?php esc_html_e( 'Total time', 'freelancer-time-log-pro' ); ?></th>
								<th><?php esc_html_e( 'Billable time', 'freelancer-time-log-pro' ); ?></th>
								<th class="tg-num"><?php esc_html_e( 'Hourly rate', 'freelancer-time-log-pro' ); ?></th>
								<th class="tg-num"><?php esc_html_e( 'Earnings', 'freelancer-time-log-pro' ); ?></th>
								<th class="tg-actions-col"></th>
							</tr>
						</thead>
						<tbody>
						<?php
						foreach ( $projects as $idx => $p ) :
							$cid   = (int) ( $p['client_user_id'] ?? 0 );
							$name  = (string) ( $p['project'] ?? '' );
							$rate  = (float) ( $p['rate'] ?? 0 );
							$key   = $this->make_project_key( $cid, $name );
							$stat  = isset( $by_key[ $key ] ) ? $by_key[ $key ] : array();
							$tone  = $this->color_for( $name );
							$total = (int) ( $stat['total_seconds'] ?? 0 );
							$bill  = (int) ( $stat['billable_seconds'] ?? 0 );
							$earn  = (float) ( $stat['earnings'] ?? 0 );
							$pct   = $total > 0 ? (int) round( ( $bill / $total ) * 100 ) : 0;
							?>
							<tr>
								<td>
									<span class="tg-proj">
										<span class="tg-proj-dot tg-tone-<?php echo esc_attr( $tone ); ?>"></span>
										<input type="text"
											name="<?php echo esc_attr( self::OPTION_PROJECTS ); ?>[<?php echo esc_attr( (string) $idx ); ?>][project]"
											value="<?php echo esc_attr( $name ); ?>"
											class="tg-input tg-input-project"
											placeholder="<?php esc_attr_e( 'e.g. Website Build', 'freelancer-time-log-pro' ); ?>" />
									</span>
								</td>
								<td>
									<?php
									wp_dropdown_users(
										array(
											'name'              => self::OPTION_PROJECTS . '[' . $idx . '][client_user_id]',
											'selected'          => $cid,
											'show_option_none'  => __( '- Select client -', 'freelancer-time-log-pro' ),
											'option_none_value' => 0,
											'orderby'           => 'display_name',
											'class'             => 'tg-input',
										)
									);
									?>
								</td>
								<td class="tg-num tg-mono"><?php echo esc_html( $this->fmt_hm( $total ) ); ?></td>
								<td>
									<div class="tg-bar-label"><?php echo esc_html( sprintf( '%s (%d%%)', $this->fmt_hm( $bill ), $pct ) ); ?></div>
									<div class="tg-bar"><span class="tg-bar-fill tg-tone-<?php echo esc_attr( $tone ); ?>" style="width:<?php echo esc_attr( (string) $pct ); ?>%"></span></div>
								</td>
								<td class="tg-num">
									<span class="tg-rate">
										<span class="tg-rate-cur"><?php echo esc_html( $this->currency() ); ?></span>
										<input type="number" step="0.01" min="0"
											name="<?php echo esc_attr( self::OPTION_PROJECTS ); ?>[<?php echo esc_attr( (string) $idx ); ?>][rate]"
											value="<?php echo esc_attr( number_format( $rate, 2, '.', '' ) ); ?>"
											class="tg-input tg-input-rate" />
									</span>
								</td>
								<td class="tg-num tg-strong"><?php echo esc_html( $this->fmt_money( $earn ) ); ?></td>
								<td class="tg-actions-col">
									<div class="tg-rowmenu">
										<button type="button" class="tg-rowmenu-btn" aria-haspopup="true" aria-expanded="false"><span class="dashicons dashicons-ellipsis"></span></button>
										<div class="tg-rowmenu-list">
											<?php if ( ! empty( $stat['project_label'] ) ) : ?>
												<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=frtlp_tlog_export_csv&scope=project&value=' . rawurlencode( (string) $stat['project_label'] ) ), 'frtlp_tlog_export_csv' ) ); ?>"><?php esc_html_e( 'Export CSV', 'freelancer-time-log-pro' ); ?></a>
											<?php endif; ?>
											<button type="button" class="awd-ttt-remove-row"><?php esc_html_e( 'Remove project', 'freelancer-time-log-pro' ); ?></button>
											<?php if ( ! empty( $stat['project_label'] ) ) : ?>
												<button type="button" class="awd-ttt-del-project tg-danger" data-project="<?php echo esc_attr( (string) $stat['project_label'] ); ?>"><?php esc_html_e( 'Delete logged time', 'freelancer-time-log-pro' ); ?></button>
											<?php endif; ?>
										</div>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<div class="tg-empty<?php echo empty( $projects ) ? '' : ' awd-ttt-hidden'; ?>" id="tg-projects-empty">
					<span class="dashicons dashicons-portfolio"></span>
					<h3><?php esc_html_e( 'No projects yet', 'freelancer-time-log-pro' ); ?></h3>
					<p><?php esc_html_e( 'Use "New Project" to add your first client and project.', 'freelancer-time-log-pro' ); ?></p>
				</div>

				<div class="tg-tablefoot">
					<span class="tg-muted" id="tg-projects-count">
						<?php
						printf(
							/* translators: %d: number of projects */
							esc_html( _n( '%d project', '%d projects', count( $projects ), 'freelancer-time-log-pro' ) ),
							count( $projects )
						);
						?>
					</span>
				</div>
			</div>

			<div class="tg-card tg-card-pad">
				<h2 class="tg-section-title"><?php esc_html_e( 'Settings', 'freelancer-time-log-pro' ); ?></h2>
				<div class="tg-grid-2">
					<div>
						<label class="awd-ttt-label" for="tg-currency"><?php esc_html_e( 'Currency symbol', 'freelancer-time-log-pro' ); ?></label>
						<input type="text" id="tg-currency" class="tg-input" maxlength="5"
							name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[currency]"
							value="<?php echo esc_attr( $this->currency() ); ?>" />
					</div>
					<div>
						<label class="awd-ttt-label" for="tg-default-rate"><?php esc_html_e( 'Default hourly rate for new projects', 'freelancer-time-log-pro' ); ?></label>
						<input type="number" step="0.01" min="0" id="tg-default-rate" class="tg-input"
							name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[default_rate]"
							value="<?php echo esc_attr( number_format( (float) $settings['default_rate'], 2, '.', '' ) ); ?>" />
					</div>
				</div>

				<p class="tg-apply-rates">
					<a class="tg-btn tg-btn-ghost" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=frtlp_tlog_apply_rates' ), 'frtlp_tlog_apply_rates' ) ); ?>">
						<span class="dashicons dashicons-update"></span><?php esc_html_e( 'Apply rates to entries without a rate', 'freelancer-time-log-pro' ); ?>
					</a>
					<span class="tg-muted tg-savehint"><?php esc_html_e( 'Save your rates first. Entries that already have a rate are left untouched.', 'freelancer-time-log-pro' ); ?></span>
				</p>
			</div>

			<p class="tg-savebar">
				<button type="submit" class="tg-btn tg-btn-primary tg-btn-lg"><?php esc_html_e( 'Save changes', 'freelancer-time-log-pro' ); ?></button>
				<span class="tg-muted tg-savehint"><?php esc_html_e( 'Rows without a client or a project name are skipped.', 'freelancer-time-log-pro' ); ?></span>
			</p>
		</form>
		</div>
		<?php
	}
}

} // end class_exists() guard.

/*
 * Boot once per request, no matter how often this file is executed.
 */
if ( ! isset( $GLOBALS['frtlp_time_tracker'] ) ) {
	$GLOBALS['frtlp_time_tracker'] = new FRTLP_Time_Tracker();
}
