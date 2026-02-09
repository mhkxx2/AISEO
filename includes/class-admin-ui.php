<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Admin_UI {
    private $issue_engine;
    private $fix_engine;
    private $db;
    private $llm;

    public function __construct($issue_engine, $fix_engine, $db, $llm_client = null) {
        $this->issue_engine = $issue_engine;
        $this->fix_engine = $fix_engine;
        $this->db = $db;
        $this->llm = $llm_client;

        add_action('admin_menu', array($this, 'register_menu'));
        add_action('admin_post_aiseo_run_daily', array($this, 'handle_run_daily'));
        add_action('admin_post_aiseo_save_settings', array($this, 'handle_save_settings'));
        add_action('admin_post_aiseo_approve_fix', array($this, 'handle_approve_fix'));
        add_action('admin_post_aiseo_bulk_approve_fixes', array($this, 'handle_bulk_approve_fixes'));
        add_action('admin_post_aiseo_apply_fix', array($this, 'handle_apply_fix'));
        add_action('admin_post_aiseo_rollback_fix', array($this, 'handle_rollback_fix'));
        add_action('admin_post_aiseo_reject_fix', array($this, 'handle_reject_fix'));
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
        add_submenu_page('aiseo-dashboard', 'Settings', 'Settings', 'manage_options', 'aiseo-settings', array($this, 'render_settings'));
    }

    public function render_dashboard() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = $this->get_settings();
        $counts = $this->db->get_issue_counts();
        $total_issues = array_sum(array_map('intval', (array) $counts));
        $applied_count = $this->db->count_fixes_by_status('applied');
        $pending_count = $this->db->count_fixes_by_status('pending');
        $issues = $this->db->get_recent_issues(60);
        $fixes = $this->db->get_recent_fixes(40);

        $auto_apply = isset($settings['ai_auto_apply']) ? $settings['ai_auto_apply'] : (isset($settings['llm_root_power']) ? $settings['llm_root_power'] : '0');
        $auto_apply_label = $auto_apply === '1' ? 'On' : 'Off';

        $gsc_auth = new AISEO_Auth();
        $gsc_tokens = $gsc_auth->get_tokens();
        $gsc_connected = !empty($gsc_tokens['access_token']);
        $gsc_client_id = isset($settings['gsc_client_id']) ? $settings['gsc_client_id'] : '';
        $gsc_client_secret = isset($settings['gsc_client_secret']) ? $settings['gsc_client_secret'] : '';
        $gsc_connect_url = '';
        if (!$gsc_connected && $gsc_client_id !== '' && $gsc_client_secret !== '') {
            $state = wp_generate_password(12, false);
            set_transient('aiseo_gsc_oauth_state', $state, 10 * MINUTE_IN_SECONDS);
            $gsc_client = new AISEO_GSC_Client($gsc_auth);
            $auth_url = $gsc_client->get_auth_url($state);
            if (!empty($auth_url['ok']) && !empty($auth_url['url'])) {
                $gsc_connect_url = (string) $auth_url['url'];
            }
        }

        $decay_count = 0;
        $striking_issues = array();
        foreach ($issues as $issue) {
            if (!empty($issue->issue_type) && strtoupper((string) $issue->issue_type) === 'CONTENT_DECAY') {
                $decay_count += 1;
            }
            if (!empty($issue->issue_type) && in_array(strtoupper((string) $issue->issue_type), array('STRIKING_DISTANCE_OPTIMIZATION', 'STRIKING_DISTANCE'), true)) {
                $striking_issues[] = $issue;
            }
        }

        $pending_fixes = array();
        foreach ($fixes as $fix) {
            if (isset($fix->status) && $fix->status === 'pending') {
                $pending_fixes[] = $fix;
            }
        }

        $avg_ctr_change = '-';
        $psi_score = '-';

        if ($this->issue_engine && method_exists($this->issue_engine, 'get_ctr_change_summary')) {
            $ctr_summary = $this->issue_engine->get_ctr_change_summary(28);
            if (!empty($ctr_summary['ok'])) {
                $delta_pp = isset($ctr_summary['delta_pp']) ? (float) $ctr_summary['delta_pp'] : 0.0;
                $avg_ctr_change = ($delta_pp >= 0 ? '+' : '') . number_format($delta_pp, 2) . ' pp';
            }
        }

        if ($this->issue_engine && method_exists($this->issue_engine, 'get_pagespeed_score_snapshot')) {
            $psi_snapshot = $this->issue_engine->get_pagespeed_score_snapshot(home_url('/'));
            if (!empty($psi_snapshot['ok']) && isset($psi_snapshot['score'])) {
                $psi_score = (string) $psi_snapshot['score'];
            }
        }

        echo '<div class="wrap aiseo-dashboard">';
        echo $this->render_dashboard_styles();

        echo '<div class="aiseo-header">';
        echo '<div class="aiseo-title-block">';
        echo '<h1>AI SEO AutoFix</h1>';
        echo '<p>Premium AI SEO Specialist for WordPress</p>';
        echo '</div>';
        echo '<div class="aiseo-header-actions">';
        if ($gsc_connected) {
            echo '<span class="aiseo-pill aiseo-pill--success"><span class="dashicons dashicons-yes"></span> GSC Connected</span>';
        } else {
            echo '<span class="aiseo-pill aiseo-pill--warning"><span class="dashicons dashicons-warning"></span> GSC Disconnected</span>';
        }
        echo '<span class="aiseo-pill"><span class="dashicons dashicons-admin-generic"></span> Auto-apply: ' . esc_html($auto_apply_label) . '</span>';
        echo '</div>';
        echo '</div>';

        echo '<nav class="aiseo-tabs">';
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">Overview</a>';
        echo '<a href="#aiseo-fix-log">Fix Log</a>';
        echo '<a href="#aiseo-growth">Growth</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">Settings</a>';
        echo '</nav>';

        if ($decay_count > 0) {
            echo '<div class="aiseo-banner aiseo-banner--warning">';
            echo '<span class="dashicons dashicons-warning"></span>';
            echo '<strong>Content Decay Alert:</strong> ' . esc_html($decay_count) . ' pages are losing traffic. Review and refresh now.';
            echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">View issues</a>';
            echo '</div>';
        }

        echo '<section id="aiseo-overview" class="aiseo-section">';
        echo '<div class="aiseo-stat-grid">';
        echo '<div class="aiseo-card aiseo-stat-card">';
        echo '<div class="aiseo-stat-label">Total Issues Detected</div>';
        echo '<div class="aiseo-stat-value">' . esc_html((string) $total_issues) . '</div>';
        echo '<div class="aiseo-sparkline"></div>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-stat-card">';
        echo '<div class="aiseo-stat-label">Fixes Applied (AI)</div>';
        echo '<div class="aiseo-stat-value">' . esc_html((string) $applied_count) . '</div>';
        echo '<div class="aiseo-sparkline"></div>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-stat-card">';
        echo '<div class="aiseo-stat-label">Avg. CTR Change</div>';
        echo '<div class="aiseo-stat-value">' . esc_html($avg_ctr_change) . '</div>';
        echo '<div class="aiseo-sparkline"></div>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-stat-card">';
        echo '<div class="aiseo-stat-label">PSI Performance Score</div>';
        echo '<div class="aiseo-stat-value">' . esc_html($psi_score) . '</div>';
        echo '<div class="aiseo-sparkline"></div>';
        echo '</div>';
        echo '</div>';

        if (!$gsc_connected) {
            echo '<div class="aiseo-card aiseo-cta">';
            echo '<div>';
            echo '<h3>Connect your Search Console</h3>';
            echo '<p>Unlock automated fixes, striking distance insights, and CTR optimization.</p>';
            echo '</div>';
            if ($gsc_connect_url !== '') {
                echo '<a class="aiseo-btn aiseo-btn--primary aiseo-btn--pulse" href="' . esc_url($gsc_connect_url) . '">Connect GSC</a>';
            } else {
                echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">Add GSC Credentials</a>';
            }
            echo '</div>';
        }

        echo '<div class="aiseo-card aiseo-progress">';
        echo '<div class="aiseo-progress-header">';
        echo '<span>Bulk Fix Progress</span>';
        echo '<span>' . esc_html((string) max(0, $applied_count)) . ' applied / ' . esc_html((string) max(0, $pending_count)) . ' pending</span>';
        echo '</div>';
        $progress_total = max(1, $applied_count + $pending_count);
        $progress_pct = min(100, (int) round(($applied_count / $progress_total) * 100));
        echo '<div class="aiseo-progress-bar"><span style="width:' . esc_attr((string) $progress_pct) . '%"></span></div>';
        echo '</div>';
        echo '</section>';

        echo '<section id="aiseo-fix-log" class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>Actionable Fix List</h2>';
        echo '<div class="aiseo-section-actions">';
        echo '<span class="aiseo-pill">Pending: ' . esc_html((string) $pending_count) . '</span>';
        echo '</div>';
        echo '</div>';

        echo '<div class="aiseo-card aiseo-table-card">';
        if (!empty($pending_fixes)) {
            echo '<table class="aiseo-table">';
            echo '<thead><tr>';
            echo '<th>Error Type</th><th>Affected URL</th><th>AI Recommendation</th><th>Actions</th>';
            echo '</tr></thead><tbody>';
            $row_count = 0;
            foreach ($pending_fixes as $fix) {
                if ($row_count >= 8) {
                    break;
                }
                $issue = $this->db->get_issue((int) $fix->issue_id);
                $issue_type = isset($issue['issue_type']) ? (string) $issue['issue_type'] : 'UNKNOWN';
                $issue_url = isset($issue['url']) ? (string) $issue['url'] : (isset($fix->url) ? (string) $fix->url : '');
                $action_snippet = $this->format_fix_recommendation($fix, $issue);

                echo '<tr>';
                echo '<td>' . $this->render_issue_badge($issue_type) . '</td>';
                echo '<td><span class="aiseo-url">' . esc_html($issue_url !== '' ? $issue_url : '-') . '</span></td>';
                echo '<td>' . $action_snippet . '</td>';
                echo '<td class="aiseo-actions">';
                echo $this->action_form_button('aiseo_approve_fix', 'Approve', (int) $fix->id, 'aiseo-btn aiseo-btn--success');
                echo $this->action_form_button('aiseo_reject_fix', 'Reject', (int) $fix->id, 'aiseo-btn aiseo-btn--ghost');
                echo '</td>';
                echo '</tr>';
                $row_count += 1;
            }
            echo '</tbody></table>';
        } else {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>All Good! Your site is healthy.</h3>';
            echo '<p>No pending fixes right now. Keep an eye on GSC updates or run a fresh scan.</p>';
            echo '</div>';
        }
        echo '</div>';
        echo '</section>';

        echo '<section id="aiseo-growth" class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>Growth: Striking Distance Keywords</h2>';
        echo '<span class="aiseo-pill aiseo-pill--warning">Page 2 Opportunities</span>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-table-card">';
        if (!empty($striking_issues)) {
            echo '<table class="aiseo-table">';
            echo '<thead><tr>';
            echo '<th>Keyword</th><th>Avg. Position</th><th>Impressions</th><th>URL</th><th></th>';
            echo '</tr></thead><tbody>';
            $count = 0;
            foreach ($striking_issues as $issue) {
                if ($count >= 8) {
                    break;
                }
                $evidence = !empty($issue->evidence_json) ? AISEO_Utils::json_decode($issue->evidence_json) : array();
                $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '-';
                $position = isset($evidence['avg_position']) ? number_format((float) $evidence['avg_position'], 1) : '-';
                $impressions = isset($evidence['impressions_28d']) ? number_format((float) $evidence['impressions_28d']) : '-';
                $url = isset($issue->url) ? (string) $issue->url : '-';
                echo '<tr>';
                echo '<td>' . esc_html($keyword) . '</td>';
                echo '<td>' . esc_html($position) . '</td>';
                echo '<td>' . esc_html($impressions) . '</td>';
                echo '<td><span class="aiseo-url">' . esc_html($url) . '</span></td>';
                echo '<td>' . $this->issue_action_form('aiseo_llm_analyze_issue', 'Boost Now', (int) $issue->id) . '</td>';
                echo '</tr>';
                $count += 1;
            }
            echo '</tbody></table>';
        } elseif ($gsc_connected) {
            echo '<div class="aiseo-skeleton">';
            echo '<div class="aiseo-skeleton-line"></div>';
            echo '<div class="aiseo-skeleton-line"></div>';
            echo '<div class="aiseo-skeleton-line"></div>';
            echo '</div>';
        } else {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>Connect GSC to unlock Growth insights.</h3>';
            echo '<p>Striking distance keywords appear once Search Console is connected.</p>';
            echo '</div>';
        }
        echo '</div>';
        echo '</section>';

        echo '<section id="aiseo-settings" class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>Settings Snapshot</h2>';
        echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">Manage settings</a>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-settings-card">';
        echo '<div class="aiseo-setting-row">';
        echo '<span>AI Auto-Apply</span>';
        echo '<span class="aiseo-toggle ' . ($auto_apply === '1' ? 'is-on' : '') . '"></span>';
        echo '</div>';
        echo '<div class="aiseo-setting-row">';
        echo '<span>Yoast Integration</span>';
        echo '<span class="aiseo-toggle ' . (isset($settings['yoast_integration']) && $settings['yoast_integration'] === '1' ? 'is-on' : '') . '"></span>';
        echo '</div>';
        echo '<div class="aiseo-setting-row">';
        echo '<span>GSC Connection</span>';
        echo '<span class="aiseo-status ' . ($gsc_connected ? 'is-ok' : 'is-bad') . '">' . ($gsc_connected ? 'Connected' : 'Disconnected') . '</span>';
        echo '</div>';
        echo '</div>';
        echo '</section>';

        if ($pending_count > 0) {
            echo '<div class="aiseo-fab">';
            echo $this->simple_action_button('aiseo_bulk_approve_fixes', 'Bulk Approve');
            echo '</div>';
        }

        echo '</div>';
    }

    public function render_issues() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $issues = $this->db->get_recent_issues(80);
        $filter = isset($_GET['filter']) ? sanitize_key((string) $_GET['filter']) : 'all';
        $quick_wins = 0;
        $decay = 0;
        foreach ($issues as $issue) {
            $type = strtoupper((string) $issue->issue_type);
            if (in_array($type, array('STRIKING_DISTANCE_OPTIMIZATION', 'STRIKING_DISTANCE'), true)) {
                $quick_wins += 1;
            }
            if ($type === 'CONTENT_DECAY') {
                $decay += 1;
            }
        }

        if ($filter === 'quick-wins') {
            $issues = array_values(array_filter($issues, function ($issue) {
                $type = strtoupper((string) $issue->issue_type);
                return in_array($type, array('STRIKING_DISTANCE_OPTIMIZATION', 'STRIKING_DISTANCE'), true);
            }));
        } elseif ($filter === 'decay') {
            $issues = array_values(array_filter($issues, function ($issue) {
                return strtoupper((string) $issue->issue_type) === 'CONTENT_DECAY';
            }));
        }

        echo '<div class="wrap aiseo-dashboard">';
        echo $this->render_dashboard_styles();
        echo '<div class="aiseo-header">';
        echo '<div class="aiseo-title-block">';
        echo '<h1>Issues</h1>';
        echo '<p>All GSC and AI-detected site health issues.</p>';
        echo '</div>';
        echo '</div>';
        echo '<nav class="aiseo-tabs">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">Overview</a>';
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">Issues</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-fixes')) . '">Fix Log</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">Settings</a>';
        echo '</nav>';

        echo '<div class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>Filters</h2>';
        echo '</div>';
        echo '<div class="aiseo-filter-row">';
        echo '<a class="aiseo-pill ' . ($filter === 'all' ? 'aiseo-pill--success' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">All Issues</a>';
        echo '<a class="aiseo-pill ' . ($filter === 'quick-wins' ? 'aiseo-pill--warning' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-issues&filter=quick-wins')) . '">Quick Wins (' . esc_html((string) $quick_wins) . ')</a>';
        echo '<a class="aiseo-pill ' . ($filter === 'decay' ? 'aiseo-pill--warning' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-issues&filter=decay')) . '">Content Decay (' . esc_html((string) $decay) . ')</a>';
        echo '</div>';
        echo '</div>';

        $notice = get_transient('aiseo_llm_issue_notice');
        if ($notice && is_array($notice)) {
            delete_transient('aiseo_llm_issue_notice');
            $notice_class = !empty($notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($notice['message']) . '</p></div>';
        }
        echo '<div class="aiseo-card aiseo-table-card">';
        echo '<table class="aiseo-table"><thead><tr>';
        echo '<th>Error Type</th><th>URL</th><th>AI Recommendation</th><th>Impact</th><th>Status</th><th>Actions</th>';
        echo '</tr></thead><tbody>';
        if (!empty($issues)) {
            foreach ($issues as $issue) {
                $evidence = array();
                if (!empty($issue->evidence_json)) {
                    $evidence = AISEO_Utils::json_decode($issue->evidence_json);
                }
                $impact = isset($evidence['impact_score']) ? (int) $evidence['impact_score'] : 0;
                $llm_analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;

                $actions = $this->issue_action_form('aiseo_llm_analyze_issue', 'LLM Analyze', (int) $issue->id);
                if ($this->llm_root_power_enabled() && $this->llm_fix_ready($llm_analysis)) {
                    $actions .= $this->issue_action_form('aiseo_llm_root_apply_fix', 'Apply Now', (int) $issue->id);
                }

                echo '<tr>';
                echo '<td>' . $this->render_issue_badge((string) $issue->issue_type) . '</td>';
                echo '<td><span class="aiseo-url">' . esc_html((string) $issue->url) . '</span></td>';
                echo '<td>' . $this->format_issue_recommendation($issue) . '</td>';
                echo '<td>' . esc_html($impact > 0 ? (string) $impact : '-') . '</td>';
                echo '<td>' . $this->render_status_badge((string) $issue->status) . '</td>';
                echo '<td class="aiseo-actions">' . $actions . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="6">';
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>All Good! Your site is healthy.</h3>';
            echo '<p>No issues detected for this filter.</p>';
            echo '</div>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    public function render_fixes() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $fixes = $this->db->get_recent_fixes(50);
        echo '<div class="wrap aiseo-dashboard">';
        echo $this->render_dashboard_styles();
        echo '<div class="aiseo-header">';
        echo '<div class="aiseo-title-block">';
        echo '<h1>Fix Log</h1>';
        echo '<p>Track applied, pending, and failed fixes.</p>';
        echo '</div>';
        echo '</div>';
        echo '<nav class="aiseo-tabs">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">Overview</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">Issues</a>';
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-fixes')) . '">Fix Log</a>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">Settings</a>';
        echo '</nav>';

        $pending_count = $this->db->count_fixes_by_status('pending');
        if ($pending_count > 0) {
            echo '<div class="aiseo-banner aiseo-banner--warning">';
            echo '<span class="dashicons dashicons-warning"></span>';
            echo '<strong>Pending fixes:</strong> ' . esc_html($pending_count) . ' awaiting review.';
            echo $this->simple_action_button('aiseo_bulk_approve_fixes', 'Bulk Approve');
            echo '</div>';
        }
        echo '<div class="aiseo-card aiseo-table-card">';
        echo '<table class="aiseo-table"><thead><tr>';
        echo '<th>Fix Type</th><th>URL</th><th>Recommendation</th><th>Status</th><th>Created</th><th>Actions</th>';
        echo '</tr></thead><tbody>';
        if (!empty($fixes)) {
            foreach ($fixes as $fix) {
                $issue = $this->db->get_issue((int) $fix->issue_id);
                $recommendation = $this->format_fix_recommendation($fix, $issue);
                echo '<tr>';
                echo '<td>' . $this->render_status_badge((string) $fix->fix_type) . '</td>';
                echo '<td><span class="aiseo-url">' . esc_html((string) $fix->url) . '</span></td>';
                echo '<td>' . $recommendation . '</td>';
                echo '<td>' . $this->render_status_badge((string) $fix->status) . '</td>';
                echo '<td>' . esc_html((string) $fix->created_at) . '</td>';
                echo '<td class="aiseo-actions">' . $this->render_fix_actions($fix) . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="6">';
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>No fixes yet.</h3>';
            echo '<p>Once fixes are approved or applied, they will appear here.</p>';
            echo '</div>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div></div>';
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
        $gsc_scope_warning = '';
        if ($gsc_connected) {
            $gsc_client_scope = new AISEO_GSC_Client($gsc_auth);
            $scope_state = $gsc_client_scope->has_write_scope_from_tokens($gsc_tokens);
            $scope_missing_flag = get_option('aiseo_gsc_write_scope_missing', '0') === '1';
            if (($scope_state['known'] && empty($scope_state['has_write_scope'])) || $scope_missing_flag) {
                $gsc_scope_warning = 'GSC token may not have write permission. Reconnect GSC to grant sitemap submit access.';
            }
        }
        $gsc_primary_property = isset($settings['gsc_primary_property']) ? $settings['gsc_primary_property'] : '';
        $gsc_properties = $this->db ? $this->db->get_gsc_properties(get_current_user_id(), 250) : array();
        $gsc_expires_at = '';
        if (!empty($gsc_tokens['created']) && !empty($gsc_tokens['expires_in'])) {
            $gsc_expires_at = gmdate('Y-m-d H:i:s', (int) $gsc_tokens['created'] + (int) $gsc_tokens['expires_in']);
        }
        $gsc_saved_count = $this->db ? $this->db->count_gsc_properties(get_current_user_id()) : 0;
        if ($gsc_scope_warning !== '') {
            echo '<div class="notice notice-warning"><p>' . esc_html($gsc_scope_warning) . '</p></div>';
        }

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
            if ($gsc_scope_warning !== '') {
                echo '<br><span style="color:#b32d2e;">' . esc_html($gsc_scope_warning) . '</span>';
            }
        } else {
            echo '<strong>Not connected</strong>';
        }
        echo '</td></tr>';
        echo '<tr><th scope="row">Primary Property</th><td><select name="gsc_primary_property">';
        echo '<option value="">Select property</option>';
        if (!empty($gsc_properties)) {
            foreach ($gsc_properties as $prop) {
                $prop_url = isset($prop['property_url']) ? $prop['property_url'] : '';
                if ($prop_url === '') {
                    continue;
                }
                echo '<option value="' . esc_attr($prop_url) . '" ' . selected($gsc_primary_property, $prop_url, false) . '>' . esc_html($prop_url) . '</option>';
            }
        }
        echo '</select>';
        echo '<p class="description">GSC detection aur sitemap submission ke liye required.</p></td></tr>';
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
                // Keep settings form valid HTML: do not nest form tags inside the main settings form.
                echo $this->simple_action_link('aiseo_gsc_fetch_properties', 'Fetch Properties');
                echo $this->simple_action_link('aiseo_gsc_disconnect', 'Disconnect GSC');
            }
            echo '</div>';
        } else {
            echo '<p class="description">Add Client ID/Secret to enable the connect button.</p>';
        }

        echo '<h2>GitHub Updates</h2>';
        $github_repo = isset($settings['github_repo']) ? $settings['github_repo'] : '';
        $github_token = isset($settings['github_token']) ? $settings['github_token'] : '';
        if ($github_repo === '' && defined('AISEO_GITHUB_REPO')) {
            $github_repo = (string) AISEO_GITHUB_REPO;
        }
        $github_code_token_set = defined('AISEO_GITHUB_TOKEN') && trim((string) AISEO_GITHUB_TOKEN) !== '';
        echo '<table class="form-table">';
        echo '<tr><th scope="row">Repository</th><td><input type="text" name="github_repo" class="regular-text" value="' . esc_attr($github_repo) . '" placeholder="owner/repo">';
        echo '<p class="description">Example: mhkxx2/AISEO (private repo supported)</p></td></tr>';
        echo '<tr><th scope="row">Access Token</th><td><input type="password" name="github_token" class="regular-text" value="">';
        echo '<p class="description">Leave blank to keep existing token. Token needs repo access for private repos.</p>';
        if ($github_code_token_set) {
            echo '<p class="description"><strong>Code token active:</strong> Using <code>AISEO_GITHUB_TOKEN</code> from plugin code.</p>';
        } elseif (!empty($github_token)) {
            echo '<p class="description"><strong>Saved token active:</strong> Token stored in plugin settings.</p>';
        }
        echo '</td></tr>';
        echo '<tr><th scope="row">Current Version</th><td><strong>' . esc_html(defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '') . '</strong></td></tr>';
        echo '</table>';

        echo '<h2>LLM Settings</h2>';
        $llm_provider = isset($settings['llm_provider']) ? $settings['llm_provider'] : 'openai';
        $openai_api_key = isset($settings['openai_api_key']) ? $settings['openai_api_key'] : '';
        $gemini_api_key = isset($settings['gemini_api_key']) ? $settings['gemini_api_key'] : '';
        $pagespeed_api_key = isset($settings['pagespeed_api_key']) ? $settings['pagespeed_api_key'] : '';
        $ai_auto_apply = isset($settings['ai_auto_apply']) ? $settings['ai_auto_apply'] : (isset($settings['llm_root_power']) ? $settings['llm_root_power'] : '0');
        $allow_override_yoast_meta = isset($settings['allow_override_existing_yoast_meta']) ? $settings['allow_override_existing_yoast_meta'] : '0';

        echo '<table class="form-table">';
        echo '<tr><th scope="row">Provider</th><td><select name="llm_provider">';
        echo '<option value="openai" ' . selected('openai', $llm_provider, false) . '>OpenAI</option>';
        echo '<option value="gemini" ' . selected('gemini', $llm_provider, false) . '>Gemini</option>';
        echo '</select></td></tr>';
        echo '<tr><th scope="row">OpenAI API Key</th><td><input type="text" name="openai_api_key" class="regular-text" value="' . esc_attr($openai_api_key) . '"></td></tr>';
        echo '<tr><th scope="row">Gemini API Key</th><td><input type="text" name="gemini_api_key" class="regular-text" value="' . esc_attr($gemini_api_key) . '"></td></tr>';
        echo '<tr><th scope="row">PageSpeed API Key</th><td><input type="text" name="pagespeed_api_key" class="regular-text" value="' . esc_attr($pagespeed_api_key) . '">';
        echo '<p class="description">Core Web Vitals checks ke liye required.</p></td></tr>';
        echo '<tr><th scope="row">AI Auto-Apply</th><td><label><input type="checkbox" name="ai_auto_apply" value="1" ' . checked('1', $ai_auto_apply, false) . '> Enable (default off: approval first)</label></td></tr>';
        echo '<tr><th scope="row">Override Existing Yoast Meta</th><td><label><input type="checkbox" name="allow_override_existing_yoast_meta" value="1" ' . checked('1', $allow_override_yoast_meta, false) . '> Allow AI to replace already-set Yoast title/meta description</label></td></tr>';
        echo '</table>';

        echo '<h2>Schema Settings</h2>';
        $schema_enable_product = isset($settings['schema_enable_product']) ? $settings['schema_enable_product'] : '1';
        $schema_enable_localbiz = isset($settings['schema_enable_localbiz']) ? $settings['schema_enable_localbiz'] : '1';
        $localbiz_name = isset($settings['localbiz_name']) ? $settings['localbiz_name'] : '';
        $localbiz_phone = isset($settings['localbiz_phone']) ? $settings['localbiz_phone'] : '';
        $localbiz_street = isset($settings['localbiz_street']) ? $settings['localbiz_street'] : '';
        $localbiz_city = isset($settings['localbiz_city']) ? $settings['localbiz_city'] : '';
        $localbiz_region = isset($settings['localbiz_region']) ? $settings['localbiz_region'] : '';
        $localbiz_postal_code = isset($settings['localbiz_postal_code']) ? $settings['localbiz_postal_code'] : '';
        $localbiz_country = isset($settings['localbiz_country']) ? $settings['localbiz_country'] : '';
        $localbiz_opening_hours = isset($settings['localbiz_opening_hours']) ? $settings['localbiz_opening_hours'] : '';
        $localbiz_price_range = isset($settings['localbiz_price_range']) ? $settings['localbiz_price_range'] : '';
        $localbiz_latitude = isset($settings['localbiz_latitude']) ? $settings['localbiz_latitude'] : '';
        $localbiz_longitude = isset($settings['localbiz_longitude']) ? $settings['localbiz_longitude'] : '';
        $localbiz_contact_slug = isset($settings['localbiz_contact_slug']) ? $settings['localbiz_contact_slug'] : 'contact';

        echo '<table class="form-table">';
        echo '<tr><th scope="row">Enable Product Schema</th><td><label><input type="checkbox" name="schema_enable_product" value="1" ' . checked('1', $schema_enable_product, false) . '> Enable</label></td></tr>';
        echo '<tr><th scope="row">Enable LocalBusiness Schema</th><td><label><input type="checkbox" name="schema_enable_localbiz" value="1" ' . checked('1', $schema_enable_localbiz, false) . '> Enable</label></td></tr>';
        echo '<tr><th scope="row">Business Name</th><td><input type="text" name="localbiz_name" class="regular-text" value="' . esc_attr($localbiz_name) . '"></td></tr>';
        echo '<tr><th scope="row">Phone</th><td><input type="text" name="localbiz_phone" class="regular-text" value="' . esc_attr($localbiz_phone) . '"></td></tr>';
        echo '<tr><th scope="row">Street Address</th><td><input type="text" name="localbiz_street" class="regular-text" value="' . esc_attr($localbiz_street) . '"></td></tr>';
        echo '<tr><th scope="row">City</th><td><input type="text" name="localbiz_city" class="regular-text" value="' . esc_attr($localbiz_city) . '"></td></tr>';
        echo '<tr><th scope="row">Region</th><td><input type="text" name="localbiz_region" class="regular-text" value="' . esc_attr($localbiz_region) . '"></td></tr>';
        echo '<tr><th scope="row">Postal Code</th><td><input type="text" name="localbiz_postal_code" class="regular-text" value="' . esc_attr($localbiz_postal_code) . '"></td></tr>';
        echo '<tr><th scope="row">Country Code</th><td><input type="text" name="localbiz_country" class="small-text" value="' . esc_attr($localbiz_country) . '" placeholder="PK"></td></tr>';
        echo '<tr><th scope="row">Opening Hours</th><td><input type="text" name="localbiz_opening_hours" class="regular-text" value="' . esc_attr($localbiz_opening_hours) . '" placeholder="Mo-Fr 09:00-18:00"></td></tr>';
        echo '<tr><th scope="row">Price Range</th><td><input type="text" name="localbiz_price_range" class="regular-text" value="' . esc_attr($localbiz_price_range) . '" placeholder="$$"></td></tr>';
        echo '<tr><th scope="row">Latitude</th><td><input type="text" name="localbiz_latitude" class="regular-text" value="' . esc_attr($localbiz_latitude) . '" placeholder="24.8607"></td></tr>';
        echo '<tr><th scope="row">Longitude</th><td><input type="text" name="localbiz_longitude" class="regular-text" value="' . esc_attr($localbiz_longitude) . '" placeholder="67.0011"></td></tr>';
        echo '<tr><th scope="row">Contact Page Slug</th><td><input type="text" name="localbiz_contact_slug" class="regular-text" value="' . esc_attr($localbiz_contact_slug) . '" placeholder="contact"></td></tr>';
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

        $settings['gsc_client_id'] = isset($_POST['gsc_client_id']) ? sanitize_text_field($_POST['gsc_client_id']) : '';
        $settings['gsc_client_secret'] = isset($_POST['gsc_client_secret']) ? sanitize_text_field($_POST['gsc_client_secret']) : '';
        $settings['gsc_redirect_uri'] = isset($_POST['gsc_redirect_uri']) ? esc_url_raw($_POST['gsc_redirect_uri']) : '';
        $settings['gsc_primary_property'] = isset($_POST['gsc_primary_property']) ? sanitize_text_field($_POST['gsc_primary_property']) : '';

        $settings['github_repo'] = isset($_POST['github_repo']) ? sanitize_text_field($_POST['github_repo']) : '';
        $github_token_input = isset($_POST['github_token']) ? sanitize_text_field(wp_unslash($_POST['github_token'])) : '';
        if ($github_token_input !== '') {
            $settings['github_token'] = $github_token_input;
        } elseif (!isset($settings['github_token'])) {
            $settings['github_token'] = '';
        }

        $settings['llm_provider'] = isset($_POST['llm_provider']) && $_POST['llm_provider'] === 'gemini' ? 'gemini' : 'openai';
        $settings['openai_api_key'] = isset($_POST['openai_api_key']) ? sanitize_text_field(wp_unslash($_POST['openai_api_key'])) : '';
        $settings['gemini_api_key'] = isset($_POST['gemini_api_key']) ? sanitize_text_field(wp_unslash($_POST['gemini_api_key'])) : '';
        $settings['pagespeed_api_key'] = isset($_POST['pagespeed_api_key']) ? sanitize_text_field(wp_unslash($_POST['pagespeed_api_key'])) : '';
        $settings['ai_auto_apply'] = isset($_POST['ai_auto_apply']) ? '1' : '0';
        $settings['llm_root_power'] = $settings['ai_auto_apply'];
        $settings['allow_override_existing_yoast_meta'] = isset($_POST['allow_override_existing_yoast_meta']) ? '1' : '0';
        $settings['schema_enable_product'] = isset($_POST['schema_enable_product']) ? '1' : '0';
        $settings['schema_enable_localbiz'] = isset($_POST['schema_enable_localbiz']) ? '1' : '0';
        $settings['localbiz_name'] = isset($_POST['localbiz_name']) ? sanitize_text_field($_POST['localbiz_name']) : '';
        $settings['localbiz_phone'] = isset($_POST['localbiz_phone']) ? sanitize_text_field($_POST['localbiz_phone']) : '';
        $settings['localbiz_street'] = isset($_POST['localbiz_street']) ? sanitize_text_field($_POST['localbiz_street']) : '';
        $settings['localbiz_city'] = isset($_POST['localbiz_city']) ? sanitize_text_field($_POST['localbiz_city']) : '';
        $settings['localbiz_region'] = isset($_POST['localbiz_region']) ? sanitize_text_field($_POST['localbiz_region']) : '';
        $settings['localbiz_postal_code'] = isset($_POST['localbiz_postal_code']) ? sanitize_text_field($_POST['localbiz_postal_code']) : '';
        $settings['localbiz_country'] = isset($_POST['localbiz_country']) ? strtoupper(sanitize_text_field($_POST['localbiz_country'])) : '';
        $settings['localbiz_opening_hours'] = isset($_POST['localbiz_opening_hours']) ? sanitize_text_field($_POST['localbiz_opening_hours']) : '';
        $settings['localbiz_price_range'] = isset($_POST['localbiz_price_range']) ? sanitize_text_field($_POST['localbiz_price_range']) : '';
        $settings['localbiz_latitude'] = isset($_POST['localbiz_latitude']) ? sanitize_text_field($_POST['localbiz_latitude']) : '';
        $settings['localbiz_longitude'] = isset($_POST['localbiz_longitude']) ? sanitize_text_field($_POST['localbiz_longitude']) : '';
        $settings['localbiz_contact_slug'] = isset($_POST['localbiz_contact_slug']) ? sanitize_title($_POST['localbiz_contact_slug']) : 'contact';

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

    public function handle_bulk_approve_fixes() {
        $this->guard('aiseo_bulk_approve_fixes');
        $updated = (int) $this->db->bulk_approve_pending_fixes();
        wp_redirect(admin_url('admin.php?page=aiseo-fixes&bulk_approved=' . $updated));
        exit;
    }

    public function handle_reject_fix() {
        $this->guard('aiseo_reject_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die('Missing fix_id');
        }
        $this->db->update_fix($fix_id, array('status' => 'rejected', 'last_error' => null));
        wp_redirect(admin_url('admin.php?page=aiseo-dashboard&rejected=1'));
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
            $scope_state = $gsc->has_write_scope_from_tokens(isset($result['tokens']) ? $result['tokens'] : array());
            if (!empty($scope_state['known']) && empty($scope_state['has_write_scope'])) {
                update_option('aiseo_gsc_write_scope_missing', '1', false);
                $this->set_gsc_notice(false, 'GSC connected, but write scope missing. Reconnect and approve requested permissions.');
            } else {
                update_option('aiseo_gsc_write_scope_missing', '0', false);
                $this->set_gsc_notice(true, 'Google Search Console connected.');
            }
        }

        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    public function handle_gsc_disconnect() {
        $this->guard('aiseo_gsc_disconnect');
        $gsc = new AISEO_GSC_Client(new AISEO_Auth());
        $gsc->revoke_tokens();
        update_option('aiseo_gsc_write_scope_missing', '0', false);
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
        if ($count > 0) {
            $settings = $this->get_settings();
            $known = array();
            foreach ($properties as $prop) {
                if (!empty($prop['property_url'])) {
                    $known[] = $prop['property_url'];
                }
            }
            $primary = isset($settings['gsc_primary_property']) ? (string) $settings['gsc_primary_property'] : '';
            if ($primary === '' || !in_array($primary, $known, true)) {
                $settings['gsc_primary_property'] = isset($known[0]) ? $known[0] : '';
                update_option('aiseo_settings', $settings, true);
            }
        }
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
            wp_die('AI Auto-Apply is disabled in settings.');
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
            $html .= $this->action_form_button('aiseo_approve_fix', 'Approve', $id, 'aiseo-btn aiseo-btn--success');
            $html .= $this->action_form_button('aiseo_apply_fix', 'Apply', $id, 'aiseo-btn aiseo-btn--primary');
            $html .= $this->action_form_button('aiseo_reject_fix', 'Reject', $id, 'aiseo-btn aiseo-btn--ghost');
        } elseif ($status === 'approved') {
            $html .= $this->action_form_button('aiseo_apply_fix', 'Apply', $id, 'aiseo-btn aiseo-btn--primary');
            $html .= $this->action_form_button('aiseo_reject_fix', 'Reject', $id, 'aiseo-btn aiseo-btn--ghost');
        } elseif ($status === 'applied') {
            $html .= $this->action_form_button('aiseo_rollback_fix', 'Rollback', $id, 'aiseo-btn aiseo-btn--ghost');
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

    private function simple_action_button($action, $label) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin-right:6px;">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="submit" class="button" value="' . esc_attr($label) . '" />';
        $html .= '</form>';
        return $html;
    }

    private function simple_action_link($action, $label) {
        $url = wp_nonce_url(admin_url('admin-post.php?action=' . $action), $action);
        $html = '<a class="button" href="' . esc_url($url) . '" style="display:inline-block;margin-right:6px;">';
        $html .= esc_html($label);
        $html .= '</a>';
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

    private function action_form_button($action, $label, $fix_id, $class) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="aiseo-inline">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="hidden" name="fix_id" value="' . esc_attr($fix_id) . '" />';
        $html .= '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . '</button>';
        $html .= '</form>';
        return $html;
    }

    private function render_issue_badge($issue_type) {
        $issue_type = strtoupper((string) $issue_type);
        $tone = 'warning';
        if (strpos($issue_type, 'STRIKING') !== false) {
            $tone = 'success';
        } elseif (strpos($issue_type, 'DECAY') !== false) {
            $tone = 'danger';
        } elseif (strpos($issue_type, 'CANONICAL') !== false) {
            $tone = 'info';
        }

        $tooltips = array(
            'GSC_404' => 'Google found a 404. Recommend redirect to a relevant live page.',
            'SOFT_404' => 'Page returns 200 but content looks missing to Google.',
            'ACCIDENTAL_NOINDEX' => 'Page is noindex but should be indexed.',
            'GSC_EXCLUDED_CRAWLED_NOT_INDEXED' => 'Crawled but not indexed. Improve uniqueness and quality.',
            'STRIKING_DISTANCE_OPTIMIZATION' => 'Query is ranking on page 2 with high impressions.',
            'CONTENT_DECAY' => 'Traffic and rankings declined vs previous period.'
        );
        $tooltip = isset($tooltips[$issue_type]) ? $tooltips[$issue_type] : 'GSC issue detected.';

        return '<span class="aiseo-badge aiseo-badge--' . esc_attr($tone) . ' aiseo-tooltip" data-tip="' . esc_attr($tooltip) . '">' . esc_html($issue_type) . '</span>';
    }

    private function render_status_badge($value) {
        $value = strtoupper((string) $value);
        $tone = 'warning';
        if (in_array($value, array('APPLIED', 'SUCCESS', 'RESOLVED'), true)) {
            $tone = 'success';
        } elseif (in_array($value, array('FAILED', 'ERROR', 'REJECTED'), true)) {
            $tone = 'danger';
        } elseif ($value === 'APPROVED') {
            $tone = 'info';
        }
        return '<span class="aiseo-badge aiseo-badge--' . esc_attr($tone) . '">' . esc_html($value) . '</span>';
    }

    private function format_issue_recommendation($issue) {
        $evidence = array();
        if (is_object($issue) && !empty($issue->evidence_json)) {
            $evidence = AISEO_Utils::json_decode($issue->evidence_json);
        }
        if (!is_array($evidence)) {
            $evidence = array();
        }
        $summary = isset($evidence['human_explanation']) ? (string) $evidence['human_explanation'] : '';
        $analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;

        if (is_array($analysis) && !empty($analysis['recommended']['action'])) {
            $action = $analysis['recommended']['action'];
            $post_id = $this->resolve_post_id_from_issue($issue, $action);
            $title_current = $post_id > 0 ? $this->get_effective_seo_title($post_id) : '';
            $desc_current = $post_id > 0 ? $this->get_effective_meta_desc($post_id) : '';
            $title_new = isset($action['seo_title']) ? (string) $action['seo_title'] : '';
            $desc_new = isset($action['meta_description']) ? (string) $action['meta_description'] : '';
            $content_addition = isset($action['content_addition']) ? (string) $action['content_addition'] : '';

            $html = '<div class="aiseo-rec">';
            if ($title_new !== '' || $desc_new !== '') {
                $html .= '<div class="aiseo-diff">';
                if ($title_new !== '') {
                    $html .= '<div class="aiseo-diff-old">' . esc_html($title_current !== '' ? $title_current : 'Current title') . '</div>';
                    $html .= '<div class="aiseo-diff-new">' . esc_html($title_new) . '</div>';
                }
                if ($desc_new !== '') {
                    $html .= '<div class="aiseo-diff-meta">' . esc_html($desc_new) . '</div>';
                }
                $html .= '</div>';
            }
            if ($content_addition !== '') {
                $excerpt = wp_trim_words(wp_strip_all_tags($content_addition), 20, '...');
                $html .= '<div class="aiseo-rec-note">Add: ' . esc_html($excerpt) . '</div>';
            }
            $html .= '</div>';
            return $html;
        }

        if ($summary === '' && is_array($analysis) && !empty($analysis['explanation']['english'])) {
            $summary = (string) $analysis['explanation']['english'];
        }
        if ($summary === '') {
            $summary = 'AI recommendation pending.';
        }
        return '<div class="aiseo-rec">' . esc_html($summary) . '</div>';
    }

    private function format_fix_recommendation($fix, $issue) {
        $fix_type = isset($fix->fix_type) ? (string) $fix->fix_type : '';
        $action = AISEO_Utils::json_decode(isset($fix->action_json) ? $fix->action_json : '');
        if (!is_array($action)) {
            $action = array();
        }

        $post_id = $this->resolve_post_id_from_issue($issue, $action);
        $title_current = $post_id > 0 ? $this->get_effective_seo_title($post_id) : '';
        $desc_current = $post_id > 0 ? $this->get_effective_meta_desc($post_id) : '';
        $title_new = isset($action['seo_title']) ? (string) $action['seo_title'] : '';
        $desc_new = isset($action['meta_description']) ? (string) $action['meta_description'] : '';
        $content_addition = isset($action['content_addition']) ? (string) $action['content_addition'] : '';

        $html = '<div class="aiseo-rec">';

        if ($fix_type === 'REDIRECT_301') {
            $target = isset($action['redirect_target']) ? (string) $action['redirect_target'] : '';
            $html .= '<div>301 Redirect -> <strong>' . esc_html($target) . '</strong></div>';
        } elseif ($fix_type === 'CANONICAL_OVERRIDE') {
            $canonical = isset($action['new_canonical']) ? (string) $action['new_canonical'] : '';
            $html .= '<div>Canonical -> <strong>' . esc_html($canonical) . '</strong></div>';
        } elseif ($fix_type === 'NOINDEX_TO_INDEX') {
            $html .= '<div>Remove <strong>noindex</strong> tag to allow indexing.</div>';
        } elseif ($fix_type === 'INDEX_TO_NOINDEX') {
            $html .= '<div>Add <strong>noindex</strong> tag for low-value page.</div>';
        } elseif (in_array($fix_type, array('META_TAG_UPDATE', 'CONTENT_EXPANSION'), true)) {
            if ($title_new !== '' || $desc_new !== '') {
                $html .= '<div class="aiseo-diff">';
                if ($title_new !== '') {
                    $html .= '<div class="aiseo-diff-old">' . esc_html($title_current !== '' ? $title_current : 'Current title') . '</div>';
                    $html .= '<div class="aiseo-diff-new">' . esc_html($title_new) . '</div>';
                }
                if ($desc_new !== '') {
                    $html .= '<div class="aiseo-diff-meta">' . esc_html($desc_new) . '</div>';
                }
                $html .= '</div>';
            }
            if ($fix_type === 'CONTENT_EXPANSION' && $content_addition !== '') {
                $excerpt = wp_trim_words(wp_strip_all_tags($content_addition), 20, '...');
                $html .= '<div class="aiseo-rec-note">Add: ' . esc_html($excerpt) . '</div>';
            }
        } else {
            $html .= '<div>AI suggestion ready.</div>';
        }

        $html .= '</div>';
        return $html;
    }

    private function resolve_post_id_from_issue($issue, $action) {
        if (is_array($action) && isset($action['post_id']) && (int) $action['post_id'] > 0) {
            return (int) $action['post_id'];
        }
        $issue_id = 0;
        $issue_url = '';
        $evidence = array();
        if (is_array($issue)) {
            $issue_id = isset($issue['id']) ? (int) $issue['id'] : 0;
            $issue_url = isset($issue['url']) ? (string) $issue['url'] : '';
            $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        } elseif (is_object($issue)) {
            $issue_id = isset($issue->id) ? (int) $issue->id : 0;
            $issue_url = isset($issue->url) ? (string) $issue->url : '';
            $evidence = !empty($issue->evidence_json) ? AISEO_Utils::json_decode($issue->evidence_json) : array();
        }
        if (is_array($evidence) && isset($evidence['post_id']) && (int) $evidence['post_id'] > 0) {
            return (int) $evidence['post_id'];
        }
        if ($issue_url !== '') {
            $post_id = (int) url_to_postid($issue_url);
            if ($post_id > 0) {
                return $post_id;
            }
        }
        return 0;
    }

    private function get_effective_seo_title($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        $custom = get_post_meta($post_id, '_aiseo_override_title', true);
        if (is_string($custom) && trim($custom) !== '') {
            return trim($custom);
        }
        $yoast = get_post_meta($post_id, '_yoast_wpseo_title', true);
        if (is_string($yoast) && trim($yoast) !== '') {
            return trim($yoast);
        }
        $title = get_the_title($post_id);
        return is_string($title) ? trim($title) : '';
    }

    private function get_effective_meta_desc($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        $custom = get_post_meta($post_id, '_aiseo_override_metadesc', true);
        if (is_string($custom) && trim($custom) !== '') {
            return trim($custom);
        }
        $yoast = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        if (is_string($yoast) && trim($yoast) !== '') {
            return trim($yoast);
        }
        return '';
    }

    private function render_dashboard_styles() {
        return '<style>
        .wrap.aiseo-dashboard { --aiseo-primary:#0061FF; --aiseo-success:#10B981; --aiseo-warning:#F59E0B; --aiseo-danger:#EF4444; --aiseo-bg:#F9FAFB; --aiseo-text:#0f172a; --aiseo-muted:#64748b; font-family:"Inter","Segoe UI",system-ui,-apple-system,sans-serif; }
        .wrap.aiseo-dashboard h1, .wrap.aiseo-dashboard h2, .wrap.aiseo-dashboard h3 { color: var(--aiseo-text); }
        .aiseo-header { display:flex; justify-content:space-between; align-items:center; margin: 12px 0 8px; }
        .aiseo-title-block p { margin:6px 0 0; color: var(--aiseo-muted); }
        .aiseo-header-actions { display:flex; gap:10px; align-items:center; }
        .aiseo-pill { display:inline-flex; align-items:center; gap:6px; background:#fff; border:1px solid #e2e8f0; padding:6px 10px; border-radius:999px; font-size:12px; color: var(--aiseo-muted); }
        .aiseo-pill--success { border-color: rgba(16,185,129,0.2); color: #065f46; }
        .aiseo-pill--warning { border-color: rgba(245,158,11,0.25); color: #92400e; }
        .aiseo-tabs { display:flex; gap:12px; margin:16px 0 20px; border-bottom:1px solid #e2e8f0; }
        .aiseo-tabs a { padding:10px 2px; text-decoration:none; color: var(--aiseo-muted); font-weight:600; border-bottom:2px solid transparent; }
        .aiseo-tabs a.is-active, .aiseo-tabs a:hover { color: var(--aiseo-primary); border-bottom-color: var(--aiseo-primary); }
        .aiseo-section { margin-bottom:28px; }
        .aiseo-section-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; }
        .aiseo-link { margin-left:12px; color: var(--aiseo-primary); text-decoration:none; font-weight:600; }
        .aiseo-filter-row { display:flex; gap:12px; flex-wrap:wrap; margin-bottom:12px; }
        .aiseo-banner { display:flex; align-items:center; gap:10px; background:#fff7ed; border:1px solid #fed7aa; color:#9a3412; padding:12px 16px; border-radius:12px; margin:16px 0; }
        .aiseo-stat-grid { display:grid; grid-template-columns: repeat(4, minmax(0,1fr)); gap:16px; margin-bottom:20px; }
        .aiseo-card { background:#fff; border:1px solid #e2e8f0; border-radius:16px; padding:16px; box-shadow:0 8px 24px rgba(15,23,42,0.04); }
        .aiseo-stat-card { position:relative; overflow:hidden; }
        .aiseo-stat-label { font-size:12px; color: var(--aiseo-muted); text-transform:uppercase; letter-spacing:0.05em; }
        .aiseo-stat-value { font-size:26px; font-weight:700; margin-top:8px; }
        .aiseo-sparkline { height:36px; margin-top:12px; background:linear-gradient(90deg, rgba(0,97,255,0.15), rgba(16,185,129,0.12)); border-radius:8px; }
        .aiseo-cta { display:flex; justify-content:space-between; align-items:center; gap:16px; }
        .aiseo-cta h3 { margin:0 0 6px; }
        .aiseo-btn { border-radius:10px; padding:8px 14px; border:1px solid transparent; font-weight:600; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; justify-content:center; }
        .aiseo-btn--primary { background: var(--aiseo-primary); color:#fff; }
        .aiseo-btn--success { background: var(--aiseo-success); color:#fff; }
        .aiseo-btn--ghost { background:#fff; border-color:#e2e8f0; color: var(--aiseo-muted); }
        .aiseo-btn--pulse { position:relative; }
        .aiseo-btn--pulse::after { content:""; position:absolute; inset:-6px; border-radius:12px; border:2px solid rgba(0,97,255,0.35); animation: aiseo-pulse 1.8s infinite; }
        @keyframes aiseo-pulse { 0%{ transform:scale(0.96); opacity:0.7; } 70%{ transform:scale(1.06); opacity:0; } 100%{ opacity:0; } }
        .wrap.aiseo-dashboard .button { background: var(--aiseo-primary); border-color: var(--aiseo-primary); color:#fff; border-radius:10px; }
        .wrap.aiseo-dashboard .button:hover { background:#0053db; border-color:#0053db; color:#fff; }
        .aiseo-progress { margin:16px 0; }
        .aiseo-progress-header { display:flex; justify-content:space-between; color: var(--aiseo-muted); font-size:12px; }
        .aiseo-progress-bar { background:#e2e8f0; height:8px; border-radius:999px; margin-top:10px; overflow:hidden; }
        .aiseo-progress-bar span { display:block; height:100%; background: var(--aiseo-primary); }
        .aiseo-table-card { padding:0; overflow:hidden; }
        .aiseo-table { width:100%; border-collapse:collapse; }
        .aiseo-table th { text-align:left; padding:14px 16px; font-size:12px; color: var(--aiseo-muted); background:#f8fafc; text-transform:uppercase; letter-spacing:0.04em; }
        .aiseo-table td { padding:14px 16px; border-top:1px solid #eef2f7; vertical-align:top; }
        .aiseo-url { color: var(--aiseo-text); font-size:12px; word-break:break-all; }
        .aiseo-actions { display:flex; gap:8px; align-items:center; }
        .aiseo-inline { display:inline-flex; }
        .aiseo-rec { font-size:13px; color: var(--aiseo-text); }
        .aiseo-diff-old { color:#ef4444; text-decoration:line-through; font-size:12px; }
        .aiseo-diff-new { color:#10b981; font-weight:600; margin-top:4px; }
        .aiseo-diff-meta { color: var(--aiseo-muted); font-size:12px; margin-top:4px; }
        .aiseo-rec-note { margin-top:6px; font-size:12px; color: var(--aiseo-muted); }
        .aiseo-badge { padding:4px 10px; border-radius:999px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; }
        .aiseo-badge--warning { background:rgba(245,158,11,0.15); color:#92400e; }
        .aiseo-badge--success { background:rgba(16,185,129,0.15); color:#065f46; }
        .aiseo-badge--danger { background:rgba(239,68,68,0.15); color:#991b1b; }
        .aiseo-badge--info { background:rgba(0,97,255,0.15); color:#1e40af; }
        .aiseo-tooltip { position:relative; }
        .aiseo-tooltip:hover::after { content: attr(data-tip); position:absolute; left:0; top:120%; background:#0f172a; color:#fff; padding:6px 8px; border-radius:6px; font-size:11px; width:220px; z-index:20; }
        .aiseo-empty { text-align:center; padding:32px; }
        .aiseo-empty-illustration { width:90px; height:90px; background:#e2e8f0; border-radius:20px; margin:0 auto 16px; }
        .aiseo-skeleton-line { height:12px; background:#e2e8f0; border-radius:8px; margin:12px 0; animation: aiseo-shimmer 1.4s infinite; }
        @keyframes aiseo-shimmer { 0%{ opacity:0.6; } 50%{ opacity:0.3; } 100%{ opacity:0.6; } }
        .aiseo-settings-card { display:grid; gap:12px; }
        .aiseo-setting-row { display:flex; justify-content:space-between; align-items:center; }
        .aiseo-toggle { width:44px; height:24px; background:#e2e8f0; border-radius:999px; position:relative; }
        .aiseo-toggle::after { content:""; width:18px; height:18px; background:#fff; position:absolute; top:3px; left:3px; border-radius:50%; transition:all .2s ease; }
        .aiseo-toggle.is-on { background: var(--aiseo-success); }
        .aiseo-toggle.is-on::after { left:23px; }
        .aiseo-status { font-weight:600; font-size:12px; }
        .aiseo-status.is-ok { color:#10b981; }
        .aiseo-status.is-bad { color:#f59e0b; }
        .aiseo-fab { position:fixed; right:30px; bottom:24px; z-index:999; }
        .aiseo-fab .button { background: var(--aiseo-primary); color:#fff; border:none; border-radius:999px; padding:12px 20px; box-shadow:0 12px 24px rgba(0,97,255,0.25); }
        @media (max-width:1200px) { .aiseo-stat-grid { grid-template-columns: repeat(2, minmax(0,1fr)); } }
        @media (max-width:782px) { .aiseo-header { flex-direction:column; align-items:flex-start; gap:12px; } .aiseo-stat-grid { grid-template-columns: 1fr; } .aiseo-tabs { flex-wrap:wrap; } }
        </style>';
    }

    private function format_llm_summary($analysis) {
        if (!is_array($analysis)) {
            return '-';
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
        $mode = $this->get_settings_value('ai_auto_apply', '');
        if ($mode === '') {
            $mode = $this->get_settings_value('llm_root_power', '0');
        }
        return $mode === '1';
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

