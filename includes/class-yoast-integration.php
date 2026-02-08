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
}
