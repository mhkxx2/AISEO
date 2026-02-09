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
    const URL_INSPECTION_ENDPOINT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    public function __construct($auth) {
        $this->auth = $auth;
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
        return array('ok' => false, 'error' => 'Signals endpoint not implemented');
    }

    public function fetch_sitemaps($property) {
        $property = (string) $property;
        if ($property === '') {
            return array('ok' => false, 'error' => 'Missing property');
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
            return array('ok' => false, 'error' => 'Missing property');
        }

        $defaults = array(
            'startDate' => gmdate('Y-m-d', strtotime('-28 days')),
            'endDate' => gmdate('Y-m-d'),
            'dimensions' => array('query'),
            'rowLimit' => 1000,
            'startRow' => 0,
            'searchType' => 'web'
        );
        $payload = wp_parse_args(is_array($args) ? $args : array(), $defaults);

        $resp = $this->api_post('/sites/' . rawurlencode($property) . '/searchAnalytics/query', $payload);
        if (!$resp['ok']) {
            return $resp;
        }
        $rows = isset($resp['data']['rows']) && is_array($resp['data']['rows']) ? $resp['data']['rows'] : array();
        return array('ok' => true, 'rows' => $rows);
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
            return array('ok' => false, 'error' => 'Missing primary property');
        }

        $days = (int) $days;
        if ($days <= 0) {
            $days = 30;
        }
        if ($days > 180) {
            $days = 180;
        }

        $end_date = gmdate('Y-m-d');
        $start_date = gmdate('Y-m-d', strtotime('-' . $days . ' days'));

        $defaults = array(
            'startDate' => $start_date,
            'endDate' => $end_date,
            'dimensions' => array('query', 'page'),
            'rowLimit' => 1000,
            'startRow' => 0,
            'searchType' => 'web'
        );

        $payload = wp_parse_args(is_array($args) ? $args : array(), $defaults);
        $resp = $this->fetch_search_analytics($property_url, $payload);
        if (empty($resp['ok'])) {
            $code = isset($resp['http_code']) ? (int) $resp['http_code'] : 0;
            if ($code === 403) {
                $resp['error'] = 'GSC access denied or insufficient permissions (HTTP 403).';
            } elseif ($code === 429) {
                $resp['error'] = 'GSC rate limited (HTTP 429). Please retry later.';
            }
            return $resp;
        }

        $rows = isset($resp['rows']) && is_array($resp['rows']) ? $resp['rows'] : array();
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
            'endDate' => $payload['endDate']
        );
    }

    public function inspect_url($property, $url, $language = 'en-US') {
        $property = (string) $property;
        $url = (string) $url;
        if ($property === '' || $url === '') {
            return array('ok' => false, 'error' => 'Missing property or inspection URL');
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
            return array('ok' => false, 'error' => 'Missing property or sitemap URL');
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
            return array('ok' => false, 'error' => 'Missing GSC client credentials');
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

    public function exchange_code($code) {
        $settings = $this->get_settings();
        $client_id = isset($settings['gsc_client_id']) ? trim((string) $settings['gsc_client_id']) : '';
        $client_secret = isset($settings['gsc_client_secret']) ? trim((string) $settings['gsc_client_secret']) : '';
        $redirect_uri = isset($settings['gsc_redirect_uri']) ? trim((string) $settings['gsc_redirect_uri']) : '';
        if ($redirect_uri === '') {
            $redirect_uri = admin_url('admin-post.php?action=aiseo_gsc_oauth');
        }
        if ($client_id === '' || $client_secret === '') {
            return array('ok' => false, 'error' => 'Missing GSC client credentials');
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
            $message = 'HTTP ' . $code;
            if (!empty($data['error']['message'])) {
                $message .= ': ' . $data['error']['message'];
            } elseif (!empty($data['error_description'])) {
                $message .= ': ' . $data['error_description'];
            } elseif (!empty($data['error'])) {
                $message .= ': ' . $data['error'];
            } elseif ($body) {
                $message .= ': ' . trim($body);
            }
            return array('ok' => false, 'error' => $message, 'http_code' => $code);
        }
        return array('ok' => true, 'data' => $data);
    }

    private function get_access_token() {
        $tokens = $this->auth->get_tokens();
        if (empty($tokens['access_token'])) {
            return array('ok' => false, 'error' => 'Missing access token');
        }

        $expires_at = 0;
        if (!empty($tokens['created']) && !empty($tokens['expires_in'])) {
            $expires_at = (int) $tokens['created'] + (int) $tokens['expires_in'];
        }

        if ($expires_at > 0 && time() > ($expires_at - 60)) {
            if (empty($tokens['refresh_token'])) {
                return array('ok' => false, 'error' => 'Access token expired');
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
        $client_id = isset($settings['gsc_client_id']) ? trim((string) $settings['gsc_client_id']) : '';
        $client_secret = isset($settings['gsc_client_secret']) ? trim((string) $settings['gsc_client_secret']) : '';
        if ($client_id === '' || $client_secret === '') {
            return array('ok' => false, 'error' => 'Missing GSC client credentials');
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
}
