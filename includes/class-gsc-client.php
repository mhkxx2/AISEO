<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_GSC_Client {
    private $auth;
    private $settings;

    const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
    const API_BASE = 'https://www.googleapis.com/webmasters/v3';
    const BROKER_BASE = 'https://auth.mudassar.net';
    const URL_INSPECTION_ENDPOINT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
    const DATA_LAG_DAYS = 3;
    const METRICS_CAUTION_START = '2025-05-13';
    const METRICS_CAUTION_END = '2026-04-27';

    /**
     * Search Analytics is final only after a 2-3 day lag.
     * Returns an inclusive window of $days that ends DATA_LAG_DAYS ago.
     */
    public static function reporting_window($days) {
        $days = (int) $days;
        if ($days < 1) {
            $days = 28;
        }
        if ($days > 480) {
            $days = 480;
        }
        $end = gmdate('Y-m-d', strtotime('-' . self::DATA_LAG_DAYS . ' days'));
        $start = gmdate('Y-m-d', strtotime($end . ' -' . ($days - 1) . ' days'));
        return array(
            'startDate' => $start,
            'endDate' => $end,
            'days' => $days,
            'lagDays' => self::DATA_LAG_DAYS
        );
    }

    public static function previous_window($days) {
        $current = self::reporting_window($days);
        $days = (int) $current['days'];
        $prev_end = gmdate('Y-m-d', strtotime($current['startDate'] . ' -1 day'));
        $prev_start = gmdate('Y-m-d', strtotime($prev_end . ' -' . ($days - 1) . ' days'));
        return array(
            'startDate' => $prev_start,
            'endDate' => $prev_end,
            'days' => $days
        );
    }

    public static function metrics_need_caution($start_date, $end_date) {
        $start_date = (string) $start_date;
        $end_date = (string) $end_date;
        if ($start_date === '' || $end_date === '') {
            return false;
        }
        return $start_date <= self::METRICS_CAUTION_END && $end_date >= self::METRICS_CAUTION_START;
    }

    public function __construct($auth) {
        $this->auth = $auth;
    }

    private function external_requests_allowed() {
        return AISEO_Utils::external_requests_allowed();
    }

    public function list_properties() {
        $resp = $this->api_get('/sites');
        if (!$resp['ok']) {
            return $resp;
        }
        $entries = isset($resp['data']['siteEntry']) && is_array($resp['data']['siteEntry']) ? $resp['data']['siteEntry'] : array();
        return array('ok' => true, 'sites' => $entries);
    }

    public function fetch_signals($property, $date_range) {
        return array('ok' => false, 'error' => __('Signals endpoint not implemented', 'ai-seo-autofix'));
    }

    public function fetch_sitemaps($property) {
        $property = (string) $property;
        if ($property === '') {
            return array('ok' => false, 'error' => __('Missing property', 'ai-seo-autofix'));
        }
        $resp = $this->api_get('/sites/' . rawurlencode($property) . '/sitemaps');
        if (!$resp['ok']) {
            return $resp;
        }
        $items = isset($resp['data']['sitemap']) && is_array($resp['data']['sitemap']) ? $resp['data']['sitemap'] : array();
        return array('ok' => true, 'sitemaps' => $items);
    }

    public function fetch_search_analytics($property, $args = array()) {
        $property = (string) $property;
        if ($property === '') {
            return array('ok' => false, 'error' => __('Missing property', 'ai-seo-autofix'));
        }

        $window = self::reporting_window(28);
        $defaults = array(
            'startDate' => $window['startDate'],
            'endDate' => $window['endDate'],
            'dimensions' => array('query'),
            'rowLimit' => 1000,
            'startRow' => 0,
            'type' => 'web'
        );
        $payload = self::normalize_analytics_payload(wp_parse_args(is_array($args) ? $args : array(), $defaults));

        $resp = $this->api_post('/sites/' . rawurlencode($property) . '/searchAnalytics/query', $payload);
        if (!$resp['ok']) {
            return $resp;
        }
        $rows = isset($resp['data']['rows']) && is_array($resp['data']['rows']) ? $resp['data']['rows'] : array();
        return array('ok' => true, 'rows' => $rows);
    }

    public function fetch_crawl_error_samples($property, $category = 'blockedByRobots', $platform = 'web') {
        unset($property, $category, $platform);
        return array(
            'ok' => false,
            'error' => __('The Search Console crawl error samples endpoint is no longer available.', 'ai-seo-autofix'),
            'error_code' => 'endpoint_unavailable',
            'http_code' => 410
        );
    }

    public function get_primary_property() {
        $settings = $this->get_settings();
        $property = isset($settings['gsc_primary_property']) ? trim((string) $settings['gsc_primary_property']) : '';
        return $property;
    }

    /**
     * Fetch Performance Data from GSC (query + page).
     */
    public function get_performance_data($days = 30, $args = array()) {
        $property_url = $this->get_primary_property();
        if ($property_url === '') {
            return array('ok' => false, 'error' => __('Missing primary property', 'ai-seo-autofix'));
        }

        $days = (int) $days;
        if ($days <= 0) {
            $days = 30;
        }
        if ($days > 180) {
            $days = 180;
        }

        $window = self::reporting_window($days);
        $defaults = array(
            'startDate' => $window['startDate'],
            'endDate' => $window['endDate'],
            'dimensions' => array('query', 'page'),
            'rowLimit' => 1000,
            'startRow' => 0,
            'type' => 'web'
        );

        $payload = self::normalize_analytics_payload(wp_parse_args(is_array($args) ? $args : array(), $defaults));
        $page_size = isset($payload['rowLimit']) ? (int) $payload['rowLimit'] : 1000;
        if ($page_size < 1) {
            $page_size = 1000;
        }
        if ($page_size > 25000) {
            $page_size = 25000;
        }
        $explicit_offset = is_array($args) && isset($args['startRow']) && (int) $args['startRow'] > 0;
        $max_rows = $explicit_offset ? $page_size : 5000;

        $rows = array();
        $start_row = isset($payload['startRow']) ? (int) $payload['startRow'] : 0;
        do {
            $page_payload = $payload;
            $page_payload['rowLimit'] = min($page_size, $max_rows - count($rows));
            $page_payload['startRow'] = $start_row;
            $resp = $this->fetch_search_analytics($property_url, $page_payload);
            if (empty($resp['ok'])) {
                $code = isset($resp['http_code']) ? (int) $resp['http_code'] : 0;
                if ($code === 403) {
                    $resp['error'] = __('GSC access denied or insufficient permissions (HTTP 403).', 'ai-seo-autofix');
                } elseif ($code === 429) {
                    $resp['error'] = __('GSC rate limited (HTTP 429). Please retry later.', 'ai-seo-autofix');
                }
                if (empty($rows)) {
                    return $resp;
                }
                break;
            }
            $page_rows = isset($resp['rows']) && is_array($resp['rows']) ? $resp['rows'] : array();
            if (empty($page_rows)) {
                break;
            }
            $rows = array_merge($rows, $page_rows);
            $fetched = count($page_rows);
            $start_row += $fetched;
            if ($explicit_offset || $fetched < $page_payload['rowLimit']) {
                break;
            }
        } while (count($rows) < $max_rows);

        $items = array();
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['keys'][0]) || empty($row['keys'][1])) {
                continue;
            }
            $items[] = array(
                'query' => (string) $row['keys'][0],
                'page' => (string) $row['keys'][1],
                'clicks' => isset($row['clicks']) ? (float) $row['clicks'] : 0.0,
                'impressions' => isset($row['impressions']) ? (float) $row['impressions'] : 0.0,
                'ctr' => isset($row['ctr']) ? (float) $row['ctr'] : 0.0,
                'position' => isset($row['position']) ? (float) $row['position'] : 0.0
            );
        }

        return array(
            'ok' => true,
            'rows' => $rows,
            'items' => $items,
            'startDate' => $payload['startDate'],
            'endDate' => $payload['endDate'],
            'metricsCaution' => self::metrics_need_caution($payload['startDate'], $payload['endDate'])
        );
    }

    private static function normalize_analytics_payload($payload) {
        $payload = is_array($payload) ? $payload : array();
        if (isset($payload['searchType']) && !isset($payload['type'])) {
            $payload['type'] = $payload['searchType'];
        }
        unset($payload['searchType']);
        if (isset($payload['dimensions']) && is_array($payload['dimensions']) && empty($payload['dimensions'])) {
            unset($payload['dimensions']);
        }
        return $payload;
    }

    public function inspect_url($property, $url, $language = 'en-US') {
        $property = (string) $property;
        $url = (string) $url;
        if ($property === '' || $url === '') {
            return array('ok' => false, 'error' => __('Missing property or inspection URL', 'ai-seo-autofix'));
        }
        if (!$this->external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }

        $token = $this->get_access_token();
        if (isset($token['error'])) {
            return $token;
        }

        $body = array(
            'inspectionUrl' => $url,
            'siteUrl' => $property,
            'languageCode' => $language
        );

        $resp = wp_remote_post(self::URL_INSPECTION_ENDPOINT, array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token['access_token'],
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ),
            'body' => wp_json_encode($body, JSON_UNESCAPED_SLASHES)
        ));

        $result = $this->handle_api_response($resp);
        if (!$result['ok']) {
            return $result;
        }

        $index_result = isset($result['data']['inspectionResult']['indexStatusResult']) && is_array($result['data']['inspectionResult']['indexStatusResult'])
            ? $result['data']['inspectionResult']['indexStatusResult']
            : array();

        return array('ok' => true, 'inspection' => $index_result, 'raw' => $result['data']);
    }

    public function submit_sitemap($property, $sitemap_url) {
        $property = (string) $property;
        $sitemap_url = (string) $sitemap_url;
        if ($property === '' || $sitemap_url === '') {
            return array('ok' => false, 'error' => __('Missing property or sitemap URL', 'ai-seo-autofix'));
        }
        $path = '/sites/' . rawurlencode($property) . '/sitemaps/' . rawurlencode($sitemap_url);
        $resp = $this->api_put($path);
        if (!$resp['ok']) {
            return $resp;
        }
        return array('ok' => true);
    }

    public function get_auth_url($state = '') {
        $settings = $this->get_settings();
        $client_id = isset($settings['gsc_client_id']) ? trim((string) $settings['gsc_client_id']) : '';
        $client_secret = isset($settings['gsc_client_secret']) ? trim((string) $settings['gsc_client_secret']) : '';
        $redirect_uri = isset($settings['gsc_redirect_uri']) ? trim((string) $settings['gsc_redirect_uri']) : '';
        if ($redirect_uri === '') {
            $redirect_uri = admin_url('admin-post.php?action=aiseo_gsc_oauth');
        }

        if ($client_id === '' || $client_secret === '') {
            return $this->broker_auth_url($state);
        }

        $params = array(
            'client_id' => $client_id,
            'redirect_uri' => $redirect_uri,
            'response_type' => 'code',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'scope' => 'https://www.googleapis.com/auth/webmasters https://www.googleapis.com/auth/webmasters.readonly'
        );
        if ($state !== '') {
            $params['state'] = $state;
        }

        return array('ok' => true, 'url' => self::AUTH_URL . '?' . http_build_query($params));
    }

    public function redeem_broker_code($broker_code) {
        $broker_code = trim((string) $broker_code);
        if (!preg_match('/^[0-9a-f-]{36}$/i', $broker_code)) {
            return array('ok' => false, 'error' => __('Invalid connection code.', 'ai-seo-autofix'));
        }
        if (!$this->external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }

        $resp = wp_remote_post($this->broker_base() . '/gsc/token', array(
            'timeout' => 30,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => wp_json_encode(array('broker_code' => $broker_code))
        ));
        $parsed = $this->handle_api_response($resp);
        if (empty($parsed['ok'])) {
            return $parsed;
        }
        $token = isset($parsed['data']) && is_array($parsed['data']) ? $parsed['data'] : array();
        if (empty($token['access_token'])) {
            $message = !empty($token['error']) ? (string) $token['error'] : __('Missing access token', 'ai-seo-autofix');
            return array('ok' => false, 'error' => $message);
        }
        $token['created'] = time();
        $token['auth_via'] = 'broker';
        $this->auth->save_tokens($token);
        return array('ok' => true, 'tokens' => $token);
    }

    public function exchange_code($code) {
        $settings = $this->get_settings();
        $client_id = isset($settings['gsc_client_id']) ? trim((string) $settings['gsc_client_id']) : '';
        $client_secret = isset($settings['gsc_client_secret']) ? trim((string) $settings['gsc_client_secret']) : '';
        $redirect_uri = isset($settings['gsc_redirect_uri']) ? trim((string) $settings['gsc_redirect_uri']) : '';
        if ($redirect_uri === '') {
            $redirect_uri = admin_url('admin-post.php?action=aiseo_gsc_oauth');
        }
        if ($client_id === '' || $client_secret === '') {
            return array('ok' => false, 'error' => __('Missing GSC client credentials', 'ai-seo-autofix'));
        }

        $body = array(
            'code' => $code,
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'redirect_uri' => $redirect_uri,
            'grant_type' => 'authorization_code'
        );

        $resp = $this->oauth_post(self::TOKEN_URL, $body);
        if (!$resp['ok']) {
            return $resp;
        }

        $token = $resp['data'];
        if (!isset($token['created'])) {
            $token['created'] = time();
        }
        $this->auth->save_tokens($token);
        return array('ok' => true, 'tokens' => $token);
    }

    public function revoke_tokens() {
        $tokens = $this->auth->get_tokens();
        if (empty($tokens)) {
            $this->auth->revoke_tokens();
            return array('ok' => true);
        }

        $token = '';
        if (!empty($tokens['refresh_token'])) {
            $token = $tokens['refresh_token'];
        } elseif (!empty($tokens['access_token'])) {
            $token = $tokens['access_token'];
        }
        if ($token !== '') {
            $this->oauth_post(self::REVOKE_URL, array('token' => $token));
        }

        $this->auth->revoke_tokens();
        return array('ok' => true);
    }

    public function has_write_scope_from_tokens($tokens = null) {
        if (!is_array($tokens)) {
            $tokens = $this->auth->get_tokens();
        }
        $scope = '';
        if (isset($tokens['scope']) && is_string($tokens['scope'])) {
            $scope = trim($tokens['scope']);
        }
        if ($scope === '') {
            return array('known' => false, 'has_write_scope' => false);
        }

        $parts = preg_split('/\s+/', strtolower($scope));
        $parts = is_array($parts) ? $parts : array();
        $has_write = in_array('https://www.googleapis.com/auth/webmasters', $parts, true);
        return array('known' => true, 'has_write_scope' => $has_write);
    }

    private function get_settings() {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        return $settings;
    }

    private function api_get($path) {
        if (!$this->external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }
        $token = $this->get_access_token();
        if (isset($token['error'])) {
            return $token;
        }

        $url = rtrim(self::API_BASE, '/') . $path;
        $resp = wp_remote_get($url, array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token['access_token'],
                'Accept' => 'application/json'
            )
        ));

        return $this->handle_api_response($resp);
    }

    private function api_post($path, $body) {
        if (!$this->external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }
        $token = $this->get_access_token();
        if (isset($token['error'])) {
            return $token;
        }

        $url = rtrim(self::API_BASE, '/') . $path;
        $resp = wp_remote_post($url, array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token['access_token'],
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ),
            'body' => wp_json_encode($body, JSON_UNESCAPED_SLASHES)
        ));

        return $this->handle_api_response($resp);
    }

    private function api_put($path) {
        if (!$this->external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }
        $token = $this->get_access_token();
        if (isset($token['error'])) {
            return $token;
        }

        $url = rtrim(self::API_BASE, '/') . $path;
        $resp = wp_remote_request($url, array(
            'method' => 'PUT',
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . $token['access_token'],
                'Accept' => 'application/json'
            )
        ));

        return $this->handle_api_response($resp);
    }

    private function oauth_post($url, $body) {
        if (!$this->external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }
        $resp = wp_remote_post($url, array(
            'timeout' => 30,
            'headers' => array(
                'Content-Type' => 'application/x-www-form-urlencoded'
            ),
            'body' => $body
        ));

        return $this->handle_api_response($resp);
    }

    private function handle_api_response($resp) {
        if (is_wp_error($resp)) {
            return array('ok' => false, 'error' => $resp->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $body = wp_remote_retrieve_body($resp);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            $data = array();
        }
        if ($code < 200 || $code >= 300) {
            $message = sprintf(__('HTTP %d', 'ai-seo-autofix'), $code);
            if (!empty($data['error']['message'])) {
                $message .= ': ' . $data['error']['message'];
            } elseif (!empty($data['error_description'])) {
                $message .= ': ' . $data['error_description'];
            } elseif (!empty($data['error'])) {
                $message .= ': ' . $data['error'];
            } elseif ($body) {
                $snippet = $this->sanitize_error_body($body);
                if ($snippet !== '') {
                    $message .= ': ' . $snippet;
                }
            }
            return array('ok' => false, 'error' => $message, 'http_code' => $code);
        }
        return array('ok' => true, 'data' => $data);
    }

    private function sanitize_error_body($body) {
        $body = trim((string) $body);
        if ($body === '') {
            return '';
        }
        $max_len = 220;
        $looks_html = (stripos($body, '<!doctype') !== false || stripos($body, '<html') !== false);
        $text = $looks_html ? wp_strip_all_tags($body) : $body;
        $text = preg_replace('/\s+/', ' ', (string) $text);
        if (strlen($text) > $max_len) {
            $text = substr($text, 0, $max_len) . '...';
        }
        return trim($text);
    }

    private function get_access_token() {
        $tokens = $this->auth->get_tokens();
        if (empty($tokens['access_token'])) {
            return array('ok' => false, 'error' => __('Missing access token', 'ai-seo-autofix'));
        }

        $expires_at = 0;
        if (!empty($tokens['created']) && !empty($tokens['expires_in'])) {
            $expires_at = (int) $tokens['created'] + (int) $tokens['expires_in'];
        }

        if ($expires_at > 0 && time() > ($expires_at - 60)) {
            if (empty($tokens['refresh_token'])) {
                return array('ok' => false, 'error' => __('Access token expired', 'ai-seo-autofix'));
            }
            $refreshed = $this->refresh_access_token($tokens['refresh_token']);
            if (isset($refreshed['error'])) {
                return $refreshed;
            }
            if (!isset($refreshed['refresh_token'])) {
                $refreshed['refresh_token'] = $tokens['refresh_token'];
            }
            if (!isset($refreshed['created'])) {
                $refreshed['created'] = time();
            }
            $this->auth->save_tokens($refreshed);
            $tokens = $refreshed;
        }

        return array('ok' => true, 'access_token' => $tokens['access_token']);
    }

    private function refresh_access_token($refresh_token) {
        $settings = $this->get_settings();
        $stored = $this->auth->get_tokens();
        $via = isset($stored['auth_via']) ? (string) $stored['auth_via'] : '';
        $client_id = isset($settings['gsc_client_id']) ? trim((string) $settings['gsc_client_id']) : '';
        $client_secret = isset($settings['gsc_client_secret']) ? trim((string) $settings['gsc_client_secret']) : '';
        if ($via === 'broker' || $client_id === '' || $client_secret === '') {
            return $this->refresh_with_broker($refresh_token, $stored);
        }

        $body = array(
            'client_id' => $client_id,
            'client_secret' => $client_secret,
            'refresh_token' => $refresh_token,
            'grant_type' => 'refresh_token'
        );

        $resp = $this->oauth_post(self::TOKEN_URL, $body);
        if (!$resp['ok']) {
            return $resp;
        }
        $token = $resp['data'];
        if (!isset($token['created'])) {
            $token['created'] = time();
        }
        return $token;
    }

    private function broker_auth_url($state) {
        $return = admin_url('admin-post.php?action=aiseo_gsc_oauth');
        if (stripos($return, 'https://') !== 0) {
            return array('ok' => false, 'error' => __('Search Console connect requires an HTTPS site.', 'ai-seo-autofix'));
        }
        $params = array('return_url' => $return);
        if ($state !== '') {
            $params['state'] = $state;
        }
        return array(
            'ok' => true,
            'url' => $this->broker_base() . '/gsc/start?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986)
        );
    }

    private function refresh_with_broker($refresh_token, $previous) {
        if (!$this->external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }
        $resp = wp_remote_post($this->broker_base() . '/gsc/refresh', array(
            'timeout' => 30,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => wp_json_encode(array('refresh_token' => $refresh_token))
        ));
        $parsed = $this->handle_api_response($resp);
        if (empty($parsed['ok'])) {
            return $parsed;
        }
        $token = isset($parsed['data']) && is_array($parsed['data']) ? $parsed['data'] : array();
        if (empty($token['access_token'])) {
            return array('ok' => false, 'error' => __('Access token expired', 'ai-seo-autofix'));
        }
        if (empty($token['refresh_token']) && !empty($previous['refresh_token'])) {
            $token['refresh_token'] = $previous['refresh_token'];
        }
        if (empty($token['scope']) && !empty($previous['scope'])) {
            $token['scope'] = $previous['scope'];
        }
        $token['created'] = time();
        $token['auth_via'] = 'broker';
        return $token;
    }

    private function broker_base() {
        $base = apply_filters('aiseo_gsc_broker_url', self::BROKER_BASE);
        $base = is_string($base) ? trim($base) : '';
        if ($base === '' || stripos($base, 'https://') !== 0) {
            $base = self::BROKER_BASE;
        }
        return rtrim($base, '/');
    }
}
