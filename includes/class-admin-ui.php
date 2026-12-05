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

        add_action('admin_head', array($this, 'print_logo_styles'));
        add_action('admin_init', array($this, 'maybe_start_onboarding'));
        add_action('admin_notices', array($this, 'render_setup_notice'));
        add_action('admin_menu', array($this, 'register_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_assets'));
        add_action('admin_post_aiseo_run_daily', array($this, 'handle_run_daily'));
        add_action('admin_post_aiseo_run_growth_scan', array($this, 'handle_run_growth_scan'));
        add_action('admin_post_aiseo_save_settings', array($this, 'handle_save_settings'));
        add_action('admin_post_aiseo_approve_fix', array($this, 'handle_approve_fix'));
        add_action('admin_post_aiseo_bulk_approve_fixes', array($this, 'handle_bulk_approve_fixes'));
        add_action('admin_post_aiseo_apply_fix', array($this, 'handle_apply_fix'));
        add_action('admin_post_aiseo_rollback_fix', array($this, 'handle_rollback_fix'));
        add_action('admin_post_aiseo_reject_fix', array($this, 'handle_reject_fix'));
        add_action('admin_post_aiseo_llm_test', array($this, 'handle_llm_test'));
        add_action('admin_post_aiseo_llm_analyze_issue', array($this, 'handle_llm_analyze_issue'));
        add_action('admin_post_aiseo_llm_root_apply_fix', array($this, 'handle_llm_root_apply_fix'));
        add_action('admin_post_aiseo_llm_apply_fix', array($this, 'handle_llm_apply_fix'));
        add_action('admin_post_aiseo_gsc_oauth', array($this, 'handle_gsc_oauth'));
        add_action('admin_post_aiseo_skip_onboarding', array($this, 'handle_skip_onboarding'));
        add_action('admin_post_aiseo_gsc_disconnect', array($this, 'handle_gsc_disconnect'));
        add_action('admin_post_aiseo_gsc_fetch_properties', array($this, 'handle_gsc_fetch_properties'));
        add_action('admin_post_aiseo_run_robots_scan', array($this, 'handle_run_robots_scan'));
        add_action('admin_post_aiseo_ping_sitemap', array($this, 'handle_ping_sitemap'));
        add_action('admin_post_aiseo_mcp_token', array($this, 'handle_mcp_token'));
        add_action('admin_post_aiseo_refresh_models', array($this, 'handle_refresh_models'));
        add_action('wp_ajax_aiseo_bulk_fix_safe_issues', array($this, 'handle_bulk_fix_safe_issues'));
        add_action('wp_ajax_aiseo_generate_gap_content', array($this, 'handle_generate_gap_content'));
        add_action('wp_ajax_aiseo_insert_gap_content', array($this, 'handle_insert_gap_content'));
        add_action('wp_ajax_aiseo_bulk_optimize_low_ctr', array($this, 'handle_bulk_optimize_low_ctr'));
        add_action('wp_ajax_aiseo_quick_optimize', array($this, 'handle_quick_optimize'));
        add_action('wp_ajax_aiseo_quick_apply_fix', array($this, 'handle_quick_apply_fix'));
        add_action('wp_dashboard_setup', array($this, 'register_dashboard_widget'));
    }

    public function register_dashboard_widget() {
        if (!current_user_can('manage_options')) {
            return;
        }
        wp_add_dashboard_widget(
            'aiseo_dashboard_widget',
            __('AI SEO AutoFix Health', 'ai-seo-autofix'),
            array($this, 'render_dashboard_widget')
        );
    }

    public function render_dashboard_widget() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $issues = method_exists($this->db, 'get_open_issues') ? $this->db->get_open_issues(300) : $this->db->get_recent_issues(120);
        $open_issues = array();
        $critical = 0;
        $high = 0;
        $medium = 0;
        $low = 0;

        foreach ((array) $issues as $issue) {
            $status = !empty($issue->status) ? (string) $issue->status : '';
            if ($status !== '' && !in_array($status, array('new', 'open', 'pending'), true)) {
                continue;
            }
            $open_issues[] = $issue;
            $severity = isset($issue->severity) ? (int) $issue->severity : 2;
            if ($severity >= 5) {
                $critical += 1;
            } elseif ($severity === 4) {
                $high += 1;
            } elseif ($severity === 3) {
                $medium += 1;
            } else {
                $low += 1;
            }
        }

        $penalty = ($critical * 15) + ($high * 8) + ($medium * 4) + ($low * 2);
        if ($penalty > 100) {
            $penalty = 100;
        }
        $health = max(0, 100 - $penalty);

        $health_label = sprintf(/* translators: %d: number */ esc_html__('SEO Health: %d%%', 'ai-seo-autofix'), (int) $health);
        $critical_label = sprintf(/* translators: %d: number */ esc_html__('%d Critical Issues Found', 'ai-seo-autofix'), (int) $critical);

        $status_class = 'aiseo-health-good';
        if ($health < 60 || $critical > 0) {
            $status_class = 'aiseo-health-bad';
        } elseif ($health < 80) {
            $status_class = 'aiseo-health-warn';
        }

        echo '<div class="aiseo-dashboard-widget">';
        $top_issues = $open_issues;
        if (!empty($top_issues)) {
            usort($top_issues, function ($a, $b) {
                $severity_a = isset($a->severity) ? (int) $a->severity : 2;
                $severity_b = isset($b->severity) ? (int) $b->severity : 2;
                if ($severity_a === $severity_b) {
                    $date_a = isset($a->created_at) ? (string) $a->created_at : '';
                    $date_b = isset($b->created_at) ? (string) $b->created_at : '';
                    return strcmp($date_b, $date_a);
                }
                return $severity_b <=> $severity_a;
            });
            $top_issues = array_slice($top_issues, 0, 5);
        }

        echo '<style>
            .aiseo-dashboard-widget .aiseo-health { font-size: 20px; font-weight: 700; margin-bottom: 4px; }
            .aiseo-dashboard-widget .aiseo-meta { color: #646970; margin-bottom: 10px; }
            .aiseo-dashboard-widget .aiseo-health-good { color: #0f766e; }
            .aiseo-dashboard-widget .aiseo-health-warn { color: #b45309; }
            .aiseo-dashboard-widget .aiseo-health-bad { color: #b91c1c; }
            .aiseo-dashboard-widget .aiseo-summary { display: flex; gap: 12px; flex-wrap: wrap; }
            .aiseo-dashboard-widget .aiseo-summary span { background: #f3f4f6; padding: 4px 8px; border-radius: 999px; font-size: 12px; }
            .aiseo-dashboard-widget .aiseo-widget-title { margin-top: 12px; font-weight: 600; font-size: 13px; }
            .aiseo-dashboard-widget .aiseo-widget-issues { list-style: none; margin: 8px 0 0; padding: 0; }
            .aiseo-dashboard-widget .aiseo-widget-issue { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
            .aiseo-dashboard-widget .aiseo-widget-url { color: #6b7280; font-size: 12px; max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .aiseo-dashboard-widget .aiseo-widget-link { display: inline-block; margin-top: 6px; }
            .aiseo-dashboard-widget .aiseo-widget-empty { margin-top: 8px; color: #6b7280; font-size: 13px; }
            .aiseo-dashboard-widget .aiseo-badge { padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; display: inline-flex; align-items: center; line-height: 1.2; }
            .aiseo-dashboard-widget .aiseo-badge--warning { background: #fef3c7; color: #92400e; }
            .aiseo-dashboard-widget .aiseo-badge--success { background: #d1fae5; color: #065f46; }
            .aiseo-dashboard-widget .aiseo-badge--info { background: #dbeafe; color: #1e40af; }
            .aiseo-dashboard-widget .aiseo-badge--critical { background: #dc2626; color: #ffffff; }
            .aiseo-dashboard-widget .aiseo-actions { margin-top: 12px; }
        </style>';
        echo '<div class="aiseo-health ' . esc_attr($status_class) . '">' . esc_html($health_label) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-meta">' . esc_html($critical_label) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-summary">';
        echo '<span>' . sprintf(/* translators: %d: number */ esc_html__('Critical: %d', 'ai-seo-autofix'), (int) $critical) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span>' . sprintf(/* translators: %d: number */ esc_html__('High: %d', 'ai-seo-autofix'), (int) $high) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span>' . sprintf(/* translators: %d: number */ esc_html__('Medium: %d', 'ai-seo-autofix'), (int) $medium) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span>' . sprintf(/* translators: %d: number */ esc_html__('Low: %d', 'ai-seo-autofix'), (int) $low) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        if (!empty($top_issues)) {
            echo '<div class="aiseo-widget-title">' . esc_html__('Top Issues', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<ul class="aiseo-widget-issues">';
            foreach ($top_issues as $issue) {
                $issue_type = !empty($issue->issue_type) ? (string) $issue->issue_type : 'ISSUE';
                $url = !empty($issue->url) ? (string) $issue->url : '';
                $display_url = $url;
                if ($display_url !== '' && strlen($display_url) > 50) {
                    $display_url = substr($display_url, 0, 47) . '...';
                }
                echo '<li class="aiseo-widget-issue">';
                echo $this->render_issue_badge($issue_type); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                if ($display_url !== '') {
                    echo '<span class="aiseo-widget-url" title="' . esc_attr($url) . '">' . esc_html($display_url) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                }
                echo '</li>';
            }
            echo '</ul>';
            if (count($open_issues) > 5) {
                echo '<a class="aiseo-widget-link" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('View All Issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
        } else {
            echo '<div class="aiseo-widget-empty">' . esc_html__('Great job! No SEO issues found.', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '<div class="aiseo-actions">';
        echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">' . esc_html__('Open AI SEO AutoFix', 'ai-seo-autofix') . '</a> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('View Issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '</div>';
    }

    public function register_menu() {
        add_menu_page(__('AI SEO AutoFix', 'ai-seo-autofix'), __('AI SEO AutoFix', 'ai-seo-autofix'), 'manage_options', 'aiseo-dashboard', array($this, 'render_dashboard'), AISEO_AUTOFIX_URL . 'assets/logo.png');
        add_submenu_page('aiseo-dashboard', __('Issues', 'ai-seo-autofix'), __('Issues', 'ai-seo-autofix'), 'manage_options', 'aiseo-issues', array($this, 'render_issues'));
        add_submenu_page('aiseo-dashboard', __('Fix Log', 'ai-seo-autofix'), __('Fix Log', 'ai-seo-autofix'), 'manage_options', 'aiseo-fixes', array($this, 'render_fixes'));
        add_submenu_page('aiseo-dashboard', __('Growth', 'ai-seo-autofix'), __('Growth', 'ai-seo-autofix'), 'manage_options', 'aiseo-growth', array($this, 'render_growth'));
        add_submenu_page('aiseo-dashboard', __('Settings', 'ai-seo-autofix'), __('Settings', 'ai-seo-autofix'), 'manage_options', 'aiseo-settings', array($this, 'render_settings'));
    }

    public function enqueue_admin_assets($hook) {
        $page = isset($_GET['page']) ? sanitize_key((string) $_GET['page']) : '';
        $allowed = array('aiseo-dashboard', 'aiseo-issues', 'aiseo-fixes', 'aiseo-growth', 'aiseo-settings');
        if (!in_array($page, $allowed, true)) {
            return;
        }

        wp_enqueue_style(
            'aiseo-admin',
            AISEO_AUTOFIX_URL . 'assets/admin.css',
            array(),
            defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.1'
        );
        wp_enqueue_script(
            'aiseo-admin',
            AISEO_AUTOFIX_URL . 'assets/admin.js',
            array(),
            defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.1',
            true
        );
    }

    public function render_dashboard() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = $this->get_settings();
        $counts = $this->db->get_issue_counts();
        $total_issues = 0;
        foreach ((array) $counts as $status => $count) {
            if (in_array((string) $status, array('new', 'open', 'pending'), true)) {
                $total_issues += (int) $count;
            }
        }
        $applied_count = $this->db->count_fixes_by_status('applied');
        $pending_count = $this->db->count_fixes_by_status('pending');
        $issues = $this->db->get_recent_issues(120);
        $open_issues = array();
        foreach ($issues as $issue) {
            if (empty($issue->status) || in_array((string) $issue->status, array('new', 'open', 'pending'), true)) {
                $open_issues[] = $issue;
            }
        }
        $fixes = $this->db->get_recent_fixes(40);

        $auto_apply = isset($settings['ai_auto_apply']) ? $settings['ai_auto_apply'] : (isset($settings['llm_root_power']) ? $settings['llm_root_power'] : '0');
        $auto_apply_label = $auto_apply === '1' ? __('On', 'ai-seo-autofix') : __('Off', 'ai-seo-autofix');

        $gsc_auth = new AISEO_Auth();
        $gsc_tokens = $gsc_auth->get_tokens();
        $gsc_connected = !empty($gsc_tokens['access_token']);
        $gsc_connect_url = '';
        if (!$gsc_connected) {
            $state = wp_generate_password(24, false);
            set_transient('aiseo_gsc_oauth_state', $state, 10 * MINUTE_IN_SECONDS);
            $gsc_client = new AISEO_GSC_Client($gsc_auth);
            $auth_url = $gsc_client->get_auth_url($state);
            if (!empty($auth_url['ok']) && !empty($auth_url['url'])) {
                $gsc_connect_url = (string) $auth_url['url'];
            }
        }

        $decay_count = 0;
        $striking_issues = array();
        foreach ($open_issues as $issue) {
            if (!empty($issue->issue_type) && strtoupper((string) $issue->issue_type) === 'CONTENT_DECAY') {
                $decay_count += 1;
            }
            if (!empty($issue->issue_type) && in_array(strtoupper((string) $issue->issue_type), array('STRIKING_DISTANCE_OPTIMIZATION', 'STRIKING_DISTANCE', 'STRIKING_DISTANCE_TITLE_FIX', 'STRIKING_DISTANCE_INTRO_FIX', 'STRIKING_DISTANCE_DEPTH_BOOST', 'SD_MISSING_IN_TITLE', 'SD_MISSING_IN_INTRO', 'SD_CONTENT_DEPTH'), true)) {
                $striking_issues[] = $issue;
            }
        }

        $pending_fixes = array();
        foreach ($fixes as $fix) {
            if (isset($fix->status) && $fix->status === 'pending') {
                $pending_fixes[] = $fix;
            }
        }
        $actionable_issues = array();
        foreach ($open_issues as $issue) {
            $actionable_issues[] = $issue;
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
        echo '<hr class="wp-header-end">';

        echo '<div class="aiseo-header">';
        echo $this->render_heading(__('AI SEO AutoFix', 'ai-seo-autofix'), __('Premium AI SEO Specialist for WordPress', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-header-actions">';
        if ($gsc_connected) {
            echo '<span class="aiseo-pill aiseo-pill--success"><span class="dashicons dashicons-yes"></span> ' . esc_html__('GSC Connected', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        } else {
            echo '<span class="aiseo-pill aiseo-pill--warning"><span class="dashicons dashicons-warning"></span> ' . esc_html__('GSC Disconnected', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '<span class="aiseo-pill"><span class="dashicons dashicons-admin-generic"></span> ' . sprintf(/* translators: %s: text */ esc_html__('Auto-apply: %s', 'ai-seo-autofix'), esc_html($auto_apply_label)) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '</div>';

        echo '<nav class="aiseo-tabs">';
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">' . esc_html__('Overview', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-fixes')) . '">' . esc_html__('Fix Log', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-growth')) . '">' . esc_html__('Growth', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Settings', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</nav>';

        $robots_alert = get_transient('aiseo_robots_alert');
        if ($robots_alert && is_array($robots_alert) && !empty($robots_alert['message'])) {
            echo '<div class="aiseo-banner aiseo-banner--danger">';
            echo '<span class="dashicons dashicons-shield-alt"></span>';
            echo '<strong>' . esc_html__('Robots.txt Alert:', 'ai-seo-autofix') . '</strong> ' . esc_html((string) $robots_alert['message']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-fixes&tab=robots')) . '">' . esc_html__('Review robots rules', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }

        $security_alert = get_transient('aiseo_security_alert');
        if ($security_alert && is_array($security_alert) && !empty($security_alert['message'])) {
            echo '<div class="aiseo-banner aiseo-banner--danger">';
            echo '<span class="dashicons dashicons-shield-alt"></span>';
            echo '<strong>' . esc_html__('Security Alert:', 'ai-seo-autofix') . '</strong> ' . esc_html((string) $security_alert['message']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            if (!empty($security_alert['samples']) && is_array($security_alert['samples'])) {
                $samples = array_values(array_filter($security_alert['samples']));
                $samples = array_slice($samples, 0, 5);
                if (!empty($samples)) {
                    $safe_samples = array();
                    foreach ($samples as $sample) {
                        $safe_samples[] = esc_html((string) $sample);
                    }
                    echo '<div class="aiseo-rec-note">' . esc_html__('Samples:', 'ai-seo-autofix') . ' ' . implode(' | ', $safe_samples) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                }
            }
            echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('Review issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }

        $feed_alert = get_transient('aiseo_feed_alert');
        if ($feed_alert && is_array($feed_alert) && !empty($feed_alert['message'])) {
            echo '<div class="aiseo-banner aiseo-banner--warning">';
            echo '<span class="dashicons dashicons-rss"></span>';
            echo '<strong>' . esc_html__('Feed Alert:', 'ai-seo-autofix') . '</strong> ' . esc_html((string) $feed_alert['message']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('View feed issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }

        if ($decay_count > 0) {
            echo '<div class="aiseo-banner aiseo-banner--warning">';
            echo '<span class="dashicons dashicons-warning"></span>';
            echo '<strong>' . esc_html__('Content Decay Alert:', 'ai-seo-autofix') . '</strong> ' . sprintf(/* translators: %d: number */ esc_html__('%d pages are losing traffic. Review and refresh now.', 'ai-seo-autofix'), esc_html((string) $decay_count)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('View issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }

        echo '<section id="aiseo-overview" class="aiseo-section">';
        echo '<div class="aiseo-stat-grid">';
        echo '<a class="aiseo-card aiseo-stat-card aiseo-card-link" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">';
        echo '<div class="aiseo-stat-label">' . esc_html__('Total Issues Detected', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-stat-value">' . esc_html((string) $total_issues) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-sparkline"></div>';
        echo '</a>';
        echo '<a class="aiseo-card aiseo-stat-card aiseo-card-link" href="' . esc_url(admin_url('admin.php?page=aiseo-fixes')) . '">';
        echo '<div class="aiseo-stat-label">' . esc_html__('Fixes Applied (AI)', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-stat-value">' . esc_html((string) $applied_count) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-sparkline"></div>';
        echo '</a>';
        echo '<div class="aiseo-card aiseo-stat-card">';
        echo '<div class="aiseo-stat-label">' . esc_html__('Avg. CTR Change', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-stat-value">' . esc_html($avg_ctr_change) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-sparkline"></div>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-stat-card">';
        echo '<div class="aiseo-stat-label">' . esc_html__('PSI Performance Score', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-stat-value">' . esc_html($psi_score) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-sparkline"></div>';
        echo '</div>';
        echo '</div>';

        if (!$gsc_connected) {
            echo '<div class="aiseo-card aiseo-cta">';
            echo '<div>';
            echo '<h3>' . esc_html__('Connect your Search Console', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Unlock automated fixes, striking distance insights, and CTR optimization.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
            if ($gsc_connect_url !== '') {
                echo '<a class="aiseo-btn aiseo-btn--primary aiseo-btn--pulse" href="' . esc_url($gsc_connect_url) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            } else {
                echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</div>';
        }

        echo '<div class="aiseo-card aiseo-progress">';
        echo '<div class="aiseo-progress-header">';
        echo '<span>' . esc_html__('Bulk Fix Progress', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span>' . sprintf(/* translators: %1$d: number, %2$d: number */ esc_html__('%1$d applied / %2$d pending', 'ai-seo-autofix'), (int) max(0, $applied_count), (int) max(0, $pending_count)) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        $progress_total = max(1, $applied_count + $pending_count);
        $progress_pct = min(100, (int) round(($applied_count / $progress_total) * 100));
        echo '<div class="aiseo-progress-bar"><span class="aiseo-progress-fill" data-progress="' . esc_attr((string) $progress_pct) . '"></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '</section>';

        echo '<section id="aiseo-fix-log" class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>' . esc_html__('Actionable Fix List', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-section-actions">';
        echo '<span class="aiseo-pill">' . sprintf(/* translators: %d: number */ esc_html__('Pending: %d', 'ai-seo-autofix'), (int) $pending_count) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($pending_count === 0 && !empty($actionable_issues)) {
            echo '<span class="aiseo-pill aiseo-pill--warning">' . sprintf(/* translators: %d: number */ esc_html__('Issues: %d', 'ai-seo-autofix'), (int) count($actionable_issues)) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('View all', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '</div>';

        echo '<div class="aiseo-card aiseo-table-card">';
        if (!empty($pending_fixes)) {
            echo '<table class="aiseo-table">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Error Type', 'ai-seo-autofix') . '</th><th>' . esc_html__('Affected URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('AI Recommendation', 'ai-seo-autofix') . '</th><th>' . esc_html__('Actions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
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
                echo '<td>' . $this->render_issue_badge($issue_type) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td><span class="aiseo-url">' . esc_html($issue_url !== '' ? $issue_url : '-') . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $action_snippet . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td class="aiseo-actions">';
                echo $this->action_form_button('aiseo_approve_fix', __('Approve', 'ai-seo-autofix'), (int) $fix->id, 'aiseo-btn aiseo-btn--success'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo $this->action_form_button('aiseo_reject_fix', __('Reject', 'ai-seo-autofix'), (int) $fix->id, 'aiseo-btn aiseo-btn--ghost'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</td>';
                echo '</tr>';
                $row_count += 1;
            }
            echo '</tbody></table>';
        } elseif (!empty($actionable_issues)) {
            echo '<table class="aiseo-table">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Error Type', 'ai-seo-autofix') . '</th><th>' . esc_html__('Affected URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('AI Recommendation', 'ai-seo-autofix') . '</th><th>' . esc_html__('Actions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</tr></thead><tbody>';
            $row_count = 0;
            foreach ($actionable_issues as $issue) {
                if ($row_count >= 8) {
                    break;
                }
                $issue_type = !empty($issue->issue_type) ? (string) $issue->issue_type : 'UNKNOWN';
                $issue_url = !empty($issue->url) ? (string) $issue->url : '-';
                $action_snippet = $this->format_issue_recommendation($issue);

                echo '<tr>';
                echo '<td>' . $this->render_issue_badge($issue_type) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td><span class="aiseo-url">' . esc_html($issue_url) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $action_snippet . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td class="aiseo-actions">';
                echo $this->issue_action_form('aiseo_llm_analyze_issue', __('Analyze', 'ai-seo-autofix'), (int) $issue->id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</td>';
                echo '</tr>';
                $row_count += 1;
            }
            echo '</tbody></table>';
        } else {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('All Good! Your site is healthy.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('No pending fixes right now. Keep an eye on GSC updates or run a fresh scan.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }
        echo '</div>';
        echo '</section>';

        echo '<section id="aiseo-growth" class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>' . esc_html__('Growth: Striking Distance Keywords', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-section-actions">';
        echo '<span class="aiseo-pill aiseo-pill--warning">' . esc_html__('Page 2 Opportunities', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($gsc_connected) {
            echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        } else {
            echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-table-card">';
        if (!empty($striking_issues)) {
            echo '<table class="aiseo-table">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Keyword', 'ai-seo-autofix') . '</th><th>' . esc_html__('Avg. Position', 'ai-seo-autofix') . '</th><th>' . esc_html__('Impressions', 'ai-seo-autofix') . '</th><th>' . esc_html__('URL', 'ai-seo-autofix') . '</th><th></th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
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
                echo '<td>' . esc_html($keyword) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html($position) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html($impressions) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td><span class="aiseo-url">' . esc_html($url) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $this->issue_action_form('aiseo_llm_analyze_issue', __('Boost Now', 'ai-seo-autofix'), (int) $issue->id) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr>';
                $count += 1;
            }
            echo '</tbody></table>';
        } elseif ($gsc_connected) {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Run a growth scan to fetch page 2 opportunities from Search Console.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        } else {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('Connect GSC to unlock Growth insights.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Striking distance keywords appear once Search Console is connected.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }
        echo '</div>';
        echo '</section>';

        echo '<section id="aiseo-settings" class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>' . esc_html__('Settings Snapshot', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="aiseo-link" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Manage settings', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<div class="aiseo-card aiseo-settings-card">';
        echo '<div class="aiseo-setting-row">';
        echo '<span>' . esc_html__('AI Auto-Apply', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span class="aiseo-toggle ' . ($auto_apply === '1' ? 'is-on' : '') . '"></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<div class="aiseo-setting-row">';
        echo '<span>' . esc_html__('Yoast Integration', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span class="aiseo-toggle ' . (isset($settings['yoast_integration']) && $settings['yoast_integration'] === '1' ? 'is-on' : '') . '"></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<div class="aiseo-setting-row">';
        echo '<span>' . esc_html__('GSC Connection', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span class="aiseo-status ' . ($gsc_connected ? 'is-ok' : 'is-bad') . '">' . esc_html($gsc_connected ? __('Connected', 'ai-seo-autofix') : __('Disconnected', 'ai-seo-autofix')) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '</div>';
        echo '</section>';

        if ($pending_count > 0) {
            echo '<div class="aiseo-fab">';
            echo $this->simple_action_button('aiseo_bulk_approve_fixes', __('Bulk Approve', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }

        echo '</div>';
        $this->render_onboarding($gsc_connected, $gsc_connect_url);
    }

    public function maybe_start_onboarding() {
        if (!is_admin() || wp_doing_ajax() || wp_doing_cron() || is_network_admin()) {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }
        if (get_transient('aiseo_start_onboarding') !== '1') {
            return;
        }
        delete_transient('aiseo_start_onboarding');
        if ($this->gsc_is_connected()) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $setup = isset($_GET['aiseo_setup']) ? sanitize_text_field(wp_unslash($_GET['aiseo_setup'])) : '';
        if ($page === 'aiseo-dashboard' && $setup === '1') {
            return;
        }
        wp_safe_redirect(admin_url('admin.php?page=aiseo-dashboard&aiseo_setup=1'));
        exit;
    }

    public function render_setup_notice() {
        if (!current_user_can('manage_options') || $this->gsc_is_connected()) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $setup = isset($_GET['aiseo_setup']) ? sanitize_text_field(wp_unslash($_GET['aiseo_setup'])) : '';
        if ($page === 'aiseo-dashboard' && $setup === '1') {
            return;
        }
        $url = admin_url('admin.php?page=aiseo-dashboard&aiseo_setup=1');
        echo '<div class="notice notice-info aiseo-setup-notice"><p>';
        echo $this->logo_markup(20); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<strong>' . esc_html__('AISEO setup is waiting.', 'ai-seo-autofix') . '</strong> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo esc_html__('Connect Google Search Console to start reading queries, pages, and indexing data.', 'ai-seo-autofix') . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="button button-primary" href="' . esc_url($url) . '">' . esc_html__('Start setup', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</p></div>';
    }

    public function handle_skip_onboarding() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_skip_onboarding');
        wp_safe_redirect(admin_url('admin.php?page=aiseo-dashboard'));
        exit;
    }

    public function print_logo_styles() {
        $plugin = plugin_basename(AISEO_AUTOFIX_PATH . 'ai-seo-autofix.php');
        echo '<style id="aiseo-logo-styles">';
        echo '#adminmenu #toplevel_page_aiseo-dashboard .wp-menu-image img{width:20px;height:20px;padding:7px 0 0;opacity:1;object-fit:cover;border-radius:4px;}';
        echo 'tr[data-plugin="' . esc_attr($plugin) . '"] .plugin-title strong{display:inline-flex;align-items:center;gap:8px;}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo 'tr[data-plugin="' . esc_attr($plugin) . '"] .plugin-title strong::before{content:"";width:28px;height:28px;border-radius:6px;background:url(' . esc_url(AISEO_AUTOFIX_URL . 'assets/logo.png') . ') center/cover no-repeat;}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '.aiseo-setup-notice .aiseo-logo{width:20px;height:20px;border-radius:4px;vertical-align:text-bottom;margin-right:6px;}';
        echo '</style>';
    }

    private function render_heading($title, $subtitle) {
        echo '<div class="aiseo-title-block">';
        echo $this->logo_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-title-copy">';
        echo '<h1>' . esc_html($title) . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p>' . esc_html($subtitle) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div></div>';
    }

    private function logo_markup($size = 48) {
        $size = max(16, (int) $size);
        $class = $size <= 24 ? 'aiseo-logo aiseo-logo--small' : 'aiseo-logo';
        return '<img class="' . esc_attr($class) . '" src="' . esc_url(AISEO_AUTOFIX_URL . 'assets/logo.png') . '" width="' . $size . '" height="' . $size . '" alt="' . esc_attr__('AISEO', 'ai-seo-autofix') . '">';
    }

    private function gsc_is_connected() {
        $tokens = (new AISEO_Auth())->get_tokens();
        return !empty($tokens['access_token']);
    }

    private function render_onboarding($connected, $connect_url) {
        $setup = isset($_GET['aiseo_setup']) ? sanitize_text_field(wp_unslash($_GET['aiseo_setup'])) : '';
        if ($connected || $setup !== '1') {
            return;
        }
        $skip = wp_nonce_url(admin_url('admin-post.php?action=aiseo_skip_onboarding'), 'aiseo_skip_onboarding');
        echo '<div class="aiseo-onboarding" role="dialog" aria-modal="true" aria-labelledby="aiseo-onboarding-title">';
        echo '<div class="aiseo-onboarding-card">';
        echo $this->logo_markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p class="aiseo-onboarding-kicker">' . esc_html__('AISEO setup', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<h2 id="aiseo-onboarding-title">' . esc_html__('Connect Search Console', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p>' . esc_html__('AISEO uses your own Search Console property to find queries, pages, and indexing issues. Google asks for that access once. No separate Google Cloud app is required.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-onboarding-actions">';
        if ($connect_url !== '') {
            echo '<a class="button button-primary button-hero" href="' . esc_url($connect_url) . '">' . esc_html__('Connect Google Search Console', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        } else {
            echo '<p class="aiseo-text-danger">' . esc_html__('Search Console connect requires an HTTPS site.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '<a class="button button-link" href="' . esc_url($skip) . '">' . esc_html__('Skip for now', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<p class="aiseo-onboarding-note">' . esc_html__('If you skip, a notice stays in wp-admin with Start setup until Search Console is connected.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div></div>';
    }

    public function render_issues() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $issues = $this->db->get_recent_issues(80);
        $all_issues = $issues;
        $filter = isset($_GET['filter']) ? sanitize_key((string) $_GET['filter']) : 'all';
        $quick_wins = 0;
        $decay = 0;
        $quick_win_types = array(
            'STRIKING_DISTANCE_OPTIMIZATION',
            'STRIKING_DISTANCE',
            'STRIKING_DISTANCE_TITLE_FIX',
            'STRIKING_DISTANCE_INTRO_FIX',
            'STRIKING_DISTANCE_DEPTH_BOOST',
            'SD_MISSING_IN_TITLE',
            'SD_MISSING_IN_INTRO',
            'SD_CONTENT_DEPTH'
        );
        foreach ($issues as $issue) {
            $type = strtoupper((string) $issue->issue_type);
            if (in_array($type, $quick_win_types, true)) {
                $quick_wins += 1;
            }
            if ($type === 'CONTENT_DECAY') {
                $decay += 1;
            }
        }

        if ($filter === 'quick-wins') {
            $issues = array_values(array_filter($issues, function ($issue) {
                $type = strtoupper((string) $issue->issue_type);
                return in_array($type, array(
                    'STRIKING_DISTANCE_OPTIMIZATION',
                    'STRIKING_DISTANCE',
                    'STRIKING_DISTANCE_TITLE_FIX',
                    'STRIKING_DISTANCE_INTRO_FIX',
                    'STRIKING_DISTANCE_DEPTH_BOOST',
                    'SD_MISSING_IN_TITLE',
                    'SD_MISSING_IN_INTRO',
                    'SD_CONTENT_DEPTH'
                ), true);
            }));
        } elseif ($filter === 'decay') {
            $issues = array_values(array_filter($issues, function ($issue) {
                return strtoupper((string) $issue->issue_type) === 'CONTENT_DECAY';
            }));
        }

        $safe_count = 0;
        if ($this->fix_engine && method_exists($this->fix_engine, 'is_safe_type')) {
            foreach ((array) $all_issues as $issue) {
                $status = !empty($issue->status) ? (string) $issue->status : '';
                if ($status !== '' && !in_array($status, array('new', 'open', 'pending'), true)) {
                    continue;
                }
                $issue_data = array(
                    'id' => isset($issue->id) ? (int) $issue->id : 0,
                    'issue_type' => isset($issue->issue_type) ? (string) $issue->issue_type : '',
                    'url' => isset($issue->url) ? (string) $issue->url : '',
                    'status' => $status,
                    'evidence_json' => isset($issue->evidence_json) ? (string) $issue->evidence_json : ''
                );
                if ($this->fix_engine->is_safe_type($issue_data['issue_type'], $issue_data, false)) {
                    $safe_count += 1;
                }
            }
        }

        echo '<div class="wrap aiseo-dashboard">';
        echo '<hr class="wp-header-end">';
        echo '<div class="aiseo-header">';
        echo $this->render_heading(__('Issues', 'ai-seo-autofix'), __('All GSC and AI-detected site health issues.', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<nav class="aiseo-tabs">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">' . esc_html__('Overview', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('Issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-fixes')) . '">' . esc_html__('Fix Log', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-growth')) . '">' . esc_html__('Growth', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Settings', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</nav>';

        echo '<div class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>' . esc_html__('Filters', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<div class="aiseo-filter-row">';
        echo '<a class="aiseo-pill ' . ($filter === 'all' ? 'aiseo-pill--success' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('All Issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="aiseo-pill ' . ($filter === 'quick-wins' ? 'aiseo-pill--warning' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-issues&filter=quick-wins')) . '">' . sprintf(/* translators: %d: number */ esc_html__('Quick Wins (%d)', 'ai-seo-autofix'), (int) $quick_wins) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="aiseo-pill ' . ($filter === 'decay' ? 'aiseo-pill--warning' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-issues&filter=decay')) . '">' . sprintf(/* translators: %d: number */ esc_html__('Content Decay (%d)', 'ai-seo-autofix'), (int) $decay) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '</div>';

        $bulk_nonce = wp_create_nonce('aiseo_bulk_fix_safe');
        $quick_nonce = wp_create_nonce('aiseo_quick_optimize');
        $bulk_disabled = $safe_count === 0 ? 'disabled' : '';
        echo '<div class="aiseo-inline-actions">';
        echo '<button type="button" class="aiseo-btn aiseo-btn--primary aiseo-bulk-fix-btn" data-nonce="' . esc_attr($bulk_nonce) . '" data-count="' . esc_attr((string) $safe_count) . '" ' . $bulk_disabled . '>' . esc_html__('Fix All Safe Issues', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<span class="aiseo-pill">' . sprintf(/* translators: %d: number */ esc_html__('Fix %d Safe Issues', 'ai-seo-autofix'), (int) $safe_count) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<div class="aiseo-progress aiseo-bulk-progress" style="display:none;">';
        echo '<div class="aiseo-progress-header"><span>' . esc_html__('Processing safe fixes...', 'ai-seo-autofix') . '</span><span class="aiseo-bulk-progress-text">0%</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-progress-bar"><span class="aiseo-progress-fill" data-progress="0"></span></div>';
        echo '</div>';
        echo '<div class="aiseo-bulk-notice"></div>';

        $notice = get_transient('aiseo_llm_issue_notice');
        if ($notice && is_array($notice)) {
            delete_transient('aiseo_llm_issue_notice');
            $notice_class = !empty($notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($notice['message']) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '<div class="aiseo-card aiseo-table-card">';
        echo '<table class="aiseo-table"><thead><tr>';
        echo '<th>' . esc_html__('Error Type', 'ai-seo-autofix') . '</th><th>' . esc_html__('URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('AI Recommendation', 'ai-seo-autofix') . '</th><th>' . esc_html__('Impact', 'ai-seo-autofix') . '</th><th>' . esc_html__('Status', 'ai-seo-autofix') . '</th><th>' . esc_html__('Actions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</tr></thead><tbody>';
        if (!empty($issues)) {
            foreach ($issues as $issue) {
                $evidence = array();
                if (!empty($issue->evidence_json)) {
                    $evidence = AISEO_Utils::json_decode($issue->evidence_json);
                }
                $impact = isset($evidence['impact_score']) ? (int) $evidence['impact_score'] : 0;
                $llm_analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;

                $actions = $this->issue_action_form('aiseo_llm_analyze_issue', __('AI Analyze', 'ai-seo-autofix'), (int) $issue->id);
                $pending_fix = null;
                $recommended_fix = !empty($issue->recommended_fix_type) ? strtoupper((string) $issue->recommended_fix_type) : '';
                $issue_type_key = !empty($issue->issue_type) ? strtoupper((string) $issue->issue_type) : '';
                $resolved_fix = $this->infer_recommended_fix_type($issue_type_key, $recommended_fix);
                if ($resolved_fix !== '' && $resolved_fix !== $recommended_fix) {
                    $recommended_fix = $resolved_fix;
                    if ($this->db) {
                        $this->db->update_issue((int) $issue->id, array('recommended_fix_type' => $recommended_fix));
                    }
                }
                if ($recommended_fix !== '' && $recommended_fix !== 'NO_ACTION' && $this->db) {
                    $pending_fix = $this->db->get_fix_for_issue_type((int) $issue->id, $recommended_fix, 'pending');
                    if (!$pending_fix) {
                        $pending_fix = $this->db->get_fix_for_issue_type((int) $issue->id, $recommended_fix, 'approved');
                    }
                    if (!$pending_fix && $this->maybe_queue_schema_fix_from_evidence($issue, $evidence, $recommended_fix)) {
                        $pending_fix = $this->db->get_fix_for_issue_type((int) $issue->id, $recommended_fix, 'pending');
                    }
                }
                if ($pending_fix && !empty($pending_fix['id'])) {
                    $actions .= $this->action_form_button('aiseo_apply_fix', __('Apply Fix', 'ai-seo-autofix'), (int) $pending_fix['id'], 'aiseo-btn aiseo-btn--primary');
                } elseif ($this->llm_fix_ready($llm_analysis) && $this->issue_engine && method_exists($this->issue_engine, 'extract_fix_from_analysis')) {
                    $fix_data = $this->issue_engine->extract_fix_from_analysis($llm_analysis, isset($issue->url) ? (string) $issue->url : '');
                    if (!empty($fix_data)) {
                        $actions .= $this->issue_action_form('aiseo_llm_apply_fix', __('Apply Fix', 'ai-seo-autofix'), (int) $issue->id);
                    } elseif ($this->llm_root_power_enabled()) {
                        $actions .= $this->issue_action_form('aiseo_llm_root_apply_fix', __('Apply Now', 'ai-seo-autofix'), (int) $issue->id);
                    }
                }
                if (in_array($issue_type_key, array('OPPORTUNITY_LOW_CTR', 'CTR_OPTIMIZATION_NEEDED'), true)) {
                    $actions .= '<button type="button" class="aiseo-btn aiseo-btn--primary aiseo-quick-optimize-btn" data-issue-id="' . esc_attr((string) $issue->id) . '" data-nonce="' . esc_attr($quick_nonce) . '">' . esc_html__('Optimize', 'ai-seo-autofix') . '</button>';
                }

                echo '<tr>';
                echo '<td>' . $this->render_issue_badge((string) $issue->issue_type) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td><span class="aiseo-url">' . esc_html((string) $issue->url) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $this->format_issue_recommendation($issue) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html($impact > 0 ? (string) $impact : '-') . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $this->render_status_badge((string) $issue->status) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td class="aiseo-actions">' . $actions . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="6">';
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('Great job! No SEO issues found.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div></div>';
        $this->render_quick_optimize_modal(wp_create_nonce('aiseo_quick_apply_fix'));
    }

    public function render_fixes() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $tab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : 'fix-log';
        if (!in_array($tab, array('fix-log', 'robots'), true)) {
            $tab = 'fix-log';
        }

        echo '<div class="wrap aiseo-dashboard">';
        echo '<hr class="wp-header-end">';
        echo '<div class="aiseo-header">';
        echo $this->render_heading(__('Fix Log', 'ai-seo-autofix'), __('Track applied, pending, and failed fixes.', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<nav class="aiseo-tabs">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">' . esc_html__('Overview', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('Issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-fixes&tab=fix-log')) . '">' . esc_html__('Fix Log', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-growth')) . '">' . esc_html__('Growth', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Settings', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</nav>';

        echo '<div class="aiseo-subtabs">';
        echo '<a class="' . ($tab === 'fix-log' ? 'is-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-fixes&tab=fix-log')) . '">' . esc_html__('Fix Log', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="' . ($tab === 'robots' ? 'is-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-fixes&tab=robots')) . '">' . esc_html__('Robots.txt Health', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';

        if ($tab === 'robots') {
            $this->render_robots_health_tab();
            echo '</div>';
            return;
        }

        $fixes = $this->db->get_recent_fixes(120);
        $internal_link_fixes = array();
        $standard_fixes = array();
        foreach ($fixes as $fix) {
            $fix_type = isset($fix->fix_type) ? (string) $fix->fix_type : '';
            if ($fix_type === 'INTERNAL_LINK_UPDATE') {
                $internal_link_fixes[] = $fix;
            } else {
                $standard_fixes[] = $fix;
            }
        }
        $pending_count = $this->db->count_fixes_by_status('pending');
        if ($pending_count > 0) {
            echo '<div class="aiseo-banner aiseo-banner--warning">';
            echo '<span class="dashicons dashicons-warning"></span>';
            echo '<strong>' . esc_html__('Pending fixes:', 'ai-seo-autofix') . '</strong> ' . sprintf(/* translators: %d: number */ esc_html__('%d awaiting review.', 'ai-seo-autofix'), (int) $pending_count); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo $this->simple_action_button('aiseo_bulk_approve_fixes', __('Bulk Approve', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }
        echo '<div class="aiseo-card aiseo-table-card">';
        echo '<table class="aiseo-table"><thead><tr>';
        echo '<th>' . esc_html__('Fix Type', 'ai-seo-autofix') . '</th><th>' . esc_html__('URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('Recommendation', 'ai-seo-autofix') . '</th><th>' . esc_html__('Status', 'ai-seo-autofix') . '</th><th>' . esc_html__('Created', 'ai-seo-autofix') . '</th><th>' . esc_html__('Actions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</tr></thead><tbody>';
        if (!empty($standard_fixes)) {
            foreach ($standard_fixes as $fix) {
                $issue = $this->db->get_issue((int) $fix->issue_id);
                $recommendation = $this->format_fix_recommendation($fix, $issue);
                echo '<tr>';
                echo '<td>' . $this->render_status_badge((string) $fix->fix_type) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td><span class="aiseo-url">' . esc_html((string) $fix->url) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $recommendation . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $this->render_status_badge((string) $fix->status) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html((string) $fix->created_at) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td class="aiseo-actions">' . $this->render_fix_actions($fix) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="6">';
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Fixes will appear here after approvals.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div></div>';

        echo '<section class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>' . esc_html__('Internal Link Updates', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-section-actions">';
        echo '<span class="aiseo-pill">' . sprintf(/* translators: %d: number */ esc_html__('%d updates', 'ai-seo-autofix'), (int) count($internal_link_fixes)) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-table-card">';
        if (!empty($internal_link_fixes)) {
            echo '<table class="aiseo-table">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Source URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('Target URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('Posts Updated', 'ai-seo-autofix') . '</th><th>' . esc_html__('Status', 'ai-seo-autofix') . '</th><th>' . esc_html__('Created', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</tr></thead><tbody>';
            foreach ($internal_link_fixes as $fix) {
                $action = AISEO_Utils::json_decode(isset($fix->action_json) ? $fix->action_json : '');
                $source = isset($action['target_url']) ? (string) $action['target_url'] : (isset($fix->url) ? (string) $fix->url : '');
                $target = isset($action['redirect_target']) ? (string) $action['redirect_target'] : '';
                $count = isset($action['updated_posts']) ? (int) $action['updated_posts'] : 0;
                echo '<tr>';
                echo '<td><span class="aiseo-url">' . esc_html($source !== '' ? $source : '-') . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td><span class="aiseo-url">' . esc_html($target !== '' ? $target : '-') . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html($count > 0 ? (string) $count : '-') . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . $this->render_status_badge((string) $fix->status) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html((string) $fix->created_at) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Internal link updates will appear here after fixes run.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }
        echo '</div>';
        echo '</section>';
    }

    private function render_robots_health_tab() {
        $gsc_auth = new AISEO_Auth();
        $gsc_tokens = $gsc_auth->get_tokens();
        $gsc_connected = !empty($gsc_tokens['access_token']);
        $external_allowed = AISEO_Utils::external_requests_allowed();

        $notice = get_transient('aiseo_robots_notice');
        if ($notice && is_array($notice)) {
            delete_transient('aiseo_robots_notice');
            $notice_class = !empty($notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($notice['message']) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }

        $robots_alert = get_transient('aiseo_robots_alert');
        if ($robots_alert && is_array($robots_alert) && !empty($robots_alert['message'])) {
            echo '<div class="aiseo-banner aiseo-banner--danger">';
            echo '<span class="dashicons dashicons-shield-alt"></span>';
            echo '<strong>' . esc_html__('Robots.txt Alert:', 'ai-seo-autofix') . '</strong> ' . esc_html((string) $robots_alert['message']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }

        if (!$external_allowed) {
            echo '<div class="aiseo-banner aiseo-banner--warning">';
            echo '<span class="dashicons dashicons-warning"></span>';
            echo '<strong>' . esc_html__('External requests are disabled:', 'ai-seo-autofix') . '</strong> '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo esc_html__('Enable external requests in Settings to scan robots.txt.', 'ai-seo-autofix'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }

        $issues = $this->db->get_recent_issues(120);
        $robots_issues = array();
        foreach ($issues as $issue) {
            $status = !empty($issue->status) ? (string) $issue->status : '';
            if ($status !== '' && !in_array($status, array('new', 'open', 'pending'), true)) {
                continue;
            }
            if (!empty($issue->issue_type) && strtoupper((string) $issue->issue_type) === 'ROBOTS_TXT_BLOCKED') {
                $robots_issues[] = $issue;
            }
        }

        echo '<section class="aiseo-section">';
        echo '<div class="aiseo-section-header">';
        echo '<h2>' . esc_html__('Robots.txt Health', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-section-actions">';
        echo '<span class="aiseo-pill aiseo-pill--warning">' . esc_html__('Blocked URLs', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($gsc_connected) {
            echo $this->simple_action_button('aiseo_run_robots_scan', __('Run Robots Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        } else {
            echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-card aiseo-table-card">';
        if (!empty($robots_issues)) {
            echo '<table class="aiseo-table">';
            echo '<thead><tr>';
            echo '<th>' . esc_html__('Blocked URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('Matching Rule', 'ai-seo-autofix') . '</th><th>' . esc_html__('AI Suggestion', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</tr></thead><tbody>';
            foreach ($robots_issues as $issue) {
                $evidence = !empty($issue->evidence_json) ? AISEO_Utils::json_decode($issue->evidence_json) : array();
                if (!is_array($evidence)) {
                    $evidence = array();
                }
                $blocked_url = isset($evidence['blocked_url']) ? (string) $evidence['blocked_url'] : (isset($issue->url) ? (string) $issue->url : '');
                $rule_match = isset($evidence['rule_match']) ? (string) $evidence['rule_match'] : '';
                $rule_text = isset($evidence['rule_text']) ? (string) $evidence['rule_text'] : '';
                $user_agent = isset($evidence['user_agent']) ? (string) $evidence['user_agent'] : '';
                $suggestion = isset($evidence['ai_suggestion']) ? (string) $evidence['ai_suggestion'] : '';
                if ($suggestion === '' && isset($evidence['human_explanation'])) {
                    $suggestion = (string) $evidence['human_explanation'];
                }
                if ($rule_match === '' && $rule_text !== '') {
                    $rule_match = $rule_text;
                }

                echo '<tr>';
                echo '<td><span class="aiseo-url">' . esc_html($blocked_url !== '' ? $blocked_url : '-') . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>';
                if ($rule_match !== '') {
                    echo '<div class="aiseo-rec">' . esc_html($rule_match) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                } else {
                    echo '<div class="aiseo-rec">' . esc_html__('No matching rule found.', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                }
                if ($user_agent !== '') {
                    echo '<div class="aiseo-rec-note">' . sprintf(/* translators: %s: text */ esc_html__('User-agent: %s', 'ai-seo-autofix'), esc_html($user_agent)) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                }
                echo '</td>';
                echo '<td>' . esc_html($suggestion !== '' ? $suggestion : __('Review robots.txt rules for this URL.', 'ai-seo-autofix')) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr>';
            }
            echo '</tbody></table>';
        } elseif ($gsc_connected) {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('No robots.txt conflicts detected yet.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Run a scan to fetch blocked URLs from Search Console.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo $this->simple_action_button('aiseo_run_robots_scan', __('Run Robots Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        } else {
            echo '<div class="aiseo-empty">';
            echo '<div class="aiseo-empty-illustration"></div>';
            echo '<h3>' . esc_html__('Connect GSC to view robots.txt conflicts.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Blocked URLs appear once Search Console is connected.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }
        echo '</div>';
        echo '</section>';
    }

    public function render_growth() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $issues = method_exists($this->db, 'get_open_issues') ? $this->db->get_open_issues(500) : $this->db->get_recent_issues(300);
        $striking_issues = array();
        $map_issues = array();
        $gap_issues = array();
        $low_ctr_issues = array();
        $gap_issue_types = array('MISSING_CONTENT_GAP', 'OPPORTUNITY_CONTENT_GAP');
        $striking_issue_types = array(
            'STRIKING_DISTANCE',
            'STRIKING_DISTANCE_TITLE_FIX',
            'STRIKING_DISTANCE_INTRO_FIX',
            'STRIKING_DISTANCE_DEPTH_BOOST',
            'SD_MISSING_IN_TITLE',
            'SD_MISSING_IN_INTRO',
            'SD_CONTENT_DEPTH'
        );
        $map_issue_types = array(
            'STRIKING_DISTANCE_OPTIMIZATION',
            'STRIKING_DISTANCE',
            'STRIKING_DISTANCE_TITLE_FIX',
            'STRIKING_DISTANCE_INTRO_FIX',
            'STRIKING_DISTANCE_DEPTH_BOOST',
            'SD_MISSING_IN_TITLE',
            'SD_MISSING_IN_INTRO',
            'SD_CONTENT_DEPTH'
        );
        foreach ($issues as $issue) {
            $status = !empty($issue->status) ? (string) $issue->status : '';
            if ($status !== '' && !in_array($status, array('new', 'open', 'pending'), true)) {
                continue;
            }
            $issue_type = !empty($issue->issue_type) ? strtoupper((string) $issue->issue_type) : '';
            if ($issue_type !== '' && in_array($issue_type, $striking_issue_types, true)) {
                $striking_issues[] = $issue;
            }
            if ($issue_type !== '' && in_array($issue_type, $map_issue_types, true)) {
                $map_issues[] = $issue;
            }
            if ($issue_type !== '' && in_array($issue_type, $gap_issue_types, true)) {
                $gap_issues[] = $issue;
            }
            if ($issue_type !== '' && in_array($issue_type, array('OPPORTUNITY_LOW_CTR', 'CTR_OPTIMIZATION_NEEDED'), true)) {
                $low_ctr_issues[] = $issue;
            }
        }

        $gsc_auth = new AISEO_Auth();
        $gsc_tokens = $gsc_auth->get_tokens();
        $gsc_connected = !empty($gsc_tokens['access_token']);

        echo '<div class="wrap aiseo-dashboard">';
        echo '<hr class="wp-header-end">';
        echo '<div class="aiseo-header">';
        echo $this->render_heading(__('Growth', 'ai-seo-autofix'), __('Page 2 opportunities and quick wins from Search Console.', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        $tab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : 'striking';
        if (!in_array($tab, array('striking', 'opportunities', 'map', 'low-ctr'), true)) {
            $tab = 'striking';
        }

        echo '<nav class="aiseo-tabs">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">' . esc_html__('Overview', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('Issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-fixes')) . '">' . esc_html__('Fix Log', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-growth')) . '">' . esc_html__('Growth', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Settings', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</nav>';

        echo '<div class="aiseo-subtabs">';
        echo '<a class="' . ($tab === 'striking' ? 'is-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-growth&tab=striking')) . '">' . esc_html__('Striking Distance', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="' . ($tab === 'opportunities' ? 'is-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-growth&tab=opportunities')) . '">' . esc_html__('Content Opportunities', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="' . ($tab === 'map' ? 'is-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-growth&tab=map')) . '">' . esc_html__('Opportunity Map', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="' . ($tab === 'low-ctr' ? 'is-active' : '') . '" href="' . esc_url(admin_url('admin.php?page=aiseo-growth&tab=low-ctr')) . '">' . esc_html__('Low CTR Fixer', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';

        $notice = get_transient('aiseo_growth_notice');
        if ($notice && is_array($notice)) {
            delete_transient('aiseo_growth_notice');
            $notice_class = !empty($notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($notice['message']) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }

        $quick_apply_nonce = wp_create_nonce('aiseo_quick_apply_fix');
        $quick_optimize_nonce = wp_create_nonce('aiseo_quick_optimize');

        if ($tab === 'opportunities') {
            $gap_nonce = wp_create_nonce('aiseo_generate_gap_content');
            $insert_nonce = wp_create_nonce('aiseo_insert_gap_content');
            echo '<section class="aiseo-section">';
            echo '<div class="aiseo-section-header">';
            echo '<h2>' . esc_html__('Content Opportunities', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-section-actions">';
            echo '<span class="aiseo-pill aiseo-pill--success">' . esc_html__('Missing Keywords', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            if ($gsc_connected) {
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            } else {
                echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</div>';
            echo '</div>';
            echo '<div class="aiseo-card aiseo-table-card">';
            if (!empty($gap_issues)) {
                echo '<table class="aiseo-table">';
                echo '<thead><tr>';
                echo '<th>' . esc_html__('Missing Keyword', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('Impressions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('Avg. Position', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('URL', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('Action', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr></thead><tbody>';
                foreach ($gap_issues as $issue) {
                    $evidence = !empty($issue->evidence_json) ? AISEO_Utils::json_decode($issue->evidence_json) : array();
                    $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '-';
                    $impressions = isset($evidence['impressions_28d']) ? number_format((float) $evidence['impressions_28d']) : '-';
                    $position = isset($evidence['avg_position']) ? number_format((float) $evidence['avg_position'], 1) : '-';
                    $url = isset($issue->url) ? (string) $issue->url : '-';
                    echo '<tr>';
                    echo '<td>' . esc_html($keyword) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td>' . esc_html($impressions) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td>' . esc_html($position) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td><span class="aiseo-url">' . esc_html($url) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td><button type="button" class="aiseo-btn aiseo-btn--primary aiseo-gap-fill-btn" data-issue-id="' . esc_attr((string) $issue->id) . '" data-nonce="' . esc_attr($gap_nonce) . '">' . esc_html__('Auto-Fill Content', 'ai-seo-autofix') . '</button></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '</tr>';
                }
                echo '</tbody></table>';
            } elseif ($gsc_connected) {
                echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<p>' . esc_html__('Run a growth scan to detect content gaps from GSC queries.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</div>';
            } else {
                echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Connect GSC to unlock Content Opportunities.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<p>' . esc_html__('Content gaps appear once Search Console is connected.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</div>';
            }
            echo '</div>';

            echo '<div class="aiseo-modal" id="aiseo-gap-modal" data-insert-nonce="' . esc_attr($insert_nonce) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-modal-backdrop"></div>';
            echo '<div class="aiseo-modal-content">';
            echo '<button type="button" class="aiseo-modal-close" aria-label="' . esc_attr__('Close', 'ai-seo-autofix') . '">&times;</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<h3>' . esc_html__('AI Gap Fill Suggestion', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-modal-body">';
            echo '<div class="aiseo-gap-field"><strong>' . esc_html__('Heading', 'ai-seo-autofix') . '</strong><div class="aiseo-gap-heading"></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-gap-field"><strong>' . esc_html__('Content', 'ai-seo-autofix') . '</strong><textarea class="aiseo-gap-content" readonly></textarea></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-gap-field"><strong>' . esc_html__('Insertion Point', 'ai-seo-autofix') . '</strong><div class="aiseo-gap-insertion"></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-modal-status"></div>';
            echo '</div>';
            echo '<div class="aiseo-modal-actions">';
            echo '<button type="button" class="aiseo-btn aiseo-btn--primary aiseo-gap-insert-btn">' . esc_html__('Insert', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<button type="button" class="aiseo-btn aiseo-btn--ghost aiseo-gap-copy-btn">' . esc_html__('Copy', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<button type="button" class="aiseo-btn aiseo-btn--ghost aiseo-modal-close">' . esc_html__('Close', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
            echo '</div>';
            echo '</div>';
            echo '</section>';
        } elseif ($tab === 'map') {
            echo '<section class="aiseo-section">';
            echo '<div class="aiseo-section-header">';
            echo '<h2>' . esc_html__('Quick Win: Push to Page 1', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-section-actions">';
            echo '<span class="aiseo-pill aiseo-pill--success">' . esc_html__('Position 10-30', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            if ($gsc_connected) {
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            } else {
                echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</div>';
            echo '</div>';

            $map_seen = array();
            if (!empty($map_issues)) {
                echo '<div class="aiseo-opportunity-grid">';
                foreach ($map_issues as $issue) {
                    $evidence = !empty($issue->evidence_json) ? AISEO_Utils::json_decode($issue->evidence_json) : array();
                    $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '-';
                    $position = isset($evidence['avg_position']) ? number_format((float) $evidence['avg_position'], 1) : '-';
                    $impressions = isset($evidence['impressions_28d']) ? (float) $evidence['impressions_28d'] : 0.0;
                    $url = isset($issue->url) ? (string) $issue->url : '-';
                    $map_key = strtolower($keyword . '|' . $url);
                    if (isset($map_seen[$map_key])) {
                        continue;
                    }
                    $map_seen[$map_key] = true;
                    $traffic_label = __('Low', 'ai-seo-autofix');
                    if ($impressions >= 200) {
                        $traffic_label = __('High', 'ai-seo-autofix');
                    } elseif ($impressions >= 100) {
                        $traffic_label = __('Medium', 'ai-seo-autofix');
                    }

                    echo '<div class="aiseo-card aiseo-opportunity-card">';
                    echo '<div class="aiseo-opportunity-top">';
                    echo '<div class="aiseo-opportunity-query">' . esc_html($keyword) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<span class="aiseo-badge aiseo-badge--success">' . esc_html__('Page 2/3', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '</div>';
                    echo '<div class="aiseo-opportunity-meta">';
                    echo '<span>' . sprintf(/* translators: %s: text */ esc_html__('Position: %s', 'ai-seo-autofix'), esc_html($position)) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<span>' . sprintf(/* translators: %s: text */ esc_html__('Potential Traffic: %s', 'ai-seo-autofix'), esc_html($traffic_label)) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '</div>';
                    echo '<div class="aiseo-opportunity-url">' . esc_html($url) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<div class="aiseo-opportunity-actions">';
                    echo '<button type="button" class="aiseo-btn aiseo-btn--primary aiseo-quick-optimize-btn" data-issue-id="' . esc_attr((string) $issue->id) . '" data-nonce="' . esc_attr($quick_optimize_nonce) . '">' . esc_html__('Optimize Now', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '</div>';
                    echo '</div>';
                }
                echo '</div>';
            } elseif ($gsc_connected) {
                echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<p>' . esc_html__('Run a growth scan to fetch new page 2/3 opportunities.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</div>';
            } else {
                echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Connect GSC to unlock Growth insights.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<p>' . esc_html__('Opportunity map appears once Search Console is connected.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</div>';
            }

            echo '</section>';
        } elseif ($tab === 'low-ctr') {
            $bulk_ctr_nonce = wp_create_nonce('aiseo_bulk_optimize_low_ctr');
            $low_ctr_count = count($low_ctr_issues);
            echo '<section class="aiseo-section">';
            echo '<div class="aiseo-section-header">';
            echo '<h2>' . esc_html__('Low CTR Fixer', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-section-actions">';
            echo '<span class="aiseo-pill aiseo-pill--warning">' . esc_html__('CTR < 1.5%', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            if ($gsc_connected) {
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            } else {
                echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</div>';
            echo '</div>';

            echo '<div class="aiseo-inline-actions">';
            echo '<button type="button" class="aiseo-btn aiseo-btn--primary aiseo-bulk-ctr-btn" data-nonce="' . esc_attr($bulk_ctr_nonce) . '" data-count="' . esc_attr((string) $low_ctr_count) . '" ' . ($low_ctr_count === 0 ? 'disabled' : '') . '>' . esc_html__('Bulk Optimize Low CTR', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<span class="aiseo-pill">' . sprintf(/* translators: %d: number */ esc_html__('Optimize %d Issues', 'ai-seo-autofix'), (int) $low_ctr_count) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
            echo '<div class="aiseo-progress aiseo-ctr-progress" style="display:none;">';
            echo '<div class="aiseo-progress-header"><span>' . esc_html__('Generating CTR optimizations...', 'ai-seo-autofix') . '</span><span class="aiseo-ctr-progress-text">0%</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-progress-bar"><span class="aiseo-progress-fill" data-progress="0"></span></div>';
            echo '</div>';
            echo '<div class="aiseo-ctr-notice"></div>';

            echo '<div class="aiseo-card aiseo-table-card">';
            if (!empty($low_ctr_issues)) {
                echo '<table class="aiseo-table">';
                echo '<thead><tr>';
                echo '<th>' . esc_html__('Keyword', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('CTR', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('Impressions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('Avg. Position', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('URL', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<th>' . esc_html__('Actions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr></thead><tbody>';
                foreach ($low_ctr_issues as $issue) {
                    $evidence = !empty($issue->evidence_json) ? AISEO_Utils::json_decode($issue->evidence_json) : array();
                    $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '-';
                    $ctr = isset($evidence['ctr']) ? (float) $evidence['ctr'] : 0.0;
                    $ctr_label = $ctr > 0 ? number_format($ctr * 100, 2) . '%' : '-';
                    $impressions = isset($evidence['impressions_28d']) ? number_format((float) $evidence['impressions_28d']) : '-';
                    $position = isset($evidence['avg_position']) ? number_format((float) $evidence['avg_position'], 1) : '-';
                    $url = isset($issue->url) ? (string) $issue->url : '-';
                    echo '<tr>';
                    echo '<td>' . esc_html($keyword) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td>' . esc_html($ctr_label) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td>' . esc_html($impressions) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td>' . esc_html($position) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td><span class="aiseo-url">' . esc_html($url) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '<td class="aiseo-actions"><button type="button" class="aiseo-btn aiseo-btn--primary aiseo-quick-optimize-btn" data-issue-id="' . esc_attr((string) $issue->id) . '" data-nonce="' . esc_attr($quick_optimize_nonce) . '">' . esc_html__('Optimize', 'ai-seo-autofix') . '</button></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                    echo '</tr>';
                }
                echo '</tbody></table>';
            } elseif ($gsc_connected) {
                echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<p>' . esc_html__('Run a growth scan to identify low CTR opportunities.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</div>';
            } else {
                echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Connect GSC to unlock CTR insights.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<p>' . esc_html__('Low CTR keywords appear once Search Console is connected.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</div>';
            }
            echo '</div>';
            echo '</section>';
        } else {
            echo '<section class="aiseo-section">';
            echo '<div class="aiseo-section-header">';
            echo '<h2>' . esc_html__('Striking Distance Keywords', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<div class="aiseo-section-actions">';
            echo '<span class="aiseo-pill aiseo-pill--warning">' . esc_html__('Position 10-30', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            if ($gsc_connected) {
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            } else {
                echo '<a class="aiseo-btn aiseo-btn--ghost" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Connect GSC', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</div>';
            echo '</div>';
            echo '<div class="aiseo-card aiseo-table-card">';
            if (!empty($striking_issues)) {
                echo '<table class="aiseo-table">';
                echo '<thead><tr>';
                echo '<th>' . esc_html__('Keyword', 'ai-seo-autofix') . '</th><th>' . esc_html__('Avg. Position', 'ai-seo-autofix') . '</th><th>' . esc_html__('Impressions', 'ai-seo-autofix') . '</th><th>' . esc_html__('URL', 'ai-seo-autofix') . '</th><th>' . esc_html__('Actions', 'ai-seo-autofix') . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr></thead><tbody>';
                foreach ($striking_issues as $issue) {
                    $evidence = !empty($issue->evidence_json) ? AISEO_Utils::json_decode($issue->evidence_json) : array();
                    $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '-';
                    $position = isset($evidence['avg_position']) ? number_format((float) $evidence['avg_position'], 1) : '-';
                    $impressions = isset($evidence['impressions_28d']) ? number_format((float) $evidence['impressions_28d']) : '-';
                    $url = isset($issue->url) ? (string) $issue->url : '-';
                    echo '<tr>';
                    echo '<td>' . esc_html($keyword) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html($position) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td>' . esc_html($impressions) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td><span class="aiseo-url">' . esc_html($url) . '</span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<td class="aiseo-actions"><button type="button" class="aiseo-btn aiseo-btn--primary aiseo-quick-optimize-btn" data-issue-id="' . esc_attr((string) $issue->id) . '" data-nonce="' . esc_attr($quick_optimize_nonce) . '">' . esc_html__('Optimize', 'ai-seo-autofix') . '</button></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</tr>';
            }
            echo '</tbody></table>';
        } elseif ($gsc_connected) {
            echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Run a Scan to see data.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '<p>' . esc_html__('Run a growth scan to fetch new page 2 opportunities.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo $this->simple_action_button('aiseo_run_growth_scan', __('Run Growth Scan', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                echo '</div>';
            } else {
                echo '<div class="aiseo-empty">';
                echo '<div class="aiseo-empty-illustration"></div>';
                echo '<h3>' . esc_html__('Connect GSC to unlock Growth insights.', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p>' . esc_html__('Striking distance keywords appear once Search Console is connected.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '</div>';
        }
        echo '</div>';
        echo '</section>';
        }

        if ($tab !== 'opportunities') {
            $this->render_quick_optimize_modal($quick_apply_nonce);
        }
        echo '</div>';
    }

    public function render_settings() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = $this->get_settings();
        $auto_fix = isset($settings['auto_fix']) ? $settings['auto_fix'] : '0';
        $auto_redirect_canonical = isset($settings['auto_redirect_canonical']) ? $settings['auto_redirect_canonical'] : '0';
        $yoast_integration = isset($settings['yoast_integration']) ? $settings['yoast_integration'] : '1';
        $risk_tier = isset($settings['risk_tier']) ? $settings['risk_tier'] : 'safe';

        echo '<div class="wrap aiseo-dashboard">';
        echo '<hr class="wp-header-end">';
        echo '<div class="aiseo-header">';
        echo $this->render_heading(__('Settings', 'ai-seo-autofix'), __('Configure API keys, automation, and schema preferences.', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<nav class="aiseo-tabs">';
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-dashboard')) . '">' . esc_html__('Overview', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-issues')) . '">' . esc_html__('Issues', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-fixes')) . '">' . esc_html__('Fix Log', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a href="' . esc_url(admin_url('admin.php?page=aiseo-growth')) . '">' . esc_html__('Growth', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<a class="is-active" href="' . esc_url(admin_url('admin.php?page=aiseo-settings')) . '">' . esc_html__('Settings', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</nav>';
        $gsc_notice = get_transient('aiseo_gsc_notice');
        if ($gsc_notice && is_array($gsc_notice)) {
            delete_transient('aiseo_gsc_notice');
            $notice_class = !empty($gsc_notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($gsc_notice['message']) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        $sitemap_notice = get_transient('aiseo_sitemap_notice');
        if ($sitemap_notice && is_array($sitemap_notice)) {
            delete_transient('aiseo_sitemap_notice');
            $notice_class = !empty($sitemap_notice['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>' . esc_html($sitemap_notice['message']) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aiseo_save_settings');
        echo '<input type="hidden" name="action" value="aiseo_save_settings" />';

        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('AutoFix Settings', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<table class="form-table aiseo-form-table">';
        echo '<tr><th scope="row">' . esc_html__('Auto-fix (Tier 1 only)', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<label><input type="checkbox" name="auto_fix" value="1" ' . checked('1', $auto_fix, false) . ' /> ' . esc_html__('Enable', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Auto 301 for Alternate Canonicals', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<label><input type="checkbox" name="auto_redirect_canonical" value="1" ' . checked('1', $auto_redirect_canonical, false) . ' /> ' . esc_html__('Enable', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p class="description">' . esc_html__('Auto-redirect AMP/mobile/tracking variants to the canonical URL. Excludes pagination/filter URLs.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Yoast Integration', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<label><input type="checkbox" name="yoast_integration" value="1" ' . checked('1', $yoast_integration, false) . ' /> ' . esc_html__('Enable', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Risk Tier', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<select name="risk_tier">';
        echo '<option value="safe" ' . selected('safe', $risk_tier, false) . '>' . esc_html__('Safe only', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="tier1" ' . selected('tier1', $risk_tier, false) . '>' . esc_html__('Tier 1', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="tier2" ' . selected('tier2', $risk_tier, false) . '>' . esc_html__('Tier 2 (Approval)', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</select>';
        echo '</td></tr>';
        echo '</table>';
        echo '</div>';

        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('Google Search Console', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $gsc_auth = new AISEO_Auth();
        $gsc_tokens = $gsc_auth->get_tokens();
        $gsc_connected = !empty($gsc_tokens['access_token']);
        $gsc_scope_warning = '';
        if ($gsc_connected) {
            $gsc_client_scope = new AISEO_GSC_Client($gsc_auth);
            $scope_state = $gsc_client_scope->has_write_scope_from_tokens($gsc_tokens);
            $scope_missing_flag = get_option('aiseo_gsc_write_scope_missing', '0') === '1';
            if (($scope_state['known'] && empty($scope_state['has_write_scope'])) || $scope_missing_flag) {
                $gsc_scope_warning = __('GSC token may not have write permission. Reconnect GSC to grant sitemap submit access.', 'ai-seo-autofix');
            }
        }
        $gsc_primary_property = isset($settings['gsc_primary_property']) ? $settings['gsc_primary_property'] : '';
        if ($gsc_connected && $this->db && (int) $this->db->count_gsc_properties(get_current_user_id()) === 0 && !get_transient('aiseo_gsc_property_sync_fail')) {
            $sync = $this->sync_gsc_properties(new AISEO_GSC_Client($gsc_auth));
            if (empty($sync['ok'])) {
                set_transient('aiseo_gsc_property_sync_fail', '1', 10 * MINUTE_IN_SECONDS);
            } else {
                $settings = $this->get_settings();
                $gsc_primary_property = isset($settings['gsc_primary_property']) ? $settings['gsc_primary_property'] : '';
            }
        }
        $gsc_properties = $this->db ? $this->db->get_gsc_properties(get_current_user_id(), 250) : array();
        $gsc_expires_at = '';
        if (!empty($gsc_tokens['created']) && !empty($gsc_tokens['expires_in'])) {
            $gsc_expires_at = gmdate('Y-m-d H:i:s', (int) $gsc_tokens['created'] + (int) $gsc_tokens['expires_in']);
        }
        $gsc_saved_count = $this->db ? $this->db->count_gsc_properties(get_current_user_id()) : 0;
        if ($gsc_scope_warning !== '') {
            echo '<div class="notice notice-warning"><p>' . esc_html($gsc_scope_warning) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }

        echo '<table class="form-table aiseo-form-table">';
        echo '<tr><th scope="row">' . esc_html__('Status', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($gsc_connected) {
            echo '<strong>' . esc_html__('Connected', 'ai-seo-autofix') . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            if ($gsc_expires_at) {
                echo ' ' . sprintf(/* translators: %s: text */ esc_html__('(token expires: %s UTC)', 'ai-seo-autofix'), esc_html($gsc_expires_at)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '<br>' . sprintf(/* translators: %d: number */ esc_html__('Saved properties: %d', 'ai-seo-autofix'), (int) $gsc_saved_count); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            if ($gsc_scope_warning !== '') {
                echo '<br><span class="aiseo-text-danger">' . esc_html($gsc_scope_warning) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
        } else {
            echo '<strong>' . esc_html__('Not connected', 'ai-seo-autofix') . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Primary Property', 'ai-seo-autofix') . '</th><td><select name="gsc_primary_property">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="">' . esc_html__('Select property', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if (!empty($gsc_properties)) {
            foreach ($gsc_properties as $prop) {
                $prop_url = isset($prop['property_url']) ? $prop['property_url'] : '';
                if ($prop_url === '') {
                    continue;
                }
                echo '<option value="' . esc_attr($prop_url) . '" ' . selected($gsc_primary_property, $prop_url, false) . '>' . esc_html($prop_url) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
        }
        echo '</select>';
        echo '<p class="description">' . esc_html__('Required for Search Console detection and sitemap submission.', 'ai-seo-autofix') . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</table>';

        $state = wp_generate_password(24, false);
        set_transient('aiseo_gsc_oauth_state', $state, 10 * MINUTE_IN_SECONDS);
        $gsc_client = new AISEO_GSC_Client($gsc_auth);
        $auth_url = $gsc_client->get_auth_url($state);
        echo '<div class="aiseo-inline-actions">';
        if (!empty($auth_url['ok']) && !empty($auth_url['url'])) {
            echo '<a class="button button-primary" href="' . esc_url($auth_url['url']) . '">' . esc_html__('Connect Google Search Console', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        } else {
            $auth_error = isset($auth_url['error']) ? $auth_url['error'] : 'unknown';
            echo '<span class="aiseo-text-danger">' . sprintf(/* translators: %s: text */ esc_html__('GSC auth URL error: %s', 'ai-seo-autofix'), esc_html($auth_error)) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        if ($gsc_connected) {
            echo $this->simple_action_link('aiseo_gsc_fetch_properties', __('Fetch Properties', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo $this->simple_action_link('aiseo_gsc_disconnect', __('Disconnect GSC', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '</div>';

        echo '</div>';

        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('AI Settings', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $llm_provider = isset($settings['llm_provider']) ? $settings['llm_provider'] : 'openai';
        $openai_api_key = isset($settings['openai_api_key']) ? $settings['openai_api_key'] : '';
        $gemini_api_key = isset($settings['gemini_api_key']) ? $settings['gemini_api_key'] : '';
        $claude_api_key = isset($settings['claude_api_key']) ? $settings['claude_api_key'] : '';
        $claude_model = isset($settings['claude_model']) ? $settings['claude_model'] : '';
        $deepseek_api_key = isset($settings['deepseek_api_key']) ? $settings['deepseek_api_key'] : '';
        $deepseek_model = isset($settings['deepseek_model']) ? $settings['deepseek_model'] : '';
        $grok_api_key = isset($settings['grok_api_key']) ? $settings['grok_api_key'] : '';
        $grok_model = isset($settings['grok_model']) ? $settings['grok_model'] : '';
        $claude_plain = AISEO_Utils::open_secret($claude_api_key);
        $deepseek_plain = AISEO_Utils::open_secret($deepseek_api_key);
        $grok_plain = AISEO_Utils::open_secret($grok_api_key);
        $ai_auto_apply = isset($settings['ai_auto_apply']) ? $settings['ai_auto_apply'] : (isset($settings['llm_root_power']) ? $settings['llm_root_power'] : '0');
        $allow_override_yoast_meta = isset($settings['allow_override_existing_yoast_meta']) ? $settings['allow_override_existing_yoast_meta'] : '0';
        if (isset($settings['allow_external_requests'])) {
            $allow_external_requests = (string) $settings['allow_external_requests'];
        } else {
            $allow_external_requests = AISEO_Utils::external_requests_allowed() ? '1' : '0';
        }
        $delete_data_on_uninstall = isset($settings['delete_data_on_uninstall']) ? $settings['delete_data_on_uninstall'] : '0';

        echo '<table class="form-table aiseo-form-table">';
        echo '<tr><th scope="row">' . esc_html__('Provider', 'ai-seo-autofix') . '</th><td><select name="llm_provider">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="openai" ' . selected('openai', $llm_provider, false) . '>' . esc_html__('OpenAI', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="gemini" ' . selected('gemini', $llm_provider, false) . '>' . esc_html__('Gemini', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="claude" ' . selected('claude', $llm_provider, false) . '>' . esc_html__('Claude', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="deepseek" ' . selected('deepseek', $llm_provider, false) . '>' . esc_html__('DeepSeek', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<option value="grok" ' . selected('grok', $llm_provider, false) . '>' . esc_html__('Grok', 'ai-seo-autofix') . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</select></td></tr>';
        echo '<tr><th scope="row">' . esc_html__('OpenAI API Key', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_secret_field('openai_api_key', $openai_api_key, __('Paste an OpenAI key. After you save, it stays hidden.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Gemini API Key', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_secret_field('gemini_api_key', $gemini_api_key, __('Paste a Gemini key. After you save, it stays hidden.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Claude API Key', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_secret_field('claude_api_key', $claude_api_key, __('Create a key at https://console.anthropic.com/settings/keys. After you save, it stays hidden and the model list loads.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Claude model', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_model_picker('claude', 'claude_model', $claude_plain, $claude_model, 'claude-sonnet-4-5', __('Models load from Claude after the key is saved. Pick the one this site should use.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('DeepSeek API Key', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_secret_field('deepseek_api_key', $deepseek_api_key, __('Create a key at https://platform.deepseek.com/api_keys. After you save, it stays hidden and the model list loads.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('DeepSeek model', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_model_picker('deepseek', 'deepseek_model', $deepseek_plain, $deepseek_model, 'deepseek-chat', __('Models load from DeepSeek after the key is saved. Pick the one this site should use.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Grok API Key', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_secret_field('grok_api_key', $grok_api_key, __('Create a key at https://grok.com/dashboard/api-keys. After you save, it stays hidden and the model list loads.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Grok model', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        $this->render_model_picker('grok', 'grok_model', $grok_plain, $grok_model, 'grok-4.7', __('Models load from Grok after the key is saved. Image, video, and voice models are left out. Pick the one this site should use.', 'ai-seo-autofix'));
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('AI Auto-Apply', 'ai-seo-autofix') . '</th><td><label><input type="checkbox" name="ai_auto_apply" value="1" ' . checked('1', $ai_auto_apply, false) . '> ' . esc_html__('Enable (default off: approval first)', 'ai-seo-autofix') . '</label></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Override Existing Yoast Meta', 'ai-seo-autofix') . '</th><td><label><input type="checkbox" name="allow_override_existing_yoast_meta" value="1" ' . checked('1', $allow_override_yoast_meta, false) . '> ' . esc_html__('Allow AI to replace already-set Yoast title/meta description', 'ai-seo-autofix') . '</label></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</table>';

        echo '</div>';

        $mcp_endpoint = rest_url('aiseo/v1/mcp');
        $mcp_token = (string) get_option('aiseo_mcp_token', '');
        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('MCP connector', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p>' . esc_html__('Connect this website to your own AI. The connector can list issues, run scans, generate content, and apply fixes with the same reach as a plugin administrator.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<table class="form-table aiseo-form-table">';
        echo '<tr><th scope="row">' . esc_html__('Connector URL', 'ai-seo-autofix') . '</th><td><input type="text" class="large-text code" readonly value="' . esc_attr($mcp_endpoint) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Connector token', 'ai-seo-autofix') . '</th><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($mcp_token === '') {
            echo '<p>' . esc_html__('No token yet. Generate one, then paste it into your AI client as a Bearer token.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        } else {
            echo '<input type="text" class="large-text code" readonly value="' . esc_attr($mcp_token) . '" autocomplete="off">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            echo '<p class="description">' . esc_html__('Treat this token like a password. Anyone who has it can change this site through the plugin.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        $mcp_token_url = wp_nonce_url(admin_url('admin-post.php?action=aiseo_mcp_token'), 'aiseo_mcp_token');
        $mcp_token_label = $mcp_token === '' ? __('Generate token', 'ai-seo-autofix') : __('Regenerate token', 'ai-seo-autofix');
        echo '<p><a class="button" href="' . esc_url($mcp_token_url) . '">' . esc_html($mcp_token_label) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</td></tr>';
        echo '</table>';
        $token_for_docs = $mcp_token !== '' ? $mcp_token : 'YOUR_TOKEN';
        $bearer = 'Authorization: Bearer ' . $token_for_docs;
        echo '<h3>' . esc_html__('Add this connector', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p>' . esc_html__('Use the connector URL and this header in every client. The token does not reveal your OpenAI, Gemini, Claude, DeepSeek, Grok, or Search Console secrets.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p><code>' . esc_html($bearer) . '</code></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.

        echo '<p><strong>' . esc_html__('Grok', 'ai-seo-autofix') . '</strong><br>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo esc_html__('Open Grok settings, then Connectors or MCP. Add a custom remote server, paste the connector URL, and set the Authorization header to the Bearer value above.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.

        echo '<p><strong>' . esc_html__('Cursor', 'ai-seo-autofix') . '</strong><br>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo esc_html__('Cursor Settings, then MCP, then Add a custom MCP server. Type is HTTP. Paste the URL and header, or save this in .cursor/mcp.json:', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<textarea class="large-text code" rows="8" readonly>' . esc_textarea($this->mcp_cursor_config($mcp_endpoint, $token_for_docs)) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.

        echo '<p><strong>' . esc_html__('Claude', 'ai-seo-autofix') . '</strong><br>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo esc_html__('In Claude.ai or Claude Desktop, open Settings, then Connectors, then Add custom connector. Paste the connector URL and the Bearer header. In Claude Code run:', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<textarea class="large-text code" rows="2" readonly>' . esc_textarea('claude mcp add --transport http aiseo ' . $mcp_endpoint . ' --header "' . $bearer . '"') . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.

        echo '<p><strong>' . esc_html__('Codex', 'ai-seo-autofix') . '</strong><br>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo esc_html__('Add this block to ~/.codex/config.toml:', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<textarea class="large-text code" rows="5" readonly>' . esc_textarea($this->mcp_codex_config($mcp_endpoint, $token_for_docs)) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.

        echo '<p><strong>' . esc_html__('Antigravity', 'ai-seo-autofix') . '</strong><br>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo esc_html__('Save this as ~/.gemini/antigravity/mcp_config.json:', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<textarea class="large-text code" rows="10" readonly>' . esc_textarea($this->mcp_antigravity_config($mcp_endpoint, $token_for_docs)) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';

        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('Data & Privacy', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<table class="form-table aiseo-form-table">';
        echo '<tr><th scope="row">' . esc_html__('Plugin updates', 'ai-seo-autofix') . '</th><td>' . esc_html__('New versions install automatically from GitHub. Turn this off from Plugins, next to AI SEO AutoFix, with Disable auto-updates.', 'ai-seo-autofix') . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Allow External API Calls', 'ai-seo-autofix') . '</th><td><label><input type="checkbox" name="allow_external_requests" value="1" ' . checked('1', $allow_external_requests, false) . '> ' . esc_html__('Enable Google Search Console, PageSpeed Insights, and AI provider requests', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p class="description">' . esc_html__('Required to fetch GSC data, run AI analysis, and perform PSI checks.', 'ai-seo-autofix') . '</p></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Delete Data on Uninstall', 'ai-seo-autofix') . '</th><td><label><input type="checkbox" name="delete_data_on_uninstall" value="1" ' . checked('1', $delete_data_on_uninstall, false) . '> ' . esc_html__('Remove plugin tables, options, and transients when uninstalling', 'ai-seo-autofix') . '</label></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</table>';
        echo '</div>';

        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('Sitemap Tools', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<p>' . esc_html__('Ping Google and flush permalinks after sitemap or redirect changes.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo $this->simple_action_link('aiseo_ping_sitemap', __('Ping Google & Flush Permalinks', 'ai-seo-autofix')); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';

        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('Schema Settings', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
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

        echo '<table class="form-table aiseo-form-table">';
        echo '<tr><th scope="row">' . esc_html__('Enable Product Schema', 'ai-seo-autofix') . '</th><td><label><input type="checkbox" name="schema_enable_product" value="1" ' . checked('1', $schema_enable_product, false) . '> ' . esc_html__('Enable', 'ai-seo-autofix') . '</label></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Enable LocalBusiness Schema', 'ai-seo-autofix') . '</th><td><label><input type="checkbox" name="schema_enable_localbiz" value="1" ' . checked('1', $schema_enable_localbiz, false) . '> ' . esc_html__('Enable', 'ai-seo-autofix') . '</label></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Business Name', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_name" class="regular-text" value="' . esc_attr($localbiz_name) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Phone', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_phone" class="regular-text" value="' . esc_attr($localbiz_phone) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Street Address', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_street" class="regular-text" value="' . esc_attr($localbiz_street) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('City', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_city" class="regular-text" value="' . esc_attr($localbiz_city) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Region', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_region" class="regular-text" value="' . esc_attr($localbiz_region) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Postal Code', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_postal_code" class="regular-text" value="' . esc_attr($localbiz_postal_code) . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Country Code', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_country" class="small-text" value="' . esc_attr($localbiz_country) . '" placeholder="' . esc_attr__('PK', 'ai-seo-autofix') . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Opening Hours', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_opening_hours" class="regular-text" value="' . esc_attr($localbiz_opening_hours) . '" placeholder="' . esc_attr__('Mo-Fr 09:00-18:00', 'ai-seo-autofix') . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Price Range', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_price_range" class="regular-text" value="' . esc_attr($localbiz_price_range) . '" placeholder="' . esc_attr__('$$', 'ai-seo-autofix') . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Latitude', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_latitude" class="regular-text" value="' . esc_attr($localbiz_latitude) . '" placeholder="' . esc_attr__('24.8607', 'ai-seo-autofix') . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Longitude', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_longitude" class="regular-text" value="' . esc_attr($localbiz_longitude) . '" placeholder="' . esc_attr__('67.0011', 'ai-seo-autofix') . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<tr><th scope="row">' . esc_html__('Contact Page Slug', 'ai-seo-autofix') . '</th><td><input type="text" name="localbiz_contact_slug" class="regular-text" value="' . esc_attr($localbiz_contact_slug) . '" placeholder="' . esc_attr__('contact', 'ai-seo-autofix') . '"></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</table>';

        echo '</div>';

        submit_button(esc_html__('Save Settings', 'ai-seo-autofix'));
        echo '</form>';

        $llm_test = get_transient('aiseo_llm_test_result');
        if ($llm_test && is_array($llm_test)) {
            delete_transient('aiseo_llm_test_result');
            $notice_class = !empty($llm_test['ok']) ? 'notice notice-success' : 'notice notice-error';
            echo '<div class="' . esc_attr($notice_class) . '"><p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            $provider_label = isset($llm_test['provider']) ? (string) $llm_test['provider'] : '';
            $model_label = isset($llm_test['model']) ? (string) $llm_test['model'] : '';
            $status_label = !empty($llm_test['ok']) ? esc_html__('Success', 'ai-seo-autofix') : esc_html__('Failed', 'ai-seo-autofix');
            echo sprintf( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
                /* translators: %1$s: text, %2$s: text, %3$s: text */ esc_html__('AI Test (%1$s %2$s): %3$s', 'ai-seo-autofix'),
                esc_html($provider_label),
                esc_html($model_label),
                $status_label
            );
            if (!empty($llm_test['error'])) {
                echo ' ' . sprintf(/* translators: %s: text */ esc_html__('Error: %s', 'ai-seo-autofix'), esc_html($llm_test['error'])); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</p>';
            if (!empty($llm_test['text'])) {
                echo '<pre class="aiseo-pre">' . esc_html($llm_test['text']) . '</pre>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</div>';
        }

        echo '<div class="aiseo-card aiseo-form-card">';
        echo '<h2>' . esc_html__('AI Test', 'ai-seo-autofix') . '</h2>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aiseo_llm_test');
        echo '<input type="hidden" name="action" value="aiseo_llm_test" />';
        echo '<table class="form-table aiseo-form-table">';
        echo '<tr><th scope="row">' . esc_html__('Prompt', 'ai-seo-autofix') . '</th><td><textarea name="prompt" rows="4" class="large-text">' . esc_textarea(__('Say hello from AI SEO AutoFix in one sentence.', 'ai-seo-autofix')) . '</textarea></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</table>';
        submit_button(esc_html__('Run AI Test', 'ai-seo-autofix'));
        echo '</form>';
        echo '</div>';
        echo '</div>';
    }

    public function handle_run_daily() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_run_daily');
        $this->issue_engine->run_daily_pipeline();
        wp_redirect(admin_url('admin.php?page=aiseo-dashboard&run=1'));
        exit;
    }

    public function handle_run_growth_scan() {
        $this->guard('aiseo_run_growth_scan');
        if (!$this->issue_engine || !method_exists($this->issue_engine, 'detect_striking_distance_keywords')) {
            $this->set_growth_notice(false, __('Growth scan not available. Missing performance detector.', 'ai-seo-autofix'));
            wp_redirect(admin_url('admin.php?page=aiseo-growth'));
            exit;
        }

        $result = $this->issue_engine->detect_striking_distance_keywords(30, 100, true);
        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : __('Growth scan failed.', 'ai-seo-autofix');
            if (!empty($result['http_code'])) {
                $error .= ' ' . sprintf(/* translators: %d: number */ esc_html__('(HTTP %d)', 'ai-seo-autofix'), (int) $result['http_code']);
            }
            $this->set_growth_notice(false, $error);
        } else {
            $issues = isset($result['issues']) ? (int) $result['issues'] : 0;
            $checked = isset($result['checked']) ? (int) $result['checked'] : 0;
            $this->set_growth_notice(true, sprintf(/* translators: %1$d: number, %2$d: number */ __('Growth scan complete: %1$d opportunities from %2$d rows.', 'ai-seo-autofix'), $issues, $checked));
        }

        wp_redirect(admin_url('admin.php?page=aiseo-growth'));
        exit;
    }

    public function handle_generate_gap_content() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Unauthorized', 'ai-seo-autofix')));
        }
        check_ajax_referer('aiseo_generate_gap_content', 'nonce');

        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if ($issue_id <= 0) {
            wp_send_json_error(array('message' => __('Missing issue ID.', 'ai-seo-autofix')));
        }

        $issue = $this->db->get_issue($issue_id);
        if (empty($issue) || !is_array($issue)) {
            wp_send_json_error(array('message' => __('Issue not found.', 'ai-seo-autofix')));
        }

        $issue_type = isset($issue['issue_type']) ? strtoupper((string) $issue['issue_type']) : '';
        if (!in_array($issue_type, array('MISSING_CONTENT_GAP', 'OPPORTUNITY_CONTENT_GAP'), true)) {
            wp_send_json_error(array('message' => __('This issue type does not support gap filling.', 'ai-seo-autofix')));
        }

        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        $keyword = isset($evidence['query']) ? (string) $evidence['query'] : (isset($evidence['keyword']) ? (string) $evidence['keyword'] : '');
        if ($keyword === '') {
            wp_send_json_error(array('message' => __('Missing keyword data for this issue.', 'ai-seo-autofix')));
        }

        $post_id = isset($evidence['post_id']) ? (int) $evidence['post_id'] : 0;
        if ($post_id <= 0 && !empty($issue['url'])) {
            $post_id = (int) AISEO_Utils::url_to_post_id((string) $issue['url']);
        }
        if ($post_id <= 0) {
            wp_send_json_error(array('message' => __('Unable to resolve post for this issue.', 'ai-seo-autofix')));
        }

        $post_title = get_the_title($post_id);
        $content = (string) get_post_field('post_content', $post_id);
        $excerpt = $content !== '' ? wp_trim_words(wp_strip_all_tags($content), 60, '...') : '';

        $context = array(
            'post_title' => (string) $post_title,
            'post_excerpt' => (string) $excerpt,
            'post_url' => !empty($issue['url']) ? (string) $issue['url'] : get_permalink($post_id)
        );

        $client = $this->llm ? $this->llm : new AISEO_LLM_Client();
        if (!method_exists($client, 'generate_gap_fill_content')) {
            wp_send_json_error(array('message' => __('AI gap fill is not available.', 'ai-seo-autofix')));
        }

        $result = $client->generate_gap_fill_content($keyword, $context);
        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : __('AI generation failed.', 'ai-seo-autofix');
            wp_send_json_error(array('message' => $error));
        }

        $data = isset($result['data']) && is_array($result['data']) ? $result['data'] : array();
        $heading = isset($data['heading']) ? (string) $data['heading'] : '';
        $body = isset($data['content']) ? (string) $data['content'] : '';
        $insertion_point = isset($data['insertion_point']) ? (string) $data['insertion_point'] : '';

        if ($heading === '' || $body === '') {
            wp_send_json_error(array('message' => __('AI response missing heading or content.', 'ai-seo-autofix')));
        }

        wp_send_json_success(array(
            'issue_id' => $issue_id,
            'post_id' => $post_id,
            'keyword' => $keyword,
            'heading' => $heading,
            'content' => $body,
            'insertion_point' => $insertion_point
        ));
    }

    public function handle_insert_gap_content() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Unauthorized', 'ai-seo-autofix')));
        }
        check_ajax_referer('aiseo_insert_gap_content', 'nonce');

        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        $heading = isset($_POST['heading']) ? sanitize_text_field(wp_unslash($_POST['heading'])) : '';
        $content = isset($_POST['content']) ? sanitize_textarea_field(wp_unslash($_POST['content'])) : '';
        $insertion_point = isset($_POST['insertion_point']) ? sanitize_text_field(wp_unslash($_POST['insertion_point'])) : '';

        if ($issue_id <= 0 || $heading === '' || $content === '') {
            wp_send_json_error(array('message' => __('Missing required content to insert.', 'ai-seo-autofix')));
        }

        $issue = $this->db->get_issue($issue_id);
        if (empty($issue) || !is_array($issue)) {
            wp_send_json_error(array('message' => __('Issue not found.', 'ai-seo-autofix')));
        }

        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        $post_id = isset($evidence['post_id']) ? (int) $evidence['post_id'] : 0;
        if ($post_id <= 0 && !empty($issue['url'])) {
            $post_id = (int) AISEO_Utils::url_to_post_id((string) $issue['url']);
        }
        if ($post_id <= 0) {
            wp_send_json_error(array('message' => __('Unable to resolve post for this issue.', 'ai-seo-autofix')));
        }

        $current_content = (string) get_post_field('post_content', $post_id);
        if ($current_content !== '' && (stripos($current_content, $heading) !== false || stripos($current_content, $content) !== false)) {
            wp_send_json_error(array('message' => __('This content already appears in the post.', 'ai-seo-autofix')));
        }

        $block = '<h2>' . esc_html($heading) . '</h2>' . "\n\n" . '<p>' . esc_html($content) . '</p>';
        $block = wp_kses_post($block);
        $new_content = $this->insert_gap_block($current_content, $block, $insertion_point);

        $updated = wp_update_post(array(
            'ID' => $post_id,
            'post_content' => $new_content
        ), true);

        if (is_wp_error($updated)) {
            wp_send_json_error(array('message' => $updated->get_error_message()));
        }

        $evidence['gap_fill'] = array(
            'heading' => $heading,
            'insertion_point' => $insertion_point,
            'inserted_at' => current_time('mysql')
        );

        $this->db->update_issue($issue_id, array(
            'status' => 'resolved',
            'evidence' => $evidence
        ));

        wp_send_json_success(array(
            'message' => __('Content inserted successfully.', 'ai-seo-autofix'),
            'post_id' => $post_id,
            'issue_id' => $issue_id
        ));
    }

    private function insert_gap_block($current_content, $block, $insertion_point) {
        $current_content = (string) $current_content;
        $block = trim((string) $block);
        $hint = strtolower(trim((string) $insertion_point));
        if ($current_content === '' || $block === '') {
            return $block !== '' ? $block : $current_content;
        }

        $offset = null;
        if ($hint !== '' && (strpos($hint, 'before the conclusion') !== false || strpos($hint, 'before conclusion') !== false)) {
            if (preg_match('/<h2[^>]*>[^<]*(conclusion|summary|final thoughts)[^<]*<\/h2>/i', $current_content, $match, PREG_OFFSET_CAPTURE)) {
                $offset = (int) $match[0][1];
                return substr($current_content, 0, $offset) . $block . "\n\n" . substr($current_content, $offset);
            }
        }
        if ($hint !== '' && (strpos($hint, 'after the first h2') !== false || strpos($hint, 'after first h2') !== false || strpos($hint, 'after the first heading') !== false)) {
            if (preg_match('/<\/h2>/i', $current_content, $match, PREG_OFFSET_CAPTURE)) {
                $offset = (int) $match[0][1] + strlen($match[0][0]);
                return substr($current_content, 0, $offset) . "\n\n" . $block . substr($current_content, $offset);
            }
        }
        if ($hint !== '' && (strpos($hint, 'after the introduction') !== false || strpos($hint, 'after introduction') !== false || strpos($hint, 'after the intro') !== false)) {
            if (preg_match('/<\/p>/i', $current_content, $match, PREG_OFFSET_CAPTURE)) {
                $offset = (int) $match[0][1] + strlen($match[0][0]);
                return substr($current_content, 0, $offset) . "\n\n" . $block . substr($current_content, $offset);
            }
        }

        return rtrim($current_content) . "\n\n" . $block;
    }

    public function handle_bulk_optimize_low_ctr() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Unauthorized', 'ai-seo-autofix')));
        }
        check_ajax_referer('aiseo_bulk_optimize_low_ctr', 'nonce');

        if (!$this->issue_engine || !method_exists($this->issue_engine, 'llm_analyze_issue')) {
            wp_send_json_error(array('message' => __('AI engine not available.', 'ai-seo-autofix')));
        }

        $issues = method_exists($this->db, 'get_open_issues') ? $this->db->get_open_issues(300) : $this->db->get_recent_issues(200);
        if (empty($issues)) {
            wp_send_json_success(array('processed' => 0, 'created' => 0, 'skipped' => 0, 'errors' => 0));
        }

        $processed = 0;
        $created = 0;
        $skipped = 0;
        $errors = 0;
        $max_items = 25;

        foreach ((array) $issues as $issue_obj) {
            if ($processed >= $max_items) {
                break;
            }

            $issue = is_object($issue_obj) ? (array) $issue_obj : (array) $issue_obj;
            $issue_id = isset($issue['id']) ? (int) $issue['id'] : (isset($issue_obj->id) ? (int) $issue_obj->id : 0);
            if ($issue_id <= 0) {
                $skipped += 1;
                continue;
            }

            $issue_type = isset($issue['issue_type']) ? strtoupper((string) $issue['issue_type']) : (isset($issue_obj->issue_type) ? strtoupper((string) $issue_obj->issue_type) : '');
            if (!in_array($issue_type, array('OPPORTUNITY_LOW_CTR', 'CTR_OPTIMIZATION_NEEDED'), true)) {
                continue;
            }

            $status = isset($issue['status']) ? (string) $issue['status'] : (isset($issue_obj->status) ? (string) $issue_obj->status : '');
            if ($status !== '' && !in_array($status, array('new', 'open', 'pending'), true)) {
                $skipped += 1;
                continue;
            }

            $issue_row = $this->db->get_issue($issue_id);
            if (empty($issue_row)) {
                $skipped += 1;
                continue;
            }

            $analysis_result = $this->issue_engine->llm_analyze_issue($issue_row);
            if (empty($analysis_result['ok'])) {
                $errors += 1;
                $processed += 1;
                continue;
            }

            $analysis = $analysis_result['analysis'];
            $evidence = !empty($issue_row['evidence_json']) ? AISEO_Utils::json_decode($issue_row['evidence_json']) : array();
            if (!is_array($evidence)) {
                $evidence = array();
            }
            $evidence['llm_analysis'] = $analysis;
            $evidence['llm_meta'] = array(
                'provider' => isset($analysis_result['provider']) ? $analysis_result['provider'] : '',
                'model' => isset($analysis_result['model']) ? $analysis_result['model'] : '',
                'raw_text' => isset($analysis_result['raw_text']) ? $analysis_result['raw_text'] : '',
                'ts' => current_time('mysql')
            );

            $update = array(
                'evidence' => $evidence
            );
            if (!empty($analysis['severity'])) {
                $update['severity'] = (int) $analysis['severity'];
            }
            if (!empty($analysis['recommended']['primary_fix_type'])) {
                $update['recommended_fix_type'] = (string) $analysis['recommended']['primary_fix_type'];
            }
            $this->db->update_issue($issue_id, $update);

            $fix_data = $this->issue_engine->extract_fix_from_analysis($analysis, isset($issue_row['url']) ? (string) $issue_row['url'] : '');
            if (empty($fix_data) || empty($fix_data['fix_type']) || empty($fix_data['action'])) {
                $skipped += 1;
                $processed += 1;
                continue;
            }

            $fix_type = (string) $fix_data['fix_type'];
            $existing = $this->db->get_fix_for_issue_type($issue_id, $fix_type);
            if (!empty($existing)) {
                $skipped += 1;
                $processed += 1;
                continue;
            }

            $fix_id = $this->db->insert_fix($issue_id, $fix_type, $fix_data['action'], 'pending');
            if ($fix_id) {
                $created += 1;
            } else {
                $errors += 1;
            }
            $processed += 1;
        }

        wp_send_json_success(array(
            'processed' => $processed,
            'created' => $created,
            'skipped' => $skipped,
            'errors' => $errors,
            'limit' => $max_items
        ));
    }

    public function handle_quick_optimize() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Unauthorized', 'ai-seo-autofix')));
        }
        check_ajax_referer('aiseo_quick_optimize', 'nonce');

        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if ($issue_id <= 0) {
            wp_send_json_error(array('message' => __('Missing issue_id', 'ai-seo-autofix')));
        }

        $issue = $this->db->get_issue($issue_id);
        if (empty($issue) || !is_array($issue)) {
            wp_send_json_error(array('message' => __('Issue not found.', 'ai-seo-autofix')));
        }

        $issue_type = $this->normalize_issue_type_key(isset($issue['issue_type']) ? (string) $issue['issue_type'] : '');
        if (!$this->is_quick_optimize_issue_type($issue_type)) {
            wp_send_json_error(array('message' => __('Quick Optimize is not available for this issue type.', 'ai-seo-autofix')));
        }

        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        if (!is_array($evidence)) {
            $evidence = array();
        }

        $force_refresh = !empty($_POST['refine']);
        $analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
        if ($force_refresh) {
            $analysis = null;
        }
        if (!$analysis) {
            if (!$this->issue_engine || !method_exists($this->issue_engine, 'llm_analyze_issue')) {
                wp_send_json_error(array('message' => __('AI engine not available.', 'ai-seo-autofix')));
            }

        $llm_options = array();
        if ($force_refresh) {
            $llm_options['prompt_suffix'] = __('Provide a different alternative than the previous suggestion. Return ONLY valid JSON.', 'ai-seo-autofix');
        }
        $result = $this->issue_engine->llm_analyze_issue($issue, $llm_options);
            if (empty($result['ok'])) {
                $message = isset($result['error']) ? (string) $result['error'] : __('AI analysis failed.', 'ai-seo-autofix');
                wp_send_json_error(array('message' => $message));
            }

            $analysis = $result['analysis'];
            $evidence['llm_analysis'] = $analysis;
            $evidence['llm_meta'] = array(
                'provider' => isset($result['provider']) ? $result['provider'] : '',
                'model' => isset($result['model']) ? $result['model'] : '',
                'raw_text' => isset($result['raw_text']) ? $result['raw_text'] : '',
                'ts' => current_time('mysql')
            );

            $update = array(
                'evidence' => $evidence
            );
            if (!empty($analysis['severity'])) {
                $update['severity'] = (int) $analysis['severity'];
            }
            if (!empty($analysis['recommended']['primary_fix_type'])) {
                $update['recommended_fix_type'] = (string) $analysis['recommended']['primary_fix_type'];
            }
            $this->db->update_issue($issue_id, $update);
        }

        $fix_data = $this->issue_engine->extract_fix_from_analysis($analysis, isset($issue['url']) ? (string) $issue['url'] : '');
        if (!$fix_data || empty($fix_data['fix_type']) || empty($fix_data['action'])) {
            wp_send_json_error(array('message' => __('AI fix is not ready for this issue.', 'ai-seo-autofix')));
        }

        $fix_type = (string) $fix_data['fix_type'];
        $action = is_array($fix_data['action']) ? $fix_data['action'] : array();

        $post_id = $this->resolve_issue_post_id($issue, $evidence);
        $post_type = $post_id > 0 ? (string) get_post_type($post_id) : '';

        $keyword = '';
        if (isset($evidence['query'])) {
            $keyword = (string) $evidence['query'];
        } elseif (isset($evidence['keyword'])) {
            $keyword = (string) $evidence['keyword'];
        }

        $payload = array(
            'issue_id' => $issue_id,
            'issue_type' => $issue_type,
            'fix_type' => $fix_type,
            'keyword' => $keyword,
            'post_type' => $post_type
        );

        if ($fix_type === 'META_TAG_UPDATE') {
            $old_title = $post_id > 0 ? $this->get_effective_title($post_id) : '';
            if ($old_title === '' && $post_id > 0) {
                $old_title = (string) get_the_title($post_id);
            }
            $old_meta = $post_id > 0 ? $this->get_effective_meta_desc($post_id) : '';

            $new_title = isset($action['seo_title']) ? (string) $action['seo_title'] : '';
            $new_meta = isset($action['meta_description']) ? (string) $action['meta_description'] : '';

            if ($new_title === '' && $new_meta === '') {
                wp_send_json_error(array('message' => __('AI response missing title or meta update.', 'ai-seo-autofix')));
            }

            $payload['old_title'] = $old_title;
            $payload['new_title'] = $new_title;
            if (in_array($issue_type, array('OPPORTUNITY_LOW_CTR', 'CTR_OPTIMIZATION_NEEDED'), true) || $new_meta !== '') {
                $payload['old_meta'] = $old_meta;
                $payload['new_meta'] = $new_meta;
                $payload['url'] = isset($issue['url']) ? (string) $issue['url'] : '';
            }
        } elseif ($fix_type === 'INTRO_UPDATE' || $fix_type === 'SHORT_DESC_UPDATE') {
            $new_intro = $fix_type === 'SHORT_DESC_UPDATE'
                ? (isset($action['short_desc_new']) ? (string) $action['short_desc_new'] : '')
                : (isset($action['intro_new']) ? (string) $action['intro_new'] : '');
            if ($new_intro === '') {
                wp_send_json_error(array('message' => __('AI response missing introduction update.', 'ai-seo-autofix')));
            }
            $payload['intro_label'] = $post_type === 'product' ? __('Short Description', 'ai-seo-autofix') : __('Introduction', 'ai-seo-autofix');
            $payload['old_intro'] = $this->get_intro_text_for_post_id($post_id);
            $payload['new_intro'] = $new_intro;
        } elseif ($fix_type === 'CONTENT_EXPANSION') {
            $question = isset($action['faq_question']) ? (string) $action['faq_question'] : '';
            $answer = isset($action['faq_answer']) ? (string) $action['faq_answer'] : '';
            if ($question === '' || $answer === '') {
                wp_send_json_error(array('message' => __('AI response missing FAQ content.', 'ai-seo-autofix')));
            }
            $payload['faq_question'] = $question;
            $payload['faq_answer'] = $answer;
        } else {
            wp_send_json_error(array('message' => __('Unsupported fix type for Quick Optimize.', 'ai-seo-autofix')));
        }

        wp_send_json_success($payload);
    }

    public function handle_quick_apply_fix() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Unauthorized', 'ai-seo-autofix')));
        }
        check_ajax_referer('aiseo_quick_apply_fix', 'nonce');

        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if ($issue_id <= 0) {
            wp_send_json_error(array('message' => __('Missing issue_id', 'ai-seo-autofix')));
        }

        $issue = $this->db->get_issue($issue_id);
        if (empty($issue) || !is_array($issue)) {
            wp_send_json_error(array('message' => __('Issue not found.', 'ai-seo-autofix')));
        }

        $issue_type = $this->normalize_issue_type_key(isset($issue['issue_type']) ? (string) $issue['issue_type'] : '');
        if (!$this->is_quick_optimize_issue_type($issue_type)) {
            wp_send_json_error(array('message' => __('Apply Fix is not available for this issue type.', 'ai-seo-autofix')));
        }

        if (!$this->fix_engine) {
            wp_send_json_error(array('message' => __('Fix engine not available.', 'ai-seo-autofix')));
        }

        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        if (!is_array($evidence)) {
            $evidence = array();
        }

        $post_id = $this->resolve_issue_post_id($issue, $evidence);
        $post_type = $post_id > 0 ? (string) get_post_type($post_id) : '';

        $fix_type = '';
        $action = array(
            'target_url' => isset($issue['url']) ? (string) $issue['url'] : '',
            'post_id' => $post_id
        );

        if (in_array($issue_type, array('STRIKING_DISTANCE_TITLE_FIX', 'SD_MISSING_IN_TITLE'), true)) {
            $new_title = isset($_POST['new_title']) ? sanitize_text_field(wp_unslash($_POST['new_title'])) : '';
            if ($new_title === '') {
                wp_send_json_error(array('message' => __('Missing new title.', 'ai-seo-autofix')));
            }
            $fix_type = 'META_TAG_UPDATE';
            $action['seo_title'] = $new_title;
        } elseif (in_array($issue_type, array('OPPORTUNITY_LOW_CTR', 'CTR_OPTIMIZATION_NEEDED'), true)) {
            $new_title = isset($_POST['new_title']) ? sanitize_text_field(wp_unslash($_POST['new_title'])) : '';
            $new_meta = isset($_POST['new_meta']) ? sanitize_textarea_field(wp_unslash($_POST['new_meta'])) : '';
            if ($new_title === '' && $new_meta === '') {
                wp_send_json_error(array('message' => __('Missing title or meta update.', 'ai-seo-autofix')));
            }
            $fix_type = 'META_TAG_UPDATE';
            if ($new_title !== '') {
                $action['seo_title'] = $new_title;
            }
            if ($new_meta !== '') {
                $action['meta_description'] = $new_meta;
            }
            $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '';
            if ($keyword !== '') {
                $action['notes_for_fix_engine'] = sprintf(/* translators: %s: text */ __('Optimized Snippet for keyword: %s', 'ai-seo-autofix'), $keyword);
            }
        } elseif (in_array($issue_type, array('STRIKING_DISTANCE_INTRO_FIX', 'SD_MISSING_IN_INTRO'), true)) {
            $new_intro = '';
            if (isset($_POST['new_intro'])) {
                $new_intro = $post_type === 'product' ? wp_kses_post(wp_unslash($_POST['new_intro'])) : sanitize_textarea_field(wp_unslash($_POST['new_intro']));
            }
            if ($new_intro === '') {
                wp_send_json_error(array('message' => __('Missing introduction update.', 'ai-seo-autofix')));
            }
            $old_intro = '';
            if (isset($_POST['old_intro'])) {
                $old_intro = $post_type === 'product' ? wp_kses_post(wp_unslash($_POST['old_intro'])) : sanitize_textarea_field(wp_unslash($_POST['old_intro']));
            }
            if ($post_type === 'product') {
                $fix_type = 'SHORT_DESC_UPDATE';
                $action['short_desc_new'] = $new_intro;
                if ($old_intro !== '') {
                    $action['short_desc_old'] = $old_intro;
                }
            } else {
                $fix_type = 'INTRO_UPDATE';
                $action['intro_new'] = $new_intro;
                if ($old_intro !== '') {
                    $action['intro_old'] = $old_intro;
                }
            }
        } elseif (in_array($issue_type, array('STRIKING_DISTANCE_DEPTH_BOOST', 'SD_CONTENT_DEPTH'), true)) {
            $faq_question = isset($_POST['faq_question']) ? sanitize_text_field(wp_unslash($_POST['faq_question'])) : '';
            $faq_answer = isset($_POST['faq_answer']) ? sanitize_textarea_field(wp_unslash($_POST['faq_answer'])) : '';
            if ($faq_question === '' || $faq_answer === '') {
                wp_send_json_error(array('message' => __('Missing FAQ content.', 'ai-seo-autofix')));
            }
            $fix_type = 'CONTENT_EXPANSION';
            $action['faq_question'] = $faq_question;
            $action['faq_answer'] = $faq_answer;
            $action['content_addition'] = "FAQ: " . $faq_question . "\n" . $faq_answer;
        } elseif (in_array($issue_type, array('STRIKING_DISTANCE', 'STRIKING_DISTANCE_OPTIMIZATION', 'OPPORTUNITY_STRIKING_DISTANCE', 'OPPORTUNITY_CONTENT_GAP', 'MISSING_CONTENT_GAP'), true)) {
            $faq_question = isset($_POST['faq_question']) ? sanitize_text_field(wp_unslash($_POST['faq_question'])) : '';
            $faq_answer = isset($_POST['faq_answer']) ? sanitize_textarea_field(wp_unslash($_POST['faq_answer'])) : '';
            if ($faq_question !== '' && $faq_answer !== '') {
                $fix_type = 'CONTENT_EXPANSION';
                $action['faq_question'] = $faq_question;
                $action['faq_answer'] = $faq_answer;
                $action['content_addition'] = "FAQ: " . $faq_question . "\n" . $faq_answer;
            } else {
                $new_intro = '';
                if (isset($_POST['new_intro'])) {
                    $new_intro = $post_type === 'product' ? wp_kses_post(wp_unslash($_POST['new_intro'])) : sanitize_textarea_field(wp_unslash($_POST['new_intro']));
                }
                if ($new_intro !== '') {
                    $old_intro = '';
                    if (isset($_POST['old_intro'])) {
                        $old_intro = $post_type === 'product' ? wp_kses_post(wp_unslash($_POST['old_intro'])) : sanitize_textarea_field(wp_unslash($_POST['old_intro']));
                    }
                    if ($post_type === 'product') {
                        $fix_type = 'SHORT_DESC_UPDATE';
                        $action['short_desc_new'] = $new_intro;
                        if ($old_intro !== '') {
                            $action['short_desc_old'] = $old_intro;
                        }
                    } else {
                        $fix_type = 'INTRO_UPDATE';
                        $action['intro_new'] = $new_intro;
                        if ($old_intro !== '') {
                            $action['intro_old'] = $old_intro;
                        }
                    }
                } else {
                    $new_title = isset($_POST['new_title']) ? sanitize_text_field(wp_unslash($_POST['new_title'])) : '';
                    $new_meta = isset($_POST['new_meta']) ? sanitize_textarea_field(wp_unslash($_POST['new_meta'])) : '';
                    if ($new_title === '' && $new_meta === '') {
                        wp_send_json_error(array('message' => __('Missing title, meta, intro, or FAQ content.', 'ai-seo-autofix')));
                    }
                    $fix_type = 'META_TAG_UPDATE';
                    if ($new_title !== '') {
                        $action['seo_title'] = $new_title;
                    }
                    if ($new_meta !== '') {
                        $action['meta_description'] = $new_meta;
                    }
                    $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '';
                    if ($keyword !== '') {
                        $action['notes_for_fix_engine'] = sprintf(/* translators: %s: text */ __('Optimized for keyword: %s', 'ai-seo-autofix'), $keyword);
                    }
                }
            }
        }

        if ($fix_type === '') {
            wp_send_json_error(array('message' => __('Unable to determine fix type.', 'ai-seo-autofix')));
        }

        $result = $this->fix_engine->apply_fix_record(array(
            'fix_type' => $fix_type,
            'action_json' => AISEO_Utils::json_encode($action)
        ));

        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : __('Apply failed', 'ai-seo-autofix');
            $fix_id = $this->db->insert_fix($issue_id, $fix_type, $action, 'failed');
            if ($fix_id) {
                $this->db->update_fix($fix_id, array('last_error' => $error));
            }
            wp_send_json_error(array('message' => $error));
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

        $evidence['quick_fix'] = array(
            'fix_type' => $fix_type,
            'applied_at' => current_time('mysql'),
            'applied_by' => (string) get_current_user_id()
        );

        $this->db->update_issue($issue_id, array(
            'status' => 'resolved',
            'recommended_fix_type' => 'NO_ACTION',
            'evidence' => $evidence
        ));

        wp_send_json_success(array(
            'message' => __('Fix applied successfully.', 'ai-seo-autofix'),
            'fix_id' => $fix_id
        ));
    }

    public function handle_run_robots_scan() {
        $this->guard('aiseo_run_robots_scan');
        if (!$this->issue_engine || !method_exists($this->issue_engine, 'detect_robots_txt_conflicts')) {
            $this->set_robots_notice(false, __('Robots scan not available. Missing robots.txt checker.', 'ai-seo-autofix'));
            wp_redirect(admin_url('admin.php?page=aiseo-fixes&tab=robots'));
            exit;
        }

        $result = $this->issue_engine->detect_robots_txt_conflicts(50, true);
        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : __('Robots scan failed.', 'ai-seo-autofix');
            if (!empty($result['http_code'])) {
                $error .= ' ' . sprintf(/* translators: %d: number */ esc_html__('(HTTP %d)', 'ai-seo-autofix'), (int) $result['http_code']);
            }
            $this->set_robots_notice(false, $error);
        } else {
            $issues = isset($result['issues']) ? (int) $result['issues'] : 0;
            $checked = isset($result['checked']) ? (int) $result['checked'] : 0;
            $message = sprintf(/* translators: %1$d: number, %2$d: number */ __('Robots.txt scan complete: %1$d blocked URLs from %2$d checked.', 'ai-seo-autofix'), $issues, $checked);
            if (!empty($result['warning'])) {
                $message .= ' ' . (string) $result['warning'];
            }
            $this->set_robots_notice(true, $message);
        }

        wp_redirect(admin_url('admin.php?page=aiseo-fixes&tab=robots'));
        exit;
    }

    public function handle_save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_save_settings');
        $settings = $this->get_settings();
        $settings['auto_fix'] = isset($_POST['auto_fix']) ? '1' : '0';
        $settings['auto_redirect_canonical'] = isset($_POST['auto_redirect_canonical']) ? '1' : '0';
        $settings['yoast_integration'] = isset($_POST['yoast_integration']) ? '1' : '0';
        $settings['risk_tier'] = isset($_POST['risk_tier']) ? sanitize_text_field($_POST['risk_tier']) : 'safe';

        $settings['gsc_primary_property'] = isset($_POST['gsc_primary_property']) ? sanitize_text_field($_POST['gsc_primary_property']) : '';

        $posted_provider = isset($_POST['llm_provider']) ? sanitize_key(wp_unslash($_POST['llm_provider'])) : 'openai';
        $settings['llm_provider'] = in_array($posted_provider, array('openai', 'gemini', 'claude', 'deepseek', 'grok'), true) ? $posted_provider : 'openai';
        $settings['openai_api_key'] = $this->posted_secret('openai_api_key', isset($settings['openai_api_key']) ? $settings['openai_api_key'] : '');
        $settings['gemini_api_key'] = $this->posted_secret('gemini_api_key', isset($settings['gemini_api_key']) ? $settings['gemini_api_key'] : '');
        unset($settings['opencode_api_key'], $settings['opencode_model'], $settings['opencode_plan']);
        $this->save_provider_model($settings, 'claude', 'claude_api_key', 'claude_model', 'preferred_claude_model');
        $this->save_provider_model($settings, 'deepseek', 'deepseek_api_key', 'deepseek_model', 'preferred_deepseek_model');
        $this->save_provider_model($settings, 'grok', 'grok_api_key', 'grok_model', 'preferred_grok_model');
        $settings['ai_auto_apply'] = isset($_POST['ai_auto_apply']) ? '1' : '0';
        $settings['llm_root_power'] = $settings['ai_auto_apply'];
        $settings['allow_override_existing_yoast_meta'] = isset($_POST['allow_override_existing_yoast_meta']) ? '1' : '0';
        $settings['allow_external_requests'] = isset($_POST['allow_external_requests']) ? '1' : '0';
        $settings['delete_data_on_uninstall'] = isset($_POST['delete_data_on_uninstall']) ? '1' : '0';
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
        update_option('aiseo_allow_external', $settings['allow_external_requests'], false);
        wp_redirect(admin_url('admin.php?page=aiseo-settings&saved=1'));
        exit;
    }

    public function handle_approve_fix() {
        $this->guard('aiseo_approve_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die(esc_html__('Missing fix_id', 'ai-seo-autofix'));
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

    public function handle_bulk_fix_safe_issues() {
        if (!current_user_can('manage_options')) {
            wp_send_json(array('fixed' => 0, 'skipped' => 0, 'errors' => 1, 'error' => __('Unauthorized', 'ai-seo-autofix')));
        }
        check_ajax_referer('aiseo_bulk_fix_safe', 'nonce');

        if (!$this->fix_engine || !method_exists($this->fix_engine, 'apply_bulk_fixes')) {
            wp_send_json(array('fixed' => 0, 'skipped' => 0, 'errors' => 1, 'error' => __('Bulk fix engine not available.', 'ai-seo-autofix')));
        }

        $result = $this->fix_engine->apply_bulk_fixes();
        $fixed = isset($result['fixed']) ? (int) $result['fixed'] : 0;
        $skipped = isset($result['skipped']) ? (int) $result['skipped'] : 0;
        $errors = isset($result['errors']) ? (int) $result['errors'] : 0;

        wp_send_json(array(
            'fixed' => $fixed,
            'skipped' => $skipped,
            'errors' => $errors
        ));
    }

    private function render_secret_field($name, $stored, $help) {
        $connected = AISEO_Utils::secret_is_set($stored);
        echo '<div class="aiseo-key-row">';
        echo '<input type="password" name="' . esc_attr($name) . '" class="regular-text" value="' . ($connected ? '***********' : '') . '" placeholder="' . esc_attr($connected ? '***********' : __('Paste API key', 'ai-seo-autofix')) . '" autocomplete="new-password" spellcheck="false">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($connected) {
            echo '<span class="aiseo-key-connected">' . esc_html__('Connected', 'ai-seo-autofix') . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '</div>';
        echo '<p class="description">' . esc_html($help) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($connected) {
            echo '<p class="description">' . esc_html__('The saved key is encrypted and is not shown again. Leave the stars in place to keep it, or paste a new key to replace it.', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
    }

    private function posted_secret($field, $previous) {
        $posted = isset($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
        $posted = trim((string) $posted);
        if ($posted === '' || preg_match('/^\*+$/', $posted)) {
            $previous = (string) $previous;
            return AISEO_Utils::is_sealed($previous) ? $previous : AISEO_Utils::seal_secret($previous);
        }
        return AISEO_Utils::seal_secret($posted);
    }

    private function render_model_picker($provider, $field, $api_key, $selected, $placeholder, $help) {
        $choices = array();
        $note = '';
        if (trim((string) $api_key) !== '') {
            $loaded = $this->cached_provider_models($provider, $api_key);
            $choices = $loaded['models'];
            $note = $loaded['error'];
        }
        if ($selected !== '' && !in_array($selected, $choices, true)) {
            array_unshift($choices, $selected);
        }
        if (!empty($choices)) {
            echo '<select name="' . esc_attr($field) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            foreach ($choices as $choice) {
                echo '<option value="' . esc_attr($choice) . '" ' . selected($choice, $selected, false) . '>' . esc_html($choice) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
            }
            echo '</select>';
            $refresh = wp_nonce_url(admin_url('admin-post.php?action=aiseo_refresh_models&provider=' . rawurlencode($provider)), 'aiseo_refresh_models');
            echo ' <a class="button" href="' . esc_url($refresh) . '">' . esc_html__('Refresh models', 'ai-seo-autofix') . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        } else {
            echo '<input type="text" name="' . esc_attr($field) . '" class="regular-text" value="' . esc_attr($selected) . '" placeholder="' . esc_attr($placeholder) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
        echo '<p class="description">' . esc_html($help) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        if ($note !== '') {
            echo '<p class="description">' . esc_html($note) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        }
    }

    private function save_provider_model(&$settings, $provider, $key_field, $model_field, $prefer_method) {
        $previous = isset($settings[$key_field]) ? (string) $settings[$key_field] : '';
        $settings[$key_field] = $this->posted_secret($key_field, $previous);
        $settings[$model_field] = isset($_POST[$model_field]) ? sanitize_text_field(wp_unslash($_POST[$model_field])) : '';
        $plain = AISEO_Utils::open_secret($settings[$key_field]);
        if (AISEO_Utils::open_secret($previous) !== $plain) {
            delete_transient('aiseo_' . $provider . '_models');
        }
        if ($plain !== '' && $settings[$model_field] === '') {
            $listed = $this->cached_provider_models($provider, $plain);
            $client = $this->llm ? $this->llm : new AISEO_LLM_Client();
            $settings[$model_field] = $client->$prefer_method($listed['models']);
        }
    }

    private function cached_provider_models($provider, $api_key) {
        $api_key = trim((string) $api_key);
        $cache_key = 'aiseo_' . $provider . '_models';
        $cached = get_transient($cache_key);
        if (is_array($cached) && isset($cached['key_hash'], $cached['models']) && hash_equals((string) $cached['key_hash'], md5($api_key))) {
            return array(
                'models' => is_array($cached['models']) ? $cached['models'] : array(),
                'error' => ''
            );
        }
        $client = $this->llm ? $this->llm : new AISEO_LLM_Client();
        $method = 'list_' . $provider . '_models';
        $result = method_exists($client, $method) ? $client->$method($api_key) : array('ok' => false, 'error' => __('Unknown provider', 'ai-seo-autofix'));
        if (empty($result['ok'])) {
            return array(
                'models' => array(),
                'error' => isset($result['error']) ? (string) $result['error'] : __('Could not load models.', 'ai-seo-autofix')
            );
        }
        $models = isset($result['models']) && is_array($result['models']) ? $result['models'] : array();
        set_transient($cache_key, array(
            'key_hash' => md5($api_key),
            'models' => $models
        ), 30 * MINUTE_IN_SECONDS);
        return array('models' => $models, 'error' => '');
    }

    private function mcp_cursor_config($url, $token) {
        return wp_json_encode(array(
            'mcpServers' => array(
                'aiseo' => array(
                    'url' => $url,
                    'headers' => array(
                        'Authorization' => 'Bearer ' . $token
                    )
                )
            )
        ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    private function mcp_codex_config($url, $token) {
        return "[mcp_servers.aiseo]\nurl = \"" . $url . "\"\n\n[mcp_servers.aiseo.http_headers]\nAuthorization = \"Bearer " . $token . "\"\n";
    }

    private function mcp_antigravity_config($url, $token) {
        return wp_json_encode(array(
            'mcpServers' => array(
                'aiseo' => array(
                    'type' => 'http',
                    'url' => $url,
                    'headers' => array(
                        'Authorization' => 'Bearer ' . $token
                    )
                )
            )
        ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    public function handle_refresh_models() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_refresh_models');
        $provider = isset($_GET['provider']) ? sanitize_key(wp_unslash($_GET['provider'])) : '';
        if (in_array($provider, array('claude', 'deepseek', 'grok'), true)) {
            delete_transient('aiseo_' . $provider . '_models');
        }
        wp_safe_redirect(admin_url('admin.php?page=aiseo-settings&models=1'));
        exit;
    }

    public function handle_mcp_token() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_mcp_token');
        $token = wp_generate_password(48, false, false);
        update_option('aiseo_mcp_token', $token, false);
        wp_safe_redirect(admin_url('admin.php?page=aiseo-settings&mcp_token=1'));
        exit;
    }

    public function handle_ping_sitemap() {
        $this->guard('aiseo_ping_sitemap');
        if (!$this->issue_engine || !method_exists($this->issue_engine, 'ping_sitemap_and_flush')) {
            $this->set_sitemap_notice(false, __('Sitemap tool not available.', 'ai-seo-autofix'));
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        $result = $this->issue_engine->ping_sitemap_and_flush();
        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : __('Sitemap ping failed.', 'ai-seo-autofix');
            if (!empty($result['http_code'])) {
                $error .= ' ' . sprintf(/* translators: %d: number */ esc_html__('(HTTP %d)', 'ai-seo-autofix'), (int) $result['http_code']);
            }
            $this->set_sitemap_notice(false, $error);
        } else {
            $msg = isset($result['sitemap']) ? sprintf(/* translators: %s: text */ __('Sitemap pinged successfully: %s', 'ai-seo-autofix'), (string) $result['sitemap']) : __('Sitemap pinged successfully.', 'ai-seo-autofix');
            $this->set_sitemap_notice(true, $msg);
        }

        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    public function handle_reject_fix() {
        $this->guard('aiseo_reject_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die(esc_html__('Missing fix_id', 'ai-seo-autofix'));
        }
        $this->db->update_fix($fix_id, array('status' => 'rejected', 'last_error' => null));
        wp_redirect(admin_url('admin.php?page=aiseo-dashboard&rejected=1'));
        exit;
    }

    public function handle_apply_fix() {
        $this->guard('aiseo_apply_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die(esc_html__('Missing fix_id', 'ai-seo-autofix'));
        }
        $fix = $this->db->get_fix($fix_id);
        if (!$fix) {
            wp_die(esc_html__('Fix not found', 'ai-seo-autofix'));
        }
        if (!in_array($fix['status'], array('approved', 'pending'), true)) {
            wp_die(esc_html__('Fix is not in an applicable state', 'ai-seo-autofix'));
        }

        $result = $this->fix_engine->apply_fix_record($fix);
        if (empty($result['ok'])) {
            $apply_error = isset($result['error']) ? (string) $result['error'] : __('Unknown error', 'ai-seo-autofix');
            $this->db->update_fix($fix_id, array(
                'status' => 'failed',
                'last_error' => $apply_error
            ));
            wp_die(sprintf(/* translators: %s: text */ esc_html__('Apply failed: %s', 'ai-seo-autofix'), esc_html($apply_error)));
        }

        $this->db->update_fix($fix_id, array(
            'status' => 'applied',
            'applied_at' => current_time('mysql'),
            'applied_by' => (string) get_current_user_id(),
            'rollback_json' => AISEO_Utils::json_encode(isset($result['rollback']) ? $result['rollback'] : array()),
            'last_error' => null
        ));
        if (!empty($fix['issue_id']) && $this->fix_engine && method_exists($this->fix_engine, 'mark_issue_resolved')) {
            $this->fix_engine->mark_issue_resolved((int) $fix['issue_id'], __('Fix applied.', 'ai-seo-autofix'));
        }

        wp_redirect(admin_url('admin.php?page=aiseo-fixes&applied=1'));
        exit;
    }

    public function handle_rollback_fix() {
        $this->guard('aiseo_rollback_fix');
        $fix_id = isset($_POST['fix_id']) ? (int) $_POST['fix_id'] : 0;
        if (!$fix_id) {
            wp_die(esc_html__('Missing fix_id', 'ai-seo-autofix'));
        }
        $fix = $this->db->get_fix($fix_id);
        if (!$fix) {
            wp_die(esc_html__('Fix not found', 'ai-seo-autofix'));
        }
        if ($fix['status'] !== 'applied') {
            wp_die(esc_html__('Fix is not applied', 'ai-seo-autofix'));
        }

        $result = $this->fix_engine->rollback_fix_record($fix);
        if (empty($result['ok'])) {
            $rollback_error = isset($result['error']) ? (string) $result['error'] : __('Rollback error', 'ai-seo-autofix');
            $this->db->update_fix($fix_id, array(
                'last_error' => $rollback_error
            ));
            wp_die(sprintf(/* translators: %s: text */ esc_html__('Rollback failed: %s', 'ai-seo-autofix'), esc_html($rollback_error)));
        }

        $this->db->update_fix($fix_id, array(
            'status' => 'rolled_back',
            'rollback_at' => current_time('mysql'),
            'last_error' => null
        ));
        if (!empty($fix['issue_id']) && $this->fix_engine && method_exists($this->fix_engine, 'reopen_issue')) {
            $this->fix_engine->reopen_issue((int) $fix['issue_id']);
        }

        wp_redirect(admin_url('admin.php?page=aiseo-fixes&rolled_back=1'));
        exit;
    }

    public function handle_llm_test() {
        $this->guard('aiseo_llm_test');
        $prompt = isset($_POST['prompt']) ? sanitize_textarea_field(wp_unslash($_POST['prompt'])) : '';
        if ($prompt === '') {
            $prompt = __('Say hello from AI SEO AutoFix in one sentence.', 'ai-seo-autofix');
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
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        $saved_state = get_transient('aiseo_gsc_oauth_state');
        delete_transient('aiseo_gsc_oauth_state');

        if (!$state || !$saved_state || !hash_equals($saved_state, $state)) {
            $this->set_gsc_notice(false, __('Invalid OAuth state. Please try connecting again.', 'ai-seo-autofix'));
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        if (isset($_GET['error'])) {
            $error = sanitize_text_field(wp_unslash($_GET['error']));
            $this->set_gsc_notice(false, sprintf(/* translators: %s: text */ __('OAuth error: %s', 'ai-seo-autofix'), $error));
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        $broker_code = isset($_GET['broker_code']) ? sanitize_text_field(wp_unslash($_GET['broker_code'])) : '';
        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';
        if ($broker_code === '' && $code === '') {
            $this->set_gsc_notice(false, __('Missing OAuth code.', 'ai-seo-autofix'));
            wp_redirect(admin_url('admin.php?page=aiseo-settings'));
            exit;
        }

        $gsc = new AISEO_GSC_Client(new AISEO_Auth());
        $result = $broker_code !== '' ? $gsc->redeem_broker_code($broker_code) : $gsc->exchange_code($code);
        if (empty($result['ok'])) {
            $gsc_error = isset($result['error']) ? $result['error'] : __('Unknown error', 'ai-seo-autofix');
            $this->set_gsc_notice(false, sprintf(/* translators: %s: text */ __('GSC connect failed: %s', 'ai-seo-autofix'), $gsc_error));
        } else {
            $scope_state = $gsc->has_write_scope_from_tokens(isset($result['tokens']) ? $result['tokens'] : array());
            $scope_missing = !empty($scope_state['known']) && empty($scope_state['has_write_scope']);
            update_option('aiseo_gsc_write_scope_missing', $scope_missing ? '1' : '0', false);
            AISEO_Utils::enable_external_requests();
            delete_transient('aiseo_gsc_property_sync_fail');
            $sync = $this->sync_gsc_properties($gsc);
            if (!empty($sync['ok'])) {
                $message = sprintf(/* translators: %d: number */ __('Google Search Console connected. %d properties loaded.', 'ai-seo-autofix'), (int) $sync['count']);
            } else {
                $message = sprintf(/* translators: %s: text */ __('Search Console connected, but properties could not be loaded: %s', 'ai-seo-autofix'), $sync['error']);
            }
            if ($scope_missing) {
                $message .= ' ' . __('Write permission is missing. Reconnect and approve the requested access.', 'ai-seo-autofix');
            }
            $this->set_gsc_notice(!empty($sync['ok']) && !$scope_missing, $message);
        }

        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    public function handle_gsc_disconnect() {
        $this->guard('aiseo_gsc_disconnect');
        $gsc = new AISEO_GSC_Client(new AISEO_Auth());
        $gsc->revoke_tokens();
        update_option('aiseo_gsc_write_scope_missing', '0', false);
        $this->set_gsc_notice(true, __('Google Search Console disconnected.', 'ai-seo-autofix'));
        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    public function handle_gsc_fetch_properties() {
        $this->guard('aiseo_gsc_fetch_properties');
        $sync = $this->sync_gsc_properties(new AISEO_GSC_Client(new AISEO_Auth()));
        if (empty($sync['ok'])) {
            $this->set_gsc_notice(false, sprintf(/* translators: %s: text */ __('GSC fetch failed: %s', 'ai-seo-autofix'), $sync['error']));
        } else {
            $this->set_gsc_notice(true, sprintf(/* translators: %d: number */ __('Fetched %d properties.', 'ai-seo-autofix'), (int) $sync['count']));
        }
        wp_redirect(admin_url('admin.php?page=aiseo-settings'));
        exit;
    }

    private function sync_gsc_properties($gsc) {
        $result = $gsc->list_properties();
        if (empty($result['ok'])) {
            $message = isset($result['error']) ? (string) $result['error'] : __('Failed to fetch properties', 'ai-seo-autofix');
            return array('ok' => false, 'count' => 0, 'error' => $message);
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
                if ($url === '') {
                    continue;
                }
                $properties[] = array(
                    'property_url' => $url,
                    'type' => strpos($url, 'sc-domain:') === 0 ? 'domain' : 'url-prefix'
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
                $settings['gsc_primary_property'] = $this->matching_property($known);
                update_option('aiseo_settings', $settings, true);
            }
        }

        return array('ok' => true, 'count' => (int) $count, 'error' => '');
    }

    private function matching_property($properties) {
        $host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host);
        $fallback = isset($properties[0]) ? (string) $properties[0] : '';
        if ($host === '') {
            return $fallback;
        }
        foreach ($properties as $property) {
            $value = strtolower((string) $property);
            if (strpos($value, 'sc-domain:' . $host) === 0 || strpos($value, $host) !== false) {
                return (string) $property;
            }
        }
        return $fallback;
    }

    public function handle_llm_analyze_issue() {
        $this->guard('aiseo_llm_analyze_issue');
        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if (!$issue_id) {
            wp_die(esc_html__('Missing issue_id', 'ai-seo-autofix'));
        }

        $issue = $this->db->get_issue($issue_id);
        if (!$issue) {
            wp_die(esc_html__('Issue not found', 'ai-seo-autofix'));
        }

        $result = $this->issue_engine->llm_analyze_issue($issue);
        if (empty($result['ok'])) {
            $message = isset($result['error']) ? $result['error'] : __('AI analysis failed', 'ai-seo-autofix');
            $this->set_llm_issue_notice(false, sprintf(/* translators: %s: text */ __('AI analysis failed: %s', 'ai-seo-autofix'), $message));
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
        $this->set_llm_issue_notice(true, sprintf(/* translators: %d: number */ __('AI analysis saved for issue #%d.', 'ai-seo-autofix'), (int) $issue_id));

        wp_redirect(admin_url('admin.php?page=aiseo-issues'));
        exit;
    }

    public function handle_llm_root_apply_fix() {
        $this->guard('aiseo_llm_root_apply_fix');
        if (!$this->llm_root_power_enabled()) {
            wp_die(esc_html__('AI Auto-Apply is disabled in settings.', 'ai-seo-autofix'));
        }

        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if (!$issue_id) {
            wp_die(esc_html__('Missing issue_id', 'ai-seo-autofix'));
        }

        $issue = $this->db->get_issue($issue_id);
        if (!$issue) {
            wp_die(esc_html__('Issue not found', 'ai-seo-autofix'));
        }

        $evidence = AISEO_Utils::json_decode(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
        $analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
        if (!$analysis) {
            $this->set_llm_issue_notice(false, sprintf(/* translators: %d: number */ __('AI analysis is missing for issue #%d.', 'ai-seo-autofix'), (int) $issue_id));
            wp_redirect(admin_url('admin.php?page=aiseo-issues'));
            exit;
        }

        $fix_data = $this->issue_engine->extract_fix_from_analysis($analysis, isset($issue['url']) ? $issue['url'] : '');
        if (!$fix_data) {
            $this->set_llm_issue_notice(false, sprintf(/* translators: %d: number */ __('AI fix is not ready or invalid for issue #%d.', 'ai-seo-autofix'), (int) $issue_id));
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
            $error = isset($result['error']) ? $result['error'] : __('Apply failed', 'ai-seo-autofix');
            $fix_id = $this->db->insert_fix($issue_id, $fix_type, $action, 'failed');
            if ($fix_id) {
                $this->db->update_fix($fix_id, array('last_error' => $error));
            }
            $this->set_llm_issue_notice(false, sprintf(/* translators: %1$d: number, %2$s: text */ __('Root apply failed for issue #%1$d: %2$s', 'ai-seo-autofix'), (int) $issue_id, (string) $error));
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
        if ($this->fix_engine && method_exists($this->fix_engine, 'mark_issue_resolved')) {
            $this->fix_engine->mark_issue_resolved($issue_id, __('Fix applied.', 'ai-seo-autofix'));
        }

        $this->set_llm_issue_notice(true, sprintf(/* translators: %d: number */ __('Root apply completed for issue #%d.', 'ai-seo-autofix'), (int) $issue_id));
        wp_redirect(admin_url('admin.php?page=aiseo-issues'));
        exit;
    }

    public function handle_llm_apply_fix() {
        $this->guard('aiseo_llm_apply_fix');

        $issue_id = isset($_POST['issue_id']) ? (int) $_POST['issue_id'] : 0;
        if (!$issue_id) {
            wp_die(esc_html__('Missing issue_id', 'ai-seo-autofix'));
        }

        $issue = $this->db->get_issue($issue_id);
        if (!$issue) {
            wp_die(esc_html__('Issue not found', 'ai-seo-autofix'));
        }

        $evidence = AISEO_Utils::json_decode(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
        $analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
        if (!$analysis) {
            $this->set_llm_issue_notice(false, sprintf(/* translators: %d: number */ __('AI analysis is missing for issue #%d.', 'ai-seo-autofix'), (int) $issue_id));
            wp_redirect(admin_url('admin.php?page=aiseo-issues'));
            exit;
        }

        $fix_data = $this->issue_engine->extract_fix_from_analysis($analysis, isset($issue['url']) ? $issue['url'] : '');
        if (!$fix_data) {
            $this->set_llm_issue_notice(false, sprintf(/* translators: %d: number */ __('AI fix is not ready or invalid for issue #%d.', 'ai-seo-autofix'), (int) $issue_id));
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
            $error = isset($result['error']) ? $result['error'] : __('Apply failed', 'ai-seo-autofix');
            $fix_id = $this->db->insert_fix($issue_id, $fix_type, $action, 'failed');
            if ($fix_id) {
                $this->db->update_fix($fix_id, array('last_error' => $error));
            }
            $this->set_llm_issue_notice(false, sprintf(/* translators: %1$d: number, %2$s: text */ __('Apply failed for issue #%1$d: %2$s', 'ai-seo-autofix'), (int) $issue_id, (string) $error));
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
        if ($this->fix_engine && method_exists($this->fix_engine, 'mark_issue_resolved')) {
            $this->fix_engine->mark_issue_resolved($issue_id, __('Fix applied.', 'ai-seo-autofix'));
        }

        $this->set_llm_issue_notice(true, sprintf(/* translators: %d: number */ __('Apply Fix completed for issue #%d.', 'ai-seo-autofix'), (int) $issue_id));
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
            $html .= $this->action_form_button('aiseo_approve_fix', __('Approve', 'ai-seo-autofix'), $id, 'aiseo-btn aiseo-btn--success');
            $html .= $this->action_form_button('aiseo_apply_fix', __('Apply', 'ai-seo-autofix'), $id, 'aiseo-btn aiseo-btn--primary');
            $html .= $this->action_form_button('aiseo_reject_fix', __('Reject', 'ai-seo-autofix'), $id, 'aiseo-btn aiseo-btn--ghost');
        } elseif ($status === 'approved') {
            $html .= $this->action_form_button('aiseo_apply_fix', __('Apply', 'ai-seo-autofix'), $id, 'aiseo-btn aiseo-btn--primary');
            $html .= $this->action_form_button('aiseo_reject_fix', __('Reject', 'ai-seo-autofix'), $id, 'aiseo-btn aiseo-btn--ghost');
        } elseif ($status === 'applied') {
            $html .= $this->action_form_button('aiseo_rollback_fix', __('Rollback', 'ai-seo-autofix'), $id, 'aiseo-btn aiseo-btn--ghost');
        }

        return $html;
    }

    private function action_form($action, $label, $fix_id) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="aiseo-inline-form">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="hidden" name="fix_id" value="' . esc_attr($fix_id) . '" />';
        $html .= '<button type="submit" class="button">' . esc_html($label) . '</button>';
        $html .= '</form>';
        return $html;
    }

    private function simple_action_button($action, $label) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="aiseo-inline-form">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<button type="submit" class="button">' . esc_html($label) . '</button>';
        $html .= '</form>';
        return $html;
    }

    private function simple_action_link($action, $label) {
        $url = wp_nonce_url(admin_url('admin-post.php?action=' . $action), $action);
        $html = '<a class="button aiseo-inline-link" href="' . esc_url($url) . '">';
        $html .= esc_html($label);
        $html .= '</a>';
        return $html;
    }

    private function issue_action_form($action, $label, $issue_id) {
        $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="aiseo-inline-form">';
        $html .= wp_nonce_field($action, '_wpnonce', true, false);
        $html .= '<input type="hidden" name="action" value="' . esc_attr($action) . '" />';
        $html .= '<input type="hidden" name="issue_id" value="' . esc_attr($issue_id) . '" />';
        $html .= '<button type="submit" class="button">' . esc_html($label) . '</button>';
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

    private function text_is_roman_urdu($text) {
        $text = strtolower((string) $text);
        if ($text === '') {
            return false;
        }
        return (bool) preg_match('/\b(hai|hain|karein|karo|nahi|hua|huay|hotay|hoti|zaroori|magar|lekin|lagao|rakhein|wapas|barhein|baqi|warna|pehle|taake|mila|mil gaya|ho rahi|ho raha|aa rahi|aa raha|de raha)\b/u', $text);
    }

    private function issue_recommendation_fallback($issue_type) {
        $issue_type = strtoupper((string) $issue_type);
        $messages = array(
            'SITEMAP_SUBMIT_ERROR' => __('Sitemap submission failed. Check Search Console permissions and the selected property.', 'ai-seo-autofix'),
            'ORPHAN_PAGE' => __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix'),
            'SCHEMA_MISSING_ARTICLE' => __('Article schema is missing. Adding structured data can improve click-through rate.', 'ai-seo-autofix'),
            'SCHEMA_MISSING_FAQ' => __('FAQ content was found. Adding FAQ schema can improve the chance of a rich result.', 'ai-seo-autofix'),
            'SCHEMA_PRODUCT_MISSING' => __('Product schema is missing. Add Product and Offer fields for rich results.', 'ai-seo-autofix'),
            'SCHEMA_LOCALBIZ_MISSING' => __('LocalBusiness schema is missing. Adding it improves local SEO signals.', 'ai-seo-autofix'),
            'META_MISSING_OR_WEAK' => __('The meta title or description is weak or missing. A clearer snippet can improve click-through rate.', 'ai-seo-autofix'),
            'MISSING_ALT_TEXT' => __('Image alt text is missing. Add accessible, descriptive alt text.', 'ai-seo-autofix')
        );
        return isset($messages[$issue_type]) ? $messages[$issue_type] : '';
    }

    private function render_issue_badge($issue_type) {
        $issue_type = strtoupper((string) $issue_type);
        $tone = 'info';
        if (strpos($issue_type, 'SECURITY') !== false || strpos($issue_type, 'HACK') !== false || strpos($issue_type, 'MALWARE') !== false || strpos($issue_type, 'SPAM') !== false || strpos($issue_type, 'SERVER_ERROR') !== false) {
            $tone = 'critical';
        } elseif (strpos($issue_type, 'INTERNAL_LINK') !== false) {
            $tone = 'success';
        } elseif (
            strpos($issue_type, 'STRIKING') !== false
            || strpos($issue_type, 'SD_') === 0
            || strpos($issue_type, 'LOW_CTR') !== false
            || strpos($issue_type, 'CTR_OPTIMIZATION') !== false
            || strpos($issue_type, 'DECAY') !== false
            || strpos($issue_type, 'NOINDEX') !== false
            || strpos($issue_type, 'GSC_404') !== false
            || strpos($issue_type, 'SOFT_404') !== false
            || strpos($issue_type, 'ORPHAN') !== false
            || strpos($issue_type, 'DISCOVERED') !== false
            || strpos($issue_type, 'CRAWLED') !== false
            || strpos($issue_type, 'ROBOTS') !== false
            || strpos($issue_type, 'NO_ANCHOR_TEXT') !== false
            || strpos($issue_type, 'SITEMAP') !== false
            || strpos($issue_type, 'PAGE_WITH_REDIRECT') !== false
            || strpos($issue_type, 'REDIRECT_ERROR') !== false
        ) {
            $tone = 'warning';
        } elseif (strpos($issue_type, 'CANONICAL') !== false || strpos($issue_type, 'REDIRECT') !== false || strpos($issue_type, 'OPPORTUNITY') !== false) {
            $tone = 'info';
        }

        $tooltips = array(
            'GSC_404' => __('Google found a 404. Recommend redirect to a relevant live page.', 'ai-seo-autofix'),
            'SOFT_404' => __('Page returns 200 but content looks missing to Google.', 'ai-seo-autofix'),
            'GSC_SOFT_404' => __('Soft 404 indicates thin content or missing page. Add content or redirect.', 'ai-seo-autofix'),
            'ACCIDENTAL_NOINDEX' => __('Page is noindex but should be indexed.', 'ai-seo-autofix'),
            'GSC_EXCLUDED_CRAWLED_NOT_INDEXED' => __('Crawled but not indexed. Check canonical, remove parameter variants from sitemap, add internal links, and improve content depth.', 'ai-seo-autofix'),
            'GSC_DISCOVERED_NOT_INDEXED' => __('Discovered but not indexed. Ensure canonical URLs only in sitemap, add internal links, and improve content quality.', 'ai-seo-autofix'),
            'GSC_PAGE_WITH_REDIRECT' => __('URL redirects. Update internal links and sitemap to the final URL.', 'ai-seo-autofix'),
            'GSC_SERVER_ERROR' => __('Server error (5xx). Fix hosting or PHP errors.', 'ai-seo-autofix'),
            'SITEMAP_SUBMIT_ERROR' => __('Sitemap submission failed. Check Search Console permissions and the selected property.', 'ai-seo-autofix'),
            'GSC_ALTERNATE_CANONICAL' => __('Alternate page with proper canonical. If it should be primary, set self-canonical; otherwise redirect and keep alternates out of sitemaps.', 'ai-seo-autofix'),
            'STRIKING_DISTANCE_OPTIMIZATION' => __('Query is ranking on page 2 with high impressions.', 'ai-seo-autofix'),
            'STRIKING_DISTANCE' => __('Keyword is on page 2. Strengthen on-page usage to push to page 1.', 'ai-seo-autofix'),
            'CONTENT_DECAY' => __('Traffic and rankings declined vs previous period.', 'ai-seo-autofix'),
            'ROBOTS_TXT_BLOCKED' => __('URL is blocked by robots.txt. Update allow/disallow rules.', 'ai-seo-autofix'),
            'OPPORTUNITY_STRIKING_DISTANCE' => __('Quick win keyword on page 2. Add the query in H2 or first 100 words.', 'ai-seo-autofix'),
            'OPPORTUNITY_LOW_CTR' => __('High impressions but low CTR. Improve title and meta description.', 'ai-seo-autofix'),
            'OPPORTUNITY_CONTENT_GAP' => __('High-impression query missing in content. Add a FAQ or paragraph.', 'ai-seo-autofix'),
            'LINKS_NO_ANCHOR_TEXT' => __('Links with empty or naked anchor text reduce crawl clarity. Use short descriptive anchor text.', 'ai-seo-autofix'),
            'MISSING_CONTENT_GAP' => __('High-impression keyword missing from content. Add a new section to cover it.', 'ai-seo-autofix'),
            'CTR_OPTIMIZATION_NEEDED' => __('High impressions but low CTR. Refresh title and meta description.', 'ai-seo-autofix'),
            'STRIKING_DISTANCE_TITLE_FIX' => __('Keyword missing from SEO title. Add it near the beginning.', 'ai-seo-autofix'),
            'STRIKING_DISTANCE_INTRO_FIX' => __('Keyword missing from intro. Add it in the first sentence.', 'ai-seo-autofix'),
            'STRIKING_DISTANCE_DEPTH_BOOST' => __('Keyword needs more depth. Add FAQ or dedicated H2 section.', 'ai-seo-autofix'),
            'SD_MISSING_IN_TITLE' => __('Keyword missing from title/H1. Add it near the beginning.', 'ai-seo-autofix'),
            'SD_MISSING_IN_INTRO' => __('Keyword missing from intro/short description. Add it in the first sentence.', 'ai-seo-autofix'),
            'SD_CONTENT_DEPTH' => __('Keyword needs more depth. Add FAQ or dedicated H2 section.', 'ai-seo-autofix')
        );
        $tooltip = isset($tooltips[$issue_type]) ? $tooltips[$issue_type] : __('GSC issue detected.', 'ai-seo-autofix');

        return '<span class="aiseo-badge aiseo-badge--' . esc_attr($tone) . ' aiseo-tooltip" data-tip="' . esc_attr($tooltip) . '">' . esc_html($issue_type) . '</span>';
    }

    private function render_status_badge($value) {
        $value = strtoupper((string) $value);
        $tone = 'info';
        if (in_array($value, array('APPLIED', 'SUCCESS', 'RESOLVED'), true) || strpos($value, 'INTERNAL_LINK') !== false) {
            $tone = 'success';
        } elseif (in_array($value, array('FAILED', 'ERROR', 'REJECTED'), true) || strpos($value, 'SERVER_ERROR') !== false || strpos($value, 'SECURITY') !== false) {
            $tone = 'critical';
        } elseif (in_array($value, array('PENDING', 'NEW', 'OPEN', 'SKIPPED'), true)) {
            $tone = 'warning';
        } elseif ($value === 'APPROVED') {
            $tone = 'info';
        } elseif (strpos($value, 'REDIRECT') !== false || strpos($value, 'CANONICAL') !== false || strpos($value, 'META') !== false || strpos($value, 'CONTENT') !== false || strpos($value, 'SCHEMA') !== false) {
            $tone = 'info';
        }
        return '<span class="aiseo-badge aiseo-badge--' . esc_attr($tone) . '">' . esc_html($value) . '</span>';
    }

    private function format_issue_recommendation($issue) {
        $evidence = array();
        if (is_object($issue) && !empty($issue->evidence_json)) {
            $evidence = AISEO_Utils::json_decode($issue->evidence_json);
        }
        $issue_type = '';
        if (is_object($issue) && !empty($issue->issue_type)) {
            $issue_type = (string) $issue->issue_type;
        } elseif (is_array($issue) && !empty($issue['issue_type'])) {
            $issue_type = (string) $issue['issue_type'];
        }
        if (!is_array($evidence)) {
            $evidence = array();
        }
        $summary = isset($evidence['human_explanation']) ? (string) $evidence['human_explanation'] : '';
        $analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
        if ($this->text_is_roman_urdu($summary)) {
            $english = '';
            if (is_array($analysis) && !empty($analysis['explanation']['english']) && !$this->text_is_roman_urdu($analysis['explanation']['english'])) {
                $english = (string) $analysis['explanation']['english'];
            }
            if ($english === '') {
                $english = $this->issue_recommendation_fallback($issue_type);
            }
            if ($english !== '') {
                $summary = $english;
            }
        }

        if (strtoupper($issue_type) === 'LINKS_NO_ANCHOR_TEXT') {
            $about = isset($evidence['about_issue']) ? (string) $evidence['about_issue'] : '';
            if ($about === '') {
                $about = __('The issue is triggered when a link has empty anchor text, a naked URL as anchor text, or only special characters.', 'ai-seo-autofix');
            }
            $ai_search = isset($evidence['ai_search_impact']) ? (string) $evidence['ai_search_impact'] : '';
            if ($ai_search === '') {
                $ai_search = __('AI search engines rely on page relationships. Missing anchor text weakens these signals and can reduce discovery of related pages.', 'ai-seo-autofix');
            }
            $how_to_fix = isset($evidence['how_to_fix']) ? (string) $evidence['how_to_fix'] : '';
            if ($how_to_fix === '') {
                $how_to_fix = __('Use short, descriptive anchor text so users and search engines can understand the destination page topic.', 'ai-seo-autofix');
            }
            $category = isset($evidence['category']) ? (string) $evidence['category'] : '';
            $project_note = isset($evidence['project_note']) ? (string) $evidence['project_note'] : '';
            $problem_links = isset($evidence['problem_links']) ? (int) $evidence['problem_links'] : 0;
            $learn_more = isset($evidence['learn_more_url']) ? esc_url_raw((string) $evidence['learn_more_url']) : '';
            $samples = isset($evidence['sample_links']) && is_array($evidence['sample_links']) ? $evidence['sample_links'] : array();

            $html = '<div class="aiseo-rec">';
            $html .= '<div class="aiseo-rec-note"><strong>' . esc_html__('About the issue:', 'ai-seo-autofix') . '</strong> ' . esc_html($about) . '</div>';
            $html .= '<div class="aiseo-rec-note"><strong>' . esc_html__('AI Search:', 'ai-seo-autofix') . '</strong> ' . esc_html($ai_search) . '</div>';
            $html .= '<div class="aiseo-rec-note"><strong>' . esc_html__('How to fix it:', 'ai-seo-autofix') . '</strong> ' . esc_html($how_to_fix) . '</div>';
            if ($category !== '') {
                $html .= '<div class="aiseo-rec-note"><strong>' . esc_html__('Category:', 'ai-seo-autofix') . '</strong> ' . esc_html($category) . '</div>';
            }
            if ($problem_links > 0) {
                $html .= '<div class="aiseo-rec-note">' . sprintf(/* translators: %d: number */ esc_html__('%d links need better anchor text.', 'ai-seo-autofix'), (int) $problem_links) . '</div>';
            }
            if (!empty($samples)) {
                $shown = 0;
                foreach ($samples as $sample) {
                    if (!is_array($sample) || empty($sample['href'])) {
                        continue;
                    }
                    $href = (string) $sample['href'];
                    $anchor = isset($sample['anchor_text']) ? (string) $sample['anchor_text'] : '';
                    $line = $href;
                    if ($anchor !== '') {
                        $line .= ' ' . sprintf(/* translators: %s: text */ __('(anchor: %s)', 'ai-seo-autofix'), $anchor);
                    }
                    $html .= '<div class="aiseo-rec-note">' . esc_html($line) . '</div>';
                    $shown += 1;
                    if ($shown >= 3) {
                        break;
                    }
                }
            }
            if ($project_note !== '') {
                $html .= '<div class="aiseo-rec-note">' . esc_html($project_note) . '</div>';
            }
            if ($learn_more !== '') {
                $html .= '<div class="aiseo-rec-note"><a href="' . esc_url($learn_more) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Learn more', 'ai-seo-autofix') . '</a></div>';
            }
            $html .= '</div>';
            return $html;
        }

        if (strtoupper($issue_type) === 'ORPHAN_PAGE') {
            if ($summary === '') {
                $summary = __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix');
            }
            $html = '<div class="aiseo-rec">' . esc_html($summary) . '</div>';
            if (!empty($evidence['link_suggestions']) && is_array($evidence['link_suggestions'])) {
                $html .= '<div class="aiseo-rec-note">' . esc_html__('Suggested internal links:', 'ai-seo-autofix') . '</div>';
                $count = 0;
                foreach ($evidence['link_suggestions'] as $suggestion) {
                    if (!is_array($suggestion) || empty($suggestion['source_url'])) {
                        continue;
                    }
                    $anchor = isset($suggestion['anchor_text']) ? (string) $suggestion['anchor_text'] : '';
                    $label = $suggestion['source_url'];
                    if ($anchor !== '') {
                        $label .= ' ' . sprintf(/* translators: %s: text */ __('(anchor: %s)', 'ai-seo-autofix'), $anchor);
                    }
                    $html .= '<div class="aiseo-rec-note">' . esc_html($label) . '</div>';
                    $count += 1;
                    if ($count >= 3) {
                        break;
                    }
                }
            }
            return $html;
        }

        if (is_array($analysis) && !empty($analysis['recommended']['action'])) {
            $action = $analysis['recommended']['action'];
            $post_id = $this->resolve_post_id_from_issue($issue, $action);
            $title_current = $post_id > 0 ? $this->get_effective_seo_title($post_id) : '';
            $desc_current = $post_id > 0 ? $this->get_effective_meta_desc($post_id) : '';
            $title_new = isset($action['seo_title']) ? (string) $action['seo_title'] : '';
            $desc_new = isset($action['meta_description']) ? (string) $action['meta_description'] : '';
            $content_addition = isset($action['content_addition']) ? (string) $action['content_addition'] : '';
            $intro_new = isset($action['intro_new']) ? (string) $action['intro_new'] : '';
            $intro_old = isset($action['intro_old']) ? (string) $action['intro_old'] : '';
            $short_desc_new = isset($action['short_desc_new']) ? (string) $action['short_desc_new'] : '';
            $short_desc_old = isset($action['short_desc_old']) ? (string) $action['short_desc_old'] : '';

            $html = '<div class="aiseo-rec">';
            if ($title_new !== '' || $desc_new !== '') {
                $html .= '<div class="aiseo-diff">';
                if ($title_new !== '') {
                    $html .= '<div class="aiseo-diff-old">' . esc_html($title_current !== '' ? $title_current : __('Current title', 'ai-seo-autofix')) . '</div>';
                    $html .= '<div class="aiseo-diff-new">' . esc_html($title_new) . '</div>';
                }
                if ($desc_new !== '') {
                    $html .= '<div class="aiseo-diff-meta">' . esc_html($desc_new) . '</div>';
                }
                $html .= '</div>';
            }
            if ($intro_new !== '' || $short_desc_new !== '') {
                $old_intro = $intro_new !== '' ? $intro_old : $short_desc_old;
                $new_intro = $intro_new !== '' ? $intro_new : $short_desc_new;
                if ($old_intro === '' && $post_id > 0) {
                    if ($intro_new !== '') {
                        $content = (string) get_post_field('post_content', $post_id);
                        $old_intro = wp_trim_words(wp_strip_all_tags($content), 40, '...');
                    } else {
                        $old_intro = (string) get_post_field('post_excerpt', $post_id);
                    }
                }
                $html .= '<div class="aiseo-diff">';
                if ($old_intro !== '') {
                    $html .= '<div class="aiseo-diff-old">' . esc_html($old_intro) . '</div>';
                }
                if ($new_intro !== '') {
                    $html .= '<div class="aiseo-diff-new">' . esc_html($new_intro) . '</div>';
                }
                $html .= '</div>';
            }
            if ($content_addition !== '') {
                $excerpt = wp_trim_words(wp_strip_all_tags($content_addition), 20, '...');
                $html .= '<div class="aiseo-rec-note">' . esc_html__('Add:', 'ai-seo-autofix') . ' ' . esc_html($excerpt) . '</div>';
            }
            $html .= '</div>';
            return $html;
        }

        if ($summary === '' && is_array($analysis) && !empty($analysis['explanation']['english'])) {
            $summary = (string) $analysis['explanation']['english'];
        }
        if ($summary === '') {
            $summary = __('AI recommendation pending.', 'ai-seo-autofix');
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
        $intro_new = isset($action['intro_new']) ? (string) $action['intro_new'] : '';
        $intro_old = isset($action['intro_old']) ? (string) $action['intro_old'] : '';
        $short_desc_new = isset($action['short_desc_new']) ? (string) $action['short_desc_new'] : '';
        $short_desc_old = isset($action['short_desc_old']) ? (string) $action['short_desc_old'] : '';

        $html = '<div class="aiseo-rec">';

        if ($fix_type === 'REDIRECT_301') {
            $target = isset($action['redirect_target']) ? (string) $action['redirect_target'] : '';
            $html .= '<div>' . esc_html__('301 Redirect ->', 'ai-seo-autofix') . ' <strong>' . esc_html($target) . '</strong></div>';
        } elseif ($fix_type === 'CANONICAL_OVERRIDE') {
            $canonical = isset($action['new_canonical']) ? (string) $action['new_canonical'] : '';
            $html .= '<div>' . esc_html__('Canonical ->', 'ai-seo-autofix') . ' <strong>' . esc_html($canonical) . '</strong></div>';
        } elseif ($fix_type === 'NOINDEX_TO_INDEX') {
            $html .= '<div>' . esc_html__('Remove', 'ai-seo-autofix') . ' <strong>noindex</strong> ' . esc_html__('tag to allow indexing.', 'ai-seo-autofix') . '</div>';
        } elseif ($fix_type === 'INDEX_TO_NOINDEX') {
            $html .= '<div>' . esc_html__('Add', 'ai-seo-autofix') . ' <strong>noindex</strong> ' . esc_html__('tag for low-value page.', 'ai-seo-autofix') . '</div>';
        } elseif ($fix_type === 'INTERNAL_LINK_UPDATE') {
            $target = isset($action['redirect_target']) ? (string) $action['redirect_target'] : '';
            $count = isset($action['updated_posts']) ? (int) $action['updated_posts'] : 0;
            $html .= '<div>' . esc_html__('Internal links updated ->', 'ai-seo-autofix') . ' <strong>' . esc_html($target) . '</strong></div>';
            if ($count > 0) {
                $html .= '<div class="aiseo-rec-note">' . sprintf(/* translators: %d: number */ esc_html__('%d posts updated', 'ai-seo-autofix'), $count) . '</div>';
            }
        } elseif (in_array($fix_type, array('INTRO_UPDATE', 'SHORT_DESC_UPDATE'), true)) {
            $old_intro = $fix_type === 'INTRO_UPDATE' ? $intro_old : $short_desc_old;
            $new_intro = $fix_type === 'INTRO_UPDATE' ? $intro_new : $short_desc_new;
            $html .= '<div class="aiseo-diff">';
            if ($old_intro !== '') {
                $html .= '<div class="aiseo-diff-old">' . esc_html($old_intro) . '</div>';
            }
            if ($new_intro !== '') {
                $html .= '<div class="aiseo-diff-new">' . esc_html($new_intro) . '</div>';
            }
            $html .= '</div>';
        } elseif (in_array($fix_type, array('META_TAG_UPDATE', 'CONTENT_EXPANSION'), true)) {
            if ($title_new !== '' || $desc_new !== '') {
                $html .= '<div class="aiseo-diff">';
                if ($title_new !== '') {
                    $html .= '<div class="aiseo-diff-old">' . esc_html($title_current !== '' ? $title_current : __('Current title', 'ai-seo-autofix')) . '</div>';
                    $html .= '<div class="aiseo-diff-new">' . esc_html($title_new) . '</div>';
                }
                if ($desc_new !== '') {
                    $html .= '<div class="aiseo-diff-meta">' . esc_html($desc_new) . '</div>';
                }
                $html .= '</div>';
            }
            if ($fix_type === 'CONTENT_EXPANSION' && $content_addition !== '') {
                $excerpt = wp_trim_words(wp_strip_all_tags($content_addition), 20, '...');
                $html .= '<div class="aiseo-rec-note">' . esc_html__('Add:', 'ai-seo-autofix') . ' ' . esc_html($excerpt) . '</div>';
            }
        } else {
            $html .= '<div>' . esc_html__('AI suggestion ready.', 'ai-seo-autofix') . '</div>';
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
            $post_id = (int) AISEO_Utils::url_to_post_id($issue_url);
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

    private function render_quick_optimize_modal($apply_nonce) {
        echo '<div class="aiseo-modal" id="aiseo-quick-modal" data-apply-nonce="' . esc_attr($apply_nonce) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-modal-backdrop"></div>';
        echo '<div class="aiseo-modal-content aiseo-quick-modal">';
        echo '<button type="button" class="aiseo-modal-close" aria-label="' . esc_attr__('Close', 'ai-seo-autofix') . '">&times;</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<h3 class="aiseo-quick-title">' . esc_html__('Optimization Suggestion', 'ai-seo-autofix') . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-quick-loading">';
        echo '<div class="aiseo-skeleton-line"></div>';
        echo '<div class="aiseo-skeleton-line"></div>';
        echo '<p>' . esc_html__('Analyzing content & generating suggestions...', 'ai-seo-autofix') . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<div class="aiseo-quick-review" style="display:none;">';
        echo '<div class="aiseo-quick-section aiseo-quick-title-section">';
        echo '<label>' . esc_html__('SEO Title', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-quick-compare">';
        echo '<div class="aiseo-quick-col">';
        echo '<div class="aiseo-quick-label">' . esc_html__('Original', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-diff-old aiseo-quick-old-title"></div>';
        echo '</div>';
        echo '<div class="aiseo-quick-col aiseo-quick-col--new">';
        echo '<div class="aiseo-quick-label">' . esc_html__('AI Suggestion', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<input type="text" class="aiseo-quick-new-title" />';
        echo '<div class="aiseo-quick-counter"><span class="aiseo-quick-title-count">0</span>/60</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-quick-section aiseo-quick-meta-section">';
        echo '<label>' . esc_html__('Meta Description', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-quick-compare">';
        echo '<div class="aiseo-quick-col">';
        echo '<div class="aiseo-quick-label">' . esc_html__('Original', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-diff-old aiseo-quick-old-meta"></div>';
        echo '</div>';
        echo '<div class="aiseo-quick-col aiseo-quick-col--new">';
        echo '<div class="aiseo-quick-label">' . esc_html__('AI Suggestion', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<textarea class="aiseo-quick-new-meta" rows="3"></textarea>';
        echo '<div class="aiseo-quick-counter"><span class="aiseo-quick-meta-count">0</span>/155</div>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-quick-section aiseo-quick-snippet-section">';
        echo '<label>' . esc_html__('Snippet Preview', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-snippet-preview">';
        echo '<div class="aiseo-snippet-url"></div>';
        echo '<div class="aiseo-snippet-title"></div>';
        echo '<div class="aiseo-snippet-meta"></div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-quick-section aiseo-quick-intro-section">';
        echo '<label class="aiseo-quick-intro-label">' . esc_html__('Introduction', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-quick-compare">';
        echo '<div class="aiseo-quick-col">';
        echo '<div class="aiseo-quick-label">' . esc_html__('Original', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<div class="aiseo-diff-old aiseo-quick-old-intro"></div>';
        echo '</div>';
        echo '<div class="aiseo-quick-col aiseo-quick-col--new">';
        echo '<div class="aiseo-quick-label">' . esc_html__('AI Suggestion', 'ai-seo-autofix') . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<textarea class="aiseo-quick-new-intro" rows="5"></textarea>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-quick-section aiseo-quick-faq-section">';
        echo '<label>' . esc_html__('FAQ Question', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<input type="text" class="aiseo-quick-faq-question" />';
        echo '<label>' . esc_html__('FAQ Answer', 'ai-seo-autofix') . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<textarea class="aiseo-quick-faq-answer" rows="4"></textarea>';
        echo '</div>';
        echo '</div>';
        echo '<div class="aiseo-modal-actions">';
        echo '<button type="button" class="aiseo-btn aiseo-btn--primary aiseo-quick-apply-btn">' . esc_html__('Apply Fix', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<button type="button" class="aiseo-btn aiseo-btn--ghost aiseo-quick-refine-btn">' . esc_html__('Refine', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '<button type="button" class="aiseo-btn aiseo-btn--ghost aiseo-modal-close">' . esc_html__('Discard', 'ai-seo-autofix') . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
        echo '</div>';
        echo '<div class="aiseo-modal-status"></div>';
        echo '</div>';
        echo '</div>';
    }

    private function get_effective_title($post_id) {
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
        return '';
    }

    private function get_intro_text_for_post_id($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        $post_type = get_post_type($post_id);
        if ($post_type === 'product') {
            $excerpt = (string) get_post_field('post_excerpt', $post_id);
            return trim(wp_strip_all_tags($excerpt));
        }
        $content = (string) get_post_field('post_content', $post_id);
        if ($content === '') {
            return '';
        }
        $intro = wp_trim_words(wp_strip_all_tags($content), 60, '...');
        return trim($intro);
    }

    private function resolve_issue_post_id($issue, $evidence = array()) {
        $post_id = 0;
        if (is_array($evidence) && isset($evidence['post_id'])) {
            $post_id = (int) $evidence['post_id'];
        }
        if ($post_id <= 0 && is_array($issue) && !empty($issue['url'])) {
            $post_id = (int) AISEO_Utils::url_to_post_id((string) $issue['url']);
        }
        return $post_id;
    }

    private function render_dashboard_styles() {
        return '';
    }

    private function format_llm_summary($analysis) {
        if (!is_array($analysis)) {
            return '-';
        }
        $fix = isset($analysis['recommended']['primary_fix_type']) ? (string) $analysis['recommended']['primary_fix_type'] : '';
        $confidence = isset($analysis['confidence']) ? (float) $analysis['confidence'] : null;
        if ($fix === '') {
            $fix = __('Ready', 'ai-seo-autofix');
        }
        $summary = $fix;
        if ($confidence !== null) {
            $summary = sprintf(/* translators: %1$s: text, %2$s: text */ __('%1$s (conf %2$s)', 'ai-seo-autofix'), $summary, number_format($confidence, 2));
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

    private function normalize_issue_type_key($issue_type) {
        $issue_type = strtoupper(trim((string) $issue_type));
        if ($issue_type === '') {
            return '';
        }
        $issue_type = preg_replace('/\s+/', '_', $issue_type);
        return $issue_type;
    }

    private function is_quick_optimize_issue_type($issue_type) {
        $issue_type = $this->normalize_issue_type_key($issue_type);
        if ($issue_type === '') {
            return false;
        }
        $allowed = array(
            'STRIKING_DISTANCE_TITLE_FIX',
            'STRIKING_DISTANCE_INTRO_FIX',
            'STRIKING_DISTANCE_DEPTH_BOOST',
            'SD_MISSING_IN_TITLE',
            'SD_MISSING_IN_INTRO',
            'SD_CONTENT_DEPTH',
            'STRIKING_DISTANCE',
            'STRIKING_DISTANCE_OPTIMIZATION',
            'OPPORTUNITY_STRIKING_DISTANCE',
            'OPPORTUNITY_LOW_CTR',
            'CTR_OPTIMIZATION_NEEDED',
            'OPPORTUNITY_CONTENT_GAP',
            'MISSING_CONTENT_GAP'
        );
        if (in_array($issue_type, $allowed, true)) {
            return true;
        }
        if (strpos($issue_type, 'STRIKING_DISTANCE') === 0 || strpos($issue_type, 'SD_') === 0) {
            return true;
        }
        if (strpos($issue_type, 'OPPORTUNITY_') === 0) {
            return true;
        }
        return false;
    }

    private function infer_recommended_fix_type($issue_type, $current_fix) {
        $issue_type = strtoupper(trim((string) $issue_type));
        $current_fix = strtoupper(trim((string) $current_fix));
        if ($current_fix !== '' && $current_fix !== 'NO_ACTION') {
            return $current_fix;
        }
        if ($issue_type === 'SCHEMA_PRODUCT_MISSING') {
            return 'SCHEMA_PRODUCT';
        }
        if ($issue_type === 'SCHEMA_LOCALBIZ_MISSING') {
            return 'SCHEMA_LOCALBIZ';
        }
        if (in_array($issue_type, array('SCHEMA_MISSING_ARTICLE', 'SCHEMA_MISSING_FAQ'), true)) {
            return 'SCHEMA_JSONLD';
        }
        if ($issue_type === 'META_MISSING_OR_WEAK') {
            return 'META_TAG_UPDATE';
        }
        if ($issue_type === 'IMAGE_ALT_MISSING') {
            return 'IMAGE_ALT_UPDATE';
        }
        if ($issue_type === 'LINKS_NO_ANCHOR_TEXT') {
            return 'NO_ACTION';
        }
        return $current_fix;
    }

    private function maybe_queue_schema_fix_from_evidence($issue, $evidence, $fix_type) {
        if (!$this->db || !is_object($issue)) {
            return false;
        }
        $fix_type = strtoupper((string) $fix_type);
        if (!in_array($fix_type, array('SCHEMA_PRODUCT', 'SCHEMA_JSONLD', 'SCHEMA_LOCALBIZ'), true)) {
            return false;
        }
        $issue_id = isset($issue->id) ? (int) $issue->id : 0;
        if ($issue_id <= 0) {
            return false;
        }
        $existing = $this->db->get_fix_for_issue_type($issue_id, $fix_type, '');
        if (!empty($existing)) {
            return false;
        }
        if (!is_array($evidence)) {
            $evidence = array();
        }
        $schema = isset($evidence['schema_preview']) ? $evidence['schema_preview'] : array();
        if (is_string($schema)) {
            $schema = AISEO_Utils::json_decode($schema);
        }
        if (!is_array($schema) || empty($schema)) {
            return false;
        }
        $post_id = $this->resolve_issue_post_id($issue, $evidence);
        $url = isset($issue->url) ? (string) $issue->url : '';
        if ($url === '' && $post_id > 0) {
            $url = get_permalink($post_id);
        }
        if ($url === '') {
            return false;
        }
        $action = array(
            'target_url' => $url,
            'post_id' => $post_id,
            'schema_jsonld' => $schema,
            'notes_for_fix_engine' => __('Generated schema suggestion from detection data.', 'ai-seo-autofix')
        );
        $this->db->insert_fix($issue_id, $fix_type, $action, 'pending');
        return true;
    }

    private function llm_fix_ready($analysis) {
        if (!is_array($analysis)) {
            return false;
        }
        if (!empty($analysis['issue_type']) && strtoupper((string) $analysis['issue_type']) === 'ORPHAN_PAGE') {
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

    private function set_growth_notice($ok, $message) {
        $payload = array(
            'ok' => (bool) $ok,
            'message' => (string) $message
        );
        set_transient('aiseo_growth_notice', $payload, 90);
    }

    private function set_robots_notice($ok, $message) {
        $payload = array(
            'ok' => (bool) $ok,
            'message' => (string) $message
        );
        set_transient('aiseo_robots_notice', $payload, 90);
    }

    private function set_sitemap_notice($ok, $message) {
        $payload = array(
            'ok' => (bool) $ok,
            'message' => (string) $message
        );
        set_transient('aiseo_sitemap_notice', $payload, 90);
    }

    private function guard($nonce_action) {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer($nonce_action);
    }

    private function get_settings() {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        return AISEO_Utils::protect_settings($settings);
    }

    private function get_settings_value($key, $default = '') {
        $settings = $this->get_settings();
        return isset($settings[$key]) ? $settings[$key] : $default;
    }
}

