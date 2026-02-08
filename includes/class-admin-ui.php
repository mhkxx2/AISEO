<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Admin_UI {
    private $issue_engine;
    private $fix_engine;
    private $db;
    private $serp_tracker;
    private $llm;

    public function __construct($issue_engine, $fix_engine, $db, $serp_tracker = null, $llm_client = null) {
        $this->issue_engine = $issue_engine;
        $this->fix_engine = $fix_engine;
        $this->db = $db;
        $this->serp_tracker = $serp_tracker;
        $this->llm = $llm_client;

        add_action('admin_menu', array($this, 'register_menu'));
        add_action('admin_post_aiseo_run_daily', array($this, 'handle_run_daily'));
        add_action('admin_post_aiseo_save_settings', array($this, 'handle_save_settings'));
        add_action('admin_post_aiseo_approve_fix', array($this, 'handle_approve_fix'));
        add_action('admin_post_aiseo_apply_fix', array($this, 'handle_apply_fix'));
        add_action('admin_post_aiseo_rollback_fix', array($this, 'handle_rollback_fix'));
        add_action('admin_post_aiseo_serp_quota_sync', array($this, 'handle_serp_quota_sync'));
        add_action('admin_post_aiseo_serp_run_daily', array($this, 'handle_serp_run_daily'));
        add_action('admin_post_aiseo_serp_run_weekly', array($this, 'handle_serp_run_weekly'));
        add_action('admin_post_aiseo_keyword_save', array($this, 'handle_keyword_save'));
        add_action('admin_post_aiseo_keyword_delete', array($this, 'handle_keyword_delete'));
        add_action('admin_post_aiseo_llm_test', array($this, 'handle_llm_test'));
        add_action('admin_post_aiseo_llm_analyze_issue', array($this, 'handle_llm_analyze_issue'));
        add_action('admin_post_aiseo_llm_root_apply_fix', array($this, 'handle_llm_root_apply_fix'));
        add_action('admin_post_aiseo_gsc_oauth', array($this, 'handle_gsc_oauth'));
        add_action('admin_post_aiseo_gsc_disconnect', array($this, 'handle_gsc_disconnect'));
        add_action('admin_post_aiseo_gsc_fetch_properties', array($this, 'handle_gsc_fetch_properties'));
    }

    public function register_menu() {
        add_menu_page('AI SEO AutoFix', 'AI SEO AutoFix', 'manage_options', 'aiseo-dashboard', array($this, 'render_dashboard'), 'dashicons-chart-area');
        add_submenu_page('aiseo-dashboard', 'Issues', 'Issues', 'manage_options', 'aiseo-issues', array($this, 'render_issues'));
        add_submenu_page('aiseo-dashboard', 'Fix Log', 'Fix Log', 'manage_options', 'aiseo-fixes', array($this, 'render_fixes'));
        add_submenu_page('aiseo-dashboard', 'Keywords', 'Keywords', 'manage_options', 'aiseo-keywords', array($this, 'render_keywords'));
        add_submenu_page('aiseo-dashboard', 'Rank Reports', 'Rank Reports', 'manage_options', 'aiseo-reports', array($this, 'render_reports'));
        add_submenu_page('aiseo-dashboard', 'Settings', 'Settings', 'manage_options', 'aiseo-settings', array($this, 'render_settings'));
    }

    public function render_dashboard() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $counts = $this->db->get_issue_counts();
        $auto_fix = $this->get_settings_value('auto_fix', '0') === '1' ? 'On' : 'Off';

        $quota_used = (int) get_option('aiseo_serp_quota_used', 0);
        $quota_limit = (int) get_option('aiseo_serp_quota_limit', 0);
        $quota_remaining = (int) get_option('aiseo_serp_quota_remaining', 0);
        $quota_last_sync = get_option('aiseo_serp_quota_last_sync', '');
        $quota_error = get_option('aiseo_serp_quota_error', '');

        echo '<div class="wrap">';
        echo '<h1>AI SEO AutoFix</h1>';
        echo '<p>Status: Auto-fix is <strong>' . esc_html($auto_fix) . '</strong></p>';
        echo '<h2>Issue Summary</h2>';
        echo '<ul>';
        if (!empty($counts)) {
            foreach ($counts as $status => $count) {
                echo '<li>' . esc_html($status) . ': ' . esc_html($count) . '</li>';
            }
        } else {
            echo '<li>No issues yet.</li>';
        }
        echo '</ul>';

        echo '<h2>SERP Quota</h2>';
        echo '<p>Used: <strong>' . esc_html($quota_used) . '</strong> / Limit: <strong>' . esc_html($quota_limit) . '</strong> / Remaining: <strong>' . esc_html($quota_remaining) . '</strong></p>';
        if ($quota_last_sync) {
            echo '<p>Last sync: ' . esc_html($quota_last_sync) . '</p>';
        }
        if ($quota_error) {
            echo '<p style="color:#b32d2e;">' . esc_html($quota_error) . '</p>';
        }

        echo '<div style="margin-top:16px;">';
        echo $this->simple_action_button('aiseo_serp_quota_sync', 'Sync SERP Quota');
        echo $this->simple_action_button('aiseo_serp_run_daily', 'Run SERP Daily');
        echo $this->simple_action_button('aiseo_serp_run_weekly', 'Run SERP Weekly');
        echo '</div>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aiseo_run_daily');
        echo '<input type="hidden" name="action" value="aiseo_run_daily" />';
        submit_button('Run GSC Daily Fetch Now');
        echo '</form>';
        echo '</div>';
    }

    public function render_issues() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $issues = $this->db->get_recent_issues(50);
        echo '<div class="wrap"><h1>Issues</h1>';
        $notice = get_transient('aiseo_llm_issue_notice');
        if ($notice && is_array($notice)) {
            delete_transient('aiseo_llm_issue_notice');
            $notice_class = !empty($notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($notice['message']) . '</p></div>';
        }
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>ID</th><th>Type</th><th>Severity</th><th>Status</th><th>URL</th><th>Created</th><th>LLM</th><th>Actions</th>';
        echo '</tr></thead><tbody>';
        if (!empty($issues)) {
            foreach ($issues as $issue) {
                $evidence = array();
                if (!empty($issue->evidence_json)) {
                    $evidence = AISEO_Utils::json_decode($issue->evidence_json);
                }
                $llm_analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
                $llm_summary = $this->format_llm_summary($llm_analysis);

                $actions = $this->issue_action_form('aiseo_llm_analyze_issue', 'LLM Analyze', (int) $issue->id);
                if ($this->llm_root_power_enabled() && $this->llm_fix_ready($llm_analysis)) {
                    $actions .= $this->issue_action_form('aiseo_llm_root_apply_fix', 'Root Apply Fix', (int) $issue->id);
                }

                echo '<tr>';
                echo '<td>' . esc_html($issue->id) . '</td>';
                echo '<td>' . esc_html($issue->issue_type) . '</td>';
                echo '<td>' . esc_html($issue->severity) . '</td>';
                echo '<td>' . esc_html($issue->status) . '</td>';
                echo '<td>' . esc_html($issue->url) . '</td>';
                echo '<td>' . esc_html($issue->created_at) . '</td>';
                echo '<td>' . esc_html($llm_summary) . '</td>';
                echo '<td>' . $actions . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="8">No issues found.</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public function render_fixes() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $fixes = $this->db->get_recent_fixes(50);
        echo '<div class="wrap"><h1>Fix Log</h1>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>ID</th><th>Type</th><th>URL</th><th>Status</th><th>Created</th><th>Applied By</th><th>Applied At</th><th>Rollback At</th><th>Actions</th>';
        echo '</tr></thead><tbody>';
        if (!empty($fixes)) {
            foreach ($fixes as $fix) {
                echo '<tr>';
                echo '<td>' . esc_html($fix->id) . '</td>';
                echo '<td>' . esc_html($fix->fix_type) . '</td>';
                echo '<td>' . esc_html($fix->url) . '</td>';
                echo '<td>' . esc_html($fix->status) . '</td>';
                echo '<td>' . esc_html($fix->created_at) . '</td>';
                echo '<td>' . esc_html($fix->applied_by) . '</td>';
                echo '<td>' . esc_html($fix->applied_at) . '</td>';
                echo '<td>' . esc_html($fix->rollback_at) . '</td>';
                echo '<td>' . $this->render_fix_actions($fix) . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="9">No fixes found.</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public function render_keywords() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $edit_id = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
        $edit_keyword = $edit_id ? $this->db->get_keyword($edit_id) : null;
        $defaults = array(
            'location' => $this->get_settings_value('serp_default_location', ''),
            'hl' => $this->get_settings_value('serp_default_hl', ''),
            'gl' => $this->get_settings_value('serp_default_gl', ''),
            'device' => $this->get_settings_value('serp_default_device', 'desktop')
        );

        echo '<div class="wrap"><h1>Keywords</h1>';
        echo '<h2>' . ($edit_keyword ? 'Edit Keyword' : 'Add Keyword') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aiseo_keyword_save');
        echo '<input type="hidden" name="action" value="aiseo_keyword_save" />';
        echo '<input type="hidden" name="keyword_id" value="' . esc_attr($edit_id) . '" />';
        echo '<input type="hidden" name="engine" value="google" />';

        $keyword_value = $edit_keyword ? $edit_keyword['keyword'] : '';
        $tag_value = $edit_keyword ? $edit_keyword['tag'] : '';
        $location_value = $edit_keyword ? $edit_keyword['location'] : $defaults['location'];
        $hl_value = $edit_keyword ? $edit_keyword['hl'] : $defaults['hl'];
        $gl_value = $edit_keyword ? $edit_keyword['gl'] : $defaults['gl'];
        $device_value = $edit_keyword ? $edit_keyword['device'] : $defaults['device'];
        $priority_value = $edit_keyword ? (int) $edit_keyword['priority'] : 3;
        $track_freq_value = $edit_keyword ? $edit_keyword['track_freq'] : 'weekly';
        $enabled_value = $edit_keyword ? (int) $edit_keyword['enabled'] : 1;

        echo '<table class="form-table">';
        echo '<tr><th scope="row">Keyword</th><td><input type="text" name="keyword" class="regular-text" value="' . esc_attr($keyword_value) . '" required></td></tr>';
        echo '<tr><th scope="row">Tag</th><td><input type="text" name="tag" class="regular-text" value="' . esc_attr($tag_value) . '"></td></tr>';
        echo '<tr><th scope="row">Location</th><td><input type="text" name="location" class="regular-text" value="' . esc_attr($location_value) . '"></td></tr>';
        echo '<tr><th scope="row">Language (hl)</th><td><input type="text" name="hl" class="regular-text" value="' . esc_attr($hl_value) . '"></td></tr>';
        echo '<tr><th scope="row">Country (gl)</th><td><input type="text" name="gl" class="regular-text" value="' . esc_attr($gl_value) . '"></td></tr>';
        echo '<tr><th scope="row">Device</th><td><select name="device">';
        echo '<option value="desktop" ' . selected('desktop', $device_value, false) . '>Desktop</option>';
        echo '<option value="mobile" ' . selected('mobile', $device_value, false) . '>Mobile</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row">Priority</th><td><select name="priority">';
        for ($i = 1; $i <= 5; $i++) {
            echo '<option value="' . $i . '" ' . selected($i, $priority_value, false) . '>' . $i . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th scope="row">Tracking Frequency</th><td><select name="track_freq">';
        echo '<option value="weekly" ' . selected('weekly', $track_freq_value, false) . '>Weekly</option>';
        echo '<option value="daily" ' . selected('daily', $track_freq_value, false) . '>Daily</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row">Enabled</th><td><label><input type="checkbox" name="enabled" value="1" ' . checked(1, $enabled_value, false) . '> Enable</label></td></tr>';
        echo '</table>';

        submit_button($edit_keyword ? 'Update Keyword' : 'Add Keyword');
        echo '</form>';

        $keywords = $this->db->get_keywords(array('enabled_only' => false, 'order' => 'priority_desc'));
        echo '<h2>Keyword List</h2>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>ID</th><th>Keyword</th><th>Tag</th><th>Location</th><th>HL</th><th>GL</th><th>Device</th><th>Priority</th><th>Freq</th><th>Enabled</th><th>Actions</th>';
        echo '</tr></thead><tbody>';
        if (!empty($keywords)) {
            foreach ($keywords as $row) {
                $edit_link = admin_url('admin.php?page=aiseo-keywords&edit=' . (int) $row->id);
                echo '<tr>';
                echo '<td>' . esc_html($row->id) . '</td>';
                echo '<td>' . esc_html($row->keyword) . '</td>';
                echo '<td>' . esc_html($row->tag) . '</td>';
                echo '<td>' . esc_html($row->location) . '</td>';
                echo '<td>' . esc_html($row->hl) . '</td>';
                echo '<td>' . esc_html($row->gl) . '</td>';
                echo '<td>' . esc_html($row->device) . '</td>';
                echo '<td>' . esc_html($row->priority) . '</td>';
                echo '<td>' . esc_html($row->track_freq) . '</td>';
                echo '<td>' . esc_html($row->enabled ? 'Yes' : 'No') . '</td>';
                echo '<td>';
                echo '<a class="button" href="' . esc_url($edit_link) . '">Edit</a> ';
                echo $this->keyword_delete_form($row->id);
                echo '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="11">No keywords found.</td></tr>';
        }
        echo '</tbody></table>';
        echo '</div>';
    }

    public function render_reports() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $keywords = $this->db->get_keywords(array('enabled_only' => false, 'order' => 'priority_desc'));
        $target_domain = $this->get_settings_value('serp_target_domain', '');
        if (!$target_domain) {
            $target_domain = AISEO_Utils::site_domain();
        }
        $target_domain = AISEO_Utils::normalize_domain($target_domain);

        echo '<div class="wrap"><h1>Rank Reports</h1>';
        echo '<p>Target domain: <strong>' . esc_html($target_domain) . '</strong></p>';

        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>Keyword</th><th>Tag</th><th>Latest Pos</th><th>Delta</th><th>URL</th><th>Title</th><th>Last Run</th><th>Status</th><th>Top Competitors</th>';
        echo '</tr></thead><tbody>';

        if (!empty($keywords)) {
            foreach ($keywords as $keyword) {
                $latest = $this->db->get_latest_run_for_keyword($keyword->id);
                $latest_pos = null;
                $prev_pos = null;
                $latest_url = '';
                $latest_title = '';
                $status = '';
                $run_date = '';
                $competitors = '';

                if ($latest) {
                    $status = $latest['status'];
                    $run_date = $latest['run_date'];
                    $best = $this->db->get_best_position_for_run($latest['id'], $target_domain);
                    if ($best) {
                        $latest_pos = (int) $best['position'];
                        $latest_url = $best['url'];
                        $latest_title = $best['title'];
                    }
                    $prev = $this->db->get_previous_run_for_keyword($keyword->id, $latest['run_date']);
                    if ($prev) {
                        $prev_best = $this->db->get_best_position_for_run($prev['id'], $target_domain);
                        if ($prev_best) {
                            $prev_pos = (int) $prev_best['position'];
                        }
                    }

                    if (!empty($latest['raw_json'])) {
                        $raw = AISEO_Utils::json_decode($latest['raw_json']);
                        if (!empty($raw['competitors']) && is_array($raw['competitors'])) {
                            $names = array();
                            foreach ($raw['competitors'] as $comp) {
                                if (isset($comp['domain'])) {
                                    $names[] = $comp['domain'] . '(' . (int) $comp['count'] . ')';
                                }
                            }
                            $competitors = implode(', ', $names);
                        }
                    }
                }

                $delta = '';
                if ($latest_pos !== null && $prev_pos !== null) {
                    $diff = $prev_pos - $latest_pos;
                    if ($diff > 0) {
                        $delta = '+' . $diff;
                    } elseif ($diff < 0) {
                        $delta = (string) $diff;
                    } else {
                        $delta = '0';
                    }
                }

                echo '<tr>';
                echo '<td>' . esc_html($keyword->keyword) . '</td>';
                echo '<td>' . esc_html($keyword->tag) . '</td>';
                echo '<td>' . esc_html($latest_pos !== null ? $latest_pos : '—') . '</td>';
                echo '<td>' . esc_html($delta !== '' ? $delta : '—') . '</td>';
                echo '<td>' . esc_html($latest_url ? $latest_url : '—') . '</td>';
                echo '<td>' . esc_html($latest_title ? $latest_title : '—') . '</td>';
                echo '<td>' . esc_html($run_date ? $run_date : '—') . '</td>';
                echo '<td>' . esc_html($status ? $status : '—') . '</td>';
                echo '<td>' . esc_html($competitors ? $competitors : '—') . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="9">No keywords found.</td></tr>';
        }

        echo '</tbody></table></div>';
    }

    public function render_settings() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = $this->get_settings();
        $auto_fix = isset($settings['auto_fix']) ? $settings['auto_fix'] : '0';
        $yoast_integration = isset($settings['yoast_integration']) ? $settings['yoast_integration'] : '1';
        $risk_tier = isset($settings['risk_tier']) ? $settings['risk_tier'] : 'safe';

        echo '<div class="wrap"><h1>Settings</h1>';
        $gsc_notice = get_transient('aiseo_gsc_notice');
        if ($gsc_notice && is_array($gsc_notice)) {
            delete_transient('aiseo_gsc_notice');
            $notice_class = !empty($gsc_notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($gsc_notice['message']) . '</p></div>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aiseo_save_settings');
        echo '<input type="hidden" name="action" value="aiseo_save_settings" />';

        echo '<h2>AutoFix Settings</h2>';
        echo '<table class="form-table">';
        echo '<tr><th scope="row">Auto-fix (Tier 1 only)</th><td>';
        echo '<label><input type="checkbox" name="auto_fix" value="1" ' . checked('1', $auto_fix, false) . ' /> Enable</label>';
        echo '</td></tr>';

        echo '<tr><th scope="row">Yoast Integration</th><td>';
        echo '<label><input type="checkbox" name="yoast_integration" value="1" ' . checked('1', $yoast_integration, false) . ' /> Enable</label>';
        echo '</td></tr>';

        echo '<tr><th scope="row">Risk Tier</th><td>';
        echo '<select name="risk_tier">';
        echo '<option value="safe" ' . selected('safe', $risk_tier, false) . '>Safe only</option>';
        echo '<option value="tier1" ' . selected('tier1', $risk_tier, false) . '>Tier 1</option>';
        echo '<option value="tier2" ' . selected('tier2', $risk_tier, false) . '>Tier 2 (Approval)</option>';
        echo '</select>';
        echo '</td></tr>';
        echo '</table>';

        echo '<h2>Google Search Console</h2>';
        $gsc_client_id = isset($settings['gsc_client_id']) ? $settings['gsc_client_id'] : '';
        $gsc_client_secret = isset($settings['gsc_client_secret']) ? $settings['gsc_client_secret'] : '';
        $gsc_redirect_uri = isset($settings['gsc_redirect_uri']) ? $settings['gsc_redirect_uri'] : '';
        $default_redirect_uri = admin_url('admin-post.php?action=aiseo_gsc_oauth');
        if ($gsc_redirect_uri === '') {
            $gsc_redirect_uri = $default_redirect_uri;
        }
        $gsc_auth = new AISEO_Auth();
        $gsc_tokens = $gsc_auth->get_tokens();
        $gsc_connected = !empty($gsc_tokens['access_token']);
        $gsc_expires_at = '';
        if (!empty($gsc_tokens['created']) && !empty($gsc_tokens['expires_in'])) {
            $gsc_expires_at = gmdate('Y-m-d H:i:s', (int) $gsc_tokens['created'] + (int) $gsc_tokens['expires_in']);
        }
        $gsc_saved_count = $this->db ? $this->db->count_gsc_properties(get_current_user_id()) : 0;

        echo '<table class="form-table">';
        echo '<tr><th scope="row">Client ID</th><td><input type="text" name="gsc_client_id" class="regular-text" value="' . esc_attr($gsc_client_id) . '"></td></tr>';
        echo '<tr><th scope="row">Client Secret</th><td><input type="text" name="gsc_client_secret" class="regular-text" value="' . esc_attr($gsc_client_secret) . '"></td></tr>';
        echo '<tr><th scope="row">Redirect URI</th><td><input type="text" name="gsc_redirect_uri" class="regular-text" value="' . esc_attr($gsc_redirect_uri) . '">';
        echo '<p class="description">Use this redirect URI in your Google Cloud OAuth consent screen. Default: ' . esc_html($default_redirect_uri) . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row">Status</th><td>';
        if ($gsc_connected) {
            echo '<strong>Connected</strong>';
            if ($gsc_expires_at) {
                echo ' (token expires: ' . esc_html($gsc_expires_at) . ' UTC)';
            }
            echo '<br>Saved properties: ' . esc_html($gsc_saved_count);
        } else {
            echo '<strong>Not connected</strong>';
        }
        echo '</td></tr>';
        echo '</table>';

        if ($gsc_client_id && $gsc_client_secret) {
            $state = wp_generate_password(12, false);
            set_transient('aiseo_gsc_oauth_state', $state, 10 * MINUTE_IN_SECONDS);
            $gsc_client = new AISEO_GSC_Client($gsc_auth);
            $auth_url = $gsc_client->get_auth_url($state);
            echo '<div style="margin:8px 0 16px;">';
            if (!empty($auth_url['ok']) && !empty($auth_url['url'])) {
                echo '<a class="button button-primary" href="' . esc_url($auth_url['url']) . '">Connect Google Search Console</a>';
            } else {
                echo '<span style="color:#b32d2e;">GSC auth URL error: ' . esc_html(isset($auth_url['error']) ? $auth_url['error'] : 'unknown') . '</span>';
            }
            if ($gsc_connected) {
                echo $this->simple_action_button('aiseo_gsc_fetch_properties', 'Fetch Properties');
                echo $this->simple_action_button('aiseo_gsc_disconnect', 'Disconnect GSC');
            }
            echo '</div>';
        } else {
            echo '<p class="description">Add Client ID/Secret to enable the connect button.</p>';
        }

        echo '<h2>GitHub Updates</h2>';
        $github_repo = isset($settings['github_repo']) ? $settings['github_repo'] : '';
        $github_token = isset($settings['github_token']) ? $settings['github_token'] : '';
        echo '<table class="form-table">';
        echo '<tr><th scope="row">Repository</th><td><input type="text" name="github_repo" class="regular-text" value="' . esc_attr($github_repo) . '" placeholder="owner/repo">';
        echo '<p class="description">Example: mhkxx2/AISEO (private repo supported)</p></td></tr>';
        echo '<tr><th scope="row">Access Token</th><td><input type="password" name="github_token" class="regular-text" value="">';
        echo '<p class="description">Leave blank to keep existing token. Token needs repo access for private repos.</p></td></tr>';
        echo '<tr><th scope="row">Current Version</th><td><strong>' . esc_html(defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '') . '</strong></td></tr>';
        echo '</table>';

        echo '<h2>SERP Tracking Settings</h2>';
        $serp_api_key = isset($settings['serp_api_key']) ? $settings['serp_api_key'] : '';
        $serp_target_domain = isset($settings['serp_target_domain']) ? $settings['serp_target_domain'] : '';
        $serp_num_results = isset($settings['serp_num_results']) ? $settings['serp_num_results'] : '10';
        $serp_daily_limit = isset($settings['serp_daily_limit']) ? (int) $settings['serp_daily_limit'] : 5;
        $serp_rotation_mode = isset($settings['serp_rotation_mode']) ? $settings['serp_rotation_mode'] : '0';
        $serp_rotation_limit = isset($settings['serp_rotation_limit']) ? (int) $settings['serp_rotation_limit'] : 8;
        $serp_default_location = isset($settings['serp_default_location']) ? $settings['serp_default_location'] : '';
        $serp_default_hl = isset($settings['serp_default_hl']) ? $settings['serp_default_hl'] : '';
        $serp_default_gl = isset($settings['serp_default_gl']) ? $settings['serp_default_gl'] : '';
        $serp_default_device = isset($settings['serp_default_device']) ? $settings['serp_default_device'] : 'desktop';

        echo '<table class="form-table">';
        echo '<tr><th scope="row">SerpApi Key</th><td><input type="text" name="serp_api_key" class="regular-text" value="' . esc_attr($serp_api_key) . '"></td></tr>';
        echo '<tr><th scope="row">Target Domain</th><td><input type="text" name="serp_target_domain" class="regular-text" value="' . esc_attr($serp_target_domain) . '" placeholder="example.com"></td></tr>';
        echo '<tr><th scope="row">Results per Search</th><td><select name="serp_num_results">';
        echo '<option value="10" ' . selected('10', $serp_num_results, false) . '>10</option>';
        echo '<option value="20" ' . selected('20', $serp_num_results, false) . '>20</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row">Daily Limit</th><td><input type="number" min="1" name="serp_daily_limit" value="' . esc_attr($serp_daily_limit) . '"></td></tr>';
        echo '<tr><th scope="row">Rotation Mode</th><td><label><input type="checkbox" name="serp_rotation_mode" value="1" ' . checked('1', $serp_rotation_mode, false) . '> Enable</label></td></tr>';
        echo '<tr><th scope="row">Rotation Limit</th><td><input type="number" min="1" name="serp_rotation_limit" value="' . esc_attr($serp_rotation_limit) . '"></td></tr>';
        echo '<tr><th scope="row">Default Location</th><td><input type="text" name="serp_default_location" class="regular-text" value="' . esc_attr($serp_default_location) . '"></td></tr>';
        echo '<tr><th scope="row">Default Language (hl)</th><td><input type="text" name="serp_default_hl" class="regular-text" value="' . esc_attr($serp_default_hl) . '"></td></tr>';
        echo '<tr><th scope="row">Default Country (gl)</th><td><input type="text" name="serp_default_gl" class="regular-text" value="' . esc_attr($serp_default_gl) . '"></td></tr>';
        echo '<tr><th scope="row">Default Device</th><td><select name="serp_default_device">';
        echo '<option value="desktop" ' . selected('desktop', $serp_default_device, false) . '>Desktop</option>';
        echo '<option value="mobile" ' . selected('mobile', $serp_default_device, false) . '>Mobile</option>';
        echo '</select></td></tr>';
        echo '</table>';

        echo '<h2>LLM Settings</h2>';
        $llm_provider = isset($settings['llm_provider']) ? $settings['llm_provider'] : 'openai';
        $openai_api_key = isset($settings['openai_api_key']) ? $settings['openai_api_key'] : '';
        $openai_model = isset($settings['openai_model']) ? $settings['openai_model'] : '';
        $openai_endpoint = isset($settings['openai_endpoint']) ? $settings['openai_endpoint'] : '';
        $gemini_api_key = isset($settings['gemini_api_key']) ? $settings['gemini_api_key'] : '';
        $gemini_model = isset($settings['gemini_model']) ? $settings['gemini_model'] : '';
        $gemini_endpoint = isset($settings['gemini_endpoint']) ? $settings['gemini_endpoint'] : '';
        $llm_temperature = isset($settings['llm_temperature']) ? $settings['llm_temperature'] : '0.2';
        $llm_max_output_tokens = isset($settings['llm_max_output_tokens']) ? (int) $settings['llm_max_output_tokens'] : 256;
        $llm_timeout = isset($settings['llm_timeout']) ? (int) $settings['llm_timeout'] : 30;
        $llm_root_power = isset($settings['llm_root_power']) ? $settings['llm_root_power'] : '0';

        echo '<table class="form-table">';
        echo '<tr><th scope="row">Provider</th><td><select name="llm_provider">';
        echo '<option value="openai" ' . selected('openai', $llm_provider, false) . '>OpenAI</option>';
        echo '<option value="gemini" ' . selected('gemini', $llm_provider, false) . '>Gemini</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row">OpenAI API Key</th><td><input type="text" name="openai_api_key" class="regular-text" value="' . esc_attr($openai_api_key) . '"></td></tr>';
        echo '<tr><th scope="row">OpenAI Model</th><td><input type="text" name="openai_model" class="regular-text" value="' . esc_attr($openai_model) . '" placeholder="e.g. gpt-4o-mini"></td></tr>';
        echo '<tr><th scope="row">OpenAI Endpoint</th><td><input type="text" name="openai_endpoint" class="regular-text" value="' . esc_attr($openai_endpoint) . '" placeholder="https://api.openai.com/v1/responses"></td></tr>';
        echo '<tr><th scope="row">Gemini API Key</th><td><input type="text" name="gemini_api_key" class="regular-text" value="' . esc_attr($gemini_api_key) . '"></td></tr>';
        echo '<tr><th scope="row">Gemini Model</th><td><input type="text" name="gemini_model" class="regular-text" value="' . esc_attr($gemini_model) . '" placeholder="e.g. gemini-1.5-flash"></td></tr>';
        echo '<tr><th scope="row">Gemini Endpoint</th><td><input type="text" name="gemini_endpoint" class="regular-text" value="' . esc_attr($gemini_endpoint) . '" placeholder="https://generativelanguage.googleapis.com/v1beta/models/gemini-1.5-flash:generateContent"></td></tr>';
        echo '<tr><th scope="row">Temperature</th><td><input type="number" step="0.1" min="0" max="2" name="llm_temperature" value="' . esc_attr($llm_temperature) . '"></td></tr>';
        echo '<tr><th scope="row">Max Output Tokens</th><td><input type="number" min="1" name="llm_max_output_tokens" value="' . esc_attr($llm_max_output_tokens) . '"></td></tr>';
        echo '<tr><th scope="row">Timeout (seconds)</th><td><input type="number" min="5" max="120" name="llm_timeout" value="' . esc_attr($llm_timeout) . '"></td></tr>';
        echo '<tr><th scope="row">Root Power Apply</th><td><label><input type="checkbox" name="llm_root_power" value="1" ' . checked('1', $llm_root_power, false) . '> Enable (applies LLM fixes immediately)</label></td></tr>';
        echo '</table>';

        submit_button('Save Settings');
        echo '</form>';

        $llm_test = get_transient('aiseo_llm_test_result');
        if ($llm_test && is_array($llm_test)) {
            delete_transient('aiseo_llm_test_result');
            $notice_class = !empty($llm_test['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>';
            echo 'LLM Test (' . esc_html(isset($llm_test['provider']) ? $llm_test['provider'] : '') . ' ';
            echo esc_html(isset($llm_test['model']) ? $llm_test['model'] : '') . '): ';
            echo esc_html(!empty($llm_test['ok']) ? 'Success' : 'Failed');
            if (!empty($llm_test['error'])) {
                echo ' - ' . esc_html($llm_test['error']);
            }
            echo '</p>';
            if (!empty($llm_test['text'])) {
                echo '<pre style="white-space:pre-wrap;max-width:900px;">' . esc_html($llm_test['text']) . '</pre>';
            }
            echo '</div>';
        }

        echo '<h2>LLM Test</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aiseo_llm_test');
        echo '<input type="hidden" name="action" value="aiseo_llm_test" />';
        echo '<table class="form-table">';
        echo '<tr><th scope="row">Prompt</th><td><textarea name="prompt" rows="4" class="large-text">Say hello from AI SEO AutoFix in one sentence.</textarea></td></tr>';
        echo '</table>';
        submit_button('Run LLM Test');
        echo '</form></div>';
    }

    public function handle_run_daily() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('aiseo_run_daily');
        $this->issue_engine->run_daily_pipeline();
        wp_redirect(admin_url('admin.php?page=aiseo-dashboard&run=1'));
        exit;
    }

    public function handle_save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('aiseo_save_settings');
        $settings = $this->get_settings();
        $settings['auto_fix'] = isset($_POST['auto_fix']) ? '1' : '0';
        $settings['yoast_integration'] = isset($_POST['yoast_integration']) ? '1' : '0';
        $settings['risk_tier'] = isset($_POST['risk_tier']) ? sanitize_text_field($_POST['risk_tier']) : 'safe';

        $settings['serp_api_key'] = isset($_POST['serp_api_key']) ? sanitize_text_field($_POST['serp_api_key']) : '';
        $settings['serp_target_domain'] = isset($_POST['serp_target_domain']) ? sanitize_text_field($_POST['serp_target_domain']) : '';
        $settings['serp_num_results'] = isset($_POST['serp_num_results']) && $_POST['serp_num_results'] === '20' ? '20' : '10';
        $settings['serp_daily_limit'] = isset($_POST['serp_daily_limit']) ? max(1, (int) $_POST['serp_daily_limit']) : 5;
        $settings['serp_rotation_mode'] = isset($_POST['serp_rotation_mode']) ? '1' : '0';
        $settings['serp_rotation_limit'] = isset($_POST['serp_rotation_limit']) ? max(1, (int) $_POST['serp_rotation_limit']) : 8;
        $settings['serp_default_location'] = isset($_POST['serp_default_location']) ? sanitize_text_field($_POST['serp_default_location']) : '';
        $settings['serp_default_hl'] = isset($_POST['serp_default_hl']) ? sanitize_text_field($_POST['serp_default_hl']) : '';
        $settings['serp_default_gl'] = isset($_POST['serp_default_gl']) ? sanitize_text_field($_POST['serp_default_gl']) : '';
        $settings['serp_default_device'] = isset($_POST['serp_default_device']) ? sanitize_text_field($_POST['serp_default_device']) : 'desktop';

        $settings['gsc_client_id'] = isset($_POST['gsc_client_id']) ? sanitize_text_field($_POST['gsc_client_id']) : '';
        $settings['gsc_client_secret'] = isset($_POST['gsc_client_secret']) ? sanitize_text_field($_POST['gsc_client_secret']) : '';
        $settings['gsc_redirect_uri'] = isset($_POST['gsc_redirect_uri']) ? esc_url_raw($_POST['gsc_redirect_uri']) : '';

        $settings['github_repo'] = isset($_POST['github_repo']) ? sanitize_text_field($_POST['github_repo']) : '';
        $github_token_input = isset($_POST['github_token']) ? sanitize_text_field($_POST['github_token']) : '';
        if ($github_token_input !== '') {
            $settings['github_token'] = $github_token_input;
        } elseif (!isset($settings['github_token'])) {
            $settings['github_token'] = '';
        }

        $settings['llm_provider'] = isset($_POST['llm_provider']) && $_POST['llm_provider'] === 'gemini' ? 'gemini' : 'openai';
        $settings['openai_api_key'] = isset($_POST['openai_api_key']) ? sanitize_text_field($_POST['openai_api_key']) : '';
        $settings['openai_model'] = isset($_POST['openai_model']) ? sanitize_text_field($_POST['openai_model']) : '';
        $settings['openai_endpoint'] = isset($_POST['openai_endpoint']) ? esc_url_raw($_POST['openai_endpoint']) : '';
        $settings['gemini_api_key'] = isset($_POST['gemini_api_key']) ? sanitize_text_field($_POST['gemini_api_key']) : '';
        $settings['gemini_model'] = isset($_POST['gemini_model']) ? sanitize_text_field($_POST['gemini_model']) : '';
        $settings['gemini_endpoint'] = isset($_POST['gemini_endpoint']) ? esc_url_raw($_POST['gemini_endpoint']) : '';
        $settings['llm_temperature'] = isset($_POST['llm_temperature']) ? max(0, min(2, (float) $_POST['llm_temperature'])) : 0.2;
        $settings['llm_max_output_tokens'] = isset($_POST['llm_max_output_tokens']) ? max(1, (int) $_POST['llm_max_output_tokens']) : 256;
        $settings['llm_timeout'] = isset($_POST['llm_timeout']) ? max(5, min(120, (int) $_POST['llm_timeout'])) : 30;
        $settings['llm_root_power'] = isset($_POST['llm_root_power']) ? '1' : '0';

        update_option('aiseo_settings', $settings, true);
        wp_redirect(admin_url('admin.php?page=aiseo-settings&saved=1'));
        exit;
    }

    public function handle_approve_fix() {
        $this->guard('aiseo_approve_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die('Missing fix_id');
        }
        $this->db->update_fix($fix_id, array('status' => 'approved', 'last_error' => null));
        wp_redirect(admin_url('admin.php?page=aiseo-fixes&approved=1'));
        exit;
    }

    public function handle_apply_fix() {
        $this->guard('aiseo_apply_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die('Missing fix_id');
        }
        $fix = $this->db->get_fix($fix_id);
        if (!$fix) {
            wp_die('Fix not found');
        }
        if (!in_array($fix['status'], array('approved', 'pending'), true)) {
            wp_die('Fix is not in an applicable state');
        }

        $result = $this->fix_engine->apply_fix_record($fix);
        if (empty($result['ok'])) {
            $this->db->update_fix($fix_id, array(
                'status' => 'failed',
                'last_error' => isset($result['error']) ? $result['error'] : 'Unknown error'
            ));
            wp_die('Apply failed: ' . esc_html(isset($result['error']) ? $result['error'] : 'Unknown error'));
        }

        $this->db->update_fix($fix_id, array(
            'status' => 'applied',
            'applied_at' => current_time('mysql'),
            'applied_by' => (string) get_current_user_id(),
            'rollback_json' => AISEO_Utils::json_encode(isset($result['rollback']) ? $result['rollback'] : array()),
            'last_error' => null
        ));

        wp_redirect(admin_url('admin.php?page=aiseo-fixes&applied=1'));
        exit;
    }

    public function handle_rollback_fix() {
        $this->guard('aiseo_rollback_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die('Missing fix_id');
        }
        $fix = $this->db->get_fix($fix_id);
        if (!$fix) {
            wp_die('Fix not found');
        }
        if ($fix['status'] !== 'applied') {
            wp_die('Fix is not applied');
        }

        $result = $this->fix_engine->rollback_fix_record($fix);
        if (empty($result['ok'])) {
            $this->db->update_fix($fix_id, array(
                'last_error' => isset($result['error']) ? $result['error'] : 'Rollback error'
            ));
            wp_die('Rollback failed: ' . esc_html(isset($result['error']) ? $result['error'] : 'Rollback error'));
        }

        $this->db->update_fix($fix_id, array(
            'status' => 'rolled_back',
            'rollback_at' => current_time('mysql'),
            'last_error' => null
        ));

        wp_redirect(admin_url('admin.php?page=aiseo-fixes&rolled_back=1'));
        exit;
    }

    public function handle_serp_quota_sync() {
        $this->guard('aiseo_serp_quota_sync');
        if ($this->serp_tracker) {
            $this->serp_tracker->run_quota_sync();
        }
        wp_redirect(admin_url('admin.php?page=aiseo-dashboard&quota=1'));
        exit;
    }

    public function handle_serp_run_daily() {
        $this->guard('aiseo_serp_run_daily');
        if ($this->serp_tracker) {
            $this->serp_tracker->run_daily();
        }
        wp_redirect(admin_url('admin.php?page=aiseo-reports&run=daily'));
        exit;
    }

    public function handle_serp_run_weekly() {
        $this->guard('aiseo_serp_run_weekly');
        if ($this->serp_tracker) {
            $this->serp_tracker->run_weekly();
        }
        wp_redirect(admin_url('admin.php?page=aiseo-reports&run=weekly'));
        exit;
    }

    public function handle_keyword_save() {
        $this->guard('aiseo_keyword_save');
        $keyword_id = isset($_POST['keyword_id']) ? (int) $_POST['keyword_id'] : 0;
        $keyword = isset($_POST['keyword']) ? sanitize_text_field($_POST['keyword']) : '';
        $tag = isset($_POST['tag']) ? sanitize_text_field($_POST['tag']) : '';
        $location = isset($_POST['location']) ? sanitize_text_field($_POST['location']) : '';
        $hl = isset($_POST['hl']) ? sanitize_text_field($_POST['hl']) : '';
        $gl = isset($_POST['gl']) ? sanitize_text_field($_POST['gl']) : '';
        $device = isset($_POST['device']) ? sanitize_text_field($_POST['device']) : 'desktop';
        $priority = isset($_POST['priority']) ? (int) $_POST['priority'] : 3;
        $track_freq = isset($_POST['track_freq']) && $_POST['track_freq'] === 'daily' ? 'daily' : 'weekly';
        $enabled = isset($_POST['enabled']) ? 1 : 0;

        if (!$keyword) {
            wp_die('Keyword is required');
        }

        $data = array(
            'keyword' => $keyword,
            'tag' => $tag,
            'location' => $location,
            'hl' => $hl,
            'gl' => $gl,
            'device' => $device,
            'priority' => max(1, min(5, $priority)),
            'track_freq' => $track_freq,
            'enabled' => $enabled,
            'engine' => 'google'
        );

        if ($keyword_id) {
            $this->db->update_keyword($keyword_id, $data);
        } else {
            $this->db->insert_keyword($data);
        }

        wp_redirect(admin_url('admin.php?page=aiseo-keywords&saved=1'));
        exit;
    }

    public function handle_keyword_delete() {
        $this->guard('aiseo_keyword_delete');
        $keyword_id = isset($_POST['keyword_id']) ? (int) $_POST['keyword_id'] : 0;
        if ($keyword_id) {
            $this->db->delete_keyword($keyword_id);
        }
        wp_redirect(admin_url('admin.php?page=aiseo-keywords&deleted=1'));
        exit;
    }

    public function handle_llm_test() {
        $this->guard('aiseo_llm_test');
        $prompt = isset($_POST['prompt']) ? sanitize_textarea_field(wp_unslash($_POST['prompt'])) : '';
        if ($prompt === '') {
            $prompt = 'Say hello from AI SEO AutoFix in one sentence.';
        }

        $client = $this->llm ? $this->llm : new AISEO_LLM_Client();
        $result = $client->generate($prompt);

        $payload = array(
            'ok' => !empty($result['ok']),
            'provider' => isset($result['provider']) ? $result['provider'] : '',
            'model' => isset($result['model']) ? $result['model'] : '',
            'text' => isset($result['text']) ? $result['text'] : '',
            'error' => isset($result['error']) ? $result['error'] : '',
            'ts' => current_time('mysql')
        );

        set_transient('aiseo_llm_test_result', $payload, 90);
        wp_redirect(admin_url('admin.php?page=aiseo-settings&llm_test=1'));
        exit;
    }

    public function handle_gsc_oauth() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        $saved_state = get_transient('aiseo_gsc_oauth_state');
        delete_transient('aiseo_gsc_oauth_state');

        if (!$state || !$saved_state || !hash_equals($saved_state, $state)) {
            $this->set_gsc_notice(false, 'Invalid OAuth state. Please try connecting again.');
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        if (isset($_GET['error'])) {
            $error = sanitize_text_field(wp_unslash($_GET['error']));
            $this->set_gsc_notice(false, 'OAuth error: ' . $error);
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        if ($code === '') {
            $this->set_gsc_notice(false, 'Missing OAuth code.');
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        $gsc = new AISEO_GSC_Client(new AISEO_Auth());
        $result = $gsc->exchange_code($code);
        if (empty($result['ok'])) {
            $this->set_gsc_notice(false, 'GSC connect failed: ' . (isset($result['error']) ? $result['error'] : 'Unknown error'));
        } else {
            $this->set_gsc_notice(true, 'Google Search Console connected.');
        }

        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    public function handle_gsc_disconnect() {
        $this->guard('aiseo_gsc_disconnect');
        $gsc = new AISEO_GSC_Client(new AISEO_Auth());
        $gsc->revoke_tokens();
        $this->set_gsc_notice(true, 'Google Search Console disconnected.');
        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    public function handle_gsc_fetch_properties() {
        $this->guard('aiseo_gsc_fetch_properties');
        $gsc = new AISEO_GSC_Client(new AISEO_Auth());
        $result = $gsc->list_properties();
        if (empty($result['ok'])) {
            $message = isset($result['error']) ? $result['error'] : 'Failed to fetch properties';
            $this->set_gsc_notice(false, 'GSC fetch failed: ' . $message);
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        $properties = array();
        if (!empty($result['sites']) && is_array($result['sites'])) {
            foreach ($result['sites'] as $site) {
                $url = '';
                if (is_object($site) && method_exists($site, 'getSiteUrl')) {
                    $url = $site->getSiteUrl();
                } elseif (is_array($site) && isset($site['siteUrl'])) {
                    $url = $site['siteUrl'];
                }
                if (!$url) {
                    continue;
                }
                $type = strpos($url, 'sc-domain:') === 0 ? 'domain' : 'url-prefix';
                $properties[] = array(
                    'property_url' => $url,
                    'type' => $type
                );
            }
        }

        $count = $this->db ? $this->db->replace_gsc_properties(get_current_user_id(), $properties) : 0;
        $this->set_gsc_notice(true, 'Fetched ' . (int) $count . ' properties.');
        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    public function handle_llm_analyze_issue() {
        $this->guard('aiseo_llm_analyze_issue');
        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if (!$issue_id) {
            wp_die('Missing issue_id');
        }

        $issue = $this->db->get_issue($issue_id);
        if (!$issue) {
            wp_die('Issue not found');
        }

        $result = $this->issue_engine->llm_analyze_issue($issue);
        if (empty($result['ok'])) {
            $message = isset($result['error']) ? $result['error'] : 'LLM analysis failed';
            $this->set_llm_issue_notice(false, 'LLM analysis failed: ' . $message);
            wp_redirect(admin_url('admin.php?page=aiseo-issues'));
            exit;
        }

        $evidence = AISEO_Utils::json_decode(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
        if (!is_array($evidence)) {
            $evidence = array();
        }

        $evidence['llm_analysis'] = $result['analysis'];
        $evidence['llm_meta'] = array(
            'provider' => isset($result['provider']) ? $result['provider'] : '',
            'model' => isset($result['model']) ? $result['model'] : '',
            'raw_text' => isset($result['raw_text']) ? $result['raw_text'] : '',
            'ts' => current_time('mysql')
        );

        $update = array(
            'evidence' => $evidence
        );

        if (!empty($result['analysis']['severity'])) {
            $update['severity'] = (int) $result['analysis']['severity'];
        }
        if (!empty($result['analysis']['recommended']['primary_fix_type'])) {
            $update['recommended_fix_type'] = (string) $result['analysis']['recommended']['primary_fix_type'];
        }

        $this->db->update_issue($issue_id, $update);
        $this->set_llm_issue_notice(true, 'LLM analysis saved for issue #' . $issue_id . '.');

        wp_redirect(admin_url('admin.php?page=aiseo-issues'));
        exit;
    }

    public function handle_llm_root_apply_fix() {
        $this->guard('aiseo_llm_root_apply_fix');
        if (!$this->llm_root_power_enabled()) {
            wp_die('Root Power Apply is not enabled in settings.');
        }

        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if (!$issue_id) {
            wp_die('Missing issue_id');
        }

        $issue = $this->db->get_issue($issue_id);
        if (!$issue) {
            wp_die('Issue not found');
        }

        $evidence = AISEO_Utils::json_decode(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
        $analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
        if (!$analysis) {
            $this->set_llm_issue_notice(false, 'LLM analysis is missing for issue #' . $issue_id . '.');
            wp_redirect(admin_url('admin.php?page=aiseo-issues'));
            exit;
        }

        $fix_data = $this->issue_engine->extract_fix_from_analysis($analysis, isset($issue['url']) ? $issue['url'] : '');
        if (!$fix_data) {
            $this->set_llm_issue_notice(false, 'LLM fix is not ready or invalid for issue #' . $issue_id . '.');
            wp_redirect(admin_url('admin.php?page=aiseo-issues'));
            exit;
        }

        $fix_type = $fix_data['fix_type'];
        $action = $fix_data['action'];

        $result = $this->fix_engine->apply_fix_record(array(
            'fix_type' => $fix_type,
            'action_json' => AISEO_Utils::json_encode($action)
        ));

        if (empty($result['ok'])) {
            $error = isset($result['error']) ? $result['error'] : 'Apply failed';
            $fix_id = $this->db->insert_fix($issue_id, $fix_type, $action, 'failed');
            if ($fix_id) {
                $this->db->update_fix($fix_id, array('last_error' => $error));
            }
            $this->set_llm_issue_notice(false, 'Root apply failed for issue #' . $issue_id . ': ' . $error);
            wp_redirect(admin_url('admin.php?page=aiseo-issues'));
            exit;
        }

        $fix_id = $this->db->insert_fix($issue_id, $fix_type, $action, 'applied');
        if ($fix_id) {
            $this->db->update_fix($fix_id, array(
                'status' => 'applied',
                'applied_at' => current_time('mysql'),
                'applied_by' => (string) get_current_user_id(),
                'rollback_json' => AISEO_Utils::json_encode(isset($result['rollback']) ? $result['rollback'] : array()),
                'last_error' => null
            ));
        }

        $this->set_llm_issue_notice(true, 'Root apply completed for issue #' . $issue_id . '.');
        wp_redirect(admin_url('admin.php?page=aiseo-issues'));
        exit;
    }

    private function render_fix_actions($fix) {
        $html = '';
        $status = isset($fix->status) ? $fix->status : '';
        $id = isset($fix->id) ? (int) $fix->id : 0;
        if (!$id) {
            return '';
        }

        if ($status === 'pending') {
            $html .= $this->action_form('aiseo_approve_fix', 'Approve', $id);
            $html .= $this->action_form('aiseo_apply_fix', 'Apply', $id);
        } elseif ($status === 'approved') {
            $html .= $this->action_form('aiseo_apply_fix', 'Apply', $id);
        } elseif ($status === 'applied') {
            $html .= $this->action_form('aiseo_rollback_fix', 'Rollback', $id);
        }

        return $html;
    }

    private function action_form($action, $label, $fix_id) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:6px;">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="hidden" name="fix_id" value="' . esc_attr($fix_id) . '" />';
        $html .= '<input type="submit" class="button" value="' . esc_attr($label) . '" />';
        $html .= '</form>';
        return $html;
    }

    private function keyword_delete_form($keyword_id) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;">';
        $html .= wp_nonce_field('aiseo_keyword_delete', '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="aiseo_keyword_delete" />';
        $html .= '<input type="hidden" name="keyword_id" value="' . esc_attr($keyword_id) . '" />';
        $html .= '<input type="submit" class="button button-link-delete" value="Delete" onclick="return confirm(\'Delete this keyword?\');" />';
        $html .= '</form>';
        return $html;
    }

    private function simple_action_button($action, $label) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:6px;">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="submit" class="button" value="' . esc_attr($label) . '" />';
        $html .= '</form>';
        return $html;
    }

    private function issue_action_form($action, $label, $issue_id) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:6px;">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="hidden" name="issue_id" value="' . esc_attr($issue_id) . '" />';
        $html .= '<input type="submit" class="button" value="' . esc_attr($label) . '" />';
        $html .= '</form>';
        return $html;
    }

    private function format_llm_summary($analysis) {
        if (!is_array($analysis)) {
            return '—';
        }
        $fix = isset($analysis['recommended']['primary_fix_type']) ? (string) $analysis['recommended']['primary_fix_type'] : '';
        $confidence = isset($analysis['confidence']) ? (float) $analysis['confidence'] : null;
        if ($fix === '') {
            $fix = 'Ready';
        }
        $summary = $fix;
        if ($confidence !== null) {
            $summary .= ' (conf ' . number_format($confidence, 2) . ')';
        }
        return $summary;
    }

    private function llm_root_power_enabled() {
        return $this->get_settings_value('llm_root_power', '0') === '1';
    }

    private function llm_fix_ready($analysis) {
        if (!is_array($analysis)) {
            return false;
        }
        $fix_type = isset($analysis['recommended']['primary_fix_type']) ? strtoupper((string) $analysis['recommended']['primary_fix_type']) : '';
        if ($fix_type === '' || $fix_type === 'NO_ACTION') {
            return false;
        }
        return true;
    }

    private function set_llm_issue_notice($ok, $message) {
        $payload = array(
            'ok' => (bool) $ok,
            'message' => (string) $message
        );
        set_transient('aiseo_llm_issue_notice', $payload, 90);
    }

    private function set_gsc_notice($ok, $message) {
        $payload = array(
            'ok' => (bool) $ok,
            'message' => (string) $message
        );
        set_transient('aiseo_gsc_notice', $payload, 90);
    }

    private function guard($nonce_action) {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer($nonce_action);
    }

    private function get_settings() {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        return $settings;
    }

    private function get_settings_value($key, $default = '') {
        $settings = $this->get_settings();
        return isset($settings[$key]) ? $settings[$key] : $default;
    }
}
