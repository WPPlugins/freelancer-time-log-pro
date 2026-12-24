<?php
/**
 * Plugin Name: TimeGuard - Freelancer Time Log Pro
 * Plugin URI:  https://guardplugins.com/products/timeguard/
 * Description: A lightweight and efficient time tracker for freelancers to log, manage, and review working hours, rates and earnings.
 * Version:     1.2.3
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:      Fred van der Meijde - GuardPlugins
 * Author URI:  https://guardplugins.com/about/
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
	define( 'FRTLP_VERSION', '1.2.3' );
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

	const DB_VERSION               = '1.3.0';
	const DB_VERSION_OPTION        = 'frtlp_tlog_db_version';
	const OPTION_PROJECTS          = 'frtlp_tlog_projects';
	const OPTION_SETTINGS          = 'frtlp_tlog_settings_opts';
	const OPTION_PLAN_KINDS        = 'frtlp_tlog_plan_kinds';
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
		'settings' => '',
		'export'   => '',
		'planning' => '',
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
		add_action( 'wp_ajax_frtlp_tlog_update_entry', array( $this, 'ajax_update_entry' ) );
		add_action( 'wp_ajax_frtlp_tlog_toggle_billable', array( $this, 'ajax_toggle_billable' ) );
		add_action( 'wp_ajax_frtlp_tlog_delete_entry', array( $this, 'ajax_delete_entry' ) );
		add_action( 'wp_ajax_frtlp_tlog_delete_all', array( $this, 'ajax_delete_all' ) );
		add_action( 'wp_ajax_frtlp_tlog_delete_project', array( $this, 'ajax_delete_project' ) );

		// Planning (calendar).
		add_action( 'wp_ajax_frtlp_tlog_plan_list', array( $this, 'ajax_plan_list' ) );
		add_action( 'wp_ajax_frtlp_tlog_plan_save', array( $this, 'ajax_plan_save' ) );
		add_action( 'wp_ajax_frtlp_tlog_plan_delete', array( $this, 'ajax_plan_delete' ) );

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
	 * Planning (calendar) table name.
	 */
	private function plan_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'frtlp_planning';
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

		// Planning items. Dates are stored as plain local calendar dates
		// (the site's timezone), not timestamps: "Friday the 16th" must stay
		// Friday the 16th whatever the server or the visitor's clock says.
		$plan_table = $this->plan_table();
		$plan_sql   = "CREATE TABLE {$plan_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			title VARCHAR(190) NOT NULL,
			notes TEXT NULL,
			kind VARCHAR(20) NOT NULL DEFAULT 'note',
			start_date DATE NOT NULL,
			end_date DATE NOT NULL,
			start_time CHAR(5) NOT NULL DEFAULT '',
			end_time CHAR(5) NOT NULL DEFAULT '',
			created_at_gmt BIGINT UNSIGNED NOT NULL,
			updated_at_gmt BIGINT UNSIGNED NOT NULL,
			PRIMARY KEY  (id),
			KEY user_dates (user_id, start_date, end_date)
		) {$charset};";

		dbDelta( $plan_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery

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
		$this->normalize_project_labels();
	}

	/**
	 * Rewrite every entry's project_label to the current canonical form.
	 *
	 * Entries logged before 1.1.0 used an em-dash separator ("Client — Project")
	 * while 1.1.0+ uses a hyphen ("Client - Project"). That left two labels for
	 * the same client + project, which split a project's totals on the Projects
	 * screen and made per-project export/delete miss half the rows. This unifies
	 * them so a project is one project again.
	 */
	private function normalize_project_labels(): void {
		global $wpdb;

		$table = $this->table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$pairs = $wpdb->get_results( "SELECT DISTINCT client_user_id, project FROM {$table}", ARRAY_A );

		foreach ( (array) $pairs as $pair ) {
			$cid  = (int) $pair['client_user_id'];
			$proj = (string) $pair['project'];
			$u    = get_userdata( $cid );
			$name = $u ? $u->display_name : __( 'Unknown', 'freelancer-time-log-pro' );

			$label = $name . ' - ' . $proj;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array( 'project_label' => $label ),
				array(
					'client_user_id' => $cid,
					'project'        => $proj,
				),
				array( '%s' ),
				array( '%d', '%s' )
			);
		}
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
					'page'        => 'frtlp-tlog-settings',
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
				'save_changes'           => __( 'Save changes', 'freelancer-time-log-pro' ),
				'new_title'              => __( 'New time entry', 'freelancer-time-log-pro' ),
				'edit_title'             => __( 'Edit time entry', 'freelancer-time-log-pro' ),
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
				/* translators: 1: number of items, 2: type being removed, 3: type the items move to */
				'kind_remove_used'       => __( '%1$d planning item(s) use "%2$s". When you save, they move to "%3$s". Remove this type?', 'freelancer-time-log-pro' ),
				'kind_last'              => __( 'Keep at least one type.', 'freelancer-time-log-pro' ),
				'kind_max'               => __( 'You can have up to 12 types.', 'freelancer-time-log-pro' ),
				'kind_unsaved'           => __( 'Unsaved changes', 'freelancer-time-log-pro' ),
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

		$this->hooks['planning'] = add_submenu_page(
			'frtlp-tlog',
			__( 'Planning', 'freelancer-time-log-pro' ),
			__( 'Planning', 'freelancer-time-log-pro' ),
			'read',
			'frtlp-tlog-planning',
			array( $this, 'planning_page' )
		);

		$this->hooks['export'] = add_submenu_page(
			'frtlp-tlog',
			__( 'Export', 'freelancer-time-log-pro' ),
			__( 'Export', 'freelancer-time-log-pro' ),
			'read',
			'frtlp-tlog-export',
			array( $this, 'export_page' )
		);

		$this->hooks['settings'] = add_submenu_page(
			'frtlp-tlog',
			__( 'Settings', 'freelancer-time-log-pro' ),
			__( 'Settings', 'freelancer-time-log-pro' ),
			'manage_options',
			'frtlp-tlog-settings',
			array( $this, 'settings_page' )
		);
	}

	/**
	 * Register the settings that back the Projects screen.
	 */
	public function register_settings() {
		register_setting(
			'frtlp_tlog_projects_group',
			self::OPTION_PROJECTS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_projects' ),
				'default'           => array(),
			)
		);

		register_setting(
			'frtlp_tlog_plan_group',
			self::OPTION_PLAN_KINDS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_plan_kinds' ),
				'default'           => array(),
			)
		);

		register_setting(
			'frtlp_tlog_settings_group',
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
							<button type="button" class="tg-btn tg-btn-secondary" id="awd-ttt-choice-resume"><?php esc_html_e( 'Resume', 'freelancer-time-log-pro' ); ?></button>
							<button type="button" class="tg-btn tg-btn-danger" id="awd-ttt-choice-discard"><?php esc_html_e( 'Discard', 'freelancer-time-log-pro' ); ?></button>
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
					<button type="button" class="tg-btn tg-btn-secondary" id="awd-ttt-cancel"><?php esc_html_e( 'Cancel', 'freelancer-time-log-pro' ); ?></button>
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
					<button type="button" class="tg-btn tg-btn-secondary tg-btn-sm" id="awd-ttt-float-stop"><?php esc_html_e( 'Stop', 'freelancer-time-log-pro' ); ?></button>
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
	 * Update an existing entry.
	 *
	 * Reuses the manual-entry form so the project, date, duration, ticket, tag,
	 * description and billable flag of a logged entry can all be corrected after
	 * the fact. The Date field maps to created_at_gmt -- the value the Entries
	 * table shows and filters on -- and the hourly rate follows the selected
	 * project, exactly like a manual entry. Ownership is enforced the same way
	 * as delete and toggle-billable.
	 */
	public function ajax_update_entry() {
		$this->ajax_check();

		global $wpdb;

		$user_id = get_current_user_id();
		$table   = $this->table();

		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid entry.', 'freelancer-time-log-pro' ) ), 400 );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, user_id FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Entry not found.', 'freelancer-time-log-pro' ) ), 404 );
		}

		if ( ! $this->can_manage() && (int) $row['user_id'] !== $user_id ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed', 'freelancer-time-log-pro' ) ), 403 );
		}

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
		$ok = $wpdb->update(
			$table,
			array(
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
			array( 'id' => $id ),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%f', '%d', '%d', '%d', '%d' ),
			array( '%d' )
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

		// Accept either the new combined "target" field (from the Export screen)
		// or the legacy scope/value pair (from the quick links).
		$scope = isset( $_GET['scope'] ) ? sanitize_key( wp_unslash( $_GET['scope'] ) ) : 'all';
		$val   = isset( $_GET['value'] ) ? sanitize_text_field( wp_unslash( $_GET['value'] ) ) : '';

		if ( isset( $_GET['target'] ) ) {
			$target = sanitize_text_field( wp_unslash( $_GET['target'] ) );
			if ( 0 === strpos( $target, 'project|' ) ) {
				$scope = 'project';
				$val   = (string) substr( $target, 8 );
			} elseif ( 0 === strpos( $target, 'client|' ) ) {
				$scope = 'client';
				$val   = (string) substr( $target, 7 );
			} else {
				$scope = 'all';
				$val   = '';
			}
		}

		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : 'csv';
		if ( ! in_array( $format, array( 'csv', 'xlsx' ), true ) ) {
			$format = 'csv';
		}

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

		$header = array(
			__( 'Date', 'freelancer-time-log-pro' ),
			__( 'Client', 'freelancer-time-log-pro' ),
			__( 'Project', 'freelancer-time-log-pro' ),
			__( 'Tag', 'freelancer-time-log-pro' ),
			__( 'Ticket', 'freelancer-time-log-pro' ),
			__( 'Description', 'freelancer-time-log-pro' ),
			__( 'Duration', 'freelancer-time-log-pro' ),
			__( 'Hours', 'freelancer-time-log-pro' ),
			__( 'Billable', 'freelancer-time-log-pro' ),
			__( 'Rate', 'freelancer-time-log-pro' ),
			__( 'Amount', 'freelancer-time-log-pro' ),
		);

		$data          = array();
		$total_seconds = 0;
		$total_amount  = 0.0;

		foreach ( $rows as $r ) {
			$client_name = '';
			if ( ! empty( $r['client_user_id'] ) ) {
				$u           = get_userdata( (int) $r['client_user_id'] );
				$client_name = $u ? $u->display_name : '';
			}

			$seconds  = (int) $r['duration_seconds'];
			$rate     = (float) ( $r['hourly_rate'] ?? 0 );
			$billable = ! isset( $r['billable'] ) || (int) $r['billable'];
			$amount   = $billable ? round( ( $seconds / 3600 ) * $rate, 2 ) : 0.0;
			$hours    = round( $seconds / 3600, 2 );

			$total_seconds += $seconds;
			$total_amount  += $amount;

			$data[] = array(
				get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $r['created_at_gmt'] ), get_option( 'date_format' ) ),
				$client_name,
				(string) ( $r['project'] ?? '' ),
				(string) ( $r['tag'] ?? '' ),
				(string) ( $r['ticket'] ?? '' ),
				(string) ( $r['description'] ?? '' ),
				$this->fmt_hm( $seconds ),
				$hours,
				$billable ? __( 'yes', 'freelancer-time-log-pro' ) : __( 'no', 'freelancer-time-log-pro' ),
				round( $rate, 2 ),
				$amount,
			);
		}

		// Columns 7 (Hours), 9 (Rate) and 10 (Amount) are real numbers.
		$numeric = array( 7, 9, 10 );

		$totals = array(
			'label'         => __( 'Total', 'freelancer-time-log-pro' ),
			'label_col'     => 0,
			'duration_col'  => 6,
			'duration_text' => $this->fmt_hm( $total_seconds ),
			'hours_col'     => 7,
			'hours'         => round( $total_seconds / 3600, 2 ),
			'amount_col'    => 10,
			'amount'        => round( $total_amount, 2 ),
		);

		if ( 'xlsx' === $format && class_exists( 'ZipArchive' ) ) {
			$this->stream_xlsx( 'timeguard-' . $filename_part . '-' . gmdate( 'Y-m-d' ) . '.xlsx', $header, $data, $numeric, $totals );
		}

		$filename = 'timeguard-' . $filename_part . '-' . gmdate( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $out, $header );

		foreach ( $data as $row ) {
			foreach ( $numeric as $i ) {
				$row[ $i ] = number_format( (float) $row[ $i ], 2, '.', '' );
			}
			fputcsv( $out, $row );
		}

		// Totals row.
		$totals_row                          = array_fill( 0, count( $header ), '' );
		$totals_row[ $totals['label_col'] ]  = $totals['label'];
		$totals_row[ $totals['duration_col'] ] = $totals['duration_text'];
		$totals_row[ $totals['hours_col'] ]  = number_format( (float) $totals['hours'], 2, '.', '' );
		$totals_row[ $totals['amount_col'] ] = number_format( (float) $totals['amount'], 2, '.', '' );
		fputcsv( $out, $totals_row );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * Escape a value for inline XLSX XML.
	 *
	 * @param string $v Value.
	 */
	private function xlsx_esc( string $v ): string {
		return str_replace(
			array( '&', '<', '>' ),
			array( '&amp;', '&lt;', '&gt;' ),
			$v
		);
	}

	/**
	 * Stream a styled .xlsx workbook and exit.
	 *
	 * A minimal, dependency-free writer: the file is a ZIP of the handful of
	 * XML parts Excel needs. Header row is bold and frozen, an autofilter is
	 * applied, and the numeric columns carry a 0.00 number format so totals
	 * work without touching a single column.
	 *
	 * @param string $filename Download filename.
	 * @param array  $header   Header labels.
	 * @param array  $data     Row data.
	 * @param array  $numeric  Zero-based indexes of numeric columns.
	 */
	private function stream_xlsx( string $filename, array $header, array $data, array $numeric, array $totals = array() ): void {
		$col = static function ( $i ) {
			$s = '';
			++$i;
			while ( $i > 0 ) {
				$m = ( $i - 1 ) % 26;
				$s = chr( 65 + $m ) . $s;
				$i = (int) ( ( $i - $m ) / 26 );
			}
			return $s;
		};

		$numeric = array_flip( $numeric );
		$last_col = $col( count( $header ) - 1 );

		// Header row.
		$sheet = '<row r="1">';
		foreach ( $header as $c => $label ) {
			$sheet .= '<c r="' . $col( $c ) . '1" t="inlineStr" s="1"><is><t xml:space="preserve">' . $this->xlsx_esc( (string) $label ) . '</t></is></c>';
		}
		$sheet .= '</row>';

		// Data rows.
		$rownum = 2;
		foreach ( $data as $row ) {
			$sheet .= '<row r="' . $rownum . '">';
			foreach ( $row as $c => $val ) {
				$ref = $col( $c ) . $rownum;
				if ( isset( $numeric[ $c ] ) ) {
					$sheet .= '<c r="' . $ref . '" s="2"><v>' . number_format( (float) $val, 2, '.', '' ) . '</v></c>';
				} else {
					$sheet .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . $this->xlsx_esc( (string) $val ) . '</t></is></c>';
				}
			}
			$sheet .= '</row>';
			++$rownum;
		}

		$data_last = $rownum - 1; // last data row number (row 1 is the header)

		// Totals row: bold, with live SUM formulas for hours and amount.
		if ( ! empty( $totals ) && $data_last >= 2 ) {
			$sheet .= '<row r="' . $rownum . '">';

			$hcol = $col( (int) $totals['hours_col'] );
			$acol = $col( (int) $totals['amount_col'] );

			$sheet .= '<c r="' . $col( (int) $totals['label_col'] ) . $rownum . '" t="inlineStr" s="1"><is><t xml:space="preserve">' . $this->xlsx_esc( (string) $totals['label'] ) . '</t></is></c>';
			$sheet .= '<c r="' . $col( (int) $totals['duration_col'] ) . $rownum . '" t="inlineStr" s="1"><is><t xml:space="preserve">' . $this->xlsx_esc( (string) $totals['duration_text'] ) . '</t></is></c>';
			$sheet .= '<c r="' . $hcol . $rownum . '" s="3"><f>SUM(' . $hcol . '2:' . $hcol . $data_last . ')</f><v>' . number_format( (float) $totals['hours'], 2, '.', '' ) . '</v></c>';
			$sheet .= '<c r="' . $acol . $rownum . '" s="3"><f>SUM(' . $acol . '2:' . $acol . $data_last . ')</f><v>' . number_format( (float) $totals['amount'], 2, '.', '' ) . '</v></c>';

			$sheet .= '</row>';
			++$rownum;
		}

		$widths = array( 13, 20, 20, 12, 10, 60, 10, 9, 10, 10, 11 );
		$cols   = '';
		foreach ( $header as $c => $label ) {
			$w      = isset( $widths[ $c ] ) ? $widths[ $c ] : 14;
			$cols  .= '<col min="' . ( $c + 1 ) . '" max="' . ( $c + 1 ) . '" width="' . $w . '" customWidth="1"/>';
		}

		$xml_decl     = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
		$content_types = $xml_decl . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>';
		$rels         = $xml_decl . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
		$workbook     = $xml_decl . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="TimeGuard" sheetId="1" r:id="rId1"/></sheets></workbook>';
		$wb_rels      = $xml_decl . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
		$styles       = $xml_decl . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="2" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
		$filter_last  = ( ! empty( $totals ) && $data_last >= 2 ) ? $data_last : ( $rownum - 1 );
		$worksheet    = $xml_decl . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>' . $cols . '</cols><sheetData>' . $sheet . '</sheetData><autoFilter ref="A1:' . $last_col . $filter_last . '"/></worksheet>';

		$tmp = wp_tempnam( $filename );
		$zip = new ZipArchive();

		if ( true !== $zip->open( $tmp, ZipArchive::OVERWRITE ) ) {
			wp_die( esc_html__( 'Could not create the Excel file. Try CSV instead.', 'freelancer-time-log-pro' ) );
		}

		$zip->addFromString( '[Content_Types].xml', $content_types );
		$zip->addFromString( '_rels/.rels', $rels );
		$zip->addFromString( 'xl/workbook.xml', $workbook );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', $wb_rels );
		$zip->addFromString( 'xl/styles.xml', $styles );
		$zip->addFromString( 'xl/worksheets/sheet1.xml', $worksheet );
		$zip->close();

		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . filesize( $tmp ) );

		readfile( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		wp_delete_file( $tmp );
		exit;
	}

	/* =========================================================
	 * Admin pages
	 * ======================================================= */

	/**
	 * Totals for one user over one period.
	 *
	 * Shared by the Entries stat cards and the status strip on the other
	 * tabs, so both always report the same numbers.
	 *
	 * @param int $user_id   User ID.
	 * @param int $start_gmt Period start (GMT timestamp).
	 * @param int $end_gmt   Period end (GMT timestamp).
	 */
	private function period_totals( int $user_id, int $start_gmt, int $end_gmt ): array {
		global $wpdb;

		$table = $this->table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS entry_count,
					COALESCE(SUM(duration_seconds), 0) AS total_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds ELSE 0 END), 0) AS billable_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds * hourly_rate / 3600 ELSE 0 END), 0) AS earnings,
					COALESCE(SUM(CASE WHEN billable = 1 AND ( hourly_rate IS NULL OR hourly_rate <= 0 ) THEN 1 ELSE 0 END), 0) AS unrated
				 FROM {$table}
				 WHERE user_id = %d AND created_at_gmt >= %d AND created_at_gmt < %d",
				$user_id,
				$start_gmt,
				$end_gmt
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$last = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at_gmt) FROM {$table} WHERE user_id = %d", $user_id ) );

		$total    = (int) ( $row['total_seconds'] ?? 0 );
		$billable = (int) ( $row['billable_seconds'] ?? 0 );

		return array(
			'entries'  => (int) ( $row['entry_count'] ?? 0 ),
			'total'    => $total,
			'billable' => $billable,
			'pct'      => $total > 0 ? (int) round( ( $billable / $total ) * 100 ) : 0,
			'earnings' => (float) ( $row['earnings'] ?? 0 ),
			'unrated'  => (int) ( $row['unrated'] ?? 0 ),
			'last'     => $last,
			'timer'    => $this->state_status( $this->get_running_state( $user_id ) ),
		);
	}

	/**
	 * The four status cards, as data: value, label, pill and one line of
	 * explanation each. The cards and the strip both read from this, so a
	 * pill and its strip item can never disagree.
	 *
	 * Pill colours follow the Guard UI kit: green = fine, blue = info,
	 * orange = worth a look, off = nothing to report yet.
	 *
	 * @param array  $t            Totals from period_totals().
	 * @param string $period_label Human label of the period.
	 */
	private function status_cards( array $t, string $period_label ): array {
		// Total time: carries the live timer state, because that is what
		// explains the number while you are working.
		if ( 'running' === $t['timer'] ) {
			$total_pill = array( 'green', __( 'Timer running', 'freelancer-time-log-pro' ) );
			$total_sub  = __( 'The running timer is added when you stop it.', 'freelancer-time-log-pro' );
		} elseif ( 'paused' === $t['timer'] ) {
			$total_pill = array( 'orange', __( 'Timer paused', 'freelancer-time-log-pro' ) );
			$total_sub  = __( 'A paused timer is waiting to be finalized or resumed.', 'freelancer-time-log-pro' );
		} elseif ( $t['total'] > 0 ) {
			$total_pill = array( 'blue', __( 'Time logged', 'freelancer-time-log-pro' ) );
			$total_sub  = __( 'All time you logged in this period.', 'freelancer-time-log-pro' );
		} else {
			$total_pill = array( 'off', __( 'Nothing logged yet', 'freelancer-time-log-pro' ) );
			$total_sub  = __( 'Press Start in the toolbar, or add an entry manually.', 'freelancer-time-log-pro' );
		}

		// Billable share.
		if ( $t['total'] <= 0 ) {
			$bill_pill = array( 'off', __( 'No time yet', 'freelancer-time-log-pro' ) );
		} elseif ( $t['pct'] >= 70 ) {
			$bill_pill = array( 'green', __( 'Healthy ratio', 'freelancer-time-log-pro' ) );
		} elseif ( $t['pct'] >= 40 ) {
			$bill_pill = array( 'blue', __( 'Mixed', 'freelancer-time-log-pro' ) );
		} else {
			$bill_pill = array( 'orange', __( 'Mostly non-billable', 'freelancer-time-log-pro' ) );
		}

		// Earnings: a billable entry without a rate earns nothing, which is
		// the one thing here that silently costs money.
		if ( $t['unrated'] > 0 ) {
			$earn_pill = array(
				'orange',
				/* translators: %d: number of billable entries without an hourly rate */
				sprintf( _n( '%d entry without a rate', '%d entries without a rate', $t['unrated'], 'freelancer-time-log-pro' ), $t['unrated'] ),
			);
			$earn_sub  = __( 'Set a project rate, then apply it under Settings.', 'freelancer-time-log-pro' );
		} elseif ( $t['earnings'] > 0 ) {
			$earn_pill = array( 'green', __( 'Earning', 'freelancer-time-log-pro' ) );
			$earn_sub  = __( 'Billable time multiplied by each entry\'s rate.', 'freelancer-time-log-pro' );
		} else {
			$earn_pill = array( 'off', __( 'No earnings yet', 'freelancer-time-log-pro' ) );
			$earn_sub  = __( 'Billable time multiplied by each entry\'s rate.', 'freelancer-time-log-pro' );
		}

		// Entries: how recently anything was logged at all.
		if ( $t['last'] <= 0 ) {
			$ent_pill = array( 'off', __( 'No entries yet', 'freelancer-time-log-pro' ) );
		} else {
			$age = time() - $t['last'];
			/* translators: %s: human time difference, e.g. "3 days" */
			$ago = sprintf( __( 'Last entry %s ago', 'freelancer-time-log-pro' ), human_time_diff( $t['last'], time() ) );
			if ( $age < DAY_IN_SECONDS ) {
				$ent_pill = array( 'green', __( 'Logged today', 'freelancer-time-log-pro' ) );
			} elseif ( $age < 7 * DAY_IN_SECONDS ) {
				$ent_pill = array( 'blue', $ago );
			} else {
				$ent_pill = array( 'orange', $ago );
			}
		}

		$manage = $this->can_manage();

		return array(
			array(
				'key'   => 'total',
				'title' => __( 'Total Time', 'freelancer-time-log-pro' ),
				'icon'  => 'clock',
				'tone'  => 'blue',
				'acc'   => 'rgba(37,99,235,.13)',
				'value' => $this->fmt_hm( $t['total'] ),
				'lbl'   => $period_label,
				'pill'  => $total_pill,
				'sub'   => $total_sub,
				'strip' => __( 'total', 'freelancer-time-log-pro' ),
				'href'  => '',
			),
			array(
				'key'   => 'billable',
				'title' => __( 'Billable Time', 'freelancer-time-log-pro' ),
				'icon'  => 'check',
				'tone'  => 'green',
				'acc'   => 'rgba(22,163,74,.13)',
				'value' => $this->fmt_hm( $t['billable'] ),
				/* translators: %d: percentage of total time that is billable */
				'lbl'   => sprintf( __( '%d%% of total', 'freelancer-time-log-pro' ), $t['pct'] ),
				'pill'  => $bill_pill,
				'sub'   => __( 'Toggle billable per entry in the table below.', 'freelancer-time-log-pro' ),
				/* translators: %d: billable percentage */
				'strip' => sprintf( __( 'billable (%d%%)', 'freelancer-time-log-pro' ), $t['pct'] ),
				'href'  => '',
			),
			array(
				'key'   => 'earnings',
				'title' => __( 'Earnings', 'freelancer-time-log-pro' ),
				'icon'  => 'money',
				'tone'  => 'amber',
				'acc'   => 'rgba(180,83,9,.12)',
				'value' => $this->fmt_money( $t['earnings'] ),
				'lbl'   => $period_label,
				'pill'  => $earn_pill,
				'sub'   => $earn_sub,
				'strip' => __( 'earned', 'freelancer-time-log-pro' ),
				'href'  => $manage ? admin_url( 'admin.php?page=frtlp-tlog-projects' ) : '',
			),
			array(
				'key'   => 'entries',
				'title' => __( 'Entries', 'freelancer-time-log-pro' ),
				'icon'  => 'chart',
				'tone'  => 'purple',
				'acc'   => 'rgba(124,58,237,.12)',
				'value' => (string) $t['entries'],
				'count' => $t['entries'],
				'lbl'   => $period_label,
				'pill'  => $ent_pill,
				'sub'   => __( 'Export them per project or client as Excel or CSV.', 'freelancer-time-log-pro' ),
				'strip' => _n( 'entry', 'entries', $t['entries'], 'freelancer-time-log-pro' ),
				'href'  => admin_url( 'admin.php?page=frtlp-tlog-export' ),
			),
		);
	}

	/**
	 * The four status cards on the Entries screen — the HelpGuard /
	 * WarpGuard anatomy: icon disc + caps title (+ chevron when the card
	 * links somewhere), the value, a label, a status pill with a pulsing
	 * dot and one line of plain explanation, over a soft accent hill and a
	 * faint outline watermark.
	 *
	 * @param array  $t            Totals from period_totals().
	 * @param string $period_label Human label of the period.
	 */
	private function render_stat_cards( array $t, string $period_label ): void {
		$chev = '<span class="tg-stat-chev"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg></span>';

		echo '<div id="tg-cards" class="tg-statgrid">';

		foreach ( $this->status_cards( $t, $period_label ) as $c ) {
			echo '<div class="tg-stat' . ( '' !== $c['href'] ? ' is-link' : '' ) . '" style="--acc:' . esc_attr( $c['acc'] ) . '">';
			echo '<span class="tg-stat-hill"></span>';
			echo '<span class="tg-stat-ghost tg-ghost-' . esc_attr( $c['tone'] ) . '">' . $this->icon( $c['icon'], 120 ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			if ( '' !== $c['href'] ) {
				echo '<a class="tg-stat-overlay" href="' . esc_url( $c['href'] ) . '" aria-label="' . esc_attr( $c['title'] ) . '"></a>';
			}

			echo '<div class="tg-stat-head">';
			echo '<span class="tg-stat-disc tg-tone-' . esc_attr( $c['tone'] ) . '">' . $this->icon( $c['icon'], 22 ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<span class="tg-stat-title">' . esc_html( $c['title'] ) . '</span>';
			if ( '' !== $c['href'] ) {
				echo $chev; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</div>';

			echo '<div class="tg-stat-body">';
			if ( isset( $c['count'] ) ) {
				echo '<div class="tg-stat-num" data-count="' . esc_attr( (string) (int) $c['count'] ) . '">' . esc_html( $c['value'] ) . '</div>';
			} else {
				echo '<div class="tg-stat-num">' . esc_html( $c['value'] ) . '</div>';
			}
			echo '<div class="tg-stat-lbl">' . esc_html( $c['lbl'] ) . '</div>';
			echo '<span class="tg-stat-pill ' . esc_attr( $c['pill'][0] ) . '"><span class="d"></span>' . esc_html( $c['pill'][1] ) . '</span>';
			echo '<div class="tg-stat-sub">' . esc_html( $c['sub'] ) . '</div>';
			echo '</div>';

			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * The four pills in one line, on every tab but Entries.
	 *
	 * Same reasoning as WarpGuard's strip: the cards are 190px tall and
	 * belong on the screen where you read them; next to a currency field
	 * you only want to know where the week stands. One row, the four
	 * values coloured by their pill, and the timer state that explains
	 * them. The whole strip links back to Entries.
	 */
	private function render_status_strip(): void {
		$user_id = get_current_user_id();

		list( $start_gmt, $end_gmt ) = $this->period_bounds( 'week' );

		$t     = $this->period_totals( $user_id, $start_gmt, $end_gmt );
		$label = __( 'This week', 'freelancer-time-log-pro' );
		$tone  = array(
			'green'  => 'is-green',
			'blue'   => 'is-blue',
			'orange' => 'is-orange',
			'red'    => 'is-orange',
			'off'    => 'is-muted',
		);

		echo '<a class="tg-strip" href="' . esc_url( admin_url( 'admin.php?page=frtlp-tlog' ) ) . '">';
		echo '<span class="tg-strip-period">' . $this->icon( 'clock', 14 ) . esc_html( $label ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		$first = true;
		foreach ( $this->status_cards( $t, $label ) as $c ) {
			if ( ! $first ) {
				echo '<span class="tg-strip-sep"></span>';
			}
			$first = false;

			$cls = isset( $tone[ $c['pill'][0] ] ) ? $tone[ $c['pill'][0] ] : 'is-muted';

			printf(
				'<span class="tg-strip-item %1$s" title="%2$s"><span class="tg-strip-dot"></span><b>%3$s</b> %4$s</span>',
				esc_attr( $cls ),
				esc_attr( $c['title'] . ': ' . $c['pill'][1] ),
				esc_html( $c['value'] ),
				esc_html( $c['strip'] )
			);
		}

		if ( 'running' === $t['timer'] ) {
			echo '<span class="tg-strip-tail is-green"><span class="tg-strip-bars"><i></i><i></i><i></i></span>' . esc_html__( 'timer running', 'freelancer-time-log-pro' ) . '</span>';
		} elseif ( 'paused' === $t['timer'] ) {
			echo '<span class="tg-strip-tail is-orange">' . esc_html__( 'timer paused', 'freelancer-time-log-pro' ) . '</span>';
		} else {
			echo '<span class="tg-strip-tail is-muted">' . esc_html__( 'timer idle', 'freelancer-time-log-pro' ) . '</span>';
		}

		echo '</a>';
	}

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
		if ( '' !== $icon ) {
			echo '<span class="tg-page-icon dashicons ' . esc_attr( $icon ) . '"></span>';
		}
		echo '<div><h1 class="tg-page-title">' . esc_html( $title ) . '</h1>';
		echo '<p class="tg-page-sub">' . esc_html( $subtitle ) . '</p></div>';
		echo '</div>';

		if ( '' !== $action ) {
			// $action is always plugin-generated markup (buttons or our inline
			// icon), never user input, so it is safe to print as-is.
			echo '<div class="tg-page-head-right">' . $action . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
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
	 * Inline stroke icon in the Guard family style.
	 *
	 * @param string $name Icon name.
	 * @param int    $size Pixel size.
	 */
	private function icon( string $name, int $size = 18 ): string {
		$paths = array(
			'clock'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
			'portfolio' => '<path d="M21 8v12H3V8"/><path d="M1 3h22v5H1z"/><path d="M10 12h4"/>',
			'gear'      => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.87l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.87-.34 1.7 1.7 0 0 0-1 1.55V21a2 2 0 1 1-4 0v-.09a1.7 1.7 0 0 0-1-1.55 1.7 1.7 0 0 0-1.87.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.7 1.7 0 0 0 .34-1.87 1.7 1.7 0 0 0-1.55-1H3a2 2 0 1 1 0-4h.09a1.7 1.7 0 0 0 1.55-1 1.7 1.7 0 0 0-.34-1.87l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.7 1.7 0 0 0 1.87.34h.01a1.7 1.7 0 0 0 1-1.55V3a2 2 0 1 1 4 0v.09a1.7 1.7 0 0 0 1 1.55h.01a1.7 1.7 0 0 0 1.87-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.7 1.7 0 0 0-.34 1.87v.01a1.7 1.7 0 0 0 1.55 1H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.55 1z"/>',
			'download'  => '<path d="M12 4v10"/><path d="m8 11 4 4 4-4"/><path d="M5 19h14"/>',
			'shield'    => '<path d="M12 3l8 3v6c0 4.5-3.2 7.8-8 9-4.8-1.2-8-4.5-8-9V6l8-3z"/><path d="m9 12 2 2 4-4"/>',
			'chart'     => '<path d="M4 20V10"/><path d="M10 20V4"/><path d="M16 20v-6"/><path d="M22 20H2"/>',
			'check'     => '<circle cx="12" cy="12" r="9"/><path d="m8.5 12 2.5 2.5 5-5"/>',
			'money'     => '<circle cx="12" cy="12" r="9"/><path d="M15 9.2a3.6 3.6 0 1 0 0 5.6"/><path d="M8 11h5"/><path d="M8 13.5h5"/>',
			'plus'      => '<path d="M12 5v14"/><path d="M5 12h14"/>',
			'calendar'  => '<rect x="3" y="4.5" width="18" height="16.5" rx="2.5"/><path d="M3 9.5h18"/><path d="M8 2.5v4"/><path d="M16 2.5v4"/><path d="M7.5 13.5h3"/><path d="M13.5 13.5h3"/><path d="M7.5 17h3"/>',
			'paw'       => '<g fill="currentColor" stroke="none"><ellipse cx="5.6" cy="10.4" rx="2.1" ry="2.7"/><ellipse cx="9.6" cy="5.9" rx="2.1" ry="2.8"/><ellipse cx="14.6" cy="5.9" rx="2.1" ry="2.8"/><ellipse cx="18.6" cy="10.4" rx="2.1" ry="2.7"/><path d="M12.1 11.6c-2.7 0-5.6 3.5-5.6 6.1 0 1.8 1.3 2.7 2.9 2.7 1.1 0 1.8-.6 2.7-.6s1.6.6 2.7.6c1.6 0 2.9-.9 2.9-2.7 0-2.6-2.9-6.1-5.6-6.1z"/></g>',
			'left'      => '<path d="m15 18-6-6 6-6"/>',
			'right'     => '<path d="m9 18 6-6-6-6"/>',
		);

		$d = isset( $paths[ $name ] ) ? $paths[ $name ] : $paths['shield'];

		return '<svg width="' . (int) $size . '" height="' . (int) $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
	}

	/**
	 * Open the Guard-style app shell: dark sidebar + main column.
	 *
	 * @param string $active Active nav key (entries|projects).
	 */
	private function render_shell_open( string $active ): void {
		// WordPress relocates admin notices to just before .wp-header-end.
		// Without this marker they are injected after our first <h1>, which
		// drops unrelated plugin notices inside the hero card.
		echo '<hr class="wp-header-end" />';

		$entries_url  = admin_url( 'admin.php?page=frtlp-tlog' );
		$projects_url = admin_url( 'admin.php?page=frtlp-tlog-projects' );
		$export_url   = admin_url( 'admin.php?page=frtlp-tlog-export' );

		echo '<div class="tg-app">';

		echo '<aside class="tg-side" aria-label="' . esc_attr__( 'TimeGuard navigation', 'freelancer-time-log-pro' ) . '">';
		echo '<div class="tg-side-inner">';

		// Brand.
		echo '<div class="tg-side-brand">';
		echo '<span class="tg-side-logo">' . $this->icon( 'shield', 22 ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<span class="tg-side-name">TimeGuard <span class="tg-side-ver">v' . esc_html( FRTLP_VERSION ) . '</span></span>';
		echo '</div>';

		// Tracking group.
		echo '<div class="tg-nav-label">' . esc_html__( 'Tracking', 'freelancer-time-log-pro' ) . '</div>';
		echo '<nav class="tg-nav">';
		printf(
			'<a class="tg-nav-a%s" href="%s"%s>%s<span>%s</span></a>',
			'entries' === $active ? ' is-active' : '',
			esc_url( $entries_url ),
			'entries' === $active ? ' aria-current="page"' : '',
			$this->icon( 'clock' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html__( 'Entries', 'freelancer-time-log-pro' )
		);

		if ( $this->can_manage() ) {
			printf(
				'<a class="tg-nav-a%s" href="%s"%s>%s<span>%s</span></a>',
				'projects' === $active ? ' is-active' : '',
				esc_url( $projects_url ),
				'projects' === $active ? ' aria-current="page"' : '',
				$this->icon( 'portfolio' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_html__( 'Projects', 'freelancer-time-log-pro' )
			);
		}
		echo '</nav>';

		// Planning group.
		echo '<div class="tg-nav-label">' . esc_html__( 'Planning', 'freelancer-time-log-pro' ) . '</div>';
		echo '<nav class="tg-nav">';
		printf(
			'<a class="tg-nav-a%s" href="%s"%s>%s<span>%s</span></a>',
			'planning' === $active ? ' is-active' : '',
			esc_url( admin_url( 'admin.php?page=frtlp-tlog-planning' ) ),
			'planning' === $active ? ' aria-current="page"' : '',
			$this->icon( 'calendar' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html__( 'Calendar', 'freelancer-time-log-pro' )
		);
		echo '</nav>';

		// System group.
		echo '<div class="tg-nav-label">' . esc_html__( 'System', 'freelancer-time-log-pro' ) . '</div>';
		echo '<nav class="tg-nav">';
		printf(
			'<a class="tg-nav-a%s" href="%s"%s>%s<span>%s</span></a>',
			'export' === $active ? ' is-active' : '',
			esc_url( $export_url ),
			'export' === $active ? ' aria-current="page"' : '',
			$this->icon( 'download' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html__( 'Export', 'freelancer-time-log-pro' )
		);
		if ( $this->can_manage() ) {
			printf(
				'<a class="tg-nav-a%s" href="%s"%s>%s<span>%s</span></a>',
				'settings' === $active ? ' is-active' : '',
				esc_url( admin_url( 'admin.php?page=frtlp-tlog-settings' ) ),
				'settings' === $active ? ' aria-current="page"' : '',
				$this->icon( 'gear' ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_html__( 'Settings', 'freelancer-time-log-pro' )
			);
		}
		echo '</nav>';

		// The Guard: the family mascot, always returns.
		echo '<div class="tg-side-guard">';
		echo '<img class="tg-side-dog" src="' . esc_url( plugin_dir_url( FRTLP_FILE ) . 'img/guard.webp' ) . '" alt="' . esc_attr__( 'The Guard', 'freelancer-time-log-pro' ) . '" loading="lazy" />';
		echo '</div>';

		echo '</div>'; // .tg-side-inner

		// Guard quote card, below the sidebar.
		echo '<div class="tg-side-quote-out"><strong><span class="tg-paw" aria-hidden="true">' . $this->icon( 'paw', 15 ) . '</span> ' . esc_html__( 'Guard says:', 'freelancer-time-log-pro' ) . '</strong> <em>' . esc_html__( 'Track it, or it never happened.', 'freelancer-time-log-pro' ) . '</em></div>';

		echo '</aside>';

		echo '<div class="tg-main">';
	}

	/**
	 * Close the app shell (main + app).
	 */
	private function render_shell_close(): void {
		echo '</div></div>';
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

		$totals      = $this->period_totals( $user_id, $start_gmt, $end_gmt );
		$entry_count = $totals['entries'];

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

		$this->render_shell_open( 'entries' );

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

		$this->render_stat_cards( $totals, $period_labels[ $period ] );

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

				$edit_key   = $this->make_project_key( (int) $r['client_user_id'], (string) $r['project'] );
				$edit_date  = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $r['created_at_gmt'] ), 'Y-m-d' );
				$edit_hours = (int) floor( $seconds / 3600 );
				$edit_mins  = (int) floor( ( $seconds % 3600 ) / 60 );

				echo '<td class="tg-actions-col"><div class="tg-rowmenu">'
					. '<button type="button" class="tg-rowmenu-btn" aria-haspopup="true" aria-expanded="false"><span class="dashicons dashicons-ellipsis"></span></button>'
					. '<div class="tg-rowmenu-list">'
					. '<button type="button" class="awd-ttt-edit"'
						. ' data-id="' . esc_attr( (string) $r['id'] ) . '"'
						. ' data-project-key="' . esc_attr( $edit_key ) . '"'
						. ' data-date="' . esc_attr( $edit_date ) . '"'
						. ' data-hours="' . esc_attr( (string) $edit_hours ) . '"'
						. ' data-minutes="' . esc_attr( (string) $edit_mins ) . '"'
						. ' data-ticket="' . esc_attr( (string) ( $r['ticket'] ?? '' ) ) . '"'
						. ' data-tag="' . esc_attr( (string) ( $r['tag'] ?? '' ) ) . '"'
						. ' data-desc="' . esc_attr( (string) ( $r['description'] ?? '' ) ) . '"'
						. ' data-billable="' . esc_attr( $billable ? '1' : '0' ) . '">'
						. esc_html__( 'Edit entry', 'freelancer-time-log-pro' ) . '</button>'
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
		echo '<a class="tg-btn tg-btn-secondary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=frtlp_tlog_export_csv&scope=all' ), 'frtlp_tlog_export_csv' ) ) . '"><span class="dashicons dashicons-download"></span>' . esc_html__( 'Export CSV (all)', 'freelancer-time-log-pro' ) . '</a>';
		echo '<button type="button" class="tg-btn tg-btn-danger" id="awd-ttt-delete-all" data-user="' . esc_attr( (string) $user_id ) . '"><span class="dashicons dashicons-trash"></span>' . esc_html__( 'Delete all entries', 'freelancer-time-log-pro' ) . '</button>';
		echo '</div>';

		$this->render_shell_close();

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
					<button type="button" class="tg-btn tg-btn-secondary" id="tg-manual-cancel"><?php esc_html_e( 'Cancel', 'freelancer-time-log-pro' ); ?></button>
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
				"SELECT client_user_id, project, MAX(project_label) AS project_label,
					COALESCE(SUM(duration_seconds), 0) AS total_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds ELSE 0 END), 0) AS billable_seconds,
					COALESCE(SUM(CASE WHEN billable = 1 THEN duration_seconds * hourly_rate / 3600 ELSE 0 END), 0) AS earnings
				 FROM {$table}
				 WHERE user_id = %d
				 GROUP BY client_user_id, project",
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

		$this->render_shell_open( 'projects' );
		$this->render_status_strip();

		$this->page_header(
			'dashicons-portfolio',
			__( 'Projects', 'freelancer-time-log-pro' ),
			__( 'Manage your projects and track time across different clients.', 'freelancer-time-log-pro' ),
			$add_btn
		);

		$this->render_recovery_panel();
		?>

		<form method="post" action="options.php" id="tg-projects-form">
			<?php settings_fields( 'frtlp_tlog_projects_group' ); ?>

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
									<div class="tg-bar"><span class="tg-bar-fill tg-bar-fill-billable" style="width:<?php echo esc_attr( (string) $pct ); ?>%"></span></div>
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

			<p class="tg-savebar">
				<button type="submit" class="tg-btn tg-btn-primary tg-btn-lg"><?php esc_html_e( 'Save changes', 'freelancer-time-log-pro' ); ?></button>
				<span class="tg-muted tg-savehint"><?php esc_html_e( 'Rows without a client or a project name are skipped.', 'freelancer-time-log-pro' ); ?></span>
			</p>
		</form>
		</div><!-- .tg-main -->
		</div><!-- .tg-app -->
		</div><!-- .wrap -->
		<?php
	}

	/**
	 * Settings screen: currency and default rate only. Projects live on their
	 * own tab.
	 */
	public function settings_page() {
		if ( ! $this->can_manage() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		$settings = $this->get_settings();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter.
		$tab = isset( $_GET['tab'] ) && 'calendar' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ? 'calendar' : 'general';

		echo '<div class="wrap tg-wrap">';
		settings_errors( 'calendar' === $tab ? self::OPTION_PLAN_KINDS : self::OPTION_SETTINGS );

		$this->render_shell_open( 'settings' );
		$this->render_status_strip();

		$this->page_header(
			'',
			__( 'Settings', 'freelancer-time-log-pro' ),
			'calendar' === $tab
				? __( 'Choose the types you can give planning items, and their colours.', 'freelancer-time-log-pro' )
				: __( 'Set your currency and the default rate for new projects.', 'freelancer-time-log-pro' ),
			'<span class="tg-head-emblem tg-tone-' . ( 'calendar' === $tab ? 'teal' : 'blue' ) . '">' . $this->icon( 'calendar' === $tab ? 'calendar' : 'gear', 30 ) . '</span>'
		);

		// Section pills.
		$pills = array(
			'general'  => array( __( 'General', 'freelancer-time-log-pro' ), 'gear' ),
			'calendar' => array( __( 'Calendar', 'freelancer-time-log-pro' ), 'calendar' ),
		);
		echo '<nav class="tg-pills" aria-label="' . esc_attr__( 'Settings sections', 'freelancer-time-log-pro' ) . '">';
		foreach ( $pills as $slug => $pill ) {
			printf(
				'<a class="tg-pill%1$s" href="%2$s"%3$s>%4$s%5$s</a>',
				$slug === $tab ? ' is-active' : '',
				esc_url( admin_url( 'admin.php?page=frtlp-tlog-settings' . ( 'general' === $slug ? '' : '&tab=' . $slug ) ) ),
				$slug === $tab ? ' aria-current="page"' : '',
				$this->icon( $pill[1], 15 ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_html( $pill[0] )
			);
		}
		echo '</nav>';

		if ( 'calendar' === $tab ) {
			$this->render_settings_calendar();
			$this->render_shell_close();
			echo '</div>';
			return;
		}

		// Result notice after applying rates.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only message after a nonce-checked redirect.
		if ( isset( $_GET['frtlp_rated'] ) ) {
			$rated = absint( wp_unslash( $_GET['frtlp_rated'] ) );
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of updated entries */
						_n( '%d entry updated with its project rate.', '%d entries updated with their project rate.', $rated, 'freelancer-time-log-pro' ),
						$rated
					)
				)
			);
		}
		?>

		<form method="post" action="options.php">
			<?php settings_fields( 'frtlp_tlog_settings_group' ); ?>

			<div class="tg-card tg-card-pad">
				<h2 class="tg-section-title"><?php esc_html_e( 'Currency and rates', 'freelancer-time-log-pro' ); ?></h2>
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
			</div>

			<p class="tg-savebar">
				<button type="submit" class="tg-btn tg-btn-primary tg-btn-lg"><?php esc_html_e( 'Save changes', 'freelancer-time-log-pro' ); ?></button>
			</p>
		</form>

		<div class="tg-card tg-card-pad">
			<h2 class="tg-section-title"><?php esc_html_e( 'Maintenance', 'freelancer-time-log-pro' ); ?></h2>
			<p class="tg-muted" style="margin-top:0;"><?php esc_html_e( 'Write the configured project rates onto older entries that still have no rate. Entries that already have a rate are left untouched.', 'freelancer-time-log-pro' ); ?></p>
			<p class="tg-apply-rates" style="border-top:0;padding-top:0;margin-top:6px;">
				<a class="tg-btn tg-btn-secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=frtlp_tlog_apply_rates' ), 'frtlp_tlog_apply_rates' ) ); ?>">
					<span class="dashicons dashicons-update"></span><?php esc_html_e( 'Apply rates to entries without a rate', 'freelancer-time-log-pro' ); ?>
				</a>
			</p>
		</div>

		<?php
		$this->render_shell_close();
		echo '</div>';
	}

	/* =========================================================
	 * Planning (calendar)
	 * ======================================================= */

	/**
	 * Planning item types: label + colour. Kept small on purpose: a
	 * freelancer's week is notes, appointments, deadlines, blocks of work
	 * and time off. The colours are the Guard accent recipes.
	 */
	private function plan_kinds(): array {
		$saved = get_option( self::OPTION_PLAN_KINDS, null );

		if ( ! is_array( $saved ) || empty( $saved ) ) {
			return $this->default_plan_kinds();
		}

		$out = array();
		foreach ( $saved as $key => $k ) {
			if ( ! is_array( $k ) || empty( $k['label'] ) ) {
				continue;
			}
			$color = sanitize_hex_color( (string) ( $k['color'] ?? '' ) );

			$out[ sanitize_key( (string) $key ) ] = array(
				'label' => (string) $k['label'],
				'color' => $color ? $color : '#64748b',
			);
		}

		return $out ? $out : $this->default_plan_kinds();
	}

	/**
	 * The types a fresh install starts with.
	 */
	private function default_plan_kinds(): array {
		return array(
			'note'        => array(
				'label' => __( 'Note', 'freelancer-time-log-pro' ),
				'color' => '#2563eb',
			),
			'appointment' => array(
				'label' => __( 'Appointment', 'freelancer-time-log-pro' ),
				'color' => '#4f46e5',
			),
			'deadline'    => array(
				'label' => __( 'Deadline', 'freelancer-time-log-pro' ),
				'color' => '#e11d48',
			),
			'work'        => array(
				'label' => __( 'Work', 'freelancer-time-log-pro' ),
				'color' => '#b45309',
			),
			'off'         => array(
				'label' => __( 'Time off', 'freelancer-time-log-pro' ),
				'color' => '#0d9488',
			),
		);
	}

	/**
	 * Sanitize the calendar types posted from Settings > Calendar.
	 *
	 * Existing types keep their key, so renaming or recolouring a type
	 * never detaches the items that use it. A removed type's items move
	 * to the first remaining type instead of becoming orphans.
	 *
	 * @param mixed $value Raw value.
	 */
	public function sanitize_plan_kinds( $value ): array {
		$old  = $this->plan_kinds();
		$rows = is_array( $value ) ? $value : array();

		/*
		 * WordPress runs this callback twice when the option is first
		 * created; the second time it receives our own output, keyed by
		 * type. Recognise that shape and just re-validate it.
		 */
		$is_stored = ! empty( $rows )
			&& ! array_filter( array_keys( $rows ), 'is_int' )
			&& ! array_filter( $rows, static function ( $r ) {
				return is_array( $r ) && isset( $r['key'] );
			} );

		if ( $is_stored ) {
			$out = array();
			foreach ( $rows as $key => $k ) {
				if ( is_array( $k ) && ! empty( $k['label'] ) ) {
					$c                           = sanitize_hex_color( (string) ( $k['color'] ?? '' ) );
					$out[ sanitize_key( $key ) ] = array(
						'label' => mb_substr( sanitize_text_field( (string) $k['label'] ), 0, 40 ),
						'color' => $c ? $c : '#64748b',
					);
				}
			}
			return $out ? $out : $old;
		}

		// Keys of existing types that are still posted: new types may not take them.
		$posted = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['key'] ) && isset( $old[ sanitize_key( (string) $row['key'] ) ] ) ) {
				$posted[] = sanitize_key( (string) $row['key'] );
			}
		}

		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = isset( $row['label'] ) ? trim( sanitize_text_field( (string) $row['label'] ) ) : '';
			if ( '' === $label ) {
				continue;
			}
			$label = mb_substr( $label, 0, 40 );

			$color = sanitize_hex_color( isset( $row['color'] ) ? (string) $row['color'] : '' );
			$color = $color ? $color : '#64748b';

			$key = isset( $row['key'] ) ? sanitize_key( (string) $row['key'] ) : '';
			if ( '' === $key || ! isset( $old[ $key ] ) || isset( $out[ $key ] ) ) {
				$base = substr( sanitize_key( sanitize_title( $label ) ), 0, 16 );
				$base = '' !== $base ? $base : 'type';
				$key  = $base;
				$i    = 2;
				while ( isset( $out[ $key ] ) || in_array( $key, $posted, true ) ) {
					$key = $base . '-' . $i++;
				}
			}

			$out[ $key ] = array(
				'label' => $label,
				'color' => $color,
			);

			if ( count( $out ) >= 12 ) {
				break;
			}
		}

		if ( empty( $out ) ) {
			add_settings_error( self::OPTION_PLAN_KINDS, 'frtlp_kinds_empty', __( 'Keep at least one calendar type. Nothing was changed.', 'freelancer-time-log-pro' ) );
			return $old;
		}

		// Items of removed types move to the first remaining type.
		$removed = array_values( array_diff( array_keys( $old ), array_keys( $out ) ) );
		if ( $removed ) {
			global $wpdb;

			$table   = $this->plan_table();
			$target  = (string) array_key_first( $out );
			$holders = implode( ',', array_fill( 0, count( $removed ), '%s' ) );

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET kind = %s WHERE kind IN ({$holders})", array_merge( array( $target ), $removed ) ) );
		}

		return $out;
	}

	/**
	 * How many planning items (all users) use each type.
	 */
	private function plan_kind_usage(): array {
		global $wpdb;

		$table = $this->plan_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( "SELECT kind, COUNT(*) AS n FROM {$table} GROUP BY kind", ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['kind'] ] = (int) $r['n'];
		}

		return $out;
	}

	/**
	 * A strict Y-m-d date, or '' when invalid.
	 *
	 * @param string $value Raw value.
	 */
	private function plan_date( string $value ): string {
		$value = trim( $value );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return '';
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : '';
	}

	/**
	 * A strict H:i time, or '' when empty/invalid. Time is optional.
	 *
	 * @param string $value Raw value.
	 */
	private function plan_time( string $value ): string {
		$value = trim( $value );
		if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Today, as a local calendar date in the site's timezone.
	 */
	private function plan_today(): string {
		return (string) current_time( 'Y-m-d' );
	}

	/**
	 * One DB row as the shape the calendar script expects.
	 *
	 * @param array $r Row.
	 */
	private function plan_out( array $r ): array {
		$kinds = $this->plan_kinds();
		$kind  = isset( $kinds[ $r['kind'] ] ) ? (string) $r['kind'] : (string) array_key_first( $kinds );

		return array(
			'id'        => (int) $r['id'],
			'title'     => (string) $r['title'],
			'notes'     => (string) ( $r['notes'] ?? '' ),
			'kind'      => $kind,
			'start'     => (string) $r['start_date'],
			'end'       => (string) $r['end_date'],
			'startTime' => (string) ( $r['start_time'] ?? '' ),
			'endTime'   => (string) ( $r['end_time'] ?? '' ),
		);
	}

	/**
	 * Items of one user that overlap [from, to] (inclusive local dates).
	 *
	 * @param int    $user_id User ID.
	 * @param string $from    Y-m-d.
	 * @param string $to      Y-m-d.
	 */
	private function plan_items( int $user_id, string $from, string $to ): array {
		global $wpdb;

		$table = $this->plan_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE user_id = %d AND start_date <= %s AND end_date >= %s
				 ORDER BY start_date ASC, start_time ASC, id ASC
				 LIMIT 1000",
				$user_id,
				$to,
				$from
			),
			ARRAY_A
		);

		return array_map( array( $this, 'plan_out' ), (array) $rows );
	}

	/**
	 * What is coming up: everything still running today or starting in
	 * the next 30 days, soonest first.
	 *
	 * @param int $user_id User ID.
	 */
	private function plan_upcoming( int $user_id ): array {
		$today = $this->plan_today();
		$until = gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) );

		return array_slice( $this->plan_items( $user_id, $today, $until ), 0, 25 );
	}

	/**
	 * The 6-week window (42 days) a month view shows, starting on the
	 * site's first day of the week.
	 *
	 * @param string $month Y-m.
	 */
	private function plan_window( string $month ): array {
		$first = strtotime( $month . '-01 00:00:00 UTC' );
		$sow   = (int) get_option( 'start_of_week', 1 );
		$dow   = (int) gmdate( 'w', $first );
		$back  = ( $dow - $sow + 7 ) % 7;
		$start = $first - $back * DAY_IN_SECONDS;

		return array( gmdate( 'Y-m-d', $start ), gmdate( 'Y-m-d', $start + 41 * DAY_IN_SECONDS ) );
	}

	/**
	 * Load items for a date window (month navigation).
	 */
	public function ajax_plan_list() {
		$this->ajax_check();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in ajax_check().
		$from = $this->plan_date( isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '' );
		$to   = $this->plan_date( isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $from || '' === $to || $to < $from ) {
			wp_send_json_error( array( 'message' => __( 'Invalid date range.', 'freelancer-time-log-pro' ) ), 400 );
		}

		// A month view never needs more than ~6 weeks; cap abuse.
		if ( ( strtotime( $to ) - strtotime( $from ) ) > 120 * DAY_IN_SECONDS ) {
			wp_send_json_error( array( 'message' => __( 'Invalid date range.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$user_id = get_current_user_id();

		wp_send_json_success(
			array(
				'items'    => $this->plan_items( $user_id, $from, $to ),
				'upcoming' => $this->plan_upcoming( $user_id ),
			)
		);
	}

	/**
	 * Create or update one planning item.
	 */
	public function ajax_plan_save() {
		$this->ajax_check();

		global $wpdb;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in ajax_check().
		$id    = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$notes = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ) : '';
		$kind  = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'note';
		$start = $this->plan_date( isset( $_POST['start'] ) ? sanitize_text_field( wp_unslash( $_POST['start'] ) ) : '' );
		$end   = $this->plan_date( isset( $_POST['end'] ) ? sanitize_text_field( wp_unslash( $_POST['end'] ) ) : '' );
		$t1    = $this->plan_time( isset( $_POST['start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['start_time'] ) ) : '' );
		$t2    = $this->plan_time( isset( $_POST['end_time'] ) ? sanitize_text_field( wp_unslash( $_POST['end_time'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$title = trim( $title );
		if ( '' === $title ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a title.', 'freelancer-time-log-pro' ) ), 400 );
		}
		$title = mb_substr( $title, 0, 190 );

		$kinds = $this->plan_kinds();
		if ( ! isset( $kinds[ $kind ] ) ) {
			$kind = (string) array_key_first( $kinds );
		}

		if ( '' === $start ) {
			wp_send_json_error( array( 'message' => __( 'Please choose a valid start date.', 'freelancer-time-log-pro' ) ), 400 );
		}
		if ( '' === $end ) {
			$end = $start;
		}
		if ( $end < $start ) {
			wp_send_json_error( array( 'message' => __( 'The end date is before the start date.', 'freelancer-time-log-pro' ) ), 400 );
		}

		// An end time without a start time means nothing; on a single day
		// the end time may not come before the start time.
		if ( '' === $t1 ) {
			$t2 = '';
		}
		if ( '' !== $t2 && $start === $end && $t2 < $t1 ) {
			wp_send_json_error( array( 'message' => __( 'The end time is before the start time.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$table   = $this->plan_table();
		$user_id = get_current_user_id();
		$now     = time();

		$data = array(
			'title'          => $title,
			'notes'          => $notes,
			'kind'           => $kind,
			'start_date'     => $start,
			'end_date'       => $end,
			'start_time'     => $t1,
			'end_time'       => $t2,
			'updated_at_gmt' => $now,
		);

		if ( $id > 0 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$owner = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE id = %d", $id ) );

			if ( null === $owner ) {
				wp_send_json_error( array( 'message' => __( 'Item not found.', 'freelancer-time-log-pro' ) ), 404 );
			}

			// The calendar is personal: only its owner may change an item.
			if ( (int) $owner !== $user_id ) {
				wp_send_json_error( array( 'message' => __( 'Not allowed', 'freelancer-time-log-pro' ) ), 403 );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, $data, array( 'id' => $id ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' ), array( '%d' ) );
		} else {
			$data['user_id']        = $user_id;
			$data['created_at_gmt'] = $now;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$ok = $wpdb->insert( $table, $data, array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d' ) );
			if ( ! $ok ) {
				wp_send_json_error( array( 'message' => __( 'The item could not be saved.', 'freelancer-time-log-pro' ) ), 500 );
			}
			$id = (int) $wpdb->insert_id;
		}

		wp_send_json_success( array( 'id' => $id ) );
	}

	/**
	 * Delete one planning item (owner only).
	 */
	public function ajax_plan_delete() {
		$this->ajax_check();

		global $wpdb;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in ajax_check().
		$id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		if ( $id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'freelancer-time-log-pro' ) ), 400 );
		}

		$table = $this->plan_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$owner = $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE id = %d", $id ) );

		if ( null === $owner ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'freelancer-time-log-pro' ) ), 404 );
		}

		if ( (int) $owner !== get_current_user_id() ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed', 'freelancer-time-log-pro' ) ), 403 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		wp_send_json_success();
	}

	/**
	 * Planning screen: a month calendar plus an agenda panel.
	 *
	 * The grid is drawn by admin.js from the JSON below, so moving between
	 * months, saving and deleting never reload the page.
	 */
	public function planning_page() {
		if ( ! $this->can_use() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		$user_id = get_current_user_id();
		$today   = $this->plan_today();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view parameter.
		$month = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			$month = substr( $today, 0, 7 );
		}

		list( $from, $to ) = $this->plan_window( $month );

		$kinds = array();
		foreach ( $this->plan_kinds() as $key => $k ) {
			$kinds[] = array(
				'key'   => $key,
				'label' => $k['label'],
				'color' => $k['color'],
			);
		}

		$boot = array(
			'month'       => $month,
			'today'       => $today,
			'from'        => $from,
			'to'          => $to,
			'startOfWeek' => (int) get_option( 'start_of_week', 1 ),
			'locale'      => str_replace( '_', '-', get_user_locale() ),
			'kinds'       => $kinds,
			'items'       => $this->plan_items( $user_id, $from, $to ),
			'upcoming'    => $this->plan_upcoming( $user_id ),
			'baseUrl'     => admin_url( 'admin.php?page=frtlp-tlog-planning' ),
			'i18n'        => array(
				'today'        => __( 'Today', 'freelancer-time-log-pro' ),
				'tomorrow'     => __( 'Tomorrow', 'freelancer-time-log-pro' ),
				'upcoming'     => __( 'Upcoming', 'freelancer-time-log-pro' ),
				'upcoming_sub' => __( 'The next 30 days', 'freelancer-time-log-pro' ),
				'nothing'      => __( 'Nothing planned. Click a day in the calendar to add something.', 'freelancer-time-log-pro' ),
				'day_empty'    => __( 'Nothing planned on this day.', 'freelancer-time-log-pro' ),
				'add_here'     => __( 'Add to this day', 'freelancer-time-log-pro' ),
				'back'         => __( 'Back to upcoming', 'freelancer-time-log-pro' ),
				'all_day'      => __( 'All day', 'freelancer-time-log-pro' ),
				/* translators: %d: number of hidden items in a calendar day */
				'more'         => __( '+%d more', 'freelancer-time-log-pro' ),
				/* translators: %d: number of days */
				'days'         => __( '%d days', 'freelancer-time-log-pro' ),
				'new_item'     => __( 'New planning item', 'freelancer-time-log-pro' ),
				'edit_item'    => __( 'Edit planning item', 'freelancer-time-log-pro' ),
				'need_title'   => __( 'Please enter a title.', 'freelancer-time-log-pro' ),
				'bad_range'    => __( 'The end date is before the start date.', 'freelancer-time-log-pro' ),
				'confirm_del'  => __( 'Delete this planning item?', 'freelancer-time-log-pro' ),
				'drag_hint'    => __( 'Tip: drag across several days to plan a period, such as a holiday.', 'freelancer-time-log-pro' ),
			),
		);

		$new_btn = '<button type="button" class="tg-btn tg-btn-primary" id="tg-plan-new">' . $this->icon( 'plus', 16 ) . esc_html__( 'New item', 'freelancer-time-log-pro' ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="wrap tg-wrap">';

		$this->render_shell_open( 'planning' );
		$this->render_status_strip();

		$this->page_header(
			'',
			__( 'Planning', 'freelancer-time-log-pro' ),
			__( 'Notes, appointments, deadlines and time off at a glance. Click a day to add, drag across days for a period.', 'freelancer-time-log-pro' ),
			$new_btn
		);
		?>

		<div class="tg-plan" id="tg-plan">
			<div class="tg-plan-main tg-card">
				<div class="tg-plan-toolbar">
					<div class="tg-plan-nav">
						<button type="button" class="tg-plan-arrow" id="tg-plan-prev" aria-label="<?php esc_attr_e( 'Previous month', 'freelancer-time-log-pro' ); ?>"><?php echo $this->icon( 'left', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
						<h2 class="tg-plan-month" id="tg-plan-month" aria-live="polite"></h2>
						<button type="button" class="tg-plan-arrow" id="tg-plan-next" aria-label="<?php esc_attr_e( 'Next month', 'freelancer-time-log-pro' ); ?>"><?php echo $this->icon( 'right', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></button>
						<button type="button" class="tg-btn tg-btn-secondary tg-btn-sm" id="tg-plan-today"><?php esc_html_e( 'Today', 'freelancer-time-log-pro' ); ?></button>
						<button type="button" class="tg-btn tg-btn-secondary tg-btn-sm tg-plan-toggle" id="tg-plan-toggle" aria-pressed="true" aria-controls="tg-plan-side"><?php echo $this->icon( 'calendar', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Agenda', 'freelancer-time-log-pro' ); ?></button>
					</div>
					<div class="tg-plan-legend" id="tg-plan-legend" role="group" aria-label="<?php esc_attr_e( 'Show types', 'freelancer-time-log-pro' ); ?>"></div>
				</div>

				<div class="tg-plan-head" id="tg-plan-head" aria-hidden="true"></div>
				<div class="tg-plan-grid" id="tg-plan-grid"></div>
				<p class="tg-plan-hint"><?php esc_html_e( 'Tip: drag across several days to plan a period, such as a holiday.', 'freelancer-time-log-pro' ); ?></p>
			</div>

			<aside class="tg-plan-side" id="tg-plan-side" aria-labelledby="tg-plan-side-title">
				<div class="tg-plan-side-bar" id="tg-plan-side-bar" title="<?php esc_attr_e( 'Drag to move', 'freelancer-time-log-pro' ); ?>">
					<span class="tg-plan-side-grip" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>
					<span class="tg-plan-side-icon" aria-hidden="true"><?php echo $this->icon( 'calendar', 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
					<span class="tg-plan-side-titles">
						<strong id="tg-plan-side-title"></strong>
						<span id="tg-plan-side-sub"></span>
					</span>
					<button type="button" class="tg-plan-side-btn" id="tg-plan-side-min" aria-expanded="true" aria-label="<?php esc_attr_e( 'Collapse', 'freelancer-time-log-pro' ); ?>" title="<?php esc_attr_e( 'Collapse', 'freelancer-time-log-pro' ); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
					<button type="button" class="tg-plan-side-btn" id="tg-plan-side-close" aria-label="<?php esc_attr_e( 'Hide agenda', 'freelancer-time-log-pro' ); ?>" title="<?php esc_attr_e( 'Hide agenda', 'freelancer-time-log-pro' ); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
				</div>
				<div class="tg-plan-side-body" id="tg-plan-side-body" aria-live="polite"></div>
			</aside>
		</div>

		<script type="application/json" id="tg-plan-data"><?php echo wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>

		<?php
		$this->render_shell_close();
		$this->render_plan_modal();
		echo '</div>';
	}

	/**
	 * Add / edit modal for planning items.
	 */
	private function render_plan_modal(): void {
		?>
		<div id="tg-plan-backdrop" class="awd-ttt-hidden"></div>
		<div id="tg-plan-modal" class="awd-ttt-hidden" role="dialog" aria-modal="true" aria-labelledby="tg-plan-title">
			<div class="awd-ttt-modal-inner tg-plan-modal-inner">
				<div class="awd-ttt-modal-header">
					<h2 id="tg-plan-title"><?php esc_html_e( 'New planning item', 'freelancer-time-log-pro' ); ?></h2>
					<button type="button" class="awd-ttt-x" id="tg-plan-close" aria-label="<?php esc_attr_e( 'Close', 'freelancer-time-log-pro' ); ?>">&times;</button>
				</div>

				<form class="awd-ttt-modal-body" id="tg-plan-form" novalidate>
					<input type="hidden" id="tg-plan-id" value="0" />

					<label class="awd-ttt-label" for="tg-plan-name"><?php esc_html_e( 'Title', 'freelancer-time-log-pro' ); ?></label>
					<input type="text" id="tg-plan-name" class="awd-ttt-field" maxlength="190" autocomplete="off" placeholder="<?php esc_attr_e( 'e.g. Call with client, Holiday in Portugal', 'freelancer-time-log-pro' ); ?>" />

					<span class="awd-ttt-label"><?php esc_html_e( 'Type', 'freelancer-time-log-pro' ); ?></span>
					<div class="tg-plan-kinds" role="radiogroup" aria-label="<?php esc_attr_e( 'Type', 'freelancer-time-log-pro' ); ?>">
						<?php
						$first_kind = '';
						foreach ( $this->plan_kinds() as $key => $k ) :
							$first_kind = '' === $first_kind ? $key : $first_kind;
							?>
							<label class="tg-plan-kind" style="--kc:<?php echo esc_attr( $k['color'] ); ?>">
								<input type="radio" name="tg-plan-kind" value="<?php echo esc_attr( $key ); ?>" <?php checked( $first_kind, $key ); ?> />
								<span><i></i><?php echo esc_html( $k['label'] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>

					<div class="tg-grid-2">
						<div>
							<label class="awd-ttt-label" for="tg-plan-start"><?php esc_html_e( 'Start date', 'freelancer-time-log-pro' ); ?></label>
							<input type="date" id="tg-plan-start" class="awd-ttt-field" />
						</div>
						<div>
							<label class="awd-ttt-label" for="tg-plan-end"><?php esc_html_e( 'End date', 'freelancer-time-log-pro' ); ?></label>
							<input type="date" id="tg-plan-end" class="awd-ttt-field" />
						</div>
					</div>

					<label class="tg-check tg-plan-allday">
						<input type="checkbox" id="tg-plan-allday" checked />
						<span><?php esc_html_e( 'All day (no time)', 'freelancer-time-log-pro' ); ?></span>
					</label>

					<div class="tg-grid-2 tg-plan-times awd-ttt-hidden" id="tg-plan-times">
						<div>
							<label class="awd-ttt-label" for="tg-plan-t1"><?php esc_html_e( 'Start time', 'freelancer-time-log-pro' ); ?></label>
							<input type="time" id="tg-plan-t1" class="awd-ttt-field" step="300" />
						</div>
						<div>
							<label class="awd-ttt-label" for="tg-plan-t2"><?php esc_html_e( 'End time (optional)', 'freelancer-time-log-pro' ); ?></label>
							<input type="time" id="tg-plan-t2" class="awd-ttt-field" step="300" />
						</div>
					</div>

					<label class="awd-ttt-label" for="tg-plan-notes"><?php esc_html_e( 'Notes', 'freelancer-time-log-pro' ); ?></label>
					<textarea id="tg-plan-notes" class="awd-ttt-field" rows="3" placeholder="<?php esc_attr_e( 'Anything to remember?', 'freelancer-time-log-pro' ); ?>"></textarea>

					<p class="tg-plan-error awd-ttt-hidden" id="tg-plan-error" role="alert"></p>
					<button type="submit" class="awd-ttt-hidden" tabindex="-1" aria-hidden="true"></button>
				</form>

				<div class="awd-ttt-modal-footer tg-plan-footer">
					<button type="button" class="tg-btn tg-btn-danger awd-ttt-hidden" id="tg-plan-delete"><span class="dashicons dashicons-trash"></span><?php esc_html_e( 'Delete', 'freelancer-time-log-pro' ); ?></button>
					<span class="tg-plan-footer-gap"></span>
					<button type="button" class="tg-btn tg-btn-secondary" id="tg-plan-cancel"><?php esc_html_e( 'Cancel', 'freelancer-time-log-pro' ); ?></button>
					<button type="button" class="tg-btn tg-btn-primary" id="tg-plan-save"><?php esc_html_e( 'Save', 'freelancer-time-log-pro' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Settings > Calendar: manage the planning types.
	 */
	private function render_settings_calendar(): void {
		$kinds = $this->plan_kinds();
		$usage = $this->plan_kind_usage();
		$name  = self::OPTION_PLAN_KINDS;

		// Presets offered for new rows, in the Guard accent family.
		$presets = array( '#2563eb', '#4f46e5', '#9333ea', '#e11d48', '#dc2626', '#b45309', '#d97706', '#16a34a', '#0d9488', '#0891b2', '#475569', '#0f172a' );
		?>
		<form method="post" action="options.php" id="tg-kinds-form">
			<?php settings_fields( 'frtlp_tlog_plan_group' ); ?>

			<div class="tg-card tg-card-pad">
				<h2 class="tg-section-title"><?php esc_html_e( 'Calendar types', 'freelancer-time-log-pro' ); ?></h2>
				<p class="tg-muted tg-kinds-intro"><?php esc_html_e( 'Rename a type or change its colour at any time: items keep their type. When you remove a type, its items move to the first type in the list.', 'freelancer-time-log-pro' ); ?></p>

				<div class="tg-kinds" id="tg-kinds" data-presets="<?php echo esc_attr( implode( ',', $presets ) ); ?>" data-name="<?php echo esc_attr( $name ); ?>">
					<?php
					$i = 0;
					foreach ( $kinds as $key => $k ) :
						$n = isset( $usage[ $key ] ) ? (int) $usage[ $key ] : 0;
						?>
						<div class="tg-kind-row" data-usage="<?php echo esc_attr( (string) $n ); ?>">
							<input type="hidden" name="<?php echo esc_attr( $name . '[' . $i . '][key]' ); ?>" value="<?php echo esc_attr( $key ); ?>" />
							<label class="tg-kind-swatch" style="--kc:<?php echo esc_attr( $k['color'] ); ?>">
								<input type="color" name="<?php echo esc_attr( $name . '[' . $i . '][color]' ); ?>" value="<?php echo esc_attr( $k['color'] ); ?>" aria-label="<?php esc_attr_e( 'Colour', 'freelancer-time-log-pro' ); ?>" />
							</label>
							<input type="text" class="tg-input tg-kind-label" maxlength="40" required name="<?php echo esc_attr( $name . '[' . $i . '][label]' ); ?>" value="<?php echo esc_attr( $k['label'] ); ?>" aria-label="<?php esc_attr_e( 'Name', 'freelancer-time-log-pro' ); ?>" />
							<span class="tg-kind-preview" style="--kc:<?php echo esc_attr( $k['color'] ); ?>"><i></i><span><?php echo esc_html( $k['label'] ); ?></span></span>
							<span class="tg-kind-usage">
								<?php
								/* translators: %d: number of planning items using this type */
								echo esc_html( sprintf( _n( '%d item', '%d items', $n, 'freelancer-time-log-pro' ), $n ) );
								?>
							</span>
							<button type="button" class="tg-kind-remove" aria-label="<?php esc_attr_e( 'Remove type', 'freelancer-time-log-pro' ); ?>" title="<?php esc_attr_e( 'Remove type', 'freelancer-time-log-pro' ); ?>"><span class="dashicons dashicons-trash"></span></button>
						</div>
						<?php
						++$i;
					endforeach;
					?>
				</div>

				<div class="tg-kinds-add">
					<button type="button" class="tg-btn tg-btn-secondary" id="tg-kind-add"><?php echo $this->icon( 'plus', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Add type', 'freelancer-time-log-pro' ); ?></button>
					<div class="tg-kind-presets" role="group" aria-label="<?php esc_attr_e( 'Quick colours for the last row', 'freelancer-time-log-pro' ); ?>">
						<span class="tg-muted"><?php esc_html_e( 'Quick colours:', 'freelancer-time-log-pro' ); ?></span>
						<?php foreach ( $presets as $c ) : ?>
							<button type="button" class="tg-kind-preset" style="--kc:<?php echo esc_attr( $c ); ?>" data-color="<?php echo esc_attr( $c ); ?>" aria-label="<?php echo esc_attr( $c ); ?>"></button>
						<?php endforeach; ?>
					</div>
				</div>

				<template id="tg-kind-template">
					<div class="tg-kind-row is-new" data-usage="0">
						<input type="hidden" data-field="key" value="" />
						<label class="tg-kind-swatch"><input type="color" data-field="color" value="#2563eb" aria-label="<?php esc_attr_e( 'Colour', 'freelancer-time-log-pro' ); ?>" /></label>
						<input type="text" class="tg-input tg-kind-label" maxlength="40" required data-field="label" value="" placeholder="<?php esc_attr_e( 'e.g. Workshop', 'freelancer-time-log-pro' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'freelancer-time-log-pro' ); ?>" />
						<span class="tg-kind-preview"><i></i><span></span></span>
						<span class="tg-kind-usage tg-kind-new"><?php esc_html_e( 'New', 'freelancer-time-log-pro' ); ?></span>
						<button type="button" class="tg-kind-remove" aria-label="<?php esc_attr_e( 'Remove type', 'freelancer-time-log-pro' ); ?>" title="<?php esc_attr_e( 'Remove type', 'freelancer-time-log-pro' ); ?>"><span class="dashicons dashicons-trash"></span></button>
					</div>
				</template>

				<p class="tg-kinds-limit tg-muted"><?php esc_html_e( 'Up to 12 types. The first type is the default for new items.', 'freelancer-time-log-pro' ); ?></p>
			</div>

			<p class="tg-savebar">
				<button type="submit" class="tg-btn tg-btn-primary tg-btn-lg"><?php esc_html_e( 'Save changes', 'freelancer-time-log-pro' ); ?></button>
				<span class="tg-muted tg-savehint" id="tg-kinds-hint"></span>
			</p>
		</form>
		<?php
	}

	/**
	 * Export screen: pick a scope and a format, then download.
	 */
	public function export_page() {
		if ( ! $this->can_use() ) {
			wp_die( esc_html__( 'Not allowed.', 'freelancer-time-log-pro' ) );
		}

		global $wpdb;

		$user_id = get_current_user_id();
		$table   = $this->table();
		$has_zip = class_exists( 'ZipArchive' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$projects = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT project_label FROM {$table} WHERE user_id = %d AND project_label <> '' ORDER BY project_label ASC", $user_id ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$client_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT client_user_id FROM {$table} WHERE user_id = %d AND client_user_id > 0 ORDER BY client_user_id ASC", $user_id ) );

		echo '<div class="wrap tg-wrap">';

		$this->render_shell_open( 'export' );
		$this->render_status_strip();

		$this->page_header(
			'',
			__( 'Export', 'freelancer-time-log-pro' ),
			__( 'Choose what to export and in which format.', 'freelancer-time-log-pro' )
		);
		?>

		<div class="tg-card tg-card-pad">
			<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="frtlp_tlog_export_csv" />
				<?php wp_nonce_field( 'frtlp_tlog_export_csv', '_wpnonce', false ); ?>

				<div class="tg-grid-2">
					<div>
						<label class="awd-ttt-label" for="tg-export-target"><?php esc_html_e( 'What to export', 'freelancer-time-log-pro' ); ?></label>
						<select id="tg-export-target" name="target" class="tg-input" style="width:100%;">
							<option value="all"><?php esc_html_e( 'All entries', 'freelancer-time-log-pro' ); ?></option>
							<?php if ( ! empty( $projects ) ) : ?>
								<optgroup label="<?php esc_attr_e( 'By project', 'freelancer-time-log-pro' ); ?>">
									<?php foreach ( $projects as $label ) : ?>
										<option value="project|<?php echo esc_attr( $label ); ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</optgroup>
							<?php endif; ?>
							<?php if ( ! empty( $client_ids ) ) : ?>
								<optgroup label="<?php esc_attr_e( 'By client', 'freelancer-time-log-pro' ); ?>">
									<?php
									foreach ( $client_ids as $cid ) :
										$u = get_userdata( (int) $cid );
										?>
										<option value="client|<?php echo esc_attr( (string) (int) $cid ); ?>"><?php echo esc_html( $u ? $u->display_name : ( 'User ' . (int) $cid ) ); ?></option>
									<?php endforeach; ?>
								</optgroup>
							<?php endif; ?>
						</select>
					</div>

					<div>
						<label class="awd-ttt-label" for="tg-export-format"><?php esc_html_e( 'Format', 'freelancer-time-log-pro' ); ?></label>
						<select id="tg-export-format" name="format" class="tg-input" style="width:100%;">
							<?php if ( $has_zip ) : ?>
								<option value="xlsx"><?php esc_html_e( 'Excel (.xlsx) — formatted, ready to use', 'freelancer-time-log-pro' ); ?></option>
							<?php endif; ?>
							<option value="csv"><?php esc_html_e( 'CSV (.csv) — plain text', 'freelancer-time-log-pro' ); ?></option>
						</select>
					</div>
				</div>

				<p class="tg-savebar">
					<button type="submit" class="tg-btn tg-btn-primary tg-btn-lg"><span class="dashicons dashicons-download"></span><?php esc_html_e( 'Download export', 'freelancer-time-log-pro' ); ?></button>
					<?php if ( $has_zip ) : ?>
						<span class="tg-muted tg-savehint"><?php esc_html_e( 'Excel keeps hours, rate and amount as real numbers with a euro format, so totals work without touching a column.', 'freelancer-time-log-pro' ); ?></span>
					<?php else : ?>
						<span class="tg-muted tg-savehint"><?php esc_html_e( 'Excel export is unavailable on this server (the ZipArchive PHP extension is missing), so only CSV is offered.', 'freelancer-time-log-pro' ); ?></span>
					<?php endif; ?>
				</p>
			</form>
		</div>

		<?php
		$this->render_shell_close();
		echo '</div>';
	}
}

} // end class_exists() guard.

/*
 * Boot once per request, no matter how often this file is executed.
 */
if ( ! isset( $GLOBALS['frtlp_time_tracker'] ) ) {
	$GLOBALS['frtlp_time_tracker'] = new FRTLP_Time_Tracker();
}
