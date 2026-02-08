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
            return array('ok' => false, 'error' => 'Yoast redirect manager not available');
        }
        $source_path = (string) wp_parse_url((string) $source_url, PHP_URL_PATH);
        if ($source_path === '') {
            $source_path = (string) $source_url;
        }
        $target_url = trim((string) $target_url);
        if ($target_url === '' || $source_path === '') {
            return array('ok' => false, 'error' => 'Missing source or target');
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

        return array('ok' => false, 'error' => 'Could not call Yoast redirect API');
    }

    public static function remove_yoast_redirect($source_url) {
        if (!class_exists('WPSEO_Redirect_Manager')) {
            return array('ok' => false, 'error' => 'Yoast redirect manager not available');
        }
        $source_path = (string) wp_parse_url((string) $source_url, PHP_URL_PATH);
        if ($source_path === '') {
            $source_path = (string) $source_url;
        }
        if ($source_path === '') {
            return array('ok' => false, 'error' => 'Missing source');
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

        return array('ok' => false, 'error' => 'Could not call Yoast redirect delete API');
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

        $raw = get_post_meta($post_id, '_aiseo_schema_jsonld', true);
        if (!is_string($raw) || trim($raw) === '') {
            return $pieces;
        }
        $schema = AISEO_Utils::json_decode($raw);
        if (empty($schema) || !is_array($schema)) {
            return $pieces;
        }

        $type = '';
        if (isset($schema['@type']) && is_string($schema['@type'])) {
            $type = strtolower($schema['@type']);
        } elseif (isset($schema[0]['@type']) && is_string($schema[0]['@type'])) {
            $type = strtolower($schema[0]['@type']);
        }

        // Prevent duplicate graph pieces Yoast already handles strongly.
        if (in_array($type, array('article', 'blogposting'), true)) {
            return $pieces;
        }

        $piece = $this->inject_into_yoast_schema($schema);
        if ($piece) {
            $pieces[] = $piece;
        }
        return $pieces;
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
            return $this->schema;
        }
    }
}
