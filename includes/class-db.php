<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_DB {
    private $wpdb;
    private $prefix;
    private $retired_utility_noindex = false;

    public function __construct() {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->prefix = $wpdb->prefix;
    }

    public function table($name) {
        return $this->prefix . $name;
    }

    public function create_tables() {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $this->wpdb->get_charset_collate();

        $properties = $this->table('aiseo_gsc_properties');
        $snapshots = $this->table('aiseo_snapshots');
        $issues = $this->table('aiseo_issues');
        $fixes = $this->table('aiseo_fixes');
        $settings = $this->table('aiseo_settings');

        $sql = "CREATE TABLE $properties (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            property_url varchar(255) NOT NULL,
            type varchar(32) NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY property_url (property_url)
        ) $charset_collate;";
        dbDelta($sql);

        $sql = "CREATE TABLE $snapshots (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            property_id bigint(20) unsigned NOT NULL,
            range_start date NOT NULL,
            range_end date NOT NULL,
            summary_json longtext NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY property_id (property_id)
        ) $charset_collate;";
        dbDelta($sql);

        $sql = "CREATE TABLE $issues (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            snapshot_id bigint(20) unsigned NOT NULL,
            issue_type varchar(64) NOT NULL,
            severity tinyint(1) NOT NULL,
            url varchar(255) NOT NULL,
            evidence_json longtext NOT NULL,
            recommended_fix_type varchar(64) NOT NULL,
            status varchar(20) NOT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NULL,
            PRIMARY KEY  (id),
            KEY issue_type (issue_type),
            KEY status (status),
            KEY url (url)
        ) $charset_collate;";
        dbDelta($sql);

        $sql = "CREATE TABLE $fixes (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            issue_id bigint(20) unsigned NOT NULL,
            fix_type varchar(64) NOT NULL,
            action_json longtext NOT NULL,
            rollback_json longtext NULL,
            status varchar(20) NOT NULL,
            last_error text NULL,
            applied_by varchar(64) NULL,
            created_at datetime NOT NULL,
            applied_at datetime NULL,
            rollback_at datetime NULL,
            PRIMARY KEY  (id),
            KEY issue_id (issue_id),
            KEY fix_type (fix_type),
            KEY status (status)
        ) $charset_collate;";
        dbDelta($sql);

        $sql = "CREATE TABLE $settings (
            `key` varchar(191) NOT NULL,
            `value` longtext NOT NULL,
            PRIMARY KEY  (`key`)
        ) $charset_collate;";
        dbDelta($sql);

    }

    public function drop_tables() {
        $tables = array(
            'aiseo_gsc_properties',
            'aiseo_snapshots',
            'aiseo_issues',
            'aiseo_fixes',
            'aiseo_settings',
            'aiseo_keywords',
            'aiseo_serp_runs',
            'aiseo_serp_positions'
        );
        foreach ($tables as $table) {
            $this->wpdb->query($this->wpdb->prepare('DROP TABLE IF EXISTS %i', $this->table($table)));
        }
    }

    public function insert_issue($issue) {
        $table = $this->table('aiseo_issues');
        $data = array(
            'snapshot_id' => isset($issue['snapshot_id']) ? (int) $issue['snapshot_id'] : 0,
            'issue_type' => $issue['issue_type'],
            'severity' => (int) $issue['severity'],
            'url' => $issue['url'],
            'evidence_json' => AISEO_Utils::json_encode($issue['evidence']),
            'recommended_fix_type' => $issue['recommended_fix_type'],
            'status' => $issue['status'],
            'created_at' => current_time('mysql')
        );
        $this->wpdb->insert($table, $data);
        return $this->wpdb->insert_id;
    }

    public function insert_fix($issue_id, $fix_type, $action, $status = 'pending') {
        $table = $this->table('aiseo_fixes');
        $data = array(
            'issue_id' => (int) $issue_id,
            'fix_type' => $fix_type,
            'action_json' => AISEO_Utils::json_encode($action),
            'rollback_json' => null,
            'status' => $status,
            'last_error' => null,
            'applied_by' => null,
            'created_at' => current_time('mysql'),
            'applied_at' => null,
            'rollback_at' => null
        );
        $this->wpdb->insert($table, $data);
        return $this->wpdb->insert_id;
    }

    public function update_fix($fix_id, $data) {
        $table = $this->table('aiseo_fixes');
        return $this->wpdb->update($table, $data, array('id' => (int) $fix_id));
    }

    public function get_fix($fix_id) {
        $table = $this->table('aiseo_fixes');
        return $this->wpdb->get_row($this->wpdb->prepare('SELECT * FROM %i WHERE id = %d', $table, $fix_id), ARRAY_A);
    }

    public function mark_fix_rolled_back($fix_id) {
        $table = $this->table('aiseo_fixes');
        return $this->wpdb->update(
            $table,
            array(
                'status' => 'rolled_back',
                'rollback_at' => current_time('mysql')
            ),
            array('id' => (int) $fix_id)
        );
    }

    public function close_issues_with_applied_fixes() {
        $issues = $this->table('aiseo_issues');
        $fixes = $this->table('aiseo_fixes');
        $now = current_time('mysql');
        $this->wpdb->query($this->wpdb->prepare(
            "UPDATE %i i
            SET i.status = 'resolved', i.updated_at = %s
            WHERE i.status IN ('new','open','pending')
            AND EXISTS (SELECT 1 FROM %i f WHERE f.issue_id = i.id AND f.status = 'applied')
            AND NOT EXISTS (SELECT 1 FROM %i f2 WHERE f2.issue_id = i.id AND f2.status IN ('pending','approved'))",
            $issues,
            $now,
            $fixes,
            $fixes
        ));
    }

    public function retire_utility_noindex_fixes() {
        if ($this->retired_utility_noindex) {
            return;
        }
        $this->retired_utility_noindex = true;

        $issues = $this->table('aiseo_issues');
        $fixes = $this->table('aiseo_fixes');
        $note = __('Cart, checkout, account, and wishlist pages stay noindex.', 'ai-seo-autofix');

        $issue_rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT id, url FROM %i WHERE issue_type = %s AND status IN ('new','open','pending') ORDER BY id DESC LIMIT %d",
            $issues,
            'ACCIDENTAL_NOINDEX',
            200
        ));
        if (is_array($issue_rows)) {
            foreach ($issue_rows as $row) {
                $url = isset($row->url) ? (string) $row->url : '';
                if (!AISEO_Utils::should_stay_noindex(0, $url)) {
                    continue;
                }
                $this->update_issue((int) $row->id, array(
                    'status' => 'ignored',
                    'recommended_fix_type' => 'NO_ACTION'
                ));
            }
        }

        $fix_rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT f.id, f.issue_id, f.action_json, i.url
            FROM %i f
            LEFT JOIN %i i ON i.id = f.issue_id
            WHERE f.fix_type = %s AND f.status IN (%s, %s)
            ORDER BY f.id DESC LIMIT %d",
            $fixes,
            $issues,
            'NOINDEX_TO_INDEX',
            'pending',
            'approved',
            200
        ));
        if (!is_array($fix_rows)) {
            return;
        }
        foreach ($fix_rows as $row) {
            $url = isset($row->url) ? (string) $row->url : '';
            if ($url === '' && !empty($row->action_json)) {
                $action = AISEO_Utils::json_decode((string) $row->action_json);
                if (!empty($action['target_url'])) {
                    $url = (string) $action['target_url'];
                }
            }
            if (!AISEO_Utils::should_stay_noindex(0, $url)) {
                continue;
            }
            $this->update_fix((int) $row->id, array(
                'status' => 'rejected',
                'last_error' => $note
            ));
            if (!empty($row->issue_id)) {
                $this->update_issue((int) $row->issue_id, array(
                    'status' => 'ignored',
                    'recommended_fix_type' => 'NO_ACTION'
                ));
            }
        }
    }

    public function get_issue_counts() {
        $this->retire_utility_noindex_fixes();
        $this->close_issues_with_applied_fixes();
        $table = $this->table('aiseo_issues');
        $rows = $this->wpdb->get_results($this->wpdb->prepare('SELECT status, COUNT(*) AS c FROM %i GROUP BY status', $table));
        $counts = array();
        foreach ($rows as $row) {
            $counts[$row->status] = (int) $row->c;
        }
        return $counts;
    }

    public function get_recent_issues($limit = 20) {
        $table = $this->table('aiseo_issues');
        $limit = (int) $limit;
        return $this->wpdb->get_results($this->wpdb->prepare('SELECT * FROM %i ORDER BY created_at DESC LIMIT %d', $table, $limit));
    }

    public function get_open_issues($limit = 500) {
        $this->retire_utility_noindex_fixes();
        $this->close_issues_with_applied_fixes();
        $table = $this->table('aiseo_issues');
        $limit = (int) $limit;
        return $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM %i WHERE status IN ('new','open','pending') ORDER BY created_at DESC LIMIT %d",
            $table,
            $limit
        ));
    }

    public function get_issues_filtered($statuses, $types, $limit) {
        $this->retire_utility_noindex_fixes();
        $this->close_issues_with_applied_fixes();
        $table = $this->table('aiseo_issues');
        $limit = max(1, min(100, (int) $limit));
        $allowed = array('new', 'open', 'pending', 'resolved', 'ignored');
        $statuses = array_values(array_intersect($allowed, array_map('strval', (array) $statuses)));
        if (empty($statuses)) {
            $statuses = array('new', 'open', 'pending');
        }
        $status_pad = array('__none__', '__none__', '__none__', '__none__', '__none__');
        foreach ($statuses as $index => $status) {
            if ($index < 5) {
                $status_pad[$index] = $status;
            }
        }
        $fetch = min(500, max($limit * 8, $limit));
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            'SELECT * FROM %i WHERE status IN (%s, %s, %s, %s, %s) ORDER BY created_at DESC LIMIT %d',
            $table,
            $status_pad[0],
            $status_pad[1],
            $status_pad[2],
            $status_pad[3],
            $status_pad[4],
            $fetch
        ));
        if (!is_array($rows)) {
            return array();
        }
        $wanted = array();
        foreach ((array) $types as $type) {
            $type = strtoupper(trim((string) $type));
            if ($type !== '') {
                $wanted[] = $type;
            }
        }
        if (empty($wanted)) {
            return array_slice($rows, 0, $limit);
        }
        $matched = array();
        foreach ($rows as $row) {
            $issue_type = isset($row->issue_type) ? strtoupper((string) $row->issue_type) : '';
            foreach ($wanted as $type) {
                if (substr($type, -1) === '%') {
                    $prefix = substr($type, 0, -1);
                    if ($prefix !== '' && strpos($issue_type, $prefix) === 0) {
                        $matched[] = $row;
                        break;
                    }
                } elseif ($issue_type === $type) {
                    $matched[] = $row;
                    break;
                }
            }
            if (count($matched) >= $limit) {
                break;
            }
        }
        return $matched;
    }

    public function replace_gsc_properties($user_id, $properties) {
        $table = $this->table('aiseo_gsc_properties');
        $user_id = (int) $user_id;
        $this->wpdb->delete($table, array('user_id' => $user_id));

        if (empty($properties) || !is_array($properties)) {
            return 0;
        }

        $count = 0;
        foreach ($properties as $prop) {
            if (!is_array($prop)) {
                continue;
            }
            $url = isset($prop['property_url']) ? sanitize_text_field($prop['property_url']) : '';
            if ($url === '') {
                continue;
            }
            $type = isset($prop['type']) ? sanitize_text_field($prop['type']) : '';
            $row = array(
                'user_id' => $user_id,
                'property_url' => $url,
                'type' => $type,
                'created_at' => current_time('mysql')
            );
            $ok = $this->wpdb->insert($table, $row);
            if ($ok) {
                $count += 1;
            }
        }

        return $count;
    }

    public function count_gsc_properties($user_id) {
        $table = $this->table('aiseo_gsc_properties');
        return (int) $this->wpdb->get_var($this->wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE user_id = %d',
            $table,
            (int) $user_id
        ));
    }

    public function get_gsc_properties($user_id, $limit = 100) {
        $table = $this->table('aiseo_gsc_properties');
        $limit = max(1, (int) $limit);
        return $this->wpdb->get_results($this->wpdb->prepare(
            'SELECT * FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d',
            $table,
            (int) $user_id,
            $limit
        ), ARRAY_A);
    }

    public function get_first_gsc_property($user_id) {
        $rows = $this->get_gsc_properties($user_id, 1);
        if (empty($rows)) {
            return null;
        }
        return $rows[0];
    }

    public function get_issue($issue_id) {
        $table = $this->table('aiseo_issues');
        return $this->wpdb->get_row($this->wpdb->prepare('SELECT * FROM %i WHERE id = %d', $table, (int) $issue_id), ARRAY_A);
    }

    public function get_open_issue_by_type_url($issue_type, $url, $query = '') {
        $table = $this->table('aiseo_issues');
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM %i WHERE issue_type = %s AND url = %s AND status IN ('new','open','pending') ORDER BY id DESC LIMIT 20",
            $table,
            sanitize_text_field($issue_type),
            $url
        ), ARRAY_A);
        if (empty($rows)) {
            return null;
        }
        $query = strtolower(trim((string) $query));
        if ($query === '') {
            return $rows[0];
        }
        foreach ($rows as $row) {
            $evidence = !empty($row['evidence_json']) ? AISEO_Utils::json_decode($row['evidence_json']) : array();
            $existing_query = isset($evidence['query']) ? strtolower(trim((string) $evidence['query'])) : '';
            if ($existing_query === $query) {
                return $row;
            }
        }
        return null;
    }

    public function upsert_open_issue($issue) {
        $issue_type = isset($issue['issue_type']) ? sanitize_text_field($issue['issue_type']) : '';
        $url = isset($issue['url']) ? (string) $issue['url'] : '';
        if ($issue_type === '' || $url === '') {
            return 0;
        }

        $query = '';
        if (isset($issue['evidence']['query'])) {
            $query = trim((string) $issue['evidence']['query']);
        }
        $existing = $this->get_open_issue_by_type_url($issue_type, $url, $query);
        if ($existing) {
            $update = array();
            if (isset($issue['severity'])) {
                $update['severity'] = max(1, min(5, (int) $issue['severity']));
            }
            if (isset($issue['recommended_fix_type'])) {
                $update['recommended_fix_type'] = sanitize_text_field($issue['recommended_fix_type']);
            }
            if (isset($issue['status'])) {
                $update['status'] = sanitize_text_field($issue['status']);
            }
            if (isset($issue['evidence'])) {
                $update['evidence_json'] = AISEO_Utils::json_encode($issue['evidence']);
            }
            $update['updated_at'] = current_time('mysql');
            $this->update_issue((int) $existing['id'], $update);
            return (int) $existing['id'];
        }

        return (int) $this->insert_issue($issue);
    }

    public function update_issue($issue_id, $data) {
        $table = $this->table('aiseo_issues');
        $row = array();

        if (isset($data['issue_type'])) {
            $row['issue_type'] = sanitize_text_field($data['issue_type']);
        }
        if (isset($data['severity'])) {
            $row['severity'] = max(1, min(5, (int) $data['severity']));
        }
        if (isset($data['url'])) {
            $row['url'] = $data['url'];
        }
        if (isset($data['recommended_fix_type'])) {
            $row['recommended_fix_type'] = sanitize_text_field($data['recommended_fix_type']);
        }
        if (isset($data['status'])) {
            $row['status'] = sanitize_text_field($data['status']);
        }

        if (isset($data['evidence'])) {
            $row['evidence_json'] = AISEO_Utils::json_encode($data['evidence']);
        } elseif (isset($data['evidence_json'])) {
            if (is_array($data['evidence_json'])) {
                $row['evidence_json'] = AISEO_Utils::json_encode($data['evidence_json']);
            } else {
                $row['evidence_json'] = (string) $data['evidence_json'];
            }
        }

        if (empty($row)) {
            return 0;
        }

        $row['updated_at'] = current_time('mysql');
        return $this->wpdb->update($table, $row, array('id' => (int) $issue_id));
    }

    public function get_recent_fixes($limit = 20) {
        $this->retire_utility_noindex_fixes();
        $fixes = $this->table('aiseo_fixes');
        $issues = $this->table('aiseo_issues');
        $limit = (int) $limit;
        return $this->wpdb->get_results($this->wpdb->prepare(
            'SELECT f.*, i.url FROM %i f LEFT JOIN %i i ON i.id = f.issue_id ORDER BY f.created_at DESC LIMIT %d',
            $fixes,
            $issues,
            $limit
        ));
    }

    public function count_fixes_by_status($status) {
        $table = $this->table('aiseo_fixes');
        return (int) $this->wpdb->get_var($this->wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE status = %s',
            $table,
            sanitize_text_field($status)
        ));
    }

    public function bulk_approve_pending_fixes() {
        $table = $this->table('aiseo_fixes');
        return $this->wpdb->query($this->wpdb->prepare(
            "UPDATE %i SET status = 'approved', last_error = NULL WHERE status = %s",
            $table,
            'pending'
        ));
    }

    public function get_fix_for_issue_type($issue_id, $fix_type, $status = '') {
        $table = $this->table('aiseo_fixes');
        $issue_id = (int) $issue_id;
        $fix_type = sanitize_text_field($fix_type);
        if ($status !== '') {
            return $this->wpdb->get_row($this->wpdb->prepare(
                'SELECT * FROM %i WHERE issue_id = %d AND fix_type = %s AND status = %s ORDER BY id DESC LIMIT 1',
                $table,
                $issue_id,
                $fix_type,
                sanitize_text_field($status)
            ), ARRAY_A);
        }
        return $this->wpdb->get_row($this->wpdb->prepare(
            'SELECT * FROM %i WHERE issue_id = %d AND fix_type = %s ORDER BY id DESC LIMIT 1',
            $table,
            $issue_id,
            $fix_type
        ), ARRAY_A);
    }

    public function get_fix_for_url($url, $fix_type) {
        $issues = $this->table('aiseo_issues');
        $fixes = $this->table('aiseo_fixes');
        return $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT f.* FROM %i f
             INNER JOIN %i i ON i.id = f.issue_id
             WHERE i.url = %s AND f.fix_type = %s AND f.status = 'applied' AND f.rollback_at IS NULL
             ORDER BY f.applied_at DESC LIMIT 1",
            $fixes,
            $issues,
            $url,
            $fix_type
        ));
    }

    public function insert_keyword($data) {
        $table = $this->table('aiseo_keywords');
        $now = current_time('mysql');
        $row = array(
            'keyword' => isset($data['keyword']) ? sanitize_text_field($data['keyword']) : '',
            'tag' => isset($data['tag']) ? sanitize_text_field($data['tag']) : '',
            'engine' => isset($data['engine']) ? sanitize_text_field($data['engine']) : 'google',
            'location' => isset($data['location']) ? sanitize_text_field($data['location']) : '',
            'hl' => isset($data['hl']) ? sanitize_text_field($data['hl']) : '',
            'gl' => isset($data['gl']) ? sanitize_text_field($data['gl']) : '',
            'device' => isset($data['device']) ? sanitize_text_field($data['device']) : '',
            'priority' => isset($data['priority']) ? (int) $data['priority'] : 3,
            'track_freq' => isset($data['track_freq']) ? sanitize_text_field($data['track_freq']) : 'weekly',
            'enabled' => isset($data['enabled']) ? (int) $data['enabled'] : 1,
            'created_at' => $now,
            'updated_at' => $now
        );
        $this->wpdb->insert($table, $row);
        return $this->wpdb->insert_id;
    }

    public function update_keyword($keyword_id, $data) {
        $table = $this->table('aiseo_keywords');
        $row = array();
        $fields = array('keyword', 'tag', 'engine', 'location', 'hl', 'gl', 'device', 'priority', 'track_freq', 'enabled');
        foreach ($fields as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $value = $data[$field];
            if ($field === 'priority' || $field === 'enabled') {
                $row[$field] = (int) $value;
            } else {
                $row[$field] = sanitize_text_field($value);
            }
        }
        $row['updated_at'] = current_time('mysql');
        return $this->wpdb->update($table, $row, array('id' => (int) $keyword_id));
    }

    public function delete_keyword($keyword_id) {
        $table = $this->table('aiseo_keywords');
        return $this->wpdb->delete($table, array('id' => (int) $keyword_id));
    }

    public function get_keyword($keyword_id) {
        $table = $this->table('aiseo_keywords');
        return $this->wpdb->get_row($this->wpdb->prepare('SELECT * FROM %i WHERE id = %d', $table, $keyword_id), ARRAY_A);
    }

    public function get_keywords($args = array()) {
        $table = $this->table('aiseo_keywords');
        $defaults = array(
            'enabled_only' => false,
            'track_freq' => '',
            'limit' => 0,
            'offset' => 0,
            'order' => 'priority_desc'
        );
        $args = wp_parse_args($args, $defaults);
        $freq = sanitize_text_field((string) $args['track_freq']);
        if (!empty($args['enabled_only']) && $freq !== '') {
            $rows = $this->wpdb->get_results($this->wpdb->prepare(
                'SELECT * FROM %i WHERE enabled = 1 AND track_freq = %s',
                $table,
                $freq
            ));
        } elseif (!empty($args['enabled_only'])) {
            $rows = $this->wpdb->get_results($this->wpdb->prepare(
                'SELECT * FROM %i WHERE enabled = 1',
                $table
            ));
        } elseif ($freq !== '') {
            $rows = $this->wpdb->get_results($this->wpdb->prepare(
                'SELECT * FROM %i WHERE track_freq = %s',
                $table,
                $freq
            ));
        } else {
            $rows = $this->wpdb->get_results($this->wpdb->prepare(
                'SELECT * FROM %i WHERE id > %d',
                $table,
                0
            ));
        }
        if (!is_array($rows)) {
            return array();
        }
        if ($args['order'] === 'keyword_asc') {
            usort($rows, function ($a, $b) {
                return strcasecmp((string) $a->keyword, (string) $b->keyword);
            });
        } else {
            usort($rows, function ($a, $b) {
                $priority = (int) $b->priority - (int) $a->priority;
                if ($priority !== 0) {
                    return $priority;
                }
                return (int) $a->id - (int) $b->id;
            });
        }
        $offset = max(0, (int) $args['offset']);
        $limit = (int) $args['limit'];
        if ($offset > 0 || $limit > 0) {
            $rows = array_slice($rows, $offset, $limit > 0 ? $limit : null);
        }
        return $rows;
    }

    public function count_keywords($enabled_only = true) {
        $table = $this->table('aiseo_keywords');
        if ($enabled_only) {
            return (int) $this->wpdb->get_var($this->wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE enabled = 1',
                $table
            ));
        }
        return (int) $this->wpdb->get_var($this->wpdb->prepare(
            'SELECT COUNT(*) FROM %i WHERE id > %d',
            $table,
            0
        ));
    }

    public function insert_serp_run($keyword_id, $status, $search_id, $raw_json) {
        $table = $this->table('aiseo_serp_runs');
        $now = current_time('mysql');
        $row = array(
            'keyword_id' => (int) $keyword_id,
            'run_date' => current_time('Y-m-d'),
            'status' => $status,
            'serpapi_search_id' => $search_id,
            'raw_json' => is_array($raw_json) ? AISEO_Utils::json_encode($raw_json) : $raw_json,
            'created_at' => $now,
            'updated_at' => $now
        );
        $this->wpdb->insert($table, $row);
        return $this->wpdb->insert_id;
    }

    public function update_serp_run($run_id, $data) {
        $table = $this->table('aiseo_serp_runs');
        $data['updated_at'] = current_time('mysql');
        return $this->wpdb->update($table, $data, array('id' => (int) $run_id));
    }

    public function insert_serp_position($run_id, $domain, $position, $url, $title = '', $snippet = '') {
        $table = $this->table('aiseo_serp_positions');
        $row = array(
            'run_id' => (int) $run_id,
            'domain' => sanitize_text_field($domain),
            'position' => (int) $position,
            'url' => $url,
            'title' => $title,
            'snippet' => $snippet,
            'created_at' => current_time('mysql')
        );
        return $this->wpdb->insert($table, $row);
    }

    public function get_latest_run_for_keyword($keyword_id) {
        $table = $this->table('aiseo_serp_runs');
        return $this->wpdb->get_row(
            $this->wpdb->prepare('SELECT * FROM %i WHERE keyword_id = %d ORDER BY run_date DESC, id DESC LIMIT 1', $table, $keyword_id),
            ARRAY_A
        );
    }

    public function get_previous_run_for_keyword($keyword_id, $run_date) {
        $table = $this->table('aiseo_serp_runs');
        return $this->wpdb->get_row(
            $this->wpdb->prepare('SELECT * FROM %i WHERE keyword_id = %d AND run_date < %s ORDER BY run_date DESC, id DESC LIMIT 1', $table, $keyword_id, $run_date),
            ARRAY_A
        );
    }

    public function get_best_position_for_run($run_id, $domain) {
        $table = $this->table('aiseo_serp_positions');
        return $this->wpdb->get_row(
            $this->wpdb->prepare('SELECT position, url, title FROM %i WHERE run_id = %d AND domain = %s ORDER BY position ASC LIMIT 1', $table, $run_id, $domain),
            ARRAY_A
        );
    }
}
