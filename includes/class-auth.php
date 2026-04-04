<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Auth {
    private $option_key = 'aiseo_gsc_tokens';

    public function get_tokens() {
        $encrypted = get_option($this->option_key, '');
        if (!$encrypted) {
            return array();
        }
        $json = $this->decrypt($encrypted);
        $data = json_decode($json, true);
        return is_array($data) ? $data : array();
    }

    public function save_tokens($tokens) {
        $json = wp_json_encode($tokens, JSON_UNESCAPED_SLASHES);
        $encrypted = $this->encrypt($json);
        update_option($this->option_key, $encrypted, true);
    }

    public function revoke_tokens() {
        delete_option($this->option_key);
    }

    private function encrypt($plain) {
        if (!function_exists('openssl_encrypt')) {
            return base64_encode($plain);
        }
        $key = hash('sha256', AUTH_KEY . SECURE_AUTH_KEY, true);
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return base64_encode($iv . $cipher);
    }

    private function decrypt($payload) {
        if (!function_exists('openssl_decrypt')) {
            return base64_decode($payload);
        }
        $raw = base64_decode($payload);
        if (!$raw || strlen($raw) < 17) {
            return '';
        }
        $iv = substr($raw, 0, 16);
        $cipher = substr($raw, 16);
        $key = hash('sha256', AUTH_KEY . SECURE_AUTH_KEY, true);
        $plain = openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return $plain ? $plain : '';
    }
}
