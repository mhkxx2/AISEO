<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Utils {
    private static function is_truthy_option($value) {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return ((int) $value) === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            return in_array($normalized, array('1', 'true', 'yes', 'on'), true);
        }
        return false;
    }

    public static function current_url() {
        $scheme = is_ssl() ? 'https' : 'http';
        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
        $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
        return $scheme . '://' . $host . $uri;
    }

    public static function normalize_url($url) {
        if (!$url) {
            return '';
        }
        $url = trim($url);
        return $url;
    }

    public static function json_encode($data) {
        return wp_json_encode($data, JSON_UNESCAPED_SLASHES);
    }

    public static function json_decode($json) {
        $data = json_decode($json, true);
        return is_array($data) ? $data : array();
    }

    public static function is_yoast_active() {
        return defined('WPSEO_VERSION');
    }

    public static function remote_status($url) {
        if (!$url) {
            return 0;
        }
        $response = wp_remote_head($url, array(
            'timeout' => 5,
            'redirection' => 0,
            'user-agent' => 'AISEO-AutoFix/0.1'
        ));
        if (is_wp_error($response)) {
            return 0;
        }
        return (int) wp_remote_retrieve_response_code($response);
    }

    public static function get_domain($url) {
        if (!$url) {
            return '';
        }
        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!$host && strpos($url, '://') === false) {
            $host = $url;
        }
        return strtolower($host);
    }

    public static function normalize_domain($domain) {
        $domain = self::get_domain($domain);
        if (strpos($domain, 'www.') === 0) {
            $domain = substr($domain, 4);
        }
        return $domain;
    }

    public static function host_matches_domain($host, $domain) {
        $host = strtolower((string) $host);
        $domain = strtolower((string) $domain);
        if (!$host || !$domain) {
            return false;
        }
        if ($host === $domain) {
            return true;
        }
        $suffix = '.' . $domain;
        return substr($host, -strlen($suffix)) === $suffix;
    }

    public static function site_domain() {
        return self::get_domain(home_url());
    }

    public static function external_requests_allowed() {
        $settings = get_option('aiseo_settings', array());
        if (is_array($settings) && array_key_exists('allow_external_requests', $settings)) {
            return self::is_truthy_option($settings['allow_external_requests']);
        }

        $flag = get_option('aiseo_allow_external', '');
        if ($flag !== '') {
            return self::is_truthy_option($flag);
        }

        return false;
    }
}
