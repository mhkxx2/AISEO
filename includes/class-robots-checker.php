<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Robots_Checker {
    public function fetch_robots_txt($url = '') {
        if (!AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }
        $robots_url = $url !== '' ? (string) $url : home_url('/robots.txt');
        $resp = wp_remote_get($robots_url, array('timeout' => 20));
        if (is_wp_error($resp)) {
            return array('ok' => false, 'error' => $resp->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $body = (string) wp_remote_retrieve_body($resp);
        if ($code < 200 || $code >= 400) {
            return array('ok' => false, 'error' => sprintf(/* translators: %d: number */ __('Robots.txt fetch failed (HTTP %d).', 'ai-seo-autofix'), $code), 'http_code' => $code);
        }

        return array(
            'ok' => true,
            'url' => $robots_url,
            'content' => $body,
            'http_code' => $code
        );
    }

    public function parse_robots($content) {
        $lines = preg_split("/\r\n|\n|\r/", (string) $content);
        if (!is_array($lines)) {
            $lines = array();
        }

        $groups = array();
        $current_group = null;
        $last_directive = '';

        foreach ($lines as $idx => $raw_line) {
            $line_num = $idx + 1;
            $line = trim((string) $raw_line);
            if ($line === '') {
                continue;
            }

            $line = preg_replace('/\s*#.*$/', '', $line);
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }

            if (!preg_match('/^([a-zA-Z\-]+)\s*:\s*(.*)$/', $line, $m)) {
                continue;
            }

            $directive = strtolower(trim($m[1]));
            $value = trim($m[2]);

            if ($directive === 'user-agent') {
                if ($last_directive !== 'user-agent' && $current_group !== null) {
                    $groups[] = $current_group;
                    $current_group = null;
                }
                if ($current_group === null) {
                    $current_group = array(
                        'agents' => array(),
                        'rules' => array(),
                        'lines' => array(),
                        'index' => count($groups)
                    );
                }
                $current_group['agents'][] = strtolower($value);
                $current_group['lines'][] = array('line' => $line_num, 'raw' => $raw_line);
                $last_directive = 'user-agent';
                continue;
            }

            if ($current_group === null) {
                $current_group = array(
                    'agents' => array('*'),
                    'rules' => array(),
                    'lines' => array(),
                    'index' => count($groups)
                );
            }

            if (in_array($directive, array('allow', 'disallow'), true)) {
                $current_group['rules'][] = array(
                    'directive' => $directive,
                    'value' => $value,
                    'line' => $line_num,
                    'raw' => $raw_line
                );
            }

            $current_group['lines'][] = array('line' => $line_num, 'raw' => $raw_line);
            $last_directive = $directive;
        }

        if ($current_group !== null) {
            $groups[] = $current_group;
        }

        return array(
            'groups' => $groups,
            'lines' => $lines
        );
    }

    public function is_url_blocked($url, $robots_content, $user_agent = 'Googlebot') {
        $parsed = is_array($robots_content) ? $robots_content : $this->parse_robots($robots_content);
        if (!isset($parsed['groups'])) {
            $parsed = $this->parse_robots((string) $robots_content);
        }

        $path = $this->normalize_path($url);
        $group = $this->select_group($parsed, (string) $user_agent);

        if (!$group) {
            return array(
                'blocked' => false,
                'path' => $path,
                'user_agent' => $user_agent,
                'group' => null,
                'rule' => null
            );
        }

        $best_rule = null;
        $best_len = -1;
        $best_dir = '';

        foreach ((array) $group['rules'] as $rule) {
            $value = isset($rule['value']) ? (string) $rule['value'] : '';
            if ($value === '') {
                continue;
            }
            if (!$this->rule_matches($value, $path)) {
                continue;
            }

            $rule_len = strlen($value);
            $dir = isset($rule['directive']) ? $rule['directive'] : '';

            if ($rule_len > $best_len || ($rule_len === $best_len && $dir === 'allow' && $best_dir === 'disallow')) {
                $best_rule = $rule;
                $best_len = $rule_len;
                $best_dir = $dir;
            }
        }

        if (!$best_rule) {
            return array(
                'blocked' => false,
                'path' => $path,
                'user_agent' => $user_agent,
                'group' => $group,
                'rule' => null
            );
        }

        return array(
            'blocked' => (isset($best_rule['directive']) && $best_rule['directive'] === 'disallow'),
            'path' => $path,
            'user_agent' => $user_agent,
            'group' => $group,
            'rule' => $best_rule,
            'rule_length' => $best_len
        );
    }

    public function detect_global_disallow($robots_content, $user_agents = array('googlebot', '*')) {
        $parsed = is_array($robots_content) ? $robots_content : $this->parse_robots($robots_content);
        if (!isset($parsed['groups'])) {
            $parsed = $this->parse_robots((string) $robots_content);
        }

        foreach ((array) $user_agents as $user_agent) {
            $group = $this->select_group($parsed, (string) $user_agent);
            if (!$group) {
                continue;
            }
            foreach ((array) $group['rules'] as $rule) {
                if (!isset($rule['directive']) || $rule['directive'] !== 'disallow') {
                    continue;
                }
                $value = isset($rule['value']) ? trim((string) $rule['value']) : '';
                if ($value === '/' || $value === '/*') {
                    return array(
                        'blocked' => true,
                        'user_agent' => $user_agent,
                        'rule' => $rule,
                        'group' => $group
                    );
                }
            }
        }

        return array('blocked' => false);
    }

    private function select_group($parsed, $user_agent) {
        $user_agent = strtolower((string) $user_agent);
        $groups = isset($parsed['groups']) && is_array($parsed['groups']) ? $parsed['groups'] : array();
        $best = null;
        $best_len = -1;
        $best_index = PHP_INT_MAX;

        foreach ($groups as $group) {
            $agents = isset($group['agents']) && is_array($group['agents']) ? $group['agents'] : array();
            foreach ($agents as $agent) {
                $agent = strtolower(trim((string) $agent));
                if ($agent === '') {
                    continue;
                }
                if ($agent !== '*' && strpos($user_agent, $agent) === false) {
                    continue;
                }
                $len = ($agent === '*') ? 0 : strlen($agent);
                $index = isset($group['index']) ? (int) $group['index'] : 0;
                if ($len > $best_len || ($len === $best_len && $index < $best_index)) {
                    $best = $group;
                    $best_len = $len;
                    $best_index = $index;
                }
            }
        }

        return $best;
    }

    private function normalize_path($url) {
        $parts = wp_parse_url((string) $url);
        $path = isset($parts['path']) ? (string) $parts['path'] : '/';
        $query = isset($parts['query']) ? (string) $parts['query'] : '';
        if ($query !== '') {
            $path .= '?' . $query;
        }
        return $path !== '' ? $path : '/';
    }

    private function rule_matches($rule_value, $path) {
        $pattern = $this->rule_to_regex($rule_value);
        if ($pattern === '') {
            return false;
        }
        return (bool) preg_match($pattern, $path);
    }

    private function rule_to_regex($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $has_end = substr($value, -1) === '$';
        $value = $has_end ? substr($value, 0, -1) : $value;

        $escaped = preg_quote($value, '/');
        $escaped = str_replace('\\*', '.*', $escaped);

        $regex = '^' . $escaped;
        if ($has_end) {
            $regex .= '$';
        }

        return '/' . $regex . '/';
    }
}
