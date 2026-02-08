<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Fix_Engine {
    private $db;

    public function __construct($db) {
        $this->db = $db;
        add_action('template_redirect', array($this, 'maybe_redirect'), 1);
    }

    public function get_fix_for_url($url, $fix_type) {
        return $this->db->get_fix_for_url($url, $fix_type);
    }

    public function apply_fix_record($fix) {
        $fix_type = $this->get_field($fix, 'fix_type');
        $action = $this->parse_json($this->get_field($fix, 'action_json'));

        if (!$fix_type) {
            return array('ok' => false, 'error' => 'Missing fix_type');
        }

        switch ($fix_type) {
            case 'REDIRECT_301':
                return $this->validate_redirect($action);
            case 'CANONICAL_OVERRIDE':
                return $this->validate_canonical($action);
            case 'NOINDEX_TO_INDEX':
                return $this->apply_robots_change($action, 'index');
            case 'INDEX_TO_NOINDEX':
                return $this->apply_robots_change($action, 'noindex');
            default:
                return array('ok' => false, 'error' => 'Unsupported fix_type: ' . $fix_type);
        }
    }

    public function rollback_fix_record($fix) {
        $fix_type = $this->get_field($fix, 'fix_type');
        $rollback = $this->parse_json($this->get_field($fix, 'rollback_json'));

        if (!$fix_type) {
            return array('ok' => false, 'error' => 'Missing fix_type');
        }

        switch ($fix_type) {
            case 'REDIRECT_301':
            case 'CANONICAL_OVERRIDE':
                return array('ok' => true);
            case 'NOINDEX_TO_INDEX':
            case 'INDEX_TO_NOINDEX':
                return $this->rollback_robots_change($rollback);
            default:
                return array('ok' => false, 'error' => 'Unsupported rollback for fix_type: ' . $fix_type);
        }
    }

    public function apply_fix($fix) {
        return $this->apply_fix_record($fix);
    }

    public function rollback_fix($fix) {
        return $this->rollback_fix_record($fix);
    }

    public function maybe_redirect() {
        if (is_admin()) {
            return;
        }
        $url = AISEO_Utils::normalize_url(AISEO_Utils::current_url());
        $fix = $this->get_fix_for_url($url, 'REDIRECT_301');
        if (!$fix) {
            return;
        }
        $action = AISEO_Utils::json_decode($fix->action_json);
        $target = isset($action['redirect_target']) ? $action['redirect_target'] : '';
        if ($target) {
            wp_redirect($target, 301);
            exit;
        }
    }

    private function validate_redirect($action) {
        $source = isset($action['source_url']) ? $action['source_url'] : (isset($action['target_url']) ? $action['target_url'] : '');
        $target = isset($action['redirect_target']) ? $action['redirect_target'] : '';
        if (!$target) {
            return array('ok' => false, 'error' => 'Missing redirect_target');
        }
        if (!preg_match('~^https?://~i', $target)) {
            return array('ok' => false, 'error' => 'Redirect target must be absolute URL');
        }
        if ($source) {
            $src_path = wp_parse_url($source, PHP_URL_PATH);
            $tgt_path = wp_parse_url($target, PHP_URL_PATH);
            if ($src_path && $tgt_path && rtrim($src_path, '/') === rtrim($tgt_path, '/')) {
                return array('ok' => false, 'error' => 'Potential redirect loop detected');
            }
        }
        return array('ok' => true, 'rollback' => array());
    }

    private function validate_canonical($action) {
        $canonical = isset($action['new_canonical']) ? $action['new_canonical'] : '';
        if (!$canonical) {
            return array('ok' => false, 'error' => 'Missing new_canonical');
        }
        if (!preg_match('~^https?://~i', $canonical)) {
            return array('ok' => false, 'error' => 'Canonical must be absolute URL');
        }
        return array('ok' => true, 'rollback' => array());
    }

    private function apply_robots_change($action, $mode) {
        if (!AISEO_Utils::is_yoast_active()) {
            return array('ok' => false, 'error' => 'Yoast SEO not active');
        }
        $post_id = isset($action['post_id']) ? (int) $action['post_id'] : 0;
        $url = isset($action['target_url']) ? $action['target_url'] : (isset($action['source_url']) ? $action['source_url'] : '');
        if (!$post_id && $url) {
            $post_id = url_to_postid($url);
        }
        if (!$post_id) {
            return array('ok' => false, 'error' => 'Missing post_id and could not resolve URL');
        }

        $prev = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);

        if ($mode === 'index') {
            delete_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex');
        } else {
            update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', '1');
        }

        return array('ok' => true, 'rollback' => array('post_id' => $post_id, 'prev_noindex' => $prev));
    }

    private function rollback_robots_change($rollback) {
        $post_id = isset($rollback['post_id']) ? (int) $rollback['post_id'] : 0;
        if (!$post_id) {
            return array('ok' => false, 'error' => 'Missing post_id for rollback');
        }
        $prev = isset($rollback['prev_noindex']) ? $rollback['prev_noindex'] : null;
        if ($prev === '' || $prev === null) {
            delete_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex');
        } else {
            update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', $prev);
        }
        return array('ok' => true);
    }

    private function get_field($fix, $key) {
        if (is_array($fix)) {
            return isset($fix[$key]) ? $fix[$key] : null;
        }
        if (is_object($fix)) {
            return isset($fix->$key) ? $fix->$key : null;
        }
        return null;
    }

    private function parse_json($value) {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value)) {
            return AISEO_Utils::json_decode($value);
        }
        return array();
    }
}
