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
        add_filter('http_request_args', array($this, 'filter_http_request_args'), 10, 2);
    }

    public function check_for_updates($transient) {
        if (empty($transient) || empty($transient->checked)) {
            return $transient;
        }
        if (!AISEO_Utils::external_requests_allowed()) {
            return $transient;
        }

        $repo = $this->get_repo();
        if ($repo === '') {
            return $transient;
        }

        $release = $this->get_latest_release();
        if (empty($release['version'])) {
            return $transient;
        }

        $current = defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.0.0';
        if (version_compare($release['version'], $current, '<=')) {
            return $transient;
        }

        $update = (object) array(
            'slug' => dirname($this->plugin_basename),
            'plugin' => $this->plugin_basename,
            'new_version' => $release['version'],
            'url' => $release['html_url'],
            'package' => $release['zipball_url']
        );

        $transient->response[$this->plugin_basename] = $update;
        return $transient;
    }

    public function plugin_info($result, $action, $args) {
        if ($action !== 'plugin_information') {
            return $result;
        }
        if (!AISEO_Utils::external_requests_allowed()) {
            return $result;
        }

        $slug = isset($args->slug) ? (string) $args->slug : '';
        if ($slug !== dirname($this->plugin_basename)) {
            return $result;
        }

        $release = $this->get_latest_release();
        if (empty($release['version'])) {
            return $result;
        }

        $info = new stdClass();
        $info->name = __('AI SEO AutoFix', 'ai-seo-autofix');
        $info->slug = $slug;
        $info->version = $release['version'];
        $info->author = __('Mudassar Hussain', 'ai-seo-autofix');
        $info->homepage = 'https://waflowz.com';
        $info->download_link = $release['zipball_url'];
        $info->sections = array(
            'description' => __('AI SEO AutoFix plugin updates from GitHub releases.', 'ai-seo-autofix'),
            'changelog' => !empty($release['body']) ? wp_kses_post($release['body']) : __('Release details are not available.', 'ai-seo-autofix')
        );
        $info->last_updated = !empty($release['published_at']) ? $release['published_at'] : '';

        return $info;
    }

    public function filter_http_request_args($args, $url) {
        $token = $this->get_token();
        if ($token === '') {
            return $args;
        }
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host) {
            return $args;
        }
        $host = strtolower($host);
        if ($host !== 'api.github.com' && $host !== 'codeload.github.com' && $host !== 'github.com') {
            return $args;
        }

        if (!isset($args['headers']) || !is_array($args['headers'])) {
            $args['headers'] = array();
        }
        $args['headers']['Authorization'] = 'token ' . $token;
        if (!isset($args['headers']['User-Agent'])) {
            $args['headers']['User-Agent'] = 'AISEO-AutoFix/' . (defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.1');
        }

        return $args;
    }

    private function get_latest_release() {
        if (!AISEO_Utils::external_requests_allowed()) {
            return array();
        }
        $cached = get_transient($this->cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        $repo = $this->get_repo();
        if ($repo === '') {
            return array();
        }

        $url = 'https://api.github.com/repos/' . $repo . '/releases/latest';
        $resp = wp_remote_get($url, array('timeout' => 15));
        if (is_wp_error($resp)) {
            return array();
        }

        $code = (int) wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        $data = json_decode($body, true);
        if ($code === 404) {
            $release = $this->get_latest_tag();
            if (!empty($release)) {
                set_transient($this->cache_key, $release, $this->cache_ttl);
            }
            return $release;
        }
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            return array();
        }

        if (!empty($data['prerelease'])) {
            return array();
        }

        $version = $this->normalize_version(isset($data['tag_name']) ? $data['tag_name'] : '');
        if ($version === '') {
            return array();
        }

        $release = array(
            'version' => $version,
            'zipball_url' => isset($data['zipball_url']) ? $data['zipball_url'] : '',
            'html_url' => isset($data['html_url']) ? $data['html_url'] : '',
            'published_at' => isset($data['published_at']) ? $data['published_at'] : '',
            'body' => isset($data['body']) ? $data['body'] : ''
        );

        set_transient($this->cache_key, $release, $this->cache_ttl);
        return $release;
    }

    private function get_latest_tag() {
        if (!AISEO_Utils::external_requests_allowed()) {
            return array();
        }
        $repo = $this->get_repo();
        if ($repo === '') {
            return array();
        }

        $url = 'https://api.github.com/repos/' . $repo . '/tags?per_page=1';
        $resp = wp_remote_get($url, array('timeout' => 15));
        if (is_wp_error($resp)) {
            return array();
        }

        $code = (int) wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        $data = json_decode($body, true);
        if ($code < 200 || $code >= 300 || !is_array($data) || empty($data[0])) {
            return array();
        }

        $tag = $data[0];
        $version = $this->normalize_version(isset($tag['name']) ? $tag['name'] : '');
        if ($version === '') {
            return array();
        }

        return array(
            'version' => $version,
            'zipball_url' => isset($tag['zipball_url']) ? $tag['zipball_url'] : '',
            'html_url' => isset($tag['tarball_url']) ? $tag['tarball_url'] : '',
            'published_at' => '',
            'body' => ''
        );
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

    private function normalize_version($tag) {
        $tag = trim((string) $tag);
        if ($tag === '') {
            return '';
        }
        $tag = ltrim($tag, "vV");
        return $tag;
    }
}
