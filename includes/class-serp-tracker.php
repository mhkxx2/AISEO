<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Serp_Tracker {
    private $db;

    public function __construct($db) {
        $this->db = $db;
    }

    public function run_quota_sync() {
        $api_key = $this->get_api_key();
        update_option('aiseo_serp_quota_last_sync', current_time('mysql'));
        if (!$api_key) {
            update_option('aiseo_serp_quota_error', 'Missing API key');
            return array('ok' => false, 'error' => 'Missing API key');
        }
        $client = new AISEO_Serp_Client($api_key);
        $data = $client->account();
        if (isset($data['error'])) {
            update_option('aiseo_serp_quota_error', $data['error']);
            return array('ok' => false, 'error' => $data['error']);
        }

        $used = $this->get_quota_value($data, array('this_month_searches', 'searches_this_month', 'used_searches', 'searches_used'));
        $limit = $this->get_quota_value($data, array('plan_searches', 'monthly_searches_limit', 'searches_limit', 'plan_limit'));
        $remaining = $this->get_quota_value($data, array('searches_left', 'remaining_searches', 'plan_searches_left'));

        if ($remaining === null && $used !== null && $limit !== null) {
            $remaining = max(0, (int) $limit - (int) $used);
        }

        update_option('aiseo_serp_quota_used', $used !== null ? (int) $used : 0);
        update_option('aiseo_serp_quota_limit', $limit !== null ? (int) $limit : 0);
        update_option('aiseo_serp_quota_remaining', $remaining !== null ? (int) $remaining : 0);
        update_option('aiseo_serp_quota_error', '');

        return array('ok' => true, 'data' => $data);
    }

    public function run_daily() {
        return $this->run_for_frequency('daily');
    }

    public function run_weekly() {
        return $this->run_for_frequency('weekly');
    }

    private function run_for_frequency($freq) {
        $api_key = $this->get_api_key();
        if (!$api_key) {
            update_option('aiseo_serp_quota_error', 'Missing API key');
            return array('ok' => false, 'error' => 'Missing API key');
        }

        $this->run_quota_sync();
        $remaining = (int) get_option('aiseo_serp_quota_remaining', 0);
        $used = (int) get_option('aiseo_serp_quota_used', 0);
        $limit = (int) get_option('aiseo_serp_quota_limit', 0);

        if ($remaining <= 0 && $limit > 0) {
            update_option('aiseo_serp_quota_notice', 'Quota depleted; next cycle will run after limit resets.');
            return array('ok' => false, 'error' => 'Quota depleted');
        }

        $rotation_mode = $this->get_setting('serp_rotation_mode', '0') === '1';
        $keywords = array();

        if ($freq === 'weekly' && $rotation_mode) {
            return array('ok' => true, 'skipped' => 'Rotation mode active');
        }

        if ($freq === 'daily') {
            if ($rotation_mode) {
                $keywords = $this->get_rotation_keywords();
            } else {
                $limit_daily = max(1, (int) $this->get_setting('serp_daily_limit', 5));
                $keywords = $this->db->get_keywords(array(
                    'enabled_only' => true,
                    'track_freq' => 'daily',
                    'limit' => $limit_daily,
                    'order' => 'priority_desc'
                ));
            }
        } else {
            $keywords = $this->db->get_keywords(array(
                'enabled_only' => true,
                'track_freq' => 'weekly',
                'order' => 'priority_desc'
            ));
        }

        if (empty($keywords)) {
            return array('ok' => true, 'skipped' => 'No keywords');
        }

        $client = new AISEO_Serp_Client($api_key);
        $target_domain = $this->get_target_domain();
        $num_results = (int) $this->get_setting('serp_num_results', 10);
        if ($num_results !== 20) {
            $num_results = 10;
        }

        foreach ($keywords as $keyword) {
            if ($remaining <= 0 && $limit > 0) {
                update_option('aiseo_serp_quota_notice', 'Quota depleted during run.');
                break;
            }

            $params = $this->build_params($keyword, $num_results);
            $response = $client->google_search($params);

            $status = isset($response['error']) ? 'failed' : 'success';
            $search_id = $this->extract_search_id($response);

            $positions = array();
            $competitors = array();

            if ($status === 'success') {
                $result = $this->extract_positions($response, $target_domain);
                $positions = $result['positions'];
                $competitors = $result['competitors'];
            }

            $raw = array(
                'search_metadata' => isset($response['search_metadata']) ? $response['search_metadata'] : array(),
                'search_information' => isset($response['search_information']) ? $response['search_information'] : array(),
                'competitors' => $competitors,
                'error' => isset($response['error']) ? $response['error'] : ''
            );

            $run_id = $this->db->insert_serp_run($keyword->id, $status, $search_id, $raw);
            if ($run_id && $status === 'success') {
                foreach ($positions as $row) {
                    $this->db->insert_serp_position(
                        $run_id,
                        $row['domain'],
                        $row['position'],
                        $row['url'],
                        $row['title'],
                        $row['snippet']
                    );
                }
            }

            $used += 1;
            if ($limit > 0) {
                $remaining = max(0, $limit - $used);
            } else {
                $remaining = max(0, $remaining - 1);
            }
        }

        update_option('aiseo_serp_quota_used', $used);
        update_option('aiseo_serp_quota_remaining', $remaining);

        return array('ok' => true);
    }

    private function build_params($keyword, $num_results) {
        $defaults = $this->get_defaults();
        $params = array(
            'engine' => !empty($keyword->engine) ? $keyword->engine : 'google',
            'q' => $keyword->keyword,
            'location' => !empty($keyword->location) ? $keyword->location : $defaults['location'],
            'hl' => !empty($keyword->hl) ? $keyword->hl : $defaults['hl'],
            'gl' => !empty($keyword->gl) ? $keyword->gl : $defaults['gl'],
            'device' => !empty($keyword->device) ? $keyword->device : $defaults['device'],
            'num' => $num_results,
            'start' => 0
        );

        foreach ($params as $key => $value) {
            if ($value === '' || $value === null) {
                unset($params[$key]);
            }
        }

        return $params;
    }

    private function extract_positions($response, $target_domain) {
        $positions = array();
        $competitor_counts = array();

        if (empty($response['organic_results']) || !is_array($response['organic_results'])) {
            return array('positions' => $positions, 'competitors' => array());
        }

        foreach ($response['organic_results'] as $index => $row) {
            $position = isset($row['position']) ? (int) $row['position'] : ($index + 1);
            $url = isset($row['link']) ? $row['link'] : '';
            if (!$url) {
                continue;
            }
            $host = AISEO_Utils::get_domain($url);
            if (!$host) {
                continue;
            }
            if (AISEO_Utils::host_matches_domain($host, $target_domain)) {
                $positions[] = array(
                    'domain' => $target_domain,
                    'position' => $position,
                    'url' => $url,
                    'title' => isset($row['title']) ? $row['title'] : '',
                    'snippet' => isset($row['snippet']) ? $row['snippet'] : ''
                );
            } elseif ($position <= 10) {
                if (!isset($competitor_counts[$host])) {
                    $competitor_counts[$host] = 0;
                }
                $competitor_counts[$host] += 1;
            }
        }

        arsort($competitor_counts);
        $competitors = array();
        foreach ($competitor_counts as $domain => $count) {
            $competitors[] = array('domain' => $domain, 'count' => $count);
            if (count($competitors) >= 5) {
                break;
            }
        }

        return array('positions' => $positions, 'competitors' => $competitors);
    }

    private function get_rotation_keywords() {
        $limit = max(1, (int) $this->get_setting('serp_rotation_limit', 8));
        $total = $this->db->count_keywords(true);
        if ($total === 0) {
            return array();
        }
        $day_index = (int) gmdate('z');
        $offset = ($day_index * $limit) % $total;
        return $this->db->get_keywords(array(
            'enabled_only' => true,
            'limit' => $limit,
            'offset' => $offset,
            'order' => 'priority_desc'
        ));
    }

    private function extract_search_id($response) {
        if (isset($response['search_metadata']['id'])) {
            return $response['search_metadata']['id'];
        }
        if (isset($response['search_metadata']['search_id'])) {
            return $response['search_metadata']['search_id'];
        }
        return '';
    }

    private function get_defaults() {
        return array(
            'location' => $this->get_setting('serp_default_location', ''),
            'hl' => $this->get_setting('serp_default_hl', ''),
            'gl' => $this->get_setting('serp_default_gl', ''),
            'device' => $this->get_setting('serp_default_device', '')
        );
    }

    private function get_api_key() {
        return trim((string) $this->get_setting('serp_api_key', ''));
    }

    private function get_target_domain() {
        $domain = $this->get_setting('serp_target_domain', '');
        if (!$domain) {
            $domain = AISEO_Utils::site_domain();
        }
        $domain = AISEO_Utils::normalize_domain($domain);
        return strtolower($domain);
    }

    private function get_setting($key, $default = '') {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        return isset($settings[$key]) ? $settings[$key] : $default;
    }

    private function get_quota_value($data, $keys) {
        foreach ($keys as $key) {
            if (isset($data[$key])) {
                return $data[$key];
            }
        }
        return null;
    }
}








