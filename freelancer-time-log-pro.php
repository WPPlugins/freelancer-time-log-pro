<?php
/**
 * Plugin Name: Freelancer Time Log Pro
 * Plugin URI:  https://www.alentejowebdesign.nl/
 * Description: A lightweight and efficient time tracker for freelancers to log, manage, and review working hours.
 * Version:     1.0.3
 * Author:      Fred van der Meijde - Alentejo Webdesign
 * Author URI:  https://www.alentejowebdesign.nl/#about-us
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: freelancer-time-log-pro
 * Domain Path: /languages
 */


if ( ! defined( 'ABSPATH' ) ) { exit; }

class FRTLP_Time_Tracker {

    const DB_VERSION               = '1.1.0';
    const DB_VERSION_OPTION        = 'frtlp_tlog_db_version';
    const OPTION_PROJECTS          = 'frtlp_tlog_projects';
    const USERMETA_RUNNING         = 'frtlp_tlog_running'; // array: started_at_gmt, started_at_local
    const LEGACY_DB_VERSION_OPTION = 'awd_ttt_db_version';
    const LEGACY_OPTION_PROJECTS   = 'awd_ttt_projects';
    const LEGACY_USERMETA_RUNNING  = 'awd_ttt_running';

    public function __construct() {
        register_activation_hook(__FILE__, [$this, 'activate']);

        add_action('init', [$this, 'load_textdomain']);
        add_action('admin_init', [$this, 'maybe_update_db']);

        add_action('admin_bar_menu', [$this, 'admin_bar'], 200);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);

        // AJAX
        add_action('wp_ajax_frtlp_tlog_get_state',     [$this, 'ajax_get_state']);
        add_action('wp_ajax_frtlp_tlog_start',         [$this, 'ajax_start']);
        add_action('wp_ajax_frtlp_tlog_pause',         [$this, 'ajax_pause']);
        add_action('wp_ajax_frtlp_tlog_resume',        [$this, 'ajax_resume']);
        add_action('wp_ajax_frtlp_tlog_finalize',      [$this, 'ajax_finalize']);
        add_action('wp_ajax_frtlp_tlog_reopen',        [$this, 'ajax_reopen']);
        add_action('wp_ajax_frtlp_tlog_stop_save',     [$this, 'ajax_stop_save']);
        add_action('wp_ajax_frtlp_tlog_delete_entry',  [$this, 'ajax_delete_entry']);
        add_action('wp_ajax_frtlp_tlog_delete_all',    [$this, 'ajax_delete_all']);
        add_action('wp_ajax_frtlp_tlog_delete_project', [$this, 'ajax_delete_project']);

        // CSV export
        add_action('admin_post_frtlp_tlog_export_csv', [$this, 'export_csv']);
    }

    /* =========================================================
     * Capabilities
     * ======================================================= */

    private function can_use(): bool {
        return current_user_can('read');
    }
    private function cache_group(): string {
        return 'frtlp_tlog';
    }

    private function cache_key(string $suffix, int $user_id): string {
        return 'ttt_' . $user_id . '_' . $suffix;
    }

    private function cache_flush_user(int $user_id): void {
        wp_cache_delete($this->cache_key('entries', $user_id), $this->cache_group());
        wp_cache_delete($this->cache_key('totals_project', $user_id), $this->cache_group());
        wp_cache_delete($this->cache_key('totals_client', $user_id), $this->cache_group());
    }

private function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'frtlp_time_entries';
    }

    private function legacy_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'awd_time_entries';
    }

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

        $new_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$new_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        if ( $new_count > 0 ) {
            return;
        }

        $wpdb->query(
            "INSERT INTO {$new_table} (id, user_id, client_user_id, project, project_label, ticket, description, started_at_gmt, ended_at_gmt, duration_seconds, created_at_gmt)
             SELECT id, user_id, client_user_id, project, project_label, ticket, description, started_at_gmt, ended_at_gmt, duration_seconds, created_at_gmt
             FROM {$legacy_table}"
        ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    public function load_textdomain(): void {
        load_plugin_textdomain(
            'freelancer-time-log-pro',
            false,
            dirname( plugin_basename( __FILE__ ) ) . '/languages'
        );
    }


    private function get_running_state( int $user_id ): array {
        $state = get_user_meta( $user_id, self::USERMETA_RUNNING, true );

        if ( empty( $state ) ) {
            $state = get_user_meta( $user_id, self::LEGACY_USERMETA_RUNNING, true );

            if ( ! empty( $state ) ) {
                update_user_meta( $user_id, self::USERMETA_RUNNING, $state );
            }
        }

        return is_array( $state ) ? $state : [];
    }

    private function set_running_state( int $user_id, array $state ): void {
        update_user_meta( $user_id, self::USERMETA_RUNNING, $state );
    }

    private function delete_running_state( int $user_id ): void {
        delete_user_meta( $user_id, self::USERMETA_RUNNING );
    }

    /* =========================================================
     * DB / schema
     * ======================================================= */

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

            started_at_gmt BIGINT UNSIGNED NOT NULL,
            ended_at_gmt BIGINT UNSIGNED NOT NULL,
            duration_seconds BIGINT UNSIGNED NOT NULL,
            created_at_gmt BIGINT UNSIGNED NOT NULL,

            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY client_user_id (client_user_id),
            KEY created_at_gmt (created_at_gmt)
        ) {$charset};";

        dbDelta($sql); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION );

        if ( null === get_option( self::OPTION_PROJECTS, null ) ) {
            $legacy_projects = get_option( self::LEGACY_OPTION_PROJECTS, null );

            if ( is_array( $legacy_projects ) && ! empty( $legacy_projects ) ) {
                add_option( self::OPTION_PROJECTS, $legacy_projects );
            } else {
                $admins = get_users([
                    'role'   => 'administrator',
                    'number' => 1,
                    'fields' => ['ID'],
                ]);
                $default_client = !empty($admins) ? (int)$admins[0]->ID : 1;

                add_option(self::OPTION_PROJECTS, [
                    ['client_user_id' => $default_client, 'project' => 'General'],
                ]);
            }
        }

        $this->maybe_migrate_legacy_table();
    }

    public function maybe_update_db() {
        if (!current_user_can('manage_options')) return;

        $ver = (string) get_option( self::DB_VERSION_OPTION, '' );
        if ( '' === $ver ) {
            $ver = (string) get_option( self::LEGACY_DB_VERSION_OPTION, '' );
        }
        if ($ver === self::DB_VERSION) return;

        $this->activate();
    }

    /* =========================================================
     * Assets
     * ======================================================= */

 public function enqueue_assets($hook) {
    if (!$this->can_use()) return;

    //$ver = self::DB_VERSION;
    $ver = self::DB_VERSION; // cache-bust via plugin version

    wp_enqueue_style('frtlp-tlog-admin', plugin_dir_url(__FILE__) . 'assets/admin.css', [], $ver);
    wp_enqueue_script('frtlp-tlog-admin', plugin_dir_url(__FILE__) . 'assets/admin.js', ['jquery'], $ver, true);

    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $screen_id = $screen ? (string) $screen->id : '';

    $localized = [
        'ajaxurl'        => admin_url('admin-ajax.php'),
        'nonce'          => wp_create_nonce('frtlp_tlog_nonce'),
        'entriesUserId'  => get_current_user_id(),
        'projectsOption' => self::OPTION_PROJECTS,
        'projectUsers'   => [],
        'i18n'           => [
            'start' => __('Start','freelancer-time-log-pro'),
            'stop' => __('Stop','freelancer-time-log-pro'),
            'resume' => __('Resume','freelancer-time-log-pro'),
            'finalize' => __('Finalize','freelancer-time-log-pro'),
            'save' => __('Save','freelancer-time-log-pro'),
            'cancel' => __('Cancel','freelancer-time-log-pro'),
            'saving' => __('Saving…','freelancer-time-log-pro'),
            'confirm_delete' => __('Delete this entry?','freelancer-time-log-pro'),
            'confirm_delete_all' => __('Delete ALL entries for this user?','freelancer-time-log-pro'),
            'confirm_delete_project' => __('Delete all entries for this project?','freelancer-time-log-pro'),
        ],
    ];

    if ( false !== strpos( $screen_id, 'frtlp-tlog_page_frtlp-tlog-projects' ) || 'toplevel_page_frtlp-tlog' === $screen_id ) {
        $users = get_users([
            'orderby' => 'display_name',
            'fields'  => ['ID', 'display_name'],
        ]);

        foreach ( $users as $user ) {
            $localized['projectUsers'][] = [
                'id'   => (int) $user->ID,
                'name' => (string) $user->display_name,
            ];
        }
    }

    wp_localize_script('frtlp-tlog-admin', 'FRTLP_TLOG', $localized);
}

    /* =========================================================
     * Admin menus
     * ======================================================= */

    public function admin_menu() {
        add_menu_page(
            __('Time Tracker','freelancer-time-log-pro'),
            __('Time Tracker','freelancer-time-log-pro'),
            'read',
            'frtlp-tlog',
            [$this, 'entries_page'],
            'dashicons-clock',
            58
        );

        add_submenu_page(
            'frtlp-tlog',
            'Time Entries',
            __('Entries','freelancer-time-log-pro'),
            'read',
            'frtlp-tlog',
            [$this, 'entries_page']
        );

        add_submenu_page(
            'frtlp-tlog',
            __('Projects','freelancer-time-log-pro'),
            __('Projects','freelancer-time-log-pro'),
            'manage_options',
            'frtlp-tlog-projects',
            [$this, 'projects_page']
        );
    }

    public function register_settings() {
        register_setting('frtlp_tlog_settings', self::OPTION_PROJECTS, [
            'type'              => 'array',
            'sanitize_callback' => [$this, 'sanitize_projects'],
            'default'           => [],
        ]);
    }

    public function sanitize_projects($value) {
        $out = [];
        if (!is_array($value)) return $out;

        foreach ($value as $row) {
            $client_user_id = isset($row['client_user_id']) ? (int)$row['client_user_id'] : 0;
            $project        = isset($row['project']) ? sanitize_text_field($row['project']) : '';

            if ($client_user_id <= 0 || $project === '') continue;

            $u = get_userdata($client_user_id);
            if (!$u) continue;

            $out[] = [
                'client_user_id' => $client_user_id,
                'project'        => $project,
            ];
        }

        if (empty($out)) {
            $admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => ['ID']]);
            $default_client = !empty($admins) ? (int)$admins[0]->ID : 1;
            $out[] = ['client_user_id' => $default_client, 'project' => 'General'];
        }

        return array_values($out);
    }

    private function get_projects(): array {
        $projects = get_option(self::OPTION_PROJECTS, []);
        return is_array($projects) ? $projects : [];
    }

    private function make_project_key(int $client_user_id, string $project): string {
        return $client_user_id . '|' . sanitize_key($project);
    }

    private function find_project_by_key(string $key): ?array {
        if ($key === '' || strpos($key, '|') === false) return null;

        [$cidRaw, $slug] = array_pad(explode('|', $key, 2), 2, '');
        $client_user_id  = (int)$cidRaw;

        foreach ($this->get_projects() as $p) {
            $cid  = (int)($p['client_user_id'] ?? 0);
            $name = (string)($p['project'] ?? '');
            if ($cid === $client_user_id && sanitize_key($name) === $slug) {
                $u = get_userdata($client_user_id);
                $client_name = $u ? $u->display_name : 'Unknown';
                return [
                    'client_user_id' => $client_user_id,
                    'client_name'    => $client_name,
                    'project'        => $name,
                    'label'          => $client_name . ' — ' . $name,
                ];
            }
        }
        return null;
    }

    /* =========================================================
     * Admin bar + modal + floating timer
     * ======================================================= */

    public function admin_bar($wp_admin_bar) {
        if (!$this->can_use() || !is_admin()) return;

        $wp_admin_bar->add_node([
            'id'    => 'frtlp-tlog',
            'title' => '<span id="awd-ttt-wrap" class="awd-ttt-wrap">
                <button type="button" id="awd-ttt-btn" class="awd-ttt-btn awd-ttt-start">Start</button>
                <span id="awd-ttt-timer" class="awd-ttt-timer">00:00:00</span>
            </span>',
            'href'  => '#',
            'meta'  => ['title' => __('Time Tracker','freelancer-time-log-pro')],
        ]);

        add_action('admin_footer', [$this, 'render_modal']);
        add_action('admin_footer', [$this, 'render_floating_timer']);
    }

    public function render_modal() {
        if (!$this->can_use()) return;
        $projects = $this->get_projects();
        ?>
        <div id="awd-ttt-modal-backdrop" class="awd-ttt-hidden"></div>
        <div id="awd-ttt-modal" class="awd-ttt-hidden" role="dialog" aria-modal="true" aria-labelledby="awd-ttt-modal-title">
            <div class="awd-ttt-modal-inner">
                <div class="awd-ttt-modal-header">
                    <h2 id="awd-ttt-modal-title">Save time entry</h2>
                    <button type="button" class="awd-ttt-x" id="awd-ttt-modal-close" aria-label="Close">×</button>
                </div>

                <div class="awd-ttt-modal-body">
                    <div id="awd-ttt-choice" class="awd-ttt-hidden">
                        <p style="margin-top:0;">Stop timer?</p>
                        <p style="margin:0 0 14px;">You can finalize this entry now, or resume to continue tracking.</p>
                        <p>
                            <button type="button" class="button button-primary" id="awd-ttt-choice-finalize">Finalize</button>
                            <button type="button" class="button" id="awd-ttt-choice-resume">Resume</button>
                        </p>
                        <hr />
                    </div>
                    <div id="awd-ttt-form">
                    <p class="awd-ttt-meta">
                        <strong>Date:</strong> <span id="awd-ttt-date"><?php echo esc_html(date_i18n(get_option('date_format'))); ?></span>
                        <span class="awd-ttt-meta-sep">•</span>
                        <strong>Duration:</strong> <span id="awd-ttt-duration">00:00:00</span>
                    </p>

                    <label class="awd-ttt-label" for="awd-ttt-project">Project</label>
                    <select id="awd-ttt-project" class="awd-ttt-field">
                        <?php foreach ($projects as $p):
                            $cid = (int)($p['client_user_id'] ?? 0);
                            $u = $cid ? get_userdata($cid) : null;
                            $client_name = $u ? $u->display_name : 'Unknown';
                            $proj = (string)($p['project'] ?? '');
                            $value = $this->make_project_key($cid, $proj);
                            $label = $client_name . ' — ' . $proj;
                        ?>
                            <option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>

                    <label class="awd-ttt-label" for="awd-ttt-ticket">Ticket #</label>
                    <input id="awd-ttt-ticket" class="awd-ttt-field" type="text" placeholder="e.g. #743" />

                    <label class="awd-ttt-label" for="awd-ttt-desc">Description</label>
                    <textarea id="awd-ttt-desc" class="awd-ttt-field" rows="4" placeholder="What did you do?"></textarea>
                    </div>
                </div>

                <div class="awd-ttt-modal-footer">
                    <button type="button" class="button button-secondary" id="awd-ttt-cancel">Cancel</button>
                    <button type="button" class="button button-primary" id="awd-ttt-save">Save</button>
                </div>
            </div>
        </div>
        <?php
    }

    public function render_floating_timer() {
        if (!$this->can_use()) return;
        ?>
        <div id="awd-ttt-float" class="awd-ttt-float awd-ttt-hidden" aria-live="polite">
            <div class="awd-ttt-float-handle" id="awd-ttt-float-handle" title="Drag">
                <span class="dashicons dashicons-move"></span>
                <strong>Timer</strong>
            </div>
            <div class="awd-ttt-float-body">
                <div class="awd-ttt-float-time" id="awd-ttt-float-time">00:00:00</div>
                <div class="awd-ttt-float-actions">
                    <button type="button" class="button button-secondary" id="awd-ttt-float-stop">Stop</button>
                    <button type="button" class="button-link" id="awd-ttt-float-hide">Hide</button>
                </div>
            </div>
        </div>
        <?php
    }

    /* =========================================================
     * Helpers
     * ======================================================= */

    private function clear_running_state(int $user_id): void {
        $this->delete_running_state($user_id);
    }

    private function fmt_duration(int $seconds): string {
        $seconds = max(0, $seconds);
        $h = (int)floor($seconds / 3600);
        $m = (int)floor(($seconds % 3600) / 60);
        $s = (int)($seconds % 60);
        return sprintf('%02d:%02d:%02d', $h, $m, $s);
    }

    private function ajax_check() {
        if (!$this->can_use()) wp_send_json_error(['message' => 'Not allowed'], 403);
        check_ajax_referer('frtlp_tlog_nonce', 'nonce');
    }

    /* =========================================================
     * AJAX
     * ======================================================= */

    public function ajax_get_state() {
        $this->ajax_check();
        $user_id = get_current_user_id();
        $state   = $this->get_running_state($user_id);

                $status = $state['status'] ?? (!empty($state['started_at_gmt']) ? 'running' : (!empty($state['accumulated_seconds']) ? 'paused' : 'idle'));
        $acc    = (int)($state['accumulated_seconds'] ?? 0);
        $started = (int)($state['started_at_gmt'] ?? 0);
        $now = time();
        $elapsed = $acc + ($started ? max(0, $now - $started) : 0);

        wp_send_json_success([
            'status'           => $status,
            'running'          => ($status === 'running'),
            'started_at_gmt'   => $started,
            'accumulated_seconds' => $acc,
            'elapsed_seconds'  => $elapsed,
            'reopen_id'        => (int)($state['reopen_id'] ?? 0),
            'prefill'          => [
                'project_key'  => (string)($state['project_key'] ?? ''),
                'ticket'       => (string)($state['ticket'] ?? ''),
                'description'  => (string)($state['description'] ?? ''),
            ],
            'server_gmt'       => $now,
        ]);
    }


    public function ajax_start() {
        $this->ajax_check();
        $user_id = get_current_user_id();
        $state = $this->get_running_state($user_id);
        $status = $state['status'] ?? (!empty($state['started_at_gmt']) ? 'running' : (!empty($state['accumulated_seconds']) ? 'paused' : 'idle'));
        if ($status !== 'idle') {
            wp_send_json_error(['message' => 'Already started'], 400);
        }

        $now_gmt   = time();
        $now_local = (int) current_time('timestamp');

        $this->set_running_state($user_id, [
            'status'            => 'running',
            'started_at_gmt'     => $now_gmt,
            'started_at_local'   => $now_local,
            'accumulated_seconds'=> 0,
        ]);

        wp_send_json_success([
            'status' => 'running',
            'started_at_gmt' => $now_gmt,
            'elapsed_seconds' => 0,
        ]);
    }

    
    public function ajax_pause() {
        $this->ajax_check();
        $user_id = get_current_user_id();
        $state = $this->get_running_state($user_id);

        $status = $state['status'] ?? (!empty($state['started_at_gmt']) ? 'running' : (!empty($state['accumulated_seconds']) ? 'paused' : 'idle'));
        if ($status !== 'running' || empty($state['started_at_gmt'])) {
            wp_send_json_error(['message' => 'Not running'], 400);
        }

        $now = time();
        $started = (int)$state['started_at_gmt'];
        $acc = (int)($state['accumulated_seconds'] ?? 0);
        $acc += max(0, $now - $started);

        // Keep prefill fields if present
        $state['status'] = 'paused';
        $state['accumulated_seconds'] = $acc;
        unset($state['started_at_gmt'], $state['started_at_local']);

        $this->set_running_state($user_id, $state);

        wp_send_json_success([
            'status' => 'paused',
            'elapsed_seconds' => $acc,
            'accumulated_seconds' => $acc,
            'server_gmt' => $now,
        ]);
    }

    public function ajax_resume() {
        $this->ajax_check();
        $user_id = get_current_user_id();
        $state = $this->get_running_state($user_id);

        $status = $state['status'] ?? (!empty($state['accumulated_seconds']) ? 'paused' : 'idle');
        if ($status !== 'paused') {
            wp_send_json_error(['message' => 'Not paused'], 400);
        }

        $now_gmt   = time();
        $now_local = (int) current_time('timestamp');

        $state['status'] = 'running';
        $state['started_at_gmt'] = $now_gmt;
        $state['started_at_local'] = $now_local;

        $this->set_running_state($user_id, $state);

        $acc = (int)($state['accumulated_seconds'] ?? 0);

        wp_send_json_success([
            'status' => 'running',
            'started_at_gmt' => $now_gmt,
            'accumulated_seconds' => $acc,
            'elapsed_seconds' => $acc,
            'server_gmt' => $now_gmt,
        ]);
    }

    public function ajax_finalize() {
        $this->ajax_check();
        $user_id = get_current_user_id();
        $state = $this->get_running_state($user_id);

        $status = $state['status'] ?? (!empty($state['started_at_gmt']) ? 'running' : (!empty($state['accumulated_seconds']) ? 'paused' : 'idle'));
        if ($status === 'idle') {
            wp_send_json_error(['message' => 'Nothing to finalize'], 400);
        }

        $project_key = isset($_POST['project_key']) ? sanitize_text_field(wp_unslash($_POST['project_key'])) : '';
        $ticket      = isset($_POST['ticket']) ? sanitize_text_field(wp_unslash($_POST['ticket'])) : '';
        $desc        = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : '';

        // store last used for convenience
        $state['project_key'] = $project_key;
        $state['ticket'] = $ticket;
        $state['description'] = $desc;

        $proj = $this->find_project_by_key($project_key);
        if (!$proj) {
            wp_send_json_error(['message' => 'Invalid project'], 400);
        }

        $now = time();
        $acc = (int)($state['accumulated_seconds'] ?? 0);
        if (!empty($state['started_at_gmt']) && $status === 'running') {
            $acc += max(0, $now - (int)$state['started_at_gmt']);
        }

        // fallback from client if still 0
        if ($acc <= 0 && isset($_POST['duration_seconds'])) {
            $acc = max(1, absint(wp_unslash($_POST['duration_seconds'])));
        }

        $duration = max(1, $acc);

        $ended_at_gmt = $now;
        $started_at_gmt = $ended_at_gmt - $duration;

        global $wpdb;
        $table = $this->table();

        $reopen_id = (int)($state['reopen_id'] ?? 0);

        if ($reopen_id > 0) {
            // Update existing entry (add time)
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d AND user_id=%d", $reopen_id, $user_id), ARRAY_A);
            if ($row) {
                $new_dur = (int)$row['duration_seconds'] + $duration;
                $data = [
                    'duration_seconds' => $new_dur,
                    'ended_at_gmt'     => $ended_at_gmt,
                ];
                // Optionally update ticket/desc if provided
                if ($ticket !== '') $data['ticket'] = $ticket;
                if ($desc !== '') $data['description'] = $desc;

                $ok = $wpdb->update($table, $data, ['id' => $reopen_id], null, ['%d']);
            } else {
                $ok = false;
            }
        } else {
            $ok = $wpdb->insert($table, [
                'user_id'          => $user_id,
                'client_user_id'   => (int)$proj['client_user_id'],
                'project'          => (string)$proj['project'],
                'project_label'    => (string)$proj['label'],
                'ticket'           => $ticket,
                'description'      => $desc,
                'started_at_gmt'   => $started_at_gmt,
                'ended_at_gmt'     => $ended_at_gmt,
                'duration_seconds' => $duration,
                'created_at_gmt'   => $ended_at_gmt,
            ], [
                '%d','%d','%s','%s','%s','%s','%d','%d','%d','%d'
            ]);
        }

        $this->clear_running_state($user_id);
        $this->cache_flush_user($user_id);

        if (!$ok) {
            $err = $wpdb->last_error ? $wpdb->last_error : 'DB write failed';
            wp_send_json_error(['message' => $err], 500);
        }

        wp_send_json_success(['duration_seconds' => $duration]);
    }

    public function ajax_reopen() {
        $this->ajax_check();
        $user_id = get_current_user_id();
        $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;
        if ($id <= 0) wp_send_json_error(['message' => 'Invalid id'], 400);

        global $wpdb;
        $table = $this->table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id=%d AND user_id=%d", $id, $user_id), ARRAY_A);
        if (!$row) wp_send_json_error(['message' => 'Not found'], 404);

        $now_gmt = time();
        $now_local = (int) current_time('timestamp');

        $project_key = $this->make_project_key((int)$row['client_user_id'], (string)$row['project']);

        $this->set_running_state($user_id, [
            'status' => 'running',
            'started_at_gmt' => $now_gmt,
            'started_at_local' => $now_local,
            'accumulated_seconds' => 0,
            'reopen_id' => (int)$id,
            'project_key' => $project_key,
            'ticket' => (string)($row['ticket'] ?? ''),
            'description' => (string)($row['description'] ?? ''),
        ]);

        wp_send_json_success([
            'status' => 'running',
            'started_at_gmt' => $now_gmt,
            'elapsed_seconds' => 0,
            'prefill' => [
                'project_key' => $project_key,
                'ticket' => (string)($row['ticket'] ?? ''),
                'description' => (string)($row['description'] ?? ''),
            ],
        ]);
    }


    public function ajax_stop_save() {
        $this->ajax_check();
        $user_id = get_current_user_id();

        $state = $this->get_running_state($user_id);
        if (empty($state['started_at_gmt'])) {
            wp_send_json_error(['message' => 'Not running'], 400);
        }

        $project_key = isset($_POST['project_key']) ? sanitize_text_field(wp_unslash($_POST['project_key'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $ticket      = isset($_POST['ticket']) ? sanitize_text_field(wp_unslash($_POST['ticket'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $desc        = isset($_POST['description']) ? sanitize_textarea_field(wp_unslash($_POST['description'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        $proj = $this->find_project_by_key($project_key);
        if (!$proj) {
            wp_send_json_error(['message' => 'Invalid project'], 400);
        }

        $ended_at_gmt   = time();
        $started_at_gmt = (int)$state['started_at_gmt'];
        $duration       = max(1, $ended_at_gmt - $started_at_gmt);

        global $wpdb;
        $table = $this->table();

        $ok = $wpdb->insert($table, [
            'user_id'          => $user_id,
            'client_user_id'   => (int)$proj['client_user_id'],
            'project'          => (string)$proj['project'],
            'project_label'    => (string)$proj['label'],
            'ticket'           => $ticket,
            'description'      => $desc,
            'started_at_gmt'   => $started_at_gmt,
            'ended_at_gmt'     => $ended_at_gmt,
            'duration_seconds' => $duration,
            'created_at_gmt'   => $ended_at_gmt,
        ], [
            '%d','%d','%s','%s','%s','%s','%d','%d','%d','%d'
        ]);

        $this->clear_running_state($user_id);
        $this->cache_flush_user($user_id);

        if (!$ok) {
            $err = $wpdb->last_error ? $wpdb->last_error : 'DB insert failed';
            wp_send_json_error(['message' => $err], 500);
        }

        wp_send_json_success(['duration_seconds' => $duration]);
    }

    public function ajax_delete_entry() {
        $this->ajax_check();

        $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if ($id <= 0) {
            wp_send_json_error(['message' => 'Invalid ID'], 400);
        }

        global $wpdb;
        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter


        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a fixed internal identifier.
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT id, user_id FROM {$table} WHERE id=%d", $id),
            ARRAY_A
        );
        if (!$row) {
            wp_send_json_error(['message' => 'Not found'], 404);
        }

        $current = get_current_user_id();
        if (!current_user_can('manage_options') && (int)$row['user_id'] !== $current) {
            wp_send_json_error(['message' => 'Not allowed'], 403);
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $wpdb->delete($table, ['id' => $id], ['%d']);
        $this->cache_flush_user((int)$row['user_id']);

        wp_send_json_success();
    }

    public function ajax_delete_all() {
        $this->ajax_check();

        $target_user = isset($_POST['user_id']) ? absint(wp_unslash($_POST['user_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if ($target_user <= 0) {
            wp_send_json_error(['message' => 'Invalid user'], 400);
        }

        $current = get_current_user_id();
        if (!current_user_can('manage_options') && $target_user !== $current) {
            wp_send_json_error(['message' => 'Not allowed'], 403);
        }

        global $wpdb;
        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $wpdb->delete($table, ['user_id' => $target_user], ['%d']);
        $this->cache_flush_user($target_user);

        wp_send_json_success();
    }

    public function ajax_delete_project() {
        $this->ajax_check();

        $user_id = get_current_user_id();
        $project_label = isset($_POST['project_label']) ? sanitize_text_field(wp_unslash($_POST['project_label'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        if ($project_label === '') {
            wp_send_json_error(['message' => 'Invalid project'], 400);
        }

        global $wpdb;
        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $wpdb->delete(
            $table,
            [
                'user_id'       => $user_id,
                'project_label' => $project_label,
            ],
            ['%d', '%s']
        );

        $this->cache_flush_user($user_id);

        wp_send_json_success();
    }

    public function export_csv() {
        if (!$this->can_use()) wp_die('Not allowed.');

        $user_id = get_current_user_id();

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, 'frtlp_tlog_export_csv')) {
            wp_die('Invalid nonce.');
        }

        $scope = isset($_GET['scope']) ? sanitize_key(wp_unslash($_GET['scope'])) : 'all';
        $val   = isset($_GET['value']) ? sanitize_text_field(wp_unslash($_GET['value'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        global $wpdb;
        $table = $this->table();
        $rows = [];

        if ($scope === 'project') {
            $project_label = $val;
            if ($project_label !== '') {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a fixed internal identifier.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT * FROM {$table} WHERE user_id = %d AND project_label = %s ORDER BY created_at_gmt ASC",
                        $user_id,
                        $project_label
                    ),
                    ARRAY_A
                );
                $filename_part = 'project-' . sanitize_key($project_label);
            }
        } elseif ($scope === 'client') {
            $client_user_id = absint($val);
            if ($client_user_id > 0) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a fixed internal identifier.
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT * FROM {$table} WHERE user_id = %d AND client_user_id = %d ORDER BY created_at_gmt ASC",
                        $user_id,
                        $client_user_id
                    ),
                    ARRAY_A
                );
                $u = get_userdata($client_user_id);
                $filename_part = 'client-' . sanitize_key($u ? $u->display_name : (string)$client_user_id);
            }
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is a fixed internal identifier.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at_gmt ASC",
                    $user_id
                ),
                ARRAY_A
            );
            $filename_part = 'all';
        }


        $date = gmdate('Y-m-d');
        $filename = 'time-tracker-' . $filename_part . '-' . $date . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Date', 'Client', 'Project', 'Ticket', 'Description', 'Duration (HH:MM:SS)', 'Duration (seconds)', 'Started (UTC)', 'Ended (UTC)']);

        foreach ($rows as $r) {
            $client_name = '';
            if (!empty($r['client_user_id'])) {
                $u = get_userdata((int)$r['client_user_id']);
                $client_name = $u ? $u->display_name : '';
            }

            $date_local  = get_date_from_gmt(gmdate('Y-m-d H:i:s', (int)$r['created_at_gmt']), 'Y-m-d');
            $started_utc = gmdate('Y-m-d H:i:s', (int)$r['started_at_gmt']);
            $ended_utc   = gmdate('Y-m-d H:i:s', (int)$r['ended_at_gmt']);

            fputcsv($out, [
                $date_local,
                $client_name,
                (string)($r['project'] ?? ''),
                (string)($r['ticket'] ?? ''),
                (string)($r['description'] ?? ''),
                $this->fmt_duration((int)$r['duration_seconds']),
                (int)$r['duration_seconds'],
                $started_utc,
                $ended_utc,
            ]);
        }

        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /* =========================================================
     * Admin pages
     * ======================================================= */

    public function entries_page() {
        if (!$this->can_use()) wp_die('Not allowed.');

        $user_id = get_current_user_id();
        global $wpdb;
        $table = $this->table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at_gmt DESC LIMIT 500",
            $user_id
        ), ARRAY_A);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $totals = $wpdb->get_results($wpdb->prepare(
            "SELECT project_label, SUM(duration_seconds) AS total_seconds
             FROM {$table}
             WHERE user_id = %d
             GROUP BY project_label
             ORDER BY project_label ASC",
            $user_id
        ), ARRAY_A);

        echo '<div class="wrap"><h1>' . esc_html__('Time Tracker','freelancer-time-log-pro') . '</h1>';

        echo '<h2>Project totals</h2>';
        if (empty($totals)) {
            echo '<p>No totals yet.</p>';
        } else {
            echo '<table class="widefat"><thead><tr><th>Project</th><th style="width:160px;">Total</th><th style="width:160px;"></th></tr></thead><tbody>';
            foreach ($totals as $t) {
                echo '<tr>'
                    . '<td>' . esc_html($t['project_label']) . '</td>'
                    . '<td>' . esc_html($this->fmt_duration((int)$t['total_seconds'])) . '</td>'
                    . '<td>
                        <a class="button" style="padding:0 8px;line-height:24px;" href="' . esc_url( wp_nonce_url( admin_url('admin-post.php?action=frtlp_tlog_export_csv&scope=project&value=' . rawurlencode($t['project_label'])), 'frtlp_tlog_export_csv') ) . '">CSV</a>
                        <button class="button-link-delete awd-ttt-del-project" data-project="' . esc_attr($t['project_label']) . '">Remove</button>
                    </td>'
                    . '</tr>';
            }
            echo '</tbody></table>';

        // Client totals
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $client_totals = $wpdb->get_results($wpdb->prepare(
            "SELECT client_user_id, SUM(duration_seconds) AS total_seconds
             FROM {$table}
             WHERE user_id = %d
             GROUP BY client_user_id
             ORDER BY client_user_id ASC",
            $user_id
        ), ARRAY_A);

        echo '<h2 style="margin-top:24px;">Client totals</h2>';
        if (empty($client_totals)) {
            echo '<p>No client totals yet.</p>';
        } else {
            echo '<table class="widefat"><thead><tr><th>Client</th><th style="width:160px;">Total</th><th style="width:160px;"></th></tr></thead><tbody>';
            foreach ($client_totals as $ct) {
                $cid = (int)($ct['client_user_id'] ?? 0);
                if ($cid <= 0) continue;
                $u = get_userdata($cid);
                $client_name = $u ? $u->display_name : ('User ' . $cid);

                echo '<tr>'
                    . '<td>' . esc_html($client_name) . '</td>'
                    . '<td>' . esc_html($this->fmt_duration((int)$ct['total_seconds'])) . '</td>'
                    . '<td><a class="button" style="padding:0 8px;line-height:24px;" href="' . esc_url( wp_nonce_url( admin_url('admin-post.php?action=frtlp_tlog_export_csv&scope=client&value=' . $cid), 'frtlp_tlog_export_csv') ) . '">CSV</a></td>'
                    . '</tr>';
            }
            echo '</tbody></table>';
        }


        }

        echo '<h2 style="margin-top:24px;">Entries</h2>';
        echo '<p>
            <a class="button button-secondary" href="' . esc_url( wp_nonce_url( admin_url('admin-post.php?action=frtlp_tlog_export_csv&scope=all'), 'frtlp_tlog_export_csv') ) . '">Export CSV (all)</a>
            <button class="button button-secondary" id="awd-ttt-delete-all" data-user="' . esc_attr($user_id) . '">Delete all entries</button>
        </p>';

        if (empty($rows)) {
            echo '<p>No entries yet.</p></div>';
            return;
        }

        echo '<table class="widefat striped">
            <thead>
                <tr>
                    <th style="width:130px;">Date</th>
                    <th style="width:260px;">Project</th>
                    <th style="width:110px;">Duration</th>
                    <th style="width:140px;">Ticket</th>
                    <th>Description</th>
                    <th style="width:160px;"></th>
                </tr>
            </thead><tbody>';

        foreach ($rows as $r) {
            $date_local = get_date_from_gmt(gmdate('Y-m-d H:i:s', (int)$r['created_at_gmt']), get_option('date_format'));
            echo '<tr>
                <td>' . esc_html($date_local) . '</td>
                <td>' . esc_html($r['project_label']) . '</td>
                <td><code>' . esc_html($this->fmt_duration((int)$r['duration_seconds'])) . '</code></td>
                <td>' . esc_html($r['ticket'] ?: '') . '</td>
                <td>' . esc_html($r['description'] ?: '') . '</td>
                <td><button type="button" class="button awd-ttt-reopen" data-id="' . esc_attr($r['id']) . '">Reopen</button> <button class="button-link-delete awd-ttt-del" data-id="' . esc_attr($r['id']) . '">Delete</button></td>
            </tr>';
        }

        echo '</tbody></table></div>';
    }

    public function projects_page() {
        if (!current_user_can('manage_options')) wp_die('Not allowed.');

        $projects = $this->get_projects();

        echo '<div class="wrap"><h1>Projects</h1>';
        echo '<p>Create client + project combinations for the popup dropdown.</p>';
        ?>
        <form method="post" action="options.php">
            <?php settings_fields('frtlp_tlog_settings'); ?>

            <table class="widefat" id="awd-ttt-projects-table">
                <thead>
                    <tr>
                        <th style="width:260px;">Client (WP user)</th>
                        <th>Project</th>
                        <th style="width:160px;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($projects as $idx => $p): ?>
                    <tr>
                        <td>
                            <?php
                            wp_dropdown_users([
                                'name'              => self::OPTION_PROJECTS . '['.$idx.'][client_user_id]',
                                'selected'          => (int)($p['client_user_id'] ?? 0),
                                'show_option_none'  => '— Select client —',
                                'option_none_value' => 0,
                                'orderby'           => 'display_name',
                            ]);
                            ?>
                        </td>
                        <td>
                            <input type="text"
                                name="<?php echo esc_attr(self::OPTION_PROJECTS); ?>[<?php echo esc_attr($idx); ?>][project]"
                                value="<?php echo esc_attr($p['project'] ?? ''); ?>"
                                class="regular-text"
                                placeholder="e.g. Performance Insurance" />
                        </td>
                        <td><button type="button" class="button awd-ttt-remove-row">Remove</button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <p><button type="button" class="button" id="awd-ttt-add-project">+ Add project</button></p>

            <?php submit_button('Save projects'); ?>
        </form>
        </div>
        <?php
    }
}

new FRTLP_Time_Tracker();

// Prevent accidental output if this file is ever included via an echoing include.
return;

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
