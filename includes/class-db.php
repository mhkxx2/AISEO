<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_DB {
    private $wpdb;
    private $prefix;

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
        $keywords = $this->table('aiseo_keywords');
        $serp_runs = $this->table('aiseo_serp_runs');
        $serp_positions = $this->table('aiseo_serp_positions');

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

        $sql = "CREATE TABLE $keywords (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            keyword varchar(255) NOT NULL,
            tag varchar(100) NULL,
            engine varchar(20) NOT NULL DEFAULT 'google',
            location varchar(255) NULL,
            hl varchar(10) NULL,
            gl varchar(10) NULL,
            device varchar(20) NULL,
            priority tinyint(3) unsigned NOT NULL DEFAULT 3,
            track_freq varchar(10) NOT NULL DEFAULT 'weekly',
            enabled tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY enabled (enabled),
            KEY track_freq (track_freq)
        ) $charset_collate;";
        dbDelta($sql);

        $sql = "CREATE TABLE $serp_runs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            keyword_id bigint(20) unsigned NOT NULL,
            run_date date NOT NULL,
            status varchar(20) NOT NULL,
            serpapi_search_id varchar(64) NULL,
            raw_json longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY keyword_id (keyword_id),
            KEY run_date (run_date),
            KEY status (status)
        ) $charset_collate;";
        dbDelta($sql);

        $sql = "CREATE TABLE $serp_positions (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            run_id bigint(20) unsigned NOT NULL,
            domain varchar(255) NOT NULL,
            position smallint(5) unsigned NOT NULL,
            url text NOT NULL,
            title text NULL,
            snippet text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY run_id (run_id),
            KEY domain (domain),
            KEY position (position)
        ) $charset_collate;";
        dbDelta($sql);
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
        return $this->wpdb->get_row($this->wpdb->prepare("SELECT * FROM $table WHERE id = %d", $fix_id), ARRAY_A);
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

    public function get_issue_counts() {
        $table = $this->table('aiseo_issues');
        $rows = $this->wpdb->get_results("SELECT status, COUNT(*) as c FROM $table GROUP BY status");
        $counts = array();
        foreach ($rows as $row) {
            $counts[$row->status] = (int) $row->c;
        }
        return $counts;
    }

    public function get_recent_issues($limit = 20) {
        $table = $this->table('aiseo_issues');
        $limit = (int) $limit;
        return $this->wpdb->get_results($this->wpdb->prepare("SELECT * FROM $table ORDER BY created_at DESC LIMIT %d", $limit));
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
        return (int) $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT COUNT(*) FROM $table WHERE user_id = %d", (int) $user_id)
        );
    }

    public function get_issue($issue_id) {
        $table = $this->table('aiseo_issues');
        return $this->wpdb->get_row($this->wpdb->prepare("SELECT * FROM $table WHERE id = %d", (int) $issue_id), ARRAY_A);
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
        $fixes = $this->table('aiseo_fixes');
        $issues = $this->table('aiseo_issues');
        $limit = (int) $limit;
        $sql = $this->wpdb->prepare(
            "SELECT f.*, i.url FROM $fixes f LEFT JOIN $issues i ON i.id = f.issue_id ORDER BY f.created_at DESC LIMIT %d",
            $limit
        );
        return $this->wpdb->get_results($sql);
    }

    public function get_fix_for_url($url, $fix_type) {
        $issues = $this->table('aiseo_issues');
        $fixes = $this->table('aiseo_fixes');
        $sql = $this->wpdb->prepare(
            "SELECT f.* FROM $fixes f
             INNER JOIN $issues i ON i.id = f.issue_id
             WHERE i.url = %s AND f.fix_type = %s AND f.status = 'applied' AND f.rollback_at IS NULL
             ORDER BY f.applied_at DESC LIMIT 1",
            $url,
            $fix_type
        );
        return $this->wpdb->get_row($sql);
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
        return $this->wpdb->get_row($this->wpdb->prepare("SELECT * FROM $table WHERE id = %d", $keyword_id), ARRAY_A);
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

        $where = array();
        $params = array();
        if (!empty($args['enabled_only'])) {
            $where[] = 'enabled = 1';
        }
        if (!empty($args['track_freq'])) {
            $where[] = 'track_freq = %s';
            $params[] = $args['track_freq'];
        }

        $sql = "SELECT * FROM $table";
        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        if ($args['order'] === 'keyword_asc') {
            $sql .= ' ORDER BY keyword ASC';
        } else {
            $sql .= ' ORDER BY priority DESC, id ASC';
        }

        $limit = (int) $args['limit'];
        $offset = (int) $args['offset'];
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit;
            if ($offset > 0) {
                $sql .= ' OFFSET ' . $offset;
            }
        }

        if (!empty($params)) {
            $sql = $this->wpdb->prepare($sql, $params);
        }

        return $this->wpdb->get_results($sql);
    }

    public function count_keywords($enabled_only = true) {
        $table = $this->table('aiseo_keywords');
        $sql = "SELECT COUNT(*) FROM $table";
        if ($enabled_only) {
            $sql .= ' WHERE enabled = 1';
        }
        return (int) $this->wpdb->get_var($sql);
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
            $this->wpdb->prepare("SELECT * FROM $table WHERE keyword_id = %d ORDER BY run_date DESC, id DESC LIMIT 1", $keyword_id),
            ARRAY_A
        );
    }

    public function get_previous_run_for_keyword($keyword_id, $run_date) {
        $table = $this->table('aiseo_serp_runs');
        return $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT * FROM $table WHERE keyword_id = %d AND run_date < %s ORDER BY run_date DESC, id DESC LIMIT 1", $keyword_id, $run_date),
            ARRAY_A
        );
    }

    public function get_best_position_for_run($run_id, $domain) {
        $table = $this->table('aiseo_serp_positions');
        return $this->wpdb->get_row(
            $this->wpdb->prepare("SELECT position, url, title FROM $table WHERE run_id = %d AND domain = %s ORDER BY position ASC LIMIT 1", $run_id, $domain),
            ARRAY_A
        );
    }
}
