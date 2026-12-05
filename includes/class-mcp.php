<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_MCP {
    private $plugin;

    public function __construct($plugin) {
        $this->plugin = $plugin;
    }

    public function register() {
        add_action('rest_api_init', array($this, 'register_route'));
    }

    public function register_route() {
        register_rest_route('aiseo/v1', '/mcp', array(
            'methods' => array('GET', 'POST', 'DELETE'),
            'callback' => array($this, 'handle'),
            'permission_callback' => '__return_true'
        ));
    }

    public function handle($request) {
        if ($request->get_method() === 'DELETE') {
            return new WP_REST_Response(null, 202);
        }

        $authed = $this->authorize($request);
        if (empty($authed['ok'])) {
            return $this->jsonrpc_response(null, $this->error(-32001, $authed['error']), 401);
        }
        $this->act_as_admin();

        if ($request->get_method() === 'GET') {
            return new WP_REST_Response(array(
                'name' => 'AI SEO AutoFix',
                'version' => AISEO_AUTOFIX_VERSION,
                'protocol' => '2025-03-26',
                'endpoint' => rest_url('aiseo/v1/mcp')
            ), 200);
        }

        $body = $request->get_json_params();
        if (!is_array($body)) {
            $raw = $request->get_body();
            $body = json_decode((string) $raw, true);
        }
        if (!is_array($body)) {
            return $this->jsonrpc_response(null, $this->error(-32700, 'Parse error'), 400);
        }

        if (isset($body[0]) && is_array($body[0])) {
            $responses = array();
            foreach ($body as $message) {
                $one = $this->dispatch_message($message);
                if ($one !== null) {
                    $responses[] = $one;
                }
            }
            if (empty($responses)) {
                return new WP_REST_Response(null, 202);
            }
            return new WP_REST_Response($responses, 200);
        }

        $response = $this->dispatch_message($body);
        if ($response === null) {
            return new WP_REST_Response(null, 202);
        }
        return new WP_REST_Response($response, 200);
    }

    private function dispatch_message($message) {
        if (!is_array($message) || !isset($message['method'])) {
            $id = is_array($message) && array_key_exists('id', $message) ? $message['id'] : null;
            return $this->rpc($id, null, $this->error(-32600, 'Invalid Request'));
        }

        $method = (string) $message['method'];
        $id = array_key_exists('id', $message) ? $message['id'] : null;
        $params = isset($message['params']) && is_array($message['params']) ? $message['params'] : array();
        $is_notification = !array_key_exists('id', $message);

        if ($method === 'notifications/initialized' || $method === 'notifications/cancelled') {
            return null;
        }

        if ($method === 'initialize') {
            return $this->rpc($id, array(
                'protocolVersion' => '2025-03-26',
                'capabilities' => array(
                    'tools' => array('listChanged' => false)
                ),
                'serverInfo' => array(
                    'name' => 'AI SEO AutoFix',
                    'version' => AISEO_AUTOFIX_VERSION
                ),
                'instructions' => 'This connector controls the AI SEO AutoFix plugin on this WordPress site. Use it to list issues, run scans, generate titles, meta descriptions, and content, and apply or roll back fixes. Changes from apply tools are written to the live site and recorded in the fix log.'
            ));
        }

        if ($method === 'ping') {
            return $this->rpc($id, array());
        }

        if ($method === 'tools/list') {
            return $this->rpc($id, array('tools' => $this->tools()));
        }

        if ($method === 'tools/call') {
            $name = isset($params['name']) ? (string) $params['name'] : '';
            $arguments = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : array();
            $result = $this->call_tool($name, $arguments);
            $payload = array(
                'content' => array(
                    array(
                        'type' => 'text',
                        'text' => wp_json_encode($result['data'], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                    )
                ),
                'isError' => empty($result['ok'])
            );
            return $this->rpc($id, $payload);
        }

        if ($is_notification) {
            return null;
        }

        return $this->rpc($id, null, $this->error(-32601, 'Method not found'));
    }

    private function tools() {
        return array(
            $this->tool('site_status', 'Read this site, Search Console connection, AI provider, and open issue counts. Secrets are not included.', array()),
            $this->tool('list_issues', 'List open SEO issues. Filter by status or issue type. CWV, speed, and pagespeed return Core Web Vitals issues. performance returns those plus Search Console content-decay issues.', array(
                'status' => array('type' => 'string', 'description' => 'new, open, pending, resolved, or all. Default open.'),
                'issue_type' => array('type' => 'string', 'description' => 'Exact type, or CWV, speed, pagespeed, or performance.'),
                'limit' => array('type' => 'integer', 'description' => 'Maximum rows, 1 to 100. Default 30.')
            )),
            $this->tool('get_issue', 'Read one issue, including evidence and any saved AI analysis.', array(
                'issue_id' => array('type' => 'integer', 'description' => 'Issue ID.')
            ), array('issue_id')),
            $this->tool('list_fixes', 'List recent fix log rows, including applied and pending fixes.', array(
                'limit' => array('type' => 'integer', 'description' => 'Maximum rows, 1 to 100. Default 30.')
            )),
            $this->tool('run_scan', 'Run a plugin scan. performance is Search Console traffic decay, not page speed. cwv and speed test one URL and return the PageSpeed score plus any CWV issue ids.', array(
                'scan' => array('type' => 'string', 'description' => 'daily, growth, robots, schema, meta, performance, cwv, speed, or sitemap.'),
                'url' => array('type' => 'string', 'description' => 'Optional page URL for a cwv or speed scan. Defaults to the homepage.')
            ), array('scan')),
            $this->tool('analyze_issue', 'Generate an AI fix for one issue and save it on the issue. Does not change the live page.', array(
                'issue_id' => array('type' => 'integer', 'description' => 'Issue ID.')
            ), array('issue_id')),
            $this->tool('generate_content', 'Generate text with the AI provider configured in plugin settings.', array(
                'prompt' => array('type' => 'string', 'description' => 'Instruction for the model.'),
                'max_output_tokens' => array('type' => 'integer', 'description' => 'Optional cap, 1 to 2000. Default 600.')
            ), array('prompt')),
            $this->tool('generate_gap_section', 'Write a heading and paragraph for a content-gap issue. Set apply true to insert it into the post.', array(
                'issue_id' => array('type' => 'integer', 'description' => 'Content gap issue ID.'),
                'apply' => array('type' => 'boolean', 'description' => 'Insert the section into the post when true.')
            ), array('issue_id')),
            $this->tool('apply_issue_fix', 'Analyze an issue if needed, then apply the AI fix to the live site and record a rollback.', array(
                'issue_id' => array('type' => 'integer', 'description' => 'Issue ID.')
            ), array('issue_id')),
            $this->tool('apply_fix', 'Apply a pending or approved fix from the fix log.', array(
                'fix_id' => array('type' => 'integer', 'description' => 'Fix log ID.')
            ), array('fix_id')),
            $this->tool('rollback_fix', 'Roll back an applied fix.', array(
                'fix_id' => array('type' => 'integer', 'description' => 'Fix log ID.')
            ), array('fix_id')),
            $this->tool('apply_safe_fixes', 'Apply the plugin safe-fix pass across open issues.', array()),
            $this->tool('ping_sitemap', 'Ping Google and flush permalinks.', array())
        );
    }

    private function tool($name, $description, $properties, $required = array()) {
        return array(
            'name' => $name,
            'description' => $description,
            'inputSchema' => array(
                'type' => 'object',
                'properties' => empty($properties) ? new stdClass() : $properties,
                'required' => array_values($required),
                'additionalProperties' => false
            )
        );
    }

    private function call_tool($name, $arguments) {
        switch ($name) {
            case 'site_status':
                return array('ok' => true, 'data' => $this->site_status());
            case 'list_issues':
                return array('ok' => true, 'data' => $this->list_issues($arguments));
            case 'get_issue':
                return $this->get_issue_result($arguments);
            case 'list_fixes':
                return array('ok' => true, 'data' => $this->list_fixes($arguments));
            case 'run_scan':
                return $this->run_scan($arguments);
            case 'analyze_issue':
                return $this->analyze_issue($arguments, false);
            case 'generate_content':
                return $this->generate_content($arguments);
            case 'generate_gap_section':
                return $this->generate_gap_section($arguments);
            case 'apply_issue_fix':
                return $this->analyze_issue($arguments, true);
            case 'apply_fix':
                return $this->apply_fix_id($arguments);
            case 'rollback_fix':
                return $this->rollback_fix_id($arguments);
            case 'apply_safe_fixes':
                return $this->apply_safe_fixes();
            case 'ping_sitemap':
                return $this->ping_sitemap();
            default:
                return array('ok' => false, 'data' => array('error' => 'Unknown tool'));
        }
    }

    private function site_status() {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        $auth = isset($this->plugin->auth) ? $this->plugin->auth : null;
        $tokens = ($auth && method_exists($auth, 'get_tokens')) ? $auth->get_tokens() : array();
        $counts = ($this->plugin->db && method_exists($this->plugin->db, 'get_issue_counts')) ? $this->plugin->db->get_issue_counts() : array();
        $provider = isset($settings['llm_provider']) ? (string) $settings['llm_provider'] : 'openai';
        return array(
            'site_url' => home_url('/'),
            'site_name' => get_bloginfo('name'),
            'plugin_version' => AISEO_AUTOFIX_VERSION,
            'gsc_connected' => !empty($tokens['access_token']),
            'gsc_property' => isset($settings['gsc_primary_property']) ? (string) $settings['gsc_primary_property'] : '',
            'ai_provider' => $provider,
            'ai_configured' => $this->provider_configured($settings, $provider),
            'claude_model' => isset($settings['claude_model']) ? (string) $settings['claude_model'] : '',
            'deepseek_model' => isset($settings['deepseek_model']) ? (string) $settings['deepseek_model'] : '',
            'grok_model' => isset($settings['grok_model']) ? (string) $settings['grok_model'] : '',
            'ai_auto_apply' => !empty($settings['ai_auto_apply']) && (string) $settings['ai_auto_apply'] === '1',
            'issue_counts' => $counts
        );
    }

    private function provider_configured($settings, $provider) {
        $field = 'openai_api_key';
        if ($provider === 'gemini') {
            $field = 'gemini_api_key';
        } elseif ($provider === 'claude') {
            $field = 'claude_api_key';
        } elseif ($provider === 'deepseek') {
            $field = 'deepseek_api_key';
        } elseif ($provider === 'grok') {
            $field = 'grok_api_key';
        }
        return AISEO_Utils::secret_is_set(isset($settings[$field]) ? $settings[$field] : '');
    }

    private function list_issues($arguments) {
        $limit = isset($arguments['limit']) ? (int) $arguments['limit'] : 30;
        $limit = max(1, min(100, $limit));
        $status = isset($arguments['status']) ? strtolower(trim((string) $arguments['status'])) : 'open';
        $type = isset($arguments['issue_type']) ? strtoupper(trim((string) $arguments['issue_type'])) : '';
        $types = $this->issue_type_filter($type);
        if (!empty($types) && method_exists($this->plugin->db, 'get_issues_filtered')) {
            if ($status === 'all') {
                $statuses = array('new', 'open', 'pending', 'resolved');
            } elseif ($status === 'open') {
                $statuses = array('new', 'open', 'pending');
            } else {
                $statuses = array($status);
            }
            $rows = $this->plugin->db->get_issues_filtered($statuses, $types, $limit);
        } else {
            $rows = method_exists($this->plugin->db, 'get_open_issues') && $status !== 'all'
                ? $this->plugin->db->get_open_issues(300)
                : $this->plugin->db->get_recent_issues(300);
        }
        $items = array();
        foreach ((array) $rows as $row) {
            $issue = $this->public_issue($row, false);
            if (empty($types) && $status !== 'all' && $status !== 'open' && $issue['status'] !== $status) {
                continue;
            }
            if ($type !== '' && !$this->issue_type_matches($issue['issue_type'], $type)) {
                continue;
            }
            $items[] = $issue;
            if (count($items) >= $limit) {
                break;
            }
        }
        return array('count' => count($items), 'issues' => $items);
    }

    private function get_issue_result($arguments) {
        $issue_id = isset($arguments['issue_id']) ? (int) $arguments['issue_id'] : 0;
        $issue = $issue_id > 0 ? $this->plugin->db->get_issue($issue_id) : null;
        if (empty($issue)) {
            return array('ok' => false, 'data' => array('error' => 'Issue not found'));
        }
        return array('ok' => true, 'data' => $this->public_issue($issue, true));
    }

    private function list_fixes($arguments) {
        $limit = isset($arguments['limit']) ? (int) $arguments['limit'] : 30;
        $limit = max(1, min(100, $limit));
        $rows = $this->plugin->db->get_recent_fixes($limit);
        $items = array();
        foreach ((array) $rows as $row) {
            $fix = is_object($row) ? get_object_vars($row) : (array) $row;
            $items[] = array(
                'id' => isset($fix['id']) ? (int) $fix['id'] : 0,
                'issue_id' => isset($fix['issue_id']) ? (int) $fix['issue_id'] : 0,
                'url' => isset($fix['url']) ? (string) $fix['url'] : '',
                'fix_type' => isset($fix['fix_type']) ? (string) $fix['fix_type'] : '',
                'status' => isset($fix['status']) ? (string) $fix['status'] : '',
                'last_error' => isset($fix['last_error']) ? (string) $fix['last_error'] : '',
                'created_at' => isset($fix['created_at']) ? (string) $fix['created_at'] : '',
                'applied_at' => isset($fix['applied_at']) ? (string) $fix['applied_at'] : ''
            );
        }
        return array('count' => count($items), 'fixes' => $items);
    }

    private function run_scan($arguments) {
        $scan = isset($arguments['scan']) ? strtolower(trim((string) $arguments['scan'])) : '';
        $engine = $this->plugin->issue_engine;
        if (!$engine) {
            return array('ok' => false, 'data' => array('error' => 'Issue engine is not available'));
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(in_array($scan, array('cwv', 'speed', 'pagespeed'), true) ? 50 : 120);
        }
        $url = isset($arguments['url']) ? esc_url_raw((string) $arguments['url']) : '';
        switch ($scan) {
            case 'daily':
                $engine->run_daily_pipeline();
                return array('ok' => true, 'data' => array('scan' => 'daily', 'ok' => true));
            case 'growth':
                $result = $engine->detect_striking_distance_keywords(30, 100, true);
                break;
            case 'robots':
                $result = $engine->detect_robots_txt_conflicts(50, true);
                break;
            case 'schema':
                $result = $engine->run_schema_detection();
                break;
            case 'meta':
                $result = $engine->run_missing_meta_detection();
                break;
            case 'performance':
                $result = $engine->run_performance_issue_detection(28);
                break;
            case 'cwv':
            case 'speed':
            case 'pagespeed':
                $result = $engine->run_cwv_detection($url, 1);
                break;
            case 'sitemap':
                $result = $engine->run_sitemap_submit(true);
                break;
            default:
                return array('ok' => false, 'data' => array('error' => 'Unknown scan. Use daily, growth, robots, schema, meta, performance, cwv, speed, or sitemap.'));
        }
        if (!is_array($result)) {
            $result = array('ok' => true);
        }
        $result['scan'] = $scan;
        return array('ok' => !empty($result['ok']) || !isset($result['ok']), 'data' => $result);
    }

    private function analyze_issue($arguments, $apply) {
        $issue_id = isset($arguments['issue_id']) ? (int) $arguments['issue_id'] : 0;
        $issue = $issue_id > 0 ? $this->plugin->db->get_issue($issue_id) : null;
        if (empty($issue)) {
            return array('ok' => false, 'data' => array('error' => 'Issue not found'));
        }
        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        if (!is_array($evidence)) {
            $evidence = array();
        }
        $analysis = isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']) ? $evidence['llm_analysis'] : null;
        $provider = '';
        $model = '';
        if (!$analysis || !$apply) {
            $result = $this->plugin->issue_engine->llm_analyze_issue($issue);
            if (empty($result['ok'])) {
                $error = isset($result['error']) ? (string) $result['error'] : 'AI analysis failed';
                return array('ok' => false, 'data' => array('error' => $error));
            }
            $analysis = $result['analysis'];
            $provider = isset($result['provider']) ? (string) $result['provider'] : '';
            $model = isset($result['model']) ? (string) $result['model'] : '';
            $evidence['llm_analysis'] = $analysis;
            $evidence['llm_meta'] = array(
                'provider' => $provider,
                'model' => $model,
                'raw_text' => isset($result['raw_text']) ? (string) $result['raw_text'] : '',
                'ts' => current_time('mysql')
            );
            $update = array('evidence' => $evidence);
            if (!empty($analysis['severity'])) {
                $update['severity'] = (int) $analysis['severity'];
            }
            if (!empty($analysis['recommended']['primary_fix_type'])) {
                $update['recommended_fix_type'] = (string) $analysis['recommended']['primary_fix_type'];
            }
            $this->plugin->db->update_issue($issue_id, $update);
        }
        if (!$apply) {
            return array('ok' => true, 'data' => array(
                'issue_id' => $issue_id,
                'provider' => $provider,
                'model' => $model,
                'analysis' => $analysis
            ));
        }
        return $this->apply_analysis($issue, $analysis);
    }

    private function apply_analysis($issue, $analysis) {
        $issue_id = isset($issue['id']) ? (int) $issue['id'] : 0;
        $fix_data = $this->plugin->issue_engine->extract_fix_from_analysis($analysis, isset($issue['url']) ? (string) $issue['url'] : '');
        if (!$fix_data || empty($fix_data['fix_type']) || empty($fix_data['action'])) {
            return array('ok' => false, 'data' => array('error' => 'AI fix is not ready to apply', 'analysis' => $analysis));
        }
        $fix_type = (string) $fix_data['fix_type'];
        $action = is_array($fix_data['action']) ? $fix_data['action'] : array();
        $result = $this->plugin->fix_engine->apply_fix_record(array(
            'fix_type' => $fix_type,
            'action_json' => AISEO_Utils::json_encode($action)
        ));
        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : 'Apply failed';
            $fix_id = $this->plugin->db->insert_fix($issue_id, $fix_type, $action, 'failed');
            if ($fix_id) {
                $this->plugin->db->update_fix($fix_id, array('last_error' => $error));
            }
            return array('ok' => false, 'data' => array('error' => $error, 'fix_id' => (int) $fix_id));
        }
        $fix_id = $this->plugin->db->insert_fix($issue_id, $fix_type, $action, 'applied');
        if ($fix_id) {
            $this->plugin->db->update_fix($fix_id, array(
                'status' => 'applied',
                'applied_at' => current_time('mysql'),
                'applied_by' => 'mcp:' . (string) get_current_user_id(),
                'rollback_json' => AISEO_Utils::json_encode(isset($result['rollback']) ? $result['rollback'] : array())
            ));
        }
        if ($issue_id > 0 && $this->plugin->fix_engine && method_exists($this->plugin->fix_engine, 'mark_issue_resolved')) {
            $this->plugin->fix_engine->mark_issue_resolved($issue_id, 'Fix applied.');
        }
        return array('ok' => true, 'data' => array(
            'issue_id' => $issue_id,
            'fix_id' => (int) $fix_id,
            'fix_type' => $fix_type,
            'applied' => true,
            'issue_status' => 'resolved'
        ));
    }

    private function generate_content($arguments) {
        $prompt = isset($arguments['prompt']) ? trim((string) $arguments['prompt']) : '';
        if ($prompt === '') {
            return array('ok' => false, 'data' => array('error' => 'Prompt is empty'));
        }
        if (strlen($prompt) > 12000) {
            $prompt = substr($prompt, 0, 12000);
        }
        $max = isset($arguments['max_output_tokens']) ? (int) $arguments['max_output_tokens'] : 600;
        $max = max(1, min(2000, $max));
        $client = $this->plugin->llm ? $this->plugin->llm : new AISEO_LLM_Client();
        $result = $client->generate($prompt, array('max_output_tokens' => $max));
        if (empty($result['ok'])) {
            return array('ok' => false, 'data' => array('error' => isset($result['error']) ? (string) $result['error'] : 'Generation failed'));
        }
        return array('ok' => true, 'data' => array(
            'provider' => isset($result['provider']) ? (string) $result['provider'] : '',
            'model' => isset($result['model']) ? (string) $result['model'] : '',
            'text' => isset($result['text']) ? (string) $result['text'] : ''
        ));
    }

    private function generate_gap_section($arguments) {
        $issue_id = isset($arguments['issue_id']) ? (int) $arguments['issue_id'] : 0;
        $issue = $issue_id > 0 ? $this->plugin->db->get_issue($issue_id) : null;
        if (empty($issue)) {
            return array('ok' => false, 'data' => array('error' => 'Issue not found'));
        }
        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        if (!is_array($evidence)) {
            $evidence = array();
        }
        $keyword = isset($evidence['query']) ? (string) $evidence['query'] : (isset($evidence['keyword']) ? (string) $evidence['keyword'] : '');
        if ($keyword === '') {
            return array('ok' => false, 'data' => array('error' => 'Issue has no keyword'));
        }
        $post_id = isset($evidence['post_id']) ? (int) $evidence['post_id'] : 0;
        if ($post_id <= 0 && !empty($issue['url'])) {
            $post_id = (int) AISEO_Utils::url_to_post_id((string) $issue['url']);
        }
        $context = array(
            'post_title' => $post_id > 0 ? (string) get_the_title($post_id) : '',
            'post_excerpt' => '',
            'post_type' => $post_id > 0 ? (string) get_post_type($post_id) : '',
            'page_surface' => AISEO_Utils::page_surface($post_id, isset($issue['url']) ? (string) $issue['url'] : '')
        );
        if ($post_id > 0) {
            $content = (string) get_post_field('post_content', $post_id);
            if ($context['post_type'] === 'product') {
                $excerpt = (string) get_post_field('post_excerpt', $post_id);
                $context['post_excerpt'] = $excerpt !== '' ? wp_trim_words(wp_strip_all_tags($excerpt), 60, '...') : '';
            }
            if ($context['post_excerpt'] === '') {
                $context['post_excerpt'] = $content !== '' ? wp_trim_words(wp_strip_all_tags($content), 60, '...') : '';
            }
        }
        $client = $this->plugin->llm ? $this->plugin->llm : new AISEO_LLM_Client();
        $result = $client->generate_gap_fill_content($keyword, $context);
        if (empty($result['ok'])) {
            return array('ok' => false, 'data' => array('error' => isset($result['error']) ? (string) $result['error'] : 'Generation failed'));
        }
        $data = isset($result['data']) && is_array($result['data']) ? $result['data'] : array();
        $apply = !empty($arguments['apply']);
        if ($apply) {
            if ($post_id <= 0) {
                return array('ok' => false, 'data' => array('error' => 'No post found for this issue', 'draft' => $data));
            }
            $inserted = $this->insert_gap_block($post_id, $data);
            if (empty($inserted['ok'])) {
                return array('ok' => false, 'data' => $inserted);
            }
            $evidence['gap_fill'] = array(
                'heading' => isset($data['heading']) ? (string) $data['heading'] : '',
                'insertion_point' => isset($data['insertion_point']) ? (string) $data['insertion_point'] : '',
                'inserted_at' => current_time('mysql'),
                'source' => 'mcp'
            );
            $this->plugin->db->update_issue($issue_id, array(
                'status' => 'resolved',
                'evidence' => $evidence
            ));
            $data['applied'] = true;
            $data['post_id'] = $post_id;
        }
        $data['issue_id'] = $issue_id;
        $data['keyword'] = $keyword;
        return array('ok' => true, 'data' => $data);
    }

    private function insert_gap_block($post_id, $data) {
        $heading = isset($data['heading']) ? sanitize_text_field((string) $data['heading']) : '';
        $content = isset($data['content']) ? sanitize_textarea_field((string) $data['content']) : '';
        if ($heading === '' || $content === '') {
            return array('ok' => false, 'error' => 'Generated section is missing a heading or paragraph');
        }
        $surface = AISEO_Utils::page_surface($post_id);
        if (AISEO_Utils::is_commerce_surface($surface) && AISEO_Utils::is_blog_copy($heading . ' ' . $content)) {
            return array('ok' => false, 'error' => 'Refused blog-style section on a WooCommerce page. Generate product or collection copy instead.');
        }
        if ($surface === 'product') {
            $excerpt = trim(wp_strip_all_tags((string) get_post_field('post_excerpt', $post_id)));
            if ($excerpt === '') {
                $updated = wp_update_post(array(
                    'ID' => (int) $post_id,
                    'post_excerpt' => $content
                ), true);
                if (is_wp_error($updated)) {
                    return array('ok' => false, 'error' => $updated->get_error_message());
                }
                return array('ok' => true);
            }
        }
        $current = (string) get_post_field('post_content', $post_id);
        if ($current !== '' && (stripos($current, $heading) !== false)) {
            return array('ok' => false, 'error' => 'This heading is already in the post');
        }
        if (AISEO_Utils::is_commerce_surface($surface)) {
            $block = '<p>' . esc_html($content) . '</p>';
        } else {
            $block = '<h2>' . esc_html($heading) . '</h2>' . "\n\n" . '<p>' . esc_html($content) . '</p>';
        }
        $updated = wp_update_post(array(
            'ID' => (int) $post_id,
            'post_content' => rtrim($current) . "\n\n" . $block
        ), true);
        if (is_wp_error($updated)) {
            return array('ok' => false, 'error' => $updated->get_error_message());
        }
        return array('ok' => true);
    }

    private function apply_fix_id($arguments) {
        $fix_id = isset($arguments['fix_id']) ? (int) $arguments['fix_id'] : 0;
        $fix = $fix_id > 0 ? $this->plugin->db->get_fix($fix_id) : null;
        if (empty($fix)) {
            return array('ok' => false, 'data' => array('error' => 'Fix not found'));
        }
        if (!in_array($fix['status'], array('approved', 'pending'), true)) {
            return array('ok' => false, 'data' => array('error' => 'Fix is not pending or approved'));
        }
        $result = $this->plugin->fix_engine->apply_fix_record($fix);
        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : 'Apply failed';
            $this->plugin->db->update_fix($fix_id, array('status' => 'failed', 'last_error' => $error));
            return array('ok' => false, 'data' => array('error' => $error));
        }
        $this->plugin->db->update_fix($fix_id, array(
            'status' => 'applied',
            'applied_at' => current_time('mysql'),
            'applied_by' => 'mcp:' . (string) get_current_user_id(),
            'rollback_json' => AISEO_Utils::json_encode(isset($result['rollback']) ? $result['rollback'] : array()),
            'last_error' => null
        ));
        $issue_id = isset($fix['issue_id']) ? (int) $fix['issue_id'] : 0;
        if ($issue_id > 0 && $this->plugin->fix_engine && method_exists($this->plugin->fix_engine, 'mark_issue_resolved')) {
            $this->plugin->fix_engine->mark_issue_resolved($issue_id, 'Fix applied.');
        }
        return array('ok' => true, 'data' => array('fix_id' => $fix_id, 'issue_id' => $issue_id, 'applied' => true, 'issue_status' => 'resolved'));
    }

    private function rollback_fix_id($arguments) {
        $fix_id = isset($arguments['fix_id']) ? (int) $arguments['fix_id'] : 0;
        $fix = $fix_id > 0 ? $this->plugin->db->get_fix($fix_id) : null;
        if (empty($fix)) {
            return array('ok' => false, 'data' => array('error' => 'Fix not found'));
        }
        if ($fix['status'] !== 'applied') {
            return array('ok' => false, 'data' => array('error' => 'Fix is not applied'));
        }
        $result = $this->plugin->fix_engine->rollback_fix_record($fix);
        if (empty($result['ok'])) {
            $error = isset($result['error']) ? (string) $result['error'] : 'Rollback failed';
            $this->plugin->db->update_fix($fix_id, array('last_error' => $error));
            return array('ok' => false, 'data' => array('error' => $error));
        }
        $this->plugin->db->update_fix($fix_id, array(
            'status' => 'rolled_back',
            'rollback_at' => current_time('mysql'),
            'last_error' => null
        ));
        $issue_id = isset($fix['issue_id']) ? (int) $fix['issue_id'] : 0;
        if ($issue_id > 0 && $this->plugin->fix_engine && method_exists($this->plugin->fix_engine, 'reopen_issue')) {
            $this->plugin->fix_engine->reopen_issue($issue_id);
        }
        return array('ok' => true, 'data' => array('fix_id' => $fix_id, 'issue_id' => $issue_id, 'rolled_back' => true, 'issue_status' => 'open'));
    }

    private function apply_safe_fixes() {
        if (!$this->plugin->fix_engine || !method_exists($this->plugin->fix_engine, 'apply_bulk_fixes')) {
            return array('ok' => false, 'data' => array('error' => 'Bulk fix engine is not available'));
        }
        $result = $this->plugin->fix_engine->apply_bulk_fixes();
        return array('ok' => true, 'data' => is_array($result) ? $result : array('ok' => true));
    }

    private function ping_sitemap() {
        if (!$this->plugin->issue_engine || !method_exists($this->plugin->issue_engine, 'ping_sitemap_and_flush')) {
            return array('ok' => false, 'data' => array('error' => 'Sitemap tool is not available'));
        }
        $result = $this->plugin->issue_engine->ping_sitemap_and_flush();
        return array('ok' => !empty($result['ok']) || !is_array($result), 'data' => is_array($result) ? $result : array('ok' => true));
    }

    private function public_issue($row, $full) {
        $issue = is_object($row) ? get_object_vars($row) : (array) $row;
        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        if (!is_array($evidence)) {
            $evidence = array();
        }
        $summary = array(
            'query' => isset($evidence['query']) ? (string) $evidence['query'] : '',
            'impressions_28d' => isset($evidence['impressions_28d']) ? $evidence['impressions_28d'] : null,
            'ctr' => isset($evidence['ctr']) ? $evidence['ctr'] : null,
            'avg_position' => isset($evidence['avg_position']) ? $evidence['avg_position'] : null,
            'performance_score' => isset($evidence['performance_score']) ? $evidence['performance_score'] : null,
            'lcp_ms' => isset($evidence['lcp_ms']) ? $evidence['lcp_ms'] : null,
            'cls' => isset($evidence['cls']) ? $evidence['cls'] : null,
            'inp_ms' => isset($evidence['inp_ms']) ? $evidence['inp_ms'] : null,
            'human_explanation' => isset($evidence['human_explanation']) ? (string) $evidence['human_explanation'] : ''
        );
        $item = array(
            'id' => isset($issue['id']) ? (int) $issue['id'] : 0,
            'issue_type' => isset($issue['issue_type']) ? (string) $issue['issue_type'] : '',
            'status' => isset($issue['status']) ? (string) $issue['status'] : '',
            'severity' => isset($issue['severity']) ? (int) $issue['severity'] : 0,
            'url' => isset($issue['url']) ? (string) $issue['url'] : '',
            'recommended_fix_type' => isset($issue['recommended_fix_type']) ? (string) $issue['recommended_fix_type'] : '',
            'summary' => $summary
        );
        if ($full) {
            $item['evidence'] = $evidence;
        }
        return $item;
    }

    private function issue_type_filter($type) {
        $type = strtoupper(trim((string) $type));
        if ($type === '') {
            return array();
        }
        if (in_array($type, array('CWV', 'SPEED', 'PAGESPEED', 'PAGE_SPEED', 'CORE_WEB_VITALS'), true)) {
            return array('CWV_%');
        }
        if ($type === 'PERFORMANCE') {
            return array('CWV_%', 'CONTENT_DECAY');
        }
        if (substr($type, -1) === '*') {
            return array(rtrim($type, '*') . '_%');
        }
        return array($type);
    }

    private function issue_type_matches($issue_type, $filter) {
        $issue_type = strtoupper(trim((string) $issue_type));
        $filter = strtoupper(trim((string) $filter));
        if ($filter === '' || $issue_type === $filter) {
            return true;
        }
        if (in_array($filter, array('CWV', 'SPEED', 'PAGESPEED', 'PAGE_SPEED', 'CORE_WEB_VITALS'), true)) {
            return strpos($issue_type, 'CWV_') === 0;
        }
        if ($filter === 'PERFORMANCE') {
            return strpos($issue_type, 'CWV_') === 0 || $issue_type === 'CONTENT_DECAY';
        }
        return strpos($issue_type, $filter . '_') === 0;
    }

    private function authorize($request) {
        $expected = (string) get_option('aiseo_mcp_token', '');
        if ($expected === '') {
            return array('ok' => false, 'error' => 'MCP connector token is not set. Generate it in AI SEO AutoFix settings.');
        }
        $header = (string) $request->get_header('authorization');
        $token = '';
        if (stripos($header, 'bearer ') === 0) {
            $token = trim(substr($header, 7));
        }
        if ($token === '') {
            $token = trim((string) $request->get_header('x-aiseo-mcp-token'));
        }
        if ($token === '' || !hash_equals($expected, $token)) {
            return array('ok' => false, 'error' => 'Unauthorized MCP token');
        }
        $bucket = 'aiseo_mcp_rate_' . md5($expected . gmdate('YmdHi'));
        $count = (int) get_transient($bucket);
        if ($count > 120) {
            return array('ok' => false, 'error' => 'Too many MCP requests. Wait a minute and try again.');
        }
        set_transient($bucket, $count + 1, MINUTE_IN_SECONDS);
        return array('ok' => true);
    }

    private function act_as_admin() {
        if (current_user_can('manage_options')) {
            return;
        }
        $admins = get_users(array(
            'role' => 'administrator',
            'number' => 1,
            'fields' => array('ID')
        ));
        if (!empty($admins)) {
            wp_set_current_user((int) $admins[0]->ID);
        }
    }

    private function rpc($id, $result, $error = null) {
        $response = array('jsonrpc' => '2.0', 'id' => $id);
        if ($error) {
            $response['error'] = $error;
        } else {
            $response['result'] = $result;
        }
        return $response;
    }

    private function error($code, $message) {
        return array('code' => (int) $code, 'message' => (string) $message);
    }

    private function jsonrpc_response($id, $error, $status) {
        return new WP_REST_Response($this->rpc($id, null, $error), (int) $status);
    }
}
