<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Serp_Client {
    private $api_key;

    public function __construct($api_key) {
        $this->api_key = $api_key;
    }

    public function account() {
        $url = 'https://serpapi.com/account?api_key=' . urlencode($this->api_key);
        return $this->get_json($url);
    }

    public function google_search($params) {
        $params['api_key'] = $this->api_key;
        if (empty($params['engine'])) {
            $params['engine'] = 'google';
        }
        $url = 'https://serpapi.com/search.json?' . http_build_query($params);
        return $this->get_json($url);
    }

    private function get_json($url) {
        $resp = wp_remote_get($url, array('timeout' => 30));
        if (is_wp_error($resp)) {
            return array('error' => $resp->get_error_message());
        }
        $body = wp_remote_retrieve_body($resp);
        $data = json_decode($body, true);
        return is_array($data) ? $data : array('error' => 'Invalid JSON');
    }
}
