<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_GitHub_Updater {
    private $plugin_file;
    private $plugin_basename;
    private $settings;
    private $cache_key = 'aiseo_github_release_v3';
    private $cache_ttl = MINUTE_IN_SECONDS;

    public function __construct($plugin_file) {
        $this->plugin_file = $plugin_file;
        $this->plugin_basename = plugin_basename($plugin_file);

        add_filter('pre_set_site_transient_update_plugins', array($this, 'check_for_updates'));
        add_filter('site_transient_update_plugins', array($this, 'check_for_updates'));
        add_filter('update_plugins_github.com', array($this, 'github_update'), 10, 3);
        add_filter('plugins_api', array($this, 'plugin_info'), 10, 3);
        add_filter('upgrader_source_selection', array($this, 'fix_source_dir'), 10, 4);
        add_filter('http_request_args', array($this, 'filter_http_request_args'), 10, 2);
        add_filter('plugin_action_links_' . $this->plugin_basename, array($this, 'action_links'));
        add_action('admin_post_aiseo_toggle_auto_update', array($this, 'toggle_auto_update'));
        add_action('admin_post_aiseo_check_updates', array($this, 'check_updates_now'));
        add_action('admin_post_aiseo_install_update', array($this, 'install_update_now'));
        add_action('admin_notices', array($this, 'render_update_notice'));
        add_action('init', array($this, 'enable_auto_updates'));
    }

    public function check_for_updates($transient) {
        if (!is_object($transient)) {
            return $transient;
        }
        if (!isset($transient->response) || !is_array($transient->response)) {
            $transient->response = array();
        }

        $offer = $this->offer();
        if ($offer === null) {
            return $transient;
        }
        if ($offer === false) {
            if (!$this->release_was_cached) {
                unset($transient->response[$this->plugin_basename]);
            }
            return $transient;
        }

        $transient->response[$this->plugin_basename] = $offer;
        if (isset($transient->no_update) && is_array($transient->no_update)) {
            unset($transient->no_update[$this->plugin_basename]);
        }
        return $transient;
    }

    public function github_update($update, $plugin_data, $plugin_file) {
        unset($plugin_data);
        if ($plugin_file !== $this->plugin_basename) {
            return $update;
        }
        $offer = $this->offer();
        if (!$offer) {
            return $update;
        }
        $offer->version = $offer->new_version;
        return $offer;
    }

    public function action_links($links) {
        $plugins = get_site_option('auto_update_plugins', array());
        $plugins = is_array($plugins) ? $plugins : array();
        $enabled = in_array($this->plugin_basename, $plugins, true);
        $url = wp_nonce_url(admin_url('admin-post.php?action=aiseo_toggle_auto_update'), 'aiseo_toggle_auto_update');
        $label = $enabled ? __('Disable auto-updates', 'ai-seo-autofix') : __('Enable auto-updates', 'ai-seo-autofix');
        $links['aiseo-auto-update'] = '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
        $check = wp_nonce_url(admin_url('admin-post.php?action=aiseo_check_updates'), 'aiseo_check_updates');
        $links['aiseo-check-updates'] = '<a href="' . esc_url($check) . '">' . esc_html__('Check for updates', 'ai-seo-autofix') . '</a>';
        return $links;
    }

    public function install_update_now() {
        if (!current_user_can('update_plugins')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_install_update');
        delete_transient($this->cache_key);
        delete_site_transient('update_plugins');

        $release = $this->get_latest_release(true);
        $current = $this->installed_version();
        if (empty($release['version']) || empty($release['zipball_url']) || version_compare($release['version'], $current, '<=')) {
            wp_safe_redirect(admin_url('plugins.php?aiseo_update=current'));
            exit;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        require_once ABSPATH . 'wp-admin/includes/class-plugin-upgrader.php';

        $skin = new Automatic_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $result = $upgrader->run(array(
            'package' => $release['zipball_url'],
            'destination' => WP_PLUGIN_DIR,
            'clear_destination' => true,
            'clear_working' => true,
            'hook_extra' => array(
                'plugin' => $this->plugin_basename,
                'type' => 'plugin',
                'action' => 'update'
            )
        ));

        if (is_wp_error($result) || $result === false) {
            $message = is_wp_error($result) ? $result->get_error_message() : __('Update failed.', 'ai-seo-autofix');
            set_transient('aiseo_growth_notice', array('ok' => false, 'message' => $message), MINUTE_IN_SECONDS);
            wp_safe_redirect(admin_url('plugins.php'));
            exit;
        }

        wp_clean_plugins_cache(true);
        wp_safe_redirect(admin_url('plugins.php?aiseo_update=done'));
        exit;
    }

    public function check_updates_now() {
        if (!current_user_can('update_plugins')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_check_updates');
        delete_transient($this->cache_key);
        delete_site_transient('update_plugins');
        if (function_exists('wp_update_plugins')) {
            wp_update_plugins();
        }
        wp_safe_redirect(admin_url('plugins.php'));
        exit;
    }

    public function render_update_notice() {
        if (!current_user_can('update_plugins')) {
            return;
        }
        $offer = $this->offer();
        if (!$offer) {
            return;
        }
        $url = wp_nonce_url(admin_url('admin-post.php?action=aiseo_install_update'), 'aiseo_install_update');
        echo '<div class="notice notice-warning"><p>';
        echo esc_html(sprintf(/* translators: %1$s: text, %2$s: text */ __('AI SEO AutoFix %1$s is available. You are running %2$s.', 'ai-seo-autofix'), $offer->new_version, defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : ''));
        echo ' <a href="' . esc_url($url) . '">' . esc_html__('Update now', 'ai-seo-autofix') . '</a>';
        echo '</p></div>';
    }

    public function render_update_row($file, $plugin_data) {
        if (!current_user_can('update_plugins')) {
            return;
        }
        $offer = $this->offer();
        if (!$offer) {
            return;
        }
        $installed = isset($plugin_data['Version']) ? (string) $plugin_data['Version'] : '';
        if ($installed !== '' && version_compare($offer->new_version, $installed, '<=')) {
            return;
        }
        $url = wp_nonce_url(admin_url('admin-post.php?action=aiseo_install_update'), 'aiseo_install_update');
        echo '<tr class="plugin-update-tr active"><td colspan="4" class="plugin-update colspanchange"><div class="update-message notice inline notice-warning notice-alt"><p>';
        echo esc_html(sprintf(/* translators: %s: text */ __('AI SEO AutoFix %s is available.', 'ai-seo-autofix'), $offer->new_version));
        echo ' <a href="' . esc_url($url) . '">' . esc_html__('Update now', 'ai-seo-autofix') . '</a>';
        echo '</p></div></td></tr>';
    }

    public function toggle_auto_update() {
        if (!current_user_can('update_plugins')) {
            wp_die(esc_html__('Unauthorized', 'ai-seo-autofix'));
        }
        check_admin_referer('aiseo_toggle_auto_update');
        $plugins = get_site_option('auto_update_plugins', array());
        $plugins = is_array($plugins) ? $plugins : array();
        if (in_array($this->plugin_basename, $plugins, true)) {
            $plugins = array_values(array_diff($plugins, array($this->plugin_basename)));
        } else {
            $plugins[] = $this->plugin_basename;
            $plugins = array_values(array_unique($plugins));
        }
        update_site_option('auto_update_plugins', $plugins);
        update_option('aiseo_auto_update_choice', '1', false);
        wp_safe_redirect(admin_url('plugins.php'));
        exit;
    }

    public function plugin_info($result, $action, $args) {
        if ($action !== 'plugin_information') {
            return $result;
        }

        $slug = isset($args->slug) ? (string) $args->slug : '';
        if ($slug !== $this->slug() && $slug !== 'ai-seo-autofix') {
            return $result;
        }

        $release = $this->get_latest_release();
        if (empty($release['version'])) {
            return $result;
        }

        $info = new stdClass();
        $info->name = 'AI SEO AutoFix';
        $info->slug = $this->slug();
        $info->version = $release['version'];
        $info->author = '<a href="https://mudassar.net/">Mudassar Hussain</a>';
        $info->homepage = 'https://github.com/mhkxx2/AISEO';
        $info->download_link = $release['zipball_url'];
        $info->requires = '6.0';
        $info->requires_php = '7.4';
        $info->tested = '6.7';
        $asset = 'https://raw.githubusercontent.com/mhkxx2/AISEO/master/assets/';
        $info->banners = array(
            'low' => $asset . 'banner-772x250.png',
            'high' => $asset . 'banner-1544x500.png'
        );
        $info->icons = array(
            '1x' => $asset . 'icon-128x128.png',
            '2x' => $asset . 'icon-256x256.png',
            'default' => $asset . 'icon-256x256.png'
        );
        $info->sections = array(
            'description' => $this->plugin_description_html(),
            'changelog' => !empty($release['body']) ? wp_kses_post(wpautop($release['body'])) : __('The latest version is on the master branch.', 'ai-seo-autofix')
        );
        $info->last_updated = !empty($release['published_at']) ? $release['published_at'] : '';

        return $info;
    }

    private function plugin_description_html() {
        return '<p>AI SEO AutoFix finds Google Search Console issues on a WordPress site and applies safe fixes with a rollback. It works beside Yoast SEO.</p>'
            . '<ul>'
            . '<li>One-click Google Search Console connection, with properties loaded after connect.</li>'
            . '<li>Striking-distance queries, low-CTR pages, content gaps, indexing problems, sitemaps, robots.txt, schema, and Core Web Vitals.</li>'
            . '<li>AI providers: OpenAI, Gemini, Claude, DeepSeek, and Grok. Claude, DeepSeek, and Grok load their model list so you can choose the model.</li>'
            . '<li>MCP connector at /wp-json/aiseo/v1/mcp for Grok, Cursor, Claude, Codex, and Antigravity. The connector can scan, generate content, apply a fix, and roll it back.</li>'
            . '<li>Updates install from this GitHub repository.</li>'
            . '</ul>';
    }

    public function fix_source_dir($source, $remote_source, $upgrader, $hook_extra = array()) {
        unset($upgrader);
        if (!is_array($hook_extra)) {
            return $source;
        }
        $plugin = '';
        if (!empty($hook_extra['plugin'])) {
            $plugin = (string) $hook_extra['plugin'];
        } elseif (!empty($hook_extra['plugins']) && is_array($hook_extra['plugins']) && count($hook_extra['plugins']) === 1) {
            $plugin = (string) $hook_extra['plugins'][0];
        }
        if ($plugin !== $this->plugin_basename) {
            return $source;
        }

        $source = trailingslashit($source);
        $folder = dirname($this->plugin_basename);
        if ($folder === '.' || $folder === '') {
            $folder = 'ai-seo-autofix';
        }
        $desired = trailingslashit($remote_source) . $folder . '/';
        if (strtolower(untrailingslashit($source)) === strtolower(untrailingslashit($desired))) {
            return $desired;
        }

        global $wp_filesystem;
        if ($wp_filesystem && $wp_filesystem->move($source, $desired, true)) {
            return $desired;
        }
        if (@rename(untrailingslashit($source), untrailingslashit($desired))) {
            return $desired;
        }

        return new WP_Error('aiseo_update_move', __('Could not prepare the AISEO update folder.', 'ai-seo-autofix'));
    }

    public function enable_auto_updates() {
        if (get_option('aiseo_auto_update_choice', null) !== null) {
            return;
        }
        $plugins = get_site_option('auto_update_plugins', array());
        if (!is_array($plugins)) {
            $plugins = array();
        }
        $plugins[] = $this->plugin_basename;
        update_site_option('auto_update_plugins', array_values(array_unique($plugins)));
        update_option('aiseo_auto_update_choice', '1', false);
    }

    public function filter_http_request_args($args, $url) {
        $token = $this->get_token();
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return $args;
        }
        $host = strtolower($host);
        $github = ($host === 'api.github.com' || $host === 'codeload.github.com' || $host === 'github.com' || $host === 'raw.githubusercontent.com');
        if (!$github) {
            return $args;
        }

        if (!isset($args['headers']) || !is_array($args['headers'])) {
            $args['headers'] = array();
        }
        if (!isset($args['headers']['User-Agent'])) {
            $args['headers']['User-Agent'] = 'AISEO-AutoFix/' . (defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.1');
        }
        if ($token !== '') {
            $args['headers']['Authorization'] = 'token ' . $token;
        }

        return $args;
    }

    private $release_was_cached = false;

    private function installed_version() {
        $header = '0.0.0';
        if (function_exists('get_file_data')) {
            $data = get_file_data($this->plugin_file, array('Version' => 'Version'));
            if (!empty($data['Version'])) {
                $header = (string) $data['Version'];
            }
        }
        $constant = defined('AISEO_AUTOFIX_VERSION') ? (string) AISEO_AUTOFIX_VERSION : $header;
        return version_compare($header, $constant, '<') ? $header : $constant;
    }

    private function get_latest_release($force = false) {
        $this->release_was_cached = false;
        if (!$force) {
            $cached = get_transient($this->cache_key);
            if (is_array($cached) && !empty($cached['version']) && !empty($cached['zipball_url'])) {
                $this->release_was_cached = true;
                return $cached;
            }
        }

        $repo = $this->get_repo();
        if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            return array();
        }

        $resp = wp_remote_get('https://raw.githubusercontent.com/' . $repo . '/master/ai-seo-autofix.php', array(
            'timeout' => 15,
            'headers' => array(
                'Accept' => 'text/plain'
            )
        ));
        if (is_wp_error($resp)) {
            return array();
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $body = (string) wp_remote_retrieve_body($resp);
        if ($code < 200 || $code >= 300) {
            return array();
        }
        if (!preg_match('/^[ \t]*\*[ \t]*Version:[ \t]*([0-9]+(?:\.[0-9]+){1,3})/mi', $body, $match)) {
            return array();
        }

        $release = array(
            'version' => $match[1],
            'zipball_url' => 'https://github.com/' . $repo . '/archive/refs/heads/master.zip',
            'html_url' => 'https://github.com/' . $repo,
            'published_at' => '',
            'body' => ''
        );
        set_transient($this->cache_key, $release, $this->cache_ttl);
        return $release;
    }

    private function offer() {
        $release = $this->get_latest_release();
        if (empty($release['version']) || empty($release['zipball_url'])) {
            return null;
        }
        $current = $this->installed_version();
        if (version_compare($release['version'], $current, '<=')) {
            if ($this->release_was_cached) {
                delete_transient($this->cache_key);
                $fresh = $this->get_latest_release(true);
                if (!empty($fresh['version']) && version_compare($fresh['version'], $current, '>')) {
                    $release = $fresh;
                } else {
                    return false;
                }
            } else {
                return false;
            }
        }
        return (object) array(
            'id' => 'https://github.com/mhkxx2/AISEO',
            'slug' => $this->slug(),
            'plugin' => $this->plugin_basename,
            'new_version' => $release['version'],
            'url' => $release['html_url'],
            'package' => $release['zipball_url'],
            'requires' => '6.0',
            'requires_php' => '7.4',
            'tested' => '6.7',
            'autoupdate' => true
        );
    }

    private function slug() {
        $dir = dirname($this->plugin_basename);
        if ($dir === '.' || $dir === '') {
            return 'ai-seo-autofix';
        }
        return $dir;
    }

    private function get_repo() {
        $code_repo = defined('AISEO_GITHUB_REPO') ? trim((string) AISEO_GITHUB_REPO) : '';
        if ($code_repo !== '') {
            return $code_repo;
        }

        $settings = $this->get_settings();
        $repo = isset($settings['github_repo']) ? trim((string) $settings['github_repo']) : '';
        if ($repo === '' && isset($settings['github_owner']) && isset($settings['github_name'])) {
            $repo = trim((string) $settings['github_owner']) . '/' . trim((string) $settings['github_name']);
        }
        return $repo;
    }

    private function get_token() {
        $code_token = defined('AISEO_GITHUB_TOKEN') ? trim((string) AISEO_GITHUB_TOKEN) : '';
        if ($code_token !== '') {
            return $code_token;
        }

        return '';
    }

    private function get_settings() {
        if (is_array($this->settings)) {
            return $this->settings;
        }
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        $this->settings = $settings;
        return $settings;
    }
}
