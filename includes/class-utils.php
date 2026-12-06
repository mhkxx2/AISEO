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

    /**
     * Resolve a public URL to a post ID.
     * url_to_postid() misses trailing-slash, scheme, and some pretty-permalink variants.
     */
    public static function url_to_post_id($url) {
        $url = self::normalize_url($url);
        if ($url === '') {
            return 0;
        }

        $candidates = array($url, untrailingslashit($url), trailingslashit($url));
        if (strpos($url, 'http://') === 0) {
            $candidates[] = 'https://' . substr($url, 7);
        } elseif (strpos($url, 'https://') === 0) {
            $candidates[] = 'http://' . substr($url, 8);
        }

        $candidates = array_values(array_unique(array_filter($candidates)));
        foreach ($candidates as $candidate) {
            $post_id = (int) url_to_postid($candidate);
            if ($post_id > 0) {
                return $post_id;
            }
        }

        $path = wp_parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? trim($path, '/') : '';
        if ($path === '') {
            $front_id = (int) get_option('page_on_front');
            return $front_id > 0 ? $front_id : 0;
        }

        $types = array('post', 'page');
        if (post_type_exists('product')) {
            $types[] = 'product';
        }

        $page = get_page_by_path($path, OBJECT, $types);
        if ($page && isset($page->ID)) {
            return (int) $page->ID;
        }

        $parts = explode('/', $path);
        $slug = (string) end($parts);
        if ($slug === '') {
            return 0;
        }

        $posts = get_posts(array(
            'name' => $slug,
            'post_type' => $types,
            'post_status' => 'publish',
            'numberposts' => 1,
            'fields' => 'ids'
        ));
        if (!empty($posts)) {
            return (int) $posts[0];
        }

        return 0;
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

    /**
     * product, store, collection, article, or page.
     * WooCommerce products, the shop, the store homepage, product archives, and other store pages are commercial.
     * Blog posts stay articles, including on a store that also has a blog.
     * A site without WooCommerce keeps the article and page behavior.
     */
    public static function page_surface($post_id = 0, $url = '') {
        $post_id = (int) $post_id;
        $post_type = ($post_id > 0 && function_exists('get_post_type')) ? (string) get_post_type($post_id) : '';
        $woo = function_exists('post_type_exists') && post_type_exists('product');
        if ($post_type === 'product') {
            return 'product';
        }
        if ($woo && self::is_store_front($post_id, $url)) {
            return 'store';
        }
        if ($woo && self::is_product_archive_url($url)) {
            return 'collection';
        }
        if ($post_type === 'post') {
            return 'article';
        }
        if ($woo && $post_type === 'page') {
            return 'collection';
        }
        return $post_type === 'page' ? 'page' : 'article';
    }

    public static function is_commerce_surface($surface) {
        return in_array((string) $surface, array('product', 'store', 'collection'), true);
    }

    /**
     * Cart, checkout, account, and wishlist pages should stay out of the index.
     */
    public static function should_stay_noindex($post_id = 0, $url = '') {
        $post_id = (int) $post_id;
        $url = (string) $url;
        $ids = self::utility_page_ids();
        if ($post_id > 0 && in_array($post_id, $ids, true)) {
            return true;
        }
        if ($url !== '' && $post_id <= 0) {
            $resolved = (int) self::url_to_post_id($url);
            if ($resolved > 0 && in_array($resolved, $ids, true)) {
                return true;
            }
        }
        $path = wp_parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? strtolower(trim($path, '/')) : '';
        if ($path === '') {
            return false;
        }
        foreach (self::utility_path_slugs() as $slug) {
            $slug = strtolower(trim((string) $slug, '/'));
            if ($slug === '') {
                continue;
            }
            if ($path === $slug || strpos($path, $slug . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    public static function is_blog_copy($text) {
        $text = strtolower(trim(wp_strip_all_tags((string) $text)));
        if ($text === '') {
            return false;
        }
        $phrases = array(
            'in this article',
            'in this guide',
            'in this post',
            'in this blog',
            'ultimate guide',
            'best alternatives',
            'alternatives to',
            'alternative to',
            "let's dive",
            'let us dive',
            'everything you need to know',
            'keep reading',
            'read on to',
            'buying guide',
            'this blog post'
        );
        foreach ($phrases as $phrase) {
            if (strpos($text, $phrase) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function is_store_front($post_id, $url) {
        $post_id = (int) $post_id;
        if ($post_id > 0 && function_exists('wc_get_page_id')) {
            $shop_id = (int) wc_get_page_id('shop');
            if ($shop_id > 0 && $shop_id === $post_id) {
                return true;
            }
        }
        $front_id = (int) get_option('page_on_front');
        if ($front_id > 0 && $post_id > 0 && $front_id === $post_id && post_type_exists('product')) {
            return true;
        }
        $path = '';
        if ($url !== '') {
            $parsed = wp_parse_url($url, PHP_URL_PATH);
            $path = is_string($parsed) ? trim($parsed, '/') : '';
        }
        if ($url !== '' && $path === '' && post_type_exists('product')) {
            return true;
        }
        return false;
    }

    private static function is_product_archive_url($url) {
        $url = (string) $url;
        if ($url === '' || !function_exists('get_term_by')) {
            return false;
        }
        $path = wp_parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? trim($path, '/') : '';
        if ($path === '') {
            return false;
        }
        foreach (array('product-category', 'product-tag', 'product_cat', 'product_tag') as $base) {
            if ($path === $base || strpos($path, $base . '/') !== false) {
                return true;
            }
        }
        $parts = explode('/', $path);
        $slug = (string) end($parts);
        if ($slug === '') {
            return false;
        }
        foreach (array('product_cat', 'product_tag') as $taxonomy) {
            if (!taxonomy_exists($taxonomy)) {
                continue;
            }
            $term = get_term_by('slug', $slug, $taxonomy);
            if ($term && !is_wp_error($term)) {
                return true;
            }
        }
        return false;
    }

    private static function utility_page_ids() {
        $ids = array();
        if (function_exists('wc_get_page_id')) {
            foreach (array('cart', 'checkout', 'myaccount') as $key) {
                $id = (int) wc_get_page_id($key);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        foreach (array('yith_wcwl_wishlist_page_id', 'tinvwl-page') as $option) {
            $id = (int) get_option($option);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    private static function utility_path_slugs() {
        $slugs = array('cart', 'checkout', 'my-account', 'myaccount', 'wishlist');
        foreach (self::utility_page_ids() as $id) {
            $permalink = get_permalink($id);
            $path = is_string($permalink) ? wp_parse_url($permalink, PHP_URL_PATH) : '';
            if (is_string($path) && trim($path, '/') !== '') {
                $slugs[] = trim($path, '/');
            }
        }
        return array_values(array_unique($slugs));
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

    public static function enable_external_requests() {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        $settings['allow_external_requests'] = '1';
        update_option('aiseo_settings', $settings, false);
        update_option('aiseo_allow_external', '1', false);
    }

    public static function secret_fields() {
        return array('openai_api_key', 'gemini_api_key', 'claude_api_key', 'deepseek_api_key', 'grok_api_key');
    }

    public static function seal_secret($plain) {
        $plain = trim((string) $plain);
        if ($plain === '' || self::is_sealed($plain)) {
            return $plain;
        }
        if (!function_exists('openssl_encrypt') || !defined('AUTH_KEY')) {
            return $plain;
        }
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', self::secret_key(), OPENSSL_RAW_DATA, $iv);
        if ($cipher === false) {
            return $plain;
        }
        return 'aiseo1:' . base64_encode($iv . $cipher);
    }

    public static function open_secret($stored) {
        $stored = (string) $stored;
        if ($stored === '' || !self::is_sealed($stored)) {
            return $stored;
        }
        if (!function_exists('openssl_decrypt') || !defined('AUTH_KEY')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 7), true);
        if ($raw === false || strlen($raw) < 17) {
            return '';
        }
        $plain = openssl_decrypt(substr($raw, 16), 'AES-256-CBC', self::secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return is_string($plain) ? $plain : '';
    }

    public static function secret_is_set($stored) {
        return trim(self::open_secret($stored)) !== '';
    }

    public static function protect_settings($settings) {
        if (!is_array($settings)) {
            return array();
        }
        $changed = false;
        foreach (self::secret_fields() as $field) {
            if (!isset($settings[$field]) || !is_string($settings[$field]) || $settings[$field] === '') {
                continue;
            }
            if (self::is_sealed($settings[$field])) {
                continue;
            }
            $sealed = self::seal_secret($settings[$field]);
            if ($sealed !== $settings[$field]) {
                $settings[$field] = $sealed;
                $changed = true;
            }
        }
        if ($changed) {
            update_option('aiseo_settings', $settings, true);
        }
        return $settings;
    }

    public static function is_sealed($value) {
        return strpos((string) $value, 'aiseo1:') === 0;
    }

    private static function secret_key() {
        $extra = defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '';
        return hash('sha256', AUTH_KEY . $extra, true);
    }
}
