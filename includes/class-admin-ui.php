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
        $counts = $this->db->get_issue_counts();
        $auto_fix = $this->get_settings_value('auto_fix', '0') === '1' ? 'On' : 'Off';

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
        echo '<th>ID</th><th>Type</th><th>Severity</th><th>Impact</th><th>Status</th><th>URL</th><th>Created</th><th>Summary</th><th>LLM</th><th>Actions</th>';
        echo '</tr></thead><tbody>';
        if (!empty($issues)) {
            foreach ($issues as $issue) {
                $evidence = array();
                if (!empty($issue->evidence_json)) {
                    $evidence = AISEO_Utils::json_decode($issue->evidence_json);
                }
                $impact = isset($evidence['impact_score']) ? (int) $evidence['impact_score'] : 0;
                $summary = isset($evidence['human_explanation']) ? (string) $evidence['human_explanation'] : '';
                $llm_analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
                $llm_summary = $this->format_llm_summary($llm_analysis);
                if ($summary === '' && is_array($llm_analysis) && !empty($llm_analysis['explanation']['english'])) {
                    $summary = (string) $llm_analysis['explanation']['english'];
                }
                if ($summary === '') {
                    $summary = '-';
                }

                $actions = $this->issue_action_form('aiseo_llm_analyze_issue', 'LLM Analyze', (int) $issue->id);
                if ($this->llm_root_power_enabled() && $this->llm_fix_ready($llm_analysis)) {
                    $actions .= $this->issue_action_form('aiseo_llm_root_apply_fix', 'Apply Now', (int) $issue->id);
                }

                echo '<tr>';
                echo '<td>' . esc_html($issue->id) . '</td>';
                echo '<td>' . esc_html($issue->issue_type) . '</td>';
                echo '<td>' . esc_html($issue->severity) . '</td>';
                echo '<td>' . esc_html($impact > 0 ? $impact : '-') . '</td>';
                echo '<td>' . esc_html($issue->status) . '</td>';
                echo '<td>' . esc_html($issue->url) . '</td>';
                echo '<td>' . esc_html($issue->created_at) . '</td>';
                echo '<td>' . esc_html($summary) . '</td>';
                echo '<td>' . esc_html($llm_summary) . '</td>';
                echo '<td>' . $actions . '</td>';
                echo '</tr>';
            }
        } else {
            echo '<tr><td colspan="10">No issues found.</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public function render_fixes() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $fixes = $this->db->get_recent_fixes(50);
        echo '<div class="wrap"><h1>Fix Log</h1>';
        $pending_count = $this->db->count_fixes_by_status('pending');
        if ($pending_count > 0) {
            echo '<p>Pending fixes: <strong>' . esc_html($pending_count) . '</strong> ' . $this->simple_action_button('aiseo_bulk_approve_fixes', 'Bulk Approve Pending') . '</p>';
        }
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

