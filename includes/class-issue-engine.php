<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Issue_Engine {
    private $gsc;
    private $db;
    private $llm;
    private $fix_engine;

    public function __construct($gsc, $db, $llm = null, $fix_engine = null) {
        $this->gsc = $gsc;
        $this->db = $db;
        $this->llm = $llm;
        $this->fix_engine = $fix_engine;
    }

    public function set_llm($llm) {
        $this->llm = $llm;
    }

    public function set_fix_engine($fix_engine) {
        $this->fix_engine = $fix_engine;
    }

    public function run_daily_pipeline() {
        do_action('aiseo_daily_pipeline_start');
        // TODO: fetch GSC data and store issues.
        $this->run_llm_daily_auto();
        do_action('aiseo_daily_pipeline_end');
    }

    public function run_weekly_pipeline() {
        do_action('aiseo_weekly_pipeline_start');
        // TODO: deeper audits.
        do_action('aiseo_weekly_pipeline_end');
    }

    public function analyze_signal($site, $signal, $wp_context) {
        $site = is_array($site) ? $site : array();
        $signal = is_array($signal) ? $signal : array();
        $wp_context = is_array($wp_context) ? $wp_context : array();

        $type = strtolower(isset($signal['type']) ? $signal['type'] : '');
        $subtype = strtolower(isset($signal['subtype']) ? $signal['subtype'] : '');
        $label = strtolower(isset($signal['label']) ? $signal['label'] : '');
        $details = isset($signal['details']) && is_array($signal['details']) ? $signal['details'] : array();
        $http_status = isset($details['http_status']) ? (int) $details['http_status'] : 0;

        $url = isset($signal['url']) ? $signal['url'] : (isset($wp_context['url']) ? $wp_context['url'] : '');
        $url = AISEO_Utils::normalize_url($url);

        $result = $this->empty_result($url);

        // Crawled - currently not indexed
        if ($type === 'coverage' && $subtype === 'excluded' && strpos($label, 'crawled') !== false && strpos($label, 'not indexed') !== false) {
            $result['issue_type'] = 'GSC_EXCLUDED_CRAWLED_NOT_INDEXED';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = 'NO_ACTION';
            $result['recommended']['action']['notes_for_fix_engine'] = 'Dashboard suggestion only. Consider CANONICAL_OVERRIDE only if a canonical mismatch is detected.';
            $result['recommended']['apply_mode'] = 'NO_ACTION';
            $result['confidence'] = 0.60;
            $result['explanation'] = array(
                'roman_urdu' => 'Page crawl ho raha hai magar index nahi. Clear technical blocker nazar nahi aa raha.',
                'english' => 'The page is crawled but not indexed. No clear technical blocker is visible.'
            );
            $result['checks'] = array(
                'HTTP status 200? (no soft 404)',
                'Meta robots contains index/follow?',
                'Canonical is self and matches preferred URL?',
                'Thin or duplicate check via word count threshold?',
                'Internal links count >= 1 from an indexable page?'
            );
            return $result;
        }

        // 404 not found
        $wp_http = isset($wp_context['http_status']) ? (int) $wp_context['http_status'] : 0;
        if (($type === 'coverage' && $subtype === 'error' && strpos($label, 'not found') !== false) || $wp_http === 404) {
            $exists_in_wp = isset($wp_context['exists_in_wp']) ? (bool) $wp_context['exists_in_wp'] : null;
            $best = $this->best_replacement($wp_context);
            $redirect_target = $best ? $best['url'] : '';
            $similarity = $best ? (float) $best['similarity'] : 0.0;
            $target_status = $redirect_target ? AISEO_Utils::remote_status($redirect_target) : 0;

            if (!$best || $similarity < 0.90) {
                $result['issue_type'] = 'GSC_404';
                $result['severity'] = 3;
                $result['recommended']['primary_fix_type'] = 'NO_ACTION';
                $result['recommended']['secondary_fix_type'] = '';
                $result['recommended']['apply_mode'] = 'NO_ACTION';
                $result['recommended']['action']['notes_for_fix_engine'] = 'No high-confidence replacement found. Recommend manual mapping.';
                $result['confidence'] = 0.60;
                $result['explanation'] = array(
                    'roman_urdu' => 'Old URL 404 hai magar strong replacement nahi mila.',
                    'english' => 'The URL is 404 and no strong replacement was found.'
                );
                $result['checks'] = array(
                    'Confirm the URL should redirect to a specific replacement.',
                    'Check if the URL is intentionally retired.'
                );
                return $result;
            }

            $auto_ok = ($exists_in_wp === false && $similarity >= 0.92 && $target_status === 200);
            $result['issue_type'] = 'GSC_404';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'REDIRECT_301';
            $result['recommended']['secondary_fix_type'] = 'NO_ACTION';
            $result['recommended']['action']['redirect_target'] = $redirect_target;
            $result['recommended']['action']['notes_for_fix_engine'] = 'Auto-apply only if: exists_in_wp=false, similarity>=0.92, target returns 200, target is indexable intent, and no existing redirect or loop.';
            $result['recommended']['apply_mode'] = $auto_ok ? 'AUTO_APPLY_SAFE' : 'REQUIRES_APPROVAL';
            $result['confidence'] = $similarity >= 0.92 ? 0.88 : 0.70;
            $result['explanation'] = array(
                'roman_urdu' => 'Old URL 404 hai aur strong match naya page mil gaya. 301 redirect safe recovery hai.',
                'english' => 'The old URL is 404 and a strong match replacement exists. A 301 redirect is a safe recovery path.'
            );
            $result['rollback'] = 'Remove the single 301 redirect rule for ' . $url . '.';
            $result['checks'] = array(
                'Target URL returns 200 and is indexable intent.',
                'Similarity >= 0.92 and no closer match exists.',
                'No existing redirect or loop for the old URL.',
                'If backlinks or traffic high, raise severity to 4.'
            );
            return $result;
        }

        // Sitemap access blocked
        if ($type === 'sitemap' && ($http_status === 401 || $http_status === 403)) {
            $result['issue_type'] = 'SITEMAP_ACCESS_BLOCKED';
            $result['severity'] = 5;
            $result['recommended']['primary_fix_type'] = 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = 'RESUBMIT_SITEMAP';
            $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $result['recommended']['action']['notes_for_fix_engine'] = 'Run live check with Googlebot UA. If 401/403 persists, show WAF/auth allowlist steps or hosting rules fix. After access is fixed, resubmit or ping sitemap.';
            $result['confidence'] = 0.87;
            $result['explanation'] = array(
                'roman_urdu' => 'Sitemap 401/403 de raha hai, GSC read nahi kar sakta. Pehle access allow karo phir resubmit karo.',
                'english' => 'The sitemap returns 401/403, so GSC cannot read it. Fix access first, then resubmit.'
            );
            $result['checks'] = array(
                'Test sitemap as Googlebot UA; confirm 200 response.',
                'Check WAF or Basic Auth blocking.',
                'Verify robots.txt does not disallow the sitemap URL.',
                'Confirm server rules are not blocking *.xml.',
                'Ensure Yoast sitemap is enabled and URL is correct.'
            );
            return $result;
        }

        // Generic sitemap error
        if ($type === 'sitemap' && ($subtype === 'error' || strpos($label, 'sitemap') !== false)) {
            $result['issue_type'] = 'SITEMAP_ERROR';
            $result['severity'] = 5;
            $result['recommended']['primary_fix_type'] = 'RESUBMIT_SITEMAP';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $result['recommended']['action']['notes_for_fix_engine'] = 'Verify sitemap is accessible and valid, then resubmit or ping in GSC.';
            $result['confidence'] = 0.85;
            $result['explanation'] = array(
                'roman_urdu' => 'Sitemap error report hua hai. Access aur validity check kar ke resubmit karo.',
                'english' => 'A sitemap error was reported. Check access and validity, then resubmit.'
            );
            $result['checks'] = array(
                'HTTP status 200 for sitemap URL.',
                'Valid XML and correct sitemap index format.',
                'No robots.txt block for sitemap URL.'
            );
            return $result;
        }

        // Canonical mismatch
        $canonical = isset($wp_context['canonical_current']) ? AISEO_Utils::normalize_url($wp_context['canonical_current']) : '';
        $intent = isset($wp_context['is_indexable_intent']) ? $wp_context['is_indexable_intent'] : 'unknown';
        if ($canonical && $url && $canonical !== $url && $intent === 'index') {
            $result['issue_type'] = 'CANONICAL_MISMATCH';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'CANONICAL_OVERRIDE';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $result['recommended']['action']['new_canonical'] = $url;
            $result['recommended']['action']['notes_for_fix_engine'] = 'Apply URL-level canonical override only after confirming preferred URL.';
            $result['confidence'] = 0.78;
            $result['explanation'] = array(
                'roman_urdu' => 'Canonical mismatch detect hua hai. Override sirf confirm karne ke baad lagao.',
                'english' => 'A canonical mismatch was detected. Override only after confirming the preferred URL.'
            );
            $result['rollback'] = 'Remove the canonical override for ' . $url . '.';
            $result['checks'] = array(
                'Preferred URL is correct and indexable.',
                'No parameter or pagination intent on this URL.',
                'No conflicting canonicals from theme or plugins.'
            );
            return $result;
        }

        // Accidental noindex
        $robots = isset($wp_context['robots_meta_current']) ? (array) $wp_context['robots_meta_current'] : array();
        $has_noindex = in_array('noindex', $robots, true);
        if ($has_noindex && $intent === 'index') {
            $result['issue_type'] = 'ACCIDENTAL_NOINDEX';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'NOINDEX_TO_INDEX';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = AISEO_Utils::is_yoast_active() ? 'AUTO_APPLY_SAFE' : 'REQUIRES_APPROVAL';
            $result['recommended']['action']['robots_change'] = array('add' => array('index'), 'remove' => array('noindex'));
            $result['recommended']['action']['notes_for_fix_engine'] = 'Switch robots to index for this URL. Use Yoast meta if active.';
            $result['confidence'] = 0.85;
            $result['explanation'] = array(
                'roman_urdu' => 'Page par noindex laga hua hai magar intent index hai. Index wapas karein.',
                'english' => 'The page is noindexed but intent is to index. Switch to index.'
            );
            $result['rollback'] = 'Restore previous robots meta for ' . $url . '.';
            $result['checks'] = array(
                'Confirm this URL should be indexable.',
                'Ensure it is not a search, tag, or author archive unless intended.'
            );
            return $result;
        }

        // Intentional noindex missing
        if (!$has_noindex && $intent === 'noindex') {
            $result['issue_type'] = 'OTHER';
            $result['severity'] = 2;
            $result['recommended']['primary_fix_type'] = 'INDEX_TO_NOINDEX';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $result['recommended']['action']['robots_change'] = array('add' => array('noindex'), 'remove' => array('index'));
            $result['recommended']['action']['notes_for_fix_engine'] = 'Apply noindex to align with intent.';
            $result['confidence'] = 0.75;
            $result['explanation'] = array(
                'roman_urdu' => 'Intent noindex hai lekin robots mein noindex nahi hai.',
                'english' => 'Intent is noindex but robots do not include noindex.'
            );
            $result['rollback'] = 'Restore previous robots meta for ' . $url . '.';
            $result['checks'] = array(
                'Confirm this template should be noindex by policy.'
            );
            return $result;
        }

        return $result;
    }

    public function llm_analyze_issue($issue, $options = array()) {
        $issue = $this->normalize_issue($issue);
        if (empty($issue['id'])) {
            return array('ok' => false, 'error' => 'Missing issue id');
        }

        $client = $this->llm ? $this->llm : new AISEO_LLM_Client();
        $evidence = $this->decode_evidence(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
        $prompt = $this->build_llm_prompt($issue, $evidence);

        $result = $client->generate($prompt, $options);
        if (empty($result['ok'])) {
            return array(
                'ok' => false,
                'error' => isset($result['error']) ? $result['error'] : 'LLM request failed'
            );
        }

        $raw_text = isset($result['text']) ? (string) $result['text'] : '';
        $parsed = $this->parse_json_from_text($raw_text);
        if (empty($parsed)) {
            return array(
                'ok' => false,
                'error' => 'LLM response did not contain valid JSON',
                'raw_text' => $this->truncate_text($raw_text, 4000)
            );
        }

        $analysis = $this->sanitize_llm_analysis($parsed, $issue);

        return array(
            'ok' => true,
            'analysis' => $analysis,
            'raw_text' => $this->truncate_text($raw_text, 4000),
            'provider' => isset($result['provider']) ? $result['provider'] : '',
            'model' => isset($result['model']) ? $result['model'] : ''
        );
    }

    public function run_llm_daily_auto($limit = 25) {
        $settings = $this->get_settings();
        if (!$this->llm_is_configured($settings)) {
            return array('ok' => false, 'error' => 'LLM not configured');
        }

        $issues = $this->db->get_recent_issues($limit);
        if (empty($issues)) {
            return array('ok' => true, 'skipped' => 'No issues');
        }

        $auto_apply = isset($settings['llm_root_power']) && $settings['llm_root_power'] === '1';
        $processed = 0;
        $applied = 0;

        foreach ($issues as $issue_obj) {
            $issue = $this->normalize_issue($issue_obj);
            if (empty($issue['id'])) {
                continue;
            }
            if ($this->issue_has_llm_analysis($issue)) {
                continue;
            }

            $result = $this->llm_analyze_issue($issue);
            if (empty($result['ok'])) {
                continue;
            }

            $this->save_llm_analysis_to_issue($issue, $result);
            $processed += 1;

            if ($auto_apply) {
                $apply = $this->apply_llm_fix_to_issue($issue, $result['analysis']);
                if (!empty($apply['ok'])) {
                    $applied += 1;
                }
            }
        }

        return array('ok' => true, 'processed' => $processed, 'applied' => $applied);
    }

    public function extract_fix_from_analysis($analysis, $issue_url) {
        if (!is_array($analysis)) {
            return null;
        }
        $fix_type = isset($analysis['recommended']['primary_fix_type']) ? (string) $analysis['recommended']['primary_fix_type'] : '';
        $fix_type = $this->normalize_fix_type($fix_type);
        if ($fix_type === 'NO_ACTION') {
            return null;
        }

        $action = isset($analysis['recommended']['action']) && is_array($analysis['recommended']['action']) ? $analysis['recommended']['action'] : array();
        $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);
        if (empty($action)) {
            return null;
        }

        return array(
            'fix_type' => $fix_type,
            'action' => $action
        );
    }

    private function empty_result($url) {
        return array(
            'issue_type' => 'OTHER',
            'severity' => 2,
            'recommended' => array(
                'primary_fix_type' => 'NO_ACTION',
                'secondary_fix_type' => '',
                'action' => array(
                    'target_url' => $url,
                    'new_canonical' => '',
                    'robots_change' => array('add' => array(), 'remove' => array()),
                    'redirect_target' => '',
                    'notes_for_fix_engine' => 'No safe action identified.'
                ),
                'apply_mode' => 'NO_ACTION'
            ),
            'confidence' => 0.50,
            'explanation' => array(
                'roman_urdu' => 'Signal ambiguous hai.',
                'english' => 'Signal is ambiguous.'
            ),
            'rollback' => 'No changes applied; nothing to rollback.',
            'checks' => array()
        );
    }

    private function best_replacement($wp_context) {
        if (!isset($wp_context['possible_replacements']) || !is_array($wp_context['possible_replacements'])) {
            return null;
        }
        $best = null;
        foreach ($wp_context['possible_replacements'] as $cand) {
            if (!isset($cand['url']) || !isset($cand['similarity'])) {
                continue;
            }
            if ($best === null || $cand['similarity'] > $best['similarity']) {
                $best = $cand;
            }
        }
        return $best;
    }

    private function issue_has_llm_analysis($issue) {
        if (empty($issue['evidence_json'])) {
            return false;
        }
        $evidence = $this->decode_evidence($issue['evidence_json']);
        return is_array($evidence) && isset($evidence['llm_analysis']) && is_array($evidence['llm_analysis']);
    }

    private function save_llm_analysis_to_issue($issue, $result) {
        $evidence = $this->decode_evidence(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
        if (!is_array($evidence)) {
            $evidence = array();
        }

        $evidence['llm_analysis'] = $result['analysis'];
        $evidence['llm_meta'] = array(
            'provider' => isset($result['provider']) ? $result['provider'] : '',
            'model' => isset($result['model']) ? $result['model'] : '',
            'raw_text' => isset($result['raw_text']) ? $result['raw_text'] : '',
            'ts' => current_time('mysql')
        );

        $update = array(
            'evidence' => $evidence
        );
        if (!empty($result['analysis']['severity'])) {
            $update['severity'] = (int) $result['analysis']['severity'];
        }
        if (!empty($result['analysis']['recommended']['primary_fix_type'])) {
            $update['recommended_fix_type'] = (string) $result['analysis']['recommended']['primary_fix_type'];
        }

        $this->db->update_issue((int) $issue['id'], $update);
    }

    private function apply_llm_fix_to_issue($issue, $analysis) {
        if (!$this->fix_engine) {
            return array('ok' => false, 'error' => 'Missing fix engine');
        }
        $fix_data = $this->extract_fix_from_analysis($analysis, isset($issue['url']) ? $issue['url'] : '');
        if (!$fix_data) {
            return array('ok' => false, 'error' => 'No valid fix');
        }

        $fix_type = $fix_data['fix_type'];
        $action = $fix_data['action'];

        $result = $this->fix_engine->apply_fix_record(array(
            'fix_type' => $fix_type,
            'action_json' => AISEO_Utils::json_encode($action)
        ));

        if (empty($result['ok'])) {
            $error = isset($result['error']) ? $result['error'] : 'Apply failed';
            $fix_id = $this->db->insert_fix((int) $issue['id'], $fix_type, $action, 'failed');
            if ($fix_id) {
                $this->db->update_fix($fix_id, array('last_error' => $error));
            }
            return array('ok' => false, 'error' => $error);
        }

        $fix_id = $this->db->insert_fix((int) $issue['id'], $fix_type, $action, 'applied');
        if ($fix_id) {
            $this->db->update_fix($fix_id, array(
                'status' => 'applied',
                'applied_at' => current_time('mysql'),
                'applied_by' => 'system',
                'rollback_json' => AISEO_Utils::json_encode(isset($result['rollback']) ? $result['rollback'] : array()),
                'last_error' => null
            ));
        }

        return array('ok' => true);
    }

    private function normalize_issue($issue) {
        if (is_array($issue)) {
            return $issue;
        }
        if (is_object($issue)) {
            return get_object_vars($issue);
        }
        return array();
    }

    private function decode_evidence($value) {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return array();
        }
        return AISEO_Utils::json_decode($value);
    }

    private function build_llm_prompt($issue, $evidence) {
        $allowed_fix_types = array('REDIRECT_301', 'CANONICAL_OVERRIDE', 'NOINDEX_TO_INDEX', 'INDEX_TO_NOINDEX', 'NO_ACTION');
        $allowed_apply_modes = array('NO_ACTION', 'AUTO_APPLY_SAFE', 'REQUIRES_APPROVAL');

        $issue_data = array(
            'id' => isset($issue['id']) ? (int) $issue['id'] : 0,
            'issue_type' => isset($issue['issue_type']) ? (string) $issue['issue_type'] : '',
            'severity' => isset($issue['severity']) ? (int) $issue['severity'] : 0,
            'url' => isset($issue['url']) ? (string) $issue['url'] : '',
            'recommended_fix_type' => isset($issue['recommended_fix_type']) ? (string) $issue['recommended_fix_type'] : '',
            'status' => isset($issue['status']) ? (string) $issue['status'] : ''
        );

        $site_context = array(
            'home_url' => home_url(),
            'domain' => AISEO_Utils::site_domain()
        );

        $evidence_json = wp_json_encode($evidence, JSON_UNESCAPED_SLASHES);
        $issue_json = wp_json_encode($issue_data, JSON_UNESCAPED_SLASHES);
        $site_json = wp_json_encode($site_context, JSON_UNESCAPED_SLASHES);

        $evidence_json = $this->truncate_text($evidence_json, 4000);

        $prompt = "You are an SEO remediation assistant for a WordPress site.\n";
        $prompt .= "Analyze the issue and return ONLY valid JSON with this exact structure:\n";
        $prompt .= "{\n";
        $prompt .= "  \"issue_type\": \"STRING\",\n";
        $prompt .= "  \"severity\": 1-5,\n";
        $prompt .= "  \"confidence\": 0-1,\n";
        $prompt .= "  \"explanation\": { \"english\": \"...\", \"roman_urdu\": \"...\" },\n";
        $prompt .= "  \"recommended\": {\n";
        $prompt .= "    \"primary_fix_type\": \"REDIRECT_301|CANONICAL_OVERRIDE|NOINDEX_TO_INDEX|INDEX_TO_NOINDEX|NO_ACTION\",\n";
        $prompt .= "    \"apply_mode\": \"NO_ACTION|AUTO_APPLY_SAFE|REQUIRES_APPROVAL\",\n";
        $prompt .= "    \"action\": {\n";
        $prompt .= "      \"target_url\": \"...\",\n";
        $prompt .= "      \"redirect_target\": \"...\",\n";
        $prompt .= "      \"new_canonical\": \"...\",\n";
        $prompt .= "      \"robots_change\": { \"add\": [], \"remove\": [] },\n";
        $prompt .= "      \"post_id\": 0,\n";
        $prompt .= "      \"notes_for_fix_engine\": \"...\"\n";
        $prompt .= "    }\n";
        $prompt .= "  }\n";
        $prompt .= "}\n";
        $prompt .= "Rules:\n";
        $prompt .= "- If no safe fix, set primary_fix_type to NO_ACTION.\n";
        $prompt .= "- Use absolute URLs for redirect_target and new_canonical.\n";
        $prompt .= "- Keep robots_change arrays empty if not used.\n";
        $prompt .= "- post_id is optional and can be 0.\n";
        $prompt .= "- Allowed fix types: " . implode(', ', $allowed_fix_types) . ".\n";
        $prompt .= "- Allowed apply modes: " . implode(', ', $allowed_apply_modes) . ".\n";
        $prompt .= "Site context: " . $site_json . "\n";
        $prompt .= "Issue: " . $issue_json . "\n";
        $prompt .= "Evidence: " . $evidence_json . "\n";

        return $prompt;
    }

    private function parse_json_from_text($text) {
        $text = trim((string) $text);
        if ($text === '') {
            return array();
        }
        $data = json_decode($text, true);
        if (is_array($data)) {
            return $data;
        }
        $first = strpos($text, '{');
        $last = strrpos($text, '}');
        if ($first === false || $last === false || $last <= $first) {
            return array();
        }
        $slice = substr($text, $first, $last - $first + 1);
        $data = json_decode($slice, true);
        return is_array($data) ? $data : array();
    }

    private function sanitize_llm_analysis($analysis, $issue) {
        $issue_url = isset($issue['url']) ? (string) $issue['url'] : '';
        $issue_type = isset($analysis['issue_type']) ? sanitize_text_field($analysis['issue_type']) : (isset($issue['issue_type']) ? (string) $issue['issue_type'] : 'OTHER');
        $severity = isset($analysis['severity']) ? (int) $analysis['severity'] : (isset($issue['severity']) ? (int) $issue['severity'] : 2);
        if ($severity < 1 || $severity > 5) {
            $severity = isset($issue['severity']) ? (int) $issue['severity'] : 2;
            if ($severity < 1 || $severity > 5) {
                $severity = 2;
            }
        }

        $confidence = isset($analysis['confidence']) && is_numeric($analysis['confidence']) ? (float) $analysis['confidence'] : 0.5;
        if ($confidence < 0) {
            $confidence = 0.0;
        }
        if ($confidence > 1) {
            $confidence = 1.0;
        }

        $explanation = array(
            'english' => '',
            'roman_urdu' => ''
        );
        if (isset($analysis['explanation']) && is_array($analysis['explanation'])) {
            if (isset($analysis['explanation']['english'])) {
                $explanation['english'] = sanitize_text_field($analysis['explanation']['english']);
            }
            if (isset($analysis['explanation']['roman_urdu'])) {
                $explanation['roman_urdu'] = sanitize_text_field($analysis['explanation']['roman_urdu']);
            }
        }

        $fix_type = '';
        if (isset($analysis['recommended']['primary_fix_type'])) {
            $fix_type = (string) $analysis['recommended']['primary_fix_type'];
        }
        $fix_type = $this->normalize_fix_type($fix_type);

        $apply_mode = 'REQUIRES_APPROVAL';
        if (isset($analysis['recommended']['apply_mode'])) {
            $apply_mode = strtoupper(trim((string) $analysis['recommended']['apply_mode']));
        }
        if (!in_array($apply_mode, array('NO_ACTION', 'AUTO_APPLY_SAFE', 'REQUIRES_APPROVAL'), true)) {
            $apply_mode = 'REQUIRES_APPROVAL';
        }
        if ($fix_type === 'NO_ACTION') {
            $apply_mode = 'NO_ACTION';
        }

        $action = array();
        if (isset($analysis['recommended']['action']) && is_array($analysis['recommended']['action'])) {
            $action = $analysis['recommended']['action'];
        }
        $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);

        return array(
            'issue_type' => $issue_type,
            'severity' => $severity,
            'confidence' => $confidence,
            'explanation' => $explanation,
            'recommended' => array(
                'primary_fix_type' => $fix_type,
                'apply_mode' => $apply_mode,
                'action' => $action
            )
        );
    }

    private function normalize_fix_type($fix_type) {
        $fix_type = strtoupper(trim((string) $fix_type));
        $allowed = array('REDIRECT_301', 'CANONICAL_OVERRIDE', 'NOINDEX_TO_INDEX', 'INDEX_TO_NOINDEX', 'NO_ACTION');
        if (!in_array($fix_type, $allowed, true)) {
            $fix_type = 'NO_ACTION';
        }
        return $fix_type;
    }

    private function sanitize_fix_action($fix_type, $action, $issue_url) {
        $action = is_array($action) ? $action : array();
        $clean = array(
            'target_url' => $issue_url,
            'redirect_target' => '',
            'new_canonical' => '',
            'robots_change' => array('add' => array(), 'remove' => array()),
            'post_id' => 0,
            'notes_for_fix_engine' => ''
        );

        if (isset($action['target_url']) && is_string($action['target_url']) && $action['target_url'] !== '') {
            $clean['target_url'] = $action['target_url'];
        }
        if (isset($action['notes_for_fix_engine'])) {
            $clean['notes_for_fix_engine'] = sanitize_textarea_field($action['notes_for_fix_engine']);
        }
        if (isset($action['post_id'])) {
            $clean['post_id'] = max(0, (int) $action['post_id']);
        }

        if ($fix_type === 'REDIRECT_301') {
            if (isset($action['redirect_target']) && is_string($action['redirect_target'])) {
                $target = trim($action['redirect_target']);
                if (preg_match('~^https?://~i', $target)) {
                    $clean['redirect_target'] = $target;
                }
            }
            if ($clean['redirect_target'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'CANONICAL_OVERRIDE') {
            if (isset($action['new_canonical']) && is_string($action['new_canonical'])) {
                $canonical = trim($action['new_canonical']);
                if (preg_match('~^https?://~i', $canonical)) {
                    $clean['new_canonical'] = $canonical;
                }
            }
            if ($clean['new_canonical'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'NOINDEX_TO_INDEX') {
            $clean['robots_change'] = array('add' => array('index'), 'remove' => array('noindex'));
            return $clean;
        }

        if ($fix_type === 'INDEX_TO_NOINDEX') {
            $clean['robots_change'] = array('add' => array('noindex'), 'remove' => array('index'));
            return $clean;
        }

        return array();
    }

    private function truncate_text($text, $limit) {
        $text = (string) $text;
        $limit = (int) $limit;
        if ($limit <= 0 || strlen($text) <= $limit) {
            return $text;
        }
        return substr($text, 0, $limit);
    }

    private function get_settings() {
        $settings = get_option('aiseo_settings', array());
        if (!is_array($settings)) {
            $settings = array();
        }
        return $settings;
    }

    private function llm_is_configured($settings) {
        if (!is_array($settings)) {
            return false;
        }
        $provider = isset($settings['llm_provider']) ? strtolower((string) $settings['llm_provider']) : 'openai';
        if ($provider === 'gemini') {
            return !empty($settings['gemini_api_key']) && !empty($settings['gemini_model']);
        }
        return !empty($settings['openai_api_key']) && !empty($settings['openai_model']);
    }
}
