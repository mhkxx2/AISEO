<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Yoast_Integration {
    private $fix_engine;

    public function __construct($fix_engine) {
        $this->fix_engine = $fix_engine;
        add_filter('wpseo_canonical', array($this, 'filter_canonical'));
        add_filter('wpseo_robots', array($this, 'filter_robots'));
        add_filter('wpseo_schema_graph_pieces', array($this, 'filter_schema_graph_pieces'), 20, 2);
        add_filter('wpseo_schema_graph', array($this, 'filter_schema_graph'), 20, 2);
    }

    private function is_enabled() {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            return true;
        }
        return !isset($settings['yoast_integration']) || $settings['yoast_integration'] === '1';
    }

    public function filter_canonical($canonical) {
        if (!AISEO_Utils::is_yoast_active() || !$this->is_enabled()) {
            return $canonical;
        }
        $url = AISEO_Utils::normalize_url(AISEO_Utils::current_url());
        $fix = $this->fix_engine->get_fix_for_url($url, 'CANONICAL_OVERRIDE');
        if (!$fix) {
            return $canonical;
        }
        $action = AISEO_Utils::json_decode($fix->action_json);
        if (!empty($action['new_canonical'])) {
            return $action['new_canonical'];
        }
        return $canonical;
    }

    public function filter_robots($robots) {
        if (!AISEO_Utils::is_yoast_active() || !$this->is_enabled()) {
            return $robots;
        }
        $robots = (array) $robots;
        $url = AISEO_Utils::normalize_url(AISEO_Utils::current_url());
        $fix_noindex = $this->fix_engine->get_fix_for_url($url, 'INDEX_TO_NOINDEX');
        $fix_index = $this->fix_engine->get_fix_for_url($url, 'NOINDEX_TO_INDEX');
        if ($fix_noindex) {
            $robots = array_diff($robots, array('index'));
            $robots[] = 'noindex';
        }
        if ($fix_index) {
            $robots = array_diff($robots, array('noindex'));
            $robots[] = 'index';
        }
        $robots = array_values(array_unique($robots));
        return $robots;
    }

    public static function get_yoast_focus_keyword($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        $value = '';
        if (class_exists('WPSEO_Meta') && method_exists('WPSEO_Meta', 'get_value')) {
            $value = (string) WPSEO_Meta::get_value('focuskw', $post_id);
            if ($value === '') {
                $value = (string) WPSEO_Meta::get_value('focuskeywords', $post_id);
            }
        }
        if ($value === '') {
            $value = (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true);
        }
        return trim($value);
    }

    public static function get_yoast_meta_value($post_id, $key) {
        $post_id = (int) $post_id;
        $key = sanitize_key((string) $key);
        if ($post_id <= 0 || $key === '') {
            return '';
        }
        $value = '';
        if (class_exists('WPSEO_Meta') && method_exists('WPSEO_Meta', 'get_value')) {
            $value = (string) WPSEO_Meta::get_value($key, $post_id);
        }
        if ($value === '') {
            $value = (string) get_post_meta($post_id, '_yoast_wpseo_' . $key, true);
        }
        return trim($value);
    }

    public static function update_yoast_meta($post_id, $key, $value) {
        $post_id = (int) $post_id;
        $key = sanitize_key((string) $key);
        if ($post_id <= 0 || $key === '') {
            return false;
        }
        $value = is_string($value) ? trim($value) : '';
        $updated = false;

        if (class_exists('WPSEO_Meta') && method_exists('WPSEO_Meta', 'set_value')) {
            WPSEO_Meta::set_value($key, $value, $post_id);
            $updated = true;
        }

        $meta_key = '_yoast_wpseo_' . $key;
        if ($value === '') {
            delete_post_meta($post_id, $meta_key);
        } else {
            update_post_meta($post_id, $meta_key, $value);
        }

        return $updated || true;
    }

    public static function allow_existing_yoast_override() {
        $settings = get_option('aiseo_settings', array());
        return is_array($settings) && isset($settings['allow_override_existing_yoast_meta']) && $settings['allow_override_existing_yoast_meta'] === '1';
    }

    public static function upsert_yoast_redirect($source_url, $target_url, $type = '301') {
        if (!class_exists('WPSEO_Redirect_Manager')) {
            return array('ok' => false, 'error' => __('Yoast redirect manager not available', 'ai-seo-autofix'));
        }
        $source_path = (string) wp_parse_url((string) $source_url, PHP_URL_PATH);
        if ($source_path === '') {
            $source_path = (string) $source_url;
        }
        $target_url = trim((string) $target_url);
        if ($target_url === '' || $source_path === '') {
            return array('ok' => false, 'error' => __('Missing source or target', 'ai-seo-autofix'));
        }

        try {
            $manager = new WPSEO_Redirect_Manager();
            $candidates = array(
                array('create_redirect', array($source_path, $target_url, (string) $type)),
                array('create_redirect', array($source_path, $target_url)),
                array('add_redirect', array($source_path, $target_url, (string) $type)),
                array('add_redirect', array($source_path, $target_url)),
                array('save_redirect', array($source_path, $target_url, (string) $type)),
                array('save_redirect', array($source_path, $target_url))
            );
            foreach ($candidates as $call) {
                $method = $call[0];
                $args = $call[1];
                if (!method_exists($manager, $method)) {
                    continue;
                }
                try {
                    $result = call_user_func_array(array($manager, $method), $args);
                    if ($result !== false) {
                        return array('ok' => true, 'source_path' => $source_path);
                    }
                } catch (Exception $e) {
                    continue;
                } catch (Error $e) {
                    continue;
                }
            }
        } catch (Exception $e) {
            return array('ok' => false, 'error' => $e->getMessage());
        } catch (Error $e) {
            return array('ok' => false, 'error' => $e->getMessage());
        }

        return array('ok' => false, 'error' => __('Could not call Yoast redirect API', 'ai-seo-autofix'));
    }

    public static function remove_yoast_redirect($source_url) {
        if (!class_exists('WPSEO_Redirect_Manager')) {
            return array('ok' => false, 'error' => __('Yoast redirect manager not available', 'ai-seo-autofix'));
        }
        $source_path = (string) wp_parse_url((string) $source_url, PHP_URL_PATH);
        if ($source_path === '') {
            $source_path = (string) $source_url;
        }
        if ($source_path === '') {
            return array('ok' => false, 'error' => __('Missing source', 'ai-seo-autofix'));
        }

        try {
            $manager = new WPSEO_Redirect_Manager();
            $candidates = array(
                array('delete_redirect', array($source_path)),
                array('remove_redirect', array($source_path)),
                array('delete', array($source_path))
            );
            foreach ($candidates as $call) {
                $method = $call[0];
                $args = $call[1];
                if (!method_exists($manager, $method)) {
                    continue;
                }
                try {
                    $result = call_user_func_array(array($manager, $method), $args);
                    if ($result !== false) {
                        return array('ok' => true);
                    }
                } catch (Exception $e) {
                    continue;
                } catch (Error $e) {
                    continue;
                }
            }
        } catch (Exception $e) {
            return array('ok' => false, 'error' => $e->getMessage());
        } catch (Error $e) {
            return array('ok' => false, 'error' => $e->getMessage());
        }

        return array('ok' => false, 'error' => __('Could not call Yoast redirect delete API', 'ai-seo-autofix'));
    }

    public function inject_into_yoast_schema($data) {
        if (!is_array($data) || empty($data)) {
            return null;
        }
        return new AISEO_Yoast_Schema_Piece($data);
    }

    public function filter_schema_graph_pieces($pieces, $context = null) {
        if (!AISEO_Utils::is_yoast_active() || !$this->is_enabled() || !is_singular()) {
            return $pieces;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return $pieces;
        }
        $candidates = $this->collect_schema_candidates($post_id);
        if (empty($candidates)) {
            return $pieces;
        }
        foreach ($candidates as $schema_node) {
            $types = $this->schema_node_types($schema_node);
            if (in_array('article', $types, true) || in_array('blogposting', $types, true)) {
                continue;
            }
            $piece = $this->inject_into_yoast_schema($schema_node);
            if ($piece) {
                $pieces[] = $piece;
            }
        }
        return $pieces;
    }

    public function filter_schema_graph($graph, $context = null) {
        if (!AISEO_Utils::is_yoast_active() || !$this->is_enabled() || !is_singular()) {
            return $graph;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return $graph;
        }
        if (!is_array($graph)) {
            $graph = array();
        }

        $candidates = $this->collect_schema_candidates($post_id);
        if (empty($candidates)) {
            return $graph;
        }

        $existing_ids = array();
        $existing_types = array();
        foreach ($graph as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['@id']) && is_string($node['@id']) && $node['@id'] !== '') {
                $existing_ids[strtolower($node['@id'])] = true;
            }
            $node_types = $this->schema_node_types($node);
            foreach ($node_types as $type) {
                $existing_types[$type] = true;
            }
        }

        $base_url = get_permalink($post_id);
        if (!$base_url) {
            $base_url = home_url('/');
        }
        $idx = 1;
        foreach ($candidates as $schema_node) {
            $types = $this->schema_node_types($schema_node);
            if (empty($types)) {
                continue;
            }
            if (in_array('article', $types, true) || in_array('blogposting', $types, true)) {
                continue;
            }

            $node = $schema_node;
            if (!isset($node['@id']) || !is_string($node['@id']) || trim($node['@id']) === '') {
                $node['@id'] = trailingslashit($base_url) . '#ai-seo-' . sanitize_title($types[0]) . '-' . $idx;
                $idx += 1;
            }

            $id_key = strtolower((string) $node['@id']);
            if (isset($existing_ids[$id_key])) {
                continue;
            }
            $type_overlap = false;
            foreach ($types as $type) {
                if (isset($existing_types[$type])) {
                    $type_overlap = true;
                    break;
                }
            }
            if ($type_overlap) {
                continue;
            }

            $graph[] = $node;
            $existing_ids[$id_key] = true;
            foreach ($types as $type) {
                $existing_types[$type] = true;
            }
        }

        return $graph;
    }

    private function collect_schema_candidates($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return array();
        }

        $candidates = array();
        $raw_meta = get_post_meta($post_id, '_aiseo_schema_jsonld', true);
        if (is_string($raw_meta) && trim($raw_meta) !== '') {
            $decoded = AISEO_Utils::json_decode($raw_meta);
            $candidates = array_merge($candidates, $this->schema_to_nodes($decoded));
        }

        $url = get_permalink($post_id);
        if ($url && $this->fix_engine) {
            $fix_types = array('SCHEMA_LOCALBIZ', 'SCHEMA_PRODUCT', 'SCHEMA_JSONLD');
            foreach ($fix_types as $fix_type) {
                $fix = $this->fix_engine->get_fix_for_url($url, $fix_type);
                if (!$fix || empty($fix->action_json)) {
                    continue;
                }
                $action = AISEO_Utils::json_decode($fix->action_json);
                $schema = isset($action['schema_jsonld']) ? $action['schema_jsonld'] : array();
                if (is_string($schema)) {
                    $schema = AISEO_Utils::json_decode($schema);
                }
                $candidates = array_merge($candidates, $this->schema_to_nodes($schema));
            }
        }

        // Runtime fallback: if no applied schema yet, build from current context/settings.
        if (empty($candidates)) {
            $product = $this->build_runtime_product_schema($post_id);
            if (!empty($product)) {
                $candidates[] = $product;
            }
            $localbiz = $this->build_runtime_localbusiness_schema($post_id);
            if (!empty($localbiz)) {
                $candidates[] = $localbiz;
            }
        }

        return $this->dedupe_schema_nodes($candidates);
    }

    private function schema_to_nodes($schema) {
        if (!is_array($schema) || empty($schema)) {
            return array();
        }
        if (isset($schema['@graph']) && is_array($schema['@graph'])) {
            return array_values(array_filter($schema['@graph'], 'is_array'));
        }
        if (isset($schema[0]) && is_array($schema[0])) {
            return array_values(array_filter($schema, 'is_array'));
        }
        return array($schema);
    }

    private function dedupe_schema_nodes($nodes) {
        $out = array();
        $seen = array();
        foreach ((array) $nodes as $node) {
            if (!is_array($node) || empty($node)) {
                continue;
            }
            $hash = md5(wp_json_encode($node, JSON_UNESCAPED_SLASHES));
            if (isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;
            $out[] = $node;
        }
        return $out;
    }

    private function schema_node_types($node) {
        if (!is_array($node)) {
            return array();
        }
        $types = array();
        if (isset($node['@type'])) {
            if (is_array($node['@type'])) {
                foreach ($node['@type'] as $type) {
                    if (is_string($type) && $type !== '') {
                        $types[] = strtolower($type);
                    }
                }
            } elseif (is_string($node['@type']) && $node['@type'] !== '') {
                $types[] = strtolower($node['@type']);
            }
        }
        return array_values(array_unique($types));
    }

    private function build_runtime_product_schema($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || get_post_type($post_id) !== 'product') {
            return array();
        }
        $settings = get_option('aiseo_settings', array());
        if (is_array($settings) && isset($settings['schema_enable_product']) && $settings['schema_enable_product'] !== '1') {
            return array();
        }

        $url = get_permalink($post_id);
        if (!$url) {
            return array();
        }
        $schema = array(
            '@type' => 'Product',
            'name' => wp_strip_all_tags((string) get_the_title($post_id)),
            'url' => $url
        );

        $desc = get_post_field('post_excerpt', $post_id);
        if (!is_string($desc) || trim($desc) === '') {
            $desc = wp_trim_words(wp_strip_all_tags((string) get_post_field('post_content', $post_id)), 40, '');
        }
        if (is_string($desc) && trim($desc) !== '') {
            $schema['description'] = trim($desc);
        }

        if (has_post_thumbnail($post_id)) {
            $img = wp_get_attachment_image_url(get_post_thumbnail_id($post_id), 'full');
            if ($img) {
                $schema['image'] = $img;
            }
        }

        $currency = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'USD';
        $price = '';
        $in_stock = true;
        if (function_exists('wc_get_product')) {
            $wc_product = wc_get_product($post_id);
            if ($wc_product) {
                $price = (string) $wc_product->get_price();
                $in_stock = (bool) $wc_product->is_in_stock();
                $brand = (string) $wc_product->get_attribute('pa_brand');
                if ($brand !== '') {
                    $schema['brand'] = array(
                        '@type' => 'Brand',
                        'name' => $brand
                    );
                }
            }
        }
        if ($price !== '' && is_numeric($price)) {
            $schema['offers'] = array(
                '@type' => 'Offer',
                'price' => (string) $price,
                'priceCurrency' => strtoupper($currency !== '' ? $currency : 'USD'),
                'availability' => $in_stock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                'url' => $url
            );
        }

        return $schema;
    }

    private function build_runtime_localbusiness_schema($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return array();
        }
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        if (isset($settings['schema_enable_localbiz']) && $settings['schema_enable_localbiz'] !== '1') {
            return array();
        }

        $contact_slug = isset($settings['localbiz_contact_slug']) ? sanitize_title((string) $settings['localbiz_contact_slug']) : 'contact';
        $post = get_post($post_id);
        $is_target_page = is_front_page() || ($post && $contact_slug !== '' && $post->post_name === $contact_slug);
        if (!$is_target_page) {
            return array();
        }

        $name = isset($settings['localbiz_name']) ? trim((string) $settings['localbiz_name']) : trim((string) get_bloginfo('name'));
        $phone = isset($settings['localbiz_phone']) ? trim((string) $settings['localbiz_phone']) : '';
        $street = isset($settings['localbiz_street']) ? trim((string) $settings['localbiz_street']) : '';
        $city = isset($settings['localbiz_city']) ? trim((string) $settings['localbiz_city']) : '';
        $country = isset($settings['localbiz_country']) ? strtoupper(trim((string) $settings['localbiz_country'])) : '';
        if ($name === '' || $phone === '' || $street === '' || $city === '' || $country === '') {
            return array();
        }

        $url = get_permalink($post_id);
        if (!$url) {
            $url = home_url('/');
        }
        $schema = array(
            '@type' => 'LocalBusiness',
            'name' => $name,
            'url' => $url,
            'telephone' => $phone,
            'address' => array(
                '@type' => 'PostalAddress',
                'streetAddress' => $street,
                'addressLocality' => $city,
                'addressRegion' => isset($settings['localbiz_region']) ? trim((string) $settings['localbiz_region']) : '',
                'postalCode' => isset($settings['localbiz_postal_code']) ? trim((string) $settings['localbiz_postal_code']) : '',
                'addressCountry' => $country
            )
        );

        $hours = isset($settings['localbiz_opening_hours']) ? trim((string) $settings['localbiz_opening_hours']) : '';
        $price_range = isset($settings['localbiz_price_range']) ? trim((string) $settings['localbiz_price_range']) : '';
        if ($hours !== '') {
            $schema['openingHours'] = $hours;
        }
        if ($price_range !== '') {
            $schema['priceRange'] = $price_range;
        }

        $lat = isset($settings['localbiz_latitude']) ? trim((string) $settings['localbiz_latitude']) : '';
        $lng = isset($settings['localbiz_longitude']) ? trim((string) $settings['localbiz_longitude']) : '';
        if ($lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng)) {
            $schema['geo'] = array(
                '@type' => 'GeoCoordinates',
                'latitude' => (float) $lat,
                'longitude' => (float) $lng
            );
        }

        return $schema;
    }
}

if (!class_exists('AISEO_Yoast_Schema_Piece')) {
    class AISEO_Yoast_Schema_Piece {
        private $schema;

        public function __construct($schema) {
            $this->schema = is_array($schema) ? $schema : array();
        }

        public function is_needed() {
            return !empty($this->schema);
        }

        public function generate() {
            $args = func_get_args();
            unset($args);
            return $this->schema;
        }
    }
}
