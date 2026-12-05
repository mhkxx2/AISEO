<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_GitHub_Updater {
    private $plugin_file;
    private $plugin_basename;
    private $settings;
    private $cache_key = 'aiseo_github_release';
    private $cache_ttl = 6 * HOUR_IN_SECONDS;

    public function __construct($plugin_file) {
        $this->plugin_file = $plugin_file;
        $this->plugin_basename = plugin_basename($plugin_file);

        add_filter('pre_set_site_transient_update_plugins', array($this, 'check_for_updates'));
        add_filter('plugins_api', array($this, 'plugin_info'), 10, 3);
        add_filter('upgrader_source_selection', array($this, 'fix_source_dir'), 10, 4);
        add_filter('http_request_args', array($this, 'filter_http_request_args'), 10, 2);
        add_action('init', array($this, 'enable_auto_updates'));
    }

    public function check_for_updates($transient) {
        if (empty($transient) || !is_object($transient) || empty($transient->checked)) {
            return $transient;
        }

        $release = $this->get_latest_release();
        if (empty($release['version']) || empty($release['zipball_url'])) {
            return $transient;
        }

        $current = defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.0.0';
        if (version_compare($release['version'], $current, '<=')) {
            return $transient;
        }

        $transient->response[$this->plugin_basename] = (object) array(
            'slug' => $this->slug(),
            'plugin' => $this->plugin_basename,
            'new_version' => $release['version'],
            'url' => $release['html_url'],
            'package' => $release['zipball_url'],
            'requires' => '6.0',
            'requires_php' => '7.4',
            'tested' => '6.7'
        );
        return $transient;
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
        $info->author = 'Mudassar Hussain';
        $info->homepage = 'https://github.com/mhkxx2/AISEO';
        $info->download_link = $release['zipball_url'];
        $info->requires = '6.0';
        $info->requires_php = '7.4';
        $info->tested = '6.7';
        $info->sections = array(
            'description' => __('AI SEO AutoFix updates itself from the GitHub repository when a newer version is published.', 'ai-seo-autofix'),
            'changelog' => !empty($release['body']) ? wp_kses_post(wpautop($release['body'])) : __('The latest version is on the master branch.', 'ai-seo-autofix')
        );
        $info->last_updated = !empty($release['published_at']) ? $release['published_at'] : '';

        return $info;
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

    private function get_latest_release() {
        $cached = get_transient($this->cache_key);
        if (is_array($cached) && !empty($cached['version']) && !empty($cached['zipball_url'])) {
            return $cached;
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
