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
        add_action('save_post', array($this, 'handle_post_save'), 20, 3);
    }

    public function set_llm($llm) {
        $this->llm = $llm;
    }

    public function set_fix_engine($fix_engine) {
        $this->fix_engine = $fix_engine;
    }

    public function run_daily_pipeline() {
        do_action('aiseo_daily_pipeline_start');
        $this->run_gsc_issue_detection();
        $this->run_404_redirect_suggestions();
        $this->run_schema_detection();
        $this->run_missing_meta_detection();
        $this->run_orphan_page_detection();
        $this->run_cwv_detection();
        $this->run_llm_daily_auto();
        $this->run_sitemap_submit();
        do_action('aiseo_daily_pipeline_end');
    }

    public function run_weekly_pipeline() {
        do_action('aiseo_weekly_pipeline_start');
        $this->detect_striking_distance_keywords();
        $this->run_performance_issue_detection();
        do_action('aiseo_weekly_pipeline_end');
    }

    public function handle_post_save($post_id, $post, $update) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }
        if (!is_object($post)) {
            $post = get_post($post_id);
        }
        if (!$post || !in_array($post->post_status, array('publish', 'future'), true)) {
            return;
        }
        if ($post->post_type === 'revision') {
            return;
        }

        // Prevent burst submissions when multiple save hooks fire.
        if (get_transient('aiseo_sitemap_submit_lock')) {
            return;
        }
        set_transient('aiseo_sitemap_submit_lock', '1', 5 * MINUTE_IN_SECONDS);
        $this->run_sitemap_submit(true);
    }

    public function run_gsc_issue_detection() {
        $property = $this->get_primary_gsc_property();
        if ($property === '' || !$this->gsc) {
            return array('ok' => false, 'error' => __('Missing GSC property', 'ai-seo-autofix'));
        }

        $gsc_pages = $this->get_top_gsc_pages($property, 40);
        $urls = array_keys($gsc_pages);
        foreach ($this->get_recent_post_urls(20) as $url) {
            $urls[] = $url;
        }
        $urls[] = home_url('/');
        $urls = array_values(array_unique(array_filter($urls)));
        if (empty($urls)) {
            return array('ok' => true, 'checked' => 0, 'upserts' => 0);
        }

        $checked = 0;
        $upserts = 0;
        $feed_hits = 0;

        foreach ($urls as $url) {
            $inspection = $this->gsc->inspect_url($property, $url);
            if (empty($inspection['ok'])) {
                continue;
            }
            $checked += 1;

            $index = isset($inspection['inspection']) && is_array($inspection['inspection']) ? $inspection['inspection'] : array();
            $coverage = isset($index['coverageState']) ? (string) $index['coverageState'] : '';
            $indexing_state = isset($index['indexingState']) ? (string) $index['indexingState'] : '';
            $page_fetch_state = isset($index['pageFetchState']) ? (string) $index['pageFetchState'] : '';
            $robots_state = isset($index['robotsTxtState']) ? (string) $index['robotsTxtState'] : '';
            $google_canonical = isset($index['googleCanonical']) ? (string) $index['googleCanonical'] : '';
            $user_canonical = isset($index['userCanonical']) ? (string) $index['userCanonical'] : '';
            $canonical_conflict = $this->canonicals_conflict($google_canonical, $user_canonical);

            if (!$this->coverage_indicates_problem($coverage, $indexing_state, $page_fetch_state, $robots_state) && !$canonical_conflict) {
                continue;
            }

            $signal = array(
                'type' => 'coverage',
                'subtype' => $this->map_coverage_to_subtype($coverage),
                'label' => $coverage,
                'url' => $url,
                'details' => array(
                    'page_fetch_state' => $page_fetch_state,
                    'indexing_state' => $indexing_state,
                    'robots_txt_state' => $robots_state,
                    'http_status' => $this->map_http_status_from_inspection($coverage, $page_fetch_state)
                )
            );
            $wp_context = $this->build_wp_context($url);
            $analysis = $this->analyze_signal($property, $signal, $wp_context);
            $analysis = $this->normalize_coverage_analysis($analysis, $coverage, $indexing_state, $page_fetch_state);
            if ($canonical_conflict) {
                $current_type = isset($analysis['issue_type']) ? (string) $analysis['issue_type'] : 'OTHER';
                if (in_array($current_type, array('OTHER', 'GSC_NOT_INDEXED_GENERIC', 'GSC_ALTERNATE_CANONICAL'), true)) {
                    $analysis['issue_type'] = 'CANONICAL_MISMATCH';
                    $analysis['severity'] = 3;
                    if (!isset($analysis['recommended']) || !is_array($analysis['recommended'])) {
                        $analysis['recommended'] = array();
                    }
                    $analysis['recommended']['primary_fix_type'] = 'CANONICAL_OVERRIDE';
                    $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
                }
            }
            if (!is_array($analysis) || !isset($analysis['issue_type']) || $analysis['issue_type'] === 'OTHER') {
                continue;
            }
            if (isset($analysis['issue_type']) && (string) $analysis['issue_type'] === 'GSC_LOW_VALUE_FEED') {
                $feed_hits += 1;
            }

            $clicks = isset($gsc_pages[$url]['clicks']) ? (float) $gsc_pages[$url]['clicks'] : 0.0;
            $impressions = isset($gsc_pages[$url]['impressions']) ? (float) $gsc_pages[$url]['impressions'] : 0.0;
            $impact_score = $this->estimate_impact_score(
                isset($analysis['severity']) ? (int) $analysis['severity'] : 2,
                (string) $analysis['issue_type'],
                $url,
                $clicks,
                $impressions
            );

            $redirect_info = array();
            if (isset($analysis['issue_type']) && strtoupper((string) $analysis['issue_type']) === 'GSC_PAGE_WITH_REDIRECT' && AISEO_Utils::external_requests_allowed()) {
                $info = $this->resolve_redirect_target($url);
                $redirect_info = array(
                    'code' => isset($info['code']) ? (int) $info['code'] : 0,
                    'target' => isset($info['target']) ? (string) $info['target'] : '',
                    'internal' => false,
                    'target_status' => 0
                );
                if ($redirect_info['target'] !== '') {
                    $host = AISEO_Utils::get_domain($redirect_info['target']);
                    $redirect_info['internal'] = $host !== '' && AISEO_Utils::host_matches_domain($host, AISEO_Utils::site_domain());
                    if ($redirect_info['internal']) {
                        $redirect_info['target_status'] = (int) AISEO_Utils::remote_status($redirect_info['target']);
                    }
                }
            }

            $evidence = array(
                'source' => 'gsc_url_inspection',
                'property' => $property,
                'gsc_index_status' => $index,
                'clicks_28d' => $clicks,
                'impressions_28d' => $impressions,
                'impact_score' => $impact_score,
                'human_explanation' => $this->build_human_explanation($analysis, $coverage, $indexing_state, $page_fetch_state),
                'explanation' => isset($analysis['explanation']) ? $analysis['explanation'] : array()
            );
            if (isset($wp_context['canonical_current']) && is_string($wp_context['canonical_current']) && $wp_context['canonical_current'] !== '') {
                $evidence['canonical_current'] = (string) $wp_context['canonical_current'];
            }
            if ($google_canonical !== '') {
                $evidence['google_canonical'] = $google_canonical;
            }
            if ($user_canonical !== '') {
                $evidence['user_canonical'] = $user_canonical;
            }
            if (isset($index['verdict']) && (string) $index['verdict'] !== '') {
                $evidence['verdict'] = (string) $index['verdict'];
            }
            if (!empty($inspection['raw']['inspectionResult']['richResultsResult']) && is_array($inspection['raw']['inspectionResult']['richResultsResult'])) {
                $evidence['rich_results'] = $inspection['raw']['inspectionResult']['richResultsResult'];
            }
            if (isset($analysis['feed_fix_snippet'])) {
                $evidence['feed_fix_snippet'] = (string) $analysis['feed_fix_snippet'];
            }
            if (isset($analysis['redirect_mismatch'])) {
                $evidence['redirect_mismatch'] = $analysis['redirect_mismatch'];
            }
            if (!empty($redirect_info)) {
                $evidence['redirect_info'] = $redirect_info;
            }

            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => isset($analysis['issue_type']) ? (string) $analysis['issue_type'] : 'OTHER',
                'severity' => isset($analysis['severity']) ? (int) $analysis['severity'] : 2,
                'url' => $url,
                'evidence' => $evidence,
                'recommended_fix_type' => isset($analysis['recommended']['primary_fix_type']) ? (string) $analysis['recommended']['primary_fix_type'] : 'NO_ACTION',
                'status' => 'new'
            ));

            if ($issue_id > 0) {
                $upserts += 1;
                $this->maybe_queue_fix_from_analysis($issue_id, $analysis, $url);
            }
        }

        $sitemap_result = $this->gsc->fetch_sitemaps($property);
        if (!empty($sitemap_result['ok']) && !empty($sitemap_result['sitemaps']) && is_array($sitemap_result['sitemaps'])) {
            foreach ($sitemap_result['sitemaps'] as $sitemap) {
                $path = isset($sitemap['path']) ? (string) $sitemap['path'] : '';
                if ($path === '') {
                    continue;
                }
                $is_pending = !empty($sitemap['isPending']);
                $errors = isset($sitemap['errors']) ? (int) $sitemap['errors'] : 0;
                $warnings = isset($sitemap['warnings']) ? (int) $sitemap['warnings'] : 0;
                if ($errors > 0) {
                    $this->db->upsert_open_issue(array(
                        'snapshot_id' => 0,
                        'issue_type' => 'SITEMAP_FETCH_FAILED',
                        'severity' => 5,
                        'url' => $path,
                        'evidence' => array(
                            'source' => 'gsc_sitemaps',
                            'sitemap' => $sitemap,
                            'error_count' => $errors,
                            'warning_count' => $warnings,
                            'is_pending' => $is_pending,
                            'human_explanation' => __('GSC reported sitemap errors. Check that the sitemap returns HTTP 200 and resubmit it after fixing.', 'ai-seo-autofix')
                        ),
                        'recommended_fix_type' => 'PING_SITEMAP',
                        'status' => 'new'
                    ));
                } elseif ($is_pending) {
                    $this->db->upsert_open_issue(array(
                        'snapshot_id' => 0,
                        'issue_type' => 'SITEMAP_PENDING',
                        'severity' => 2,
                        'url' => $path,
                        'evidence' => array(
                            'source' => 'gsc_sitemaps',
                            'sitemap' => $sitemap,
                            'warning_count' => $warnings,
                            'impact_score' => 20,
                            'human_explanation' => __('Google is still processing this sitemap. An empty last download is normal until processing finishes.', 'ai-seo-autofix')
                        ),
                        'recommended_fix_type' => 'NO_ACTION',
                        'status' => 'new'
                    ));
                } elseif ($warnings > 0) {
                    $this->db->upsert_open_issue(array(
                        'snapshot_id' => 0,
                        'issue_type' => 'SITEMAP_WARNING',
                        'severity' => 2,
                        'url' => $path,
                        'evidence' => array(
                            'source' => 'gsc_sitemaps',
                            'sitemap' => $sitemap,
                            'warning_count' => $warnings,
                            'human_explanation' => __('Google accepted the sitemap with warnings. Review the sitemap details in Search Console.', 'ai-seo-autofix')
                        ),
                        'recommended_fix_type' => 'NO_ACTION',
                        'status' => 'new'
                    ));
                }
            }
        }

        $robots_result = $this->detect_robots_txt_conflicts(50);
        if (!empty($robots_result['ok']) && !empty($robots_result['issues'])) {
            $upserts += (int) $robots_result['issues'];
        }

        $security_result = $this->detect_hacked_url_spikes(220, 150);
        if (!empty($security_result['ok']) && !empty($security_result['issues'])) {
            $upserts += (int) $security_result['issues'];
        }

        if ($feed_hits > 0) {
            $feed_alert = sprintf(/* translators: %d: number */ __('Feed bloat detected: %d feed URLs appear in "Crawled - currently not indexed". Consider noindexing feeds or redirecting to parent content.', 'ai-seo-autofix'), (int) $feed_hits);
            set_transient('aiseo_feed_alert', array('ok' => false, 'message' => $feed_alert, 'count' => $feed_hits), 6 * HOUR_IN_SECONDS);
        } else {
            delete_transient('aiseo_feed_alert');
        }

        return array('ok' => true, 'checked' => $checked, 'upserts' => $upserts);
    }

    public function detect_robots_txt_conflicts($limit = 50, $force = false) {
        $limit = max(1, (int) $limit);
        if (!$this->gsc || !method_exists($this->gsc, 'fetch_crawl_error_samples')) {
            return array('ok' => false, 'error' => __('Missing GSC client for crawl errors', 'ai-seo-autofix'));
        }
        $property = $this->get_primary_gsc_property();
        if ($property === '') {
            return array('ok' => false, 'error' => __('Missing GSC property', 'ai-seo-autofix'));
        }

        // urlCrawlErrorsSamples was removed from the Search Console API.
        $source = 'local_robots_scan';
        $candidate_urls = $this->get_robots_scan_candidates($property, $limit);

        $candidate_urls = array_values(array_unique(array_filter($candidate_urls)));
        if (empty($candidate_urls)) {
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $checker = new AISEO_Robots_Checker();
        $robots = $checker->fetch_robots_txt();
        if (empty($robots['ok'])) {
            return array('ok' => false, 'error' => isset($robots['error']) ? $robots['error'] : __('Robots.txt fetch failed', 'ai-seo-autofix'));
        }

        $parsed = $checker->parse_robots(isset($robots['content']) ? $robots['content'] : '');
        $alert = $checker->detect_global_disallow($parsed, array('googlebot', '*'));
        if (!empty($alert['blocked'])) {
            $rule = isset($alert['rule']) && is_array($alert['rule']) ? $alert['rule'] : array();
            $line = isset($rule['line']) ? (int) $rule['line'] : 0;
            $raw = isset($rule['raw']) ? (string) $rule['raw'] : '';
            $alert_msg = $line > 0
                ? sprintf(/* translators: %d: number */ __('High priority: robots.txt contains Disallow: / on line %d.', 'ai-seo-autofix'), $line)
                : __('High priority: robots.txt contains Disallow: /.', 'ai-seo-autofix');
            set_transient('aiseo_robots_alert', array('ok' => false, 'message' => $alert_msg, 'rule' => $raw), 6 * HOUR_IN_SECONDS);
        } else {
            delete_transient('aiseo_robots_alert');
        }

        $issues = 0;
        $checked = 0;
        $count = 0;
        $human_explanation = __('Robots.txt rules match this URL for Googlebot.', 'ai-seo-autofix');

        foreach ($candidate_urls as $blocked_url) {
            if ($count >= $limit) {
                break;
            }

            $blocked_url = AISEO_Utils::normalize_url($blocked_url);
            if ($blocked_url === '') {
                continue;
            }

            $checked += 1;
            $count += 1;

            $match = $checker->is_url_blocked($blocked_url, $parsed, 'Googlebot');
            if (empty($match['blocked'])) {
                continue;
            }

            $rule = isset($match['rule']) && is_array($match['rule']) ? $match['rule'] : array();
            $line = isset($rule['line']) ? (int) $rule['line'] : 0;
            $rule_value = isset($rule['value']) ? (string) $rule['value'] : '';
            $rule_raw = isset($rule['raw']) ? (string) $rule['raw'] : '';
            if ($rule_raw === '' && $rule_value !== '') {
                $rule_raw = 'Disallow: ' . $rule_value;
            }

            $match_line = $line > 0
                ? sprintf(/* translators: %1$d: number, %2$s: text */ __('Line %1$d: %2$s', 'ai-seo-autofix'), $line, $rule_raw)
                : $rule_raw;

            $suggestion = $line > 0
                ? sprintf(/* translators: %1$s: text, %2$d: number */ __('If this URL should be crawlable, add an Allow rule for %1$s or remove the Disallow rule on line %2$d in robots.txt (Yoast SEO > Tools > File editor).', 'ai-seo-autofix'), $rule_value !== '' ? $rule_value : $match['path'], $line)
                : sprintf(/* translators: %1$s: text */ __('If this URL should be crawlable, add an Allow rule for %1$s or remove the matching Disallow rule in robots.txt (Yoast SEO > Tools > File editor).', 'ai-seo-autofix'), $rule_value !== '' ? $rule_value : $match['path']);

            $severity = ($rule_value === '/' || $rule_value === '/*') ? 5 : 4;
            $impact_score = $this->estimate_impact_score($severity, 'ROBOTS_TXT_BLOCKED', $blocked_url, 0, 0);

            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'ROBOTS_TXT_BLOCKED',
                'severity' => $severity,
                'url' => $blocked_url,
                'evidence' => array(
                    'source' => $source,
                    'blocked_url' => $blocked_url,
                    'rule_line' => $line,
                    'rule_text' => $rule_raw,
                    'rule_value' => $rule_value,
                    'rule_match' => $match_line,
                    'user_agent' => isset($match['user_agent']) ? (string) $match['user_agent'] : 'Googlebot',
                    'group_agents' => isset($match['group']['agents']) ? $match['group']['agents'] : array(),
                    'robots_url' => isset($robots['url']) ? (string) $robots['url'] : home_url('/robots.txt'),
                    'impact_score' => $impact_score,
                    'human_explanation' => $human_explanation,
                    'ai_suggestion' => $suggestion
                ),
                'recommended_fix_type' => 'NO_ACTION',
                'status' => 'new'
            ));

            if ($issue_id > 0) {
                $issues += 1;
            }
        }

        return array('ok' => true, 'checked' => $checked, 'issues' => $issues);
    }

    public function run_404_redirect_suggestions($limit = 20) {
        $rows = $this->db->get_recent_issues(max(20, (int) $limit));
        if (empty($rows)) {
            return array('ok' => true, 'checked' => 0, 'suggested' => 0);
        }

        $checked = 0;
        $suggested = 0;
        foreach ($rows as $row) {
            $issue = $this->normalize_issue($row);
            if (empty($issue['id']) || empty($issue['url'])) {
                continue;
            }
            if (!isset($issue['issue_type']) || strtoupper((string) $issue['issue_type']) !== 'GSC_404') {
                continue;
            }
            if (isset($issue['status']) && in_array((string) $issue['status'], array('resolved', 'closed', 'ignored'), true)) {
                continue;
            }
            if ($this->has_active_fix_record((int) $issue['id'], 'REDIRECT_301')) {
                continue;
            }
            $checked += 1;

            $candidate = $this->find_best_redirect_candidate((string) $issue['url']);
            if (empty($candidate['url']) || empty($candidate['similarity'])) {
                continue;
            }
            if ((float) $candidate['similarity'] < 0.86) {
                continue;
            }
            $target = AISEO_Utils::normalize_url((string) $candidate['url']);
            if ($target === '' || AISEO_Utils::remote_status($target) !== 200) {
                continue;
            }

            $action = array(
                'target_url' => (string) $issue['url'],
                'redirect_target' => $target,
                'notes_for_fix_engine' => __('Suggested by 404 matcher based on slug/title/category similarity.', 'ai-seo-autofix')
            );

            $this->ensure_pending_fix((int) $issue['id'], 'REDIRECT_301', $action);

            $evidence = $this->decode_evidence(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
            if (!is_array($evidence)) {
                $evidence = array();
            }
            $evidence['redirect_suggestion'] = array(
                'target_url' => $target,
                'similarity' => (float) $candidate['similarity']
            );
            $this->db->update_issue((int) $issue['id'], array(
                'recommended_fix_type' => 'REDIRECT_301',
                'evidence' => $evidence
            ));
            $suggested += 1;
        }

        return array('ok' => true, 'checked' => $checked, 'suggested' => $suggested);
    }

    public function run_schema_detection() {
        $settings = $this->get_settings();
        $enable_product = !isset($settings['schema_enable_product']) || $settings['schema_enable_product'] === '1';
        $enable_localbiz = !isset($settings['schema_enable_localbiz']) || $settings['schema_enable_localbiz'] === '1';

        $post_types = array('post', 'page');
        if ($enable_product && post_type_exists('product')) {
            $post_types[] = 'product';
        }

        $posts = get_posts(array(
            'post_type' => $post_types,
            'post_status' => 'publish',
            'numberposts' => 14,
            'orderby' => 'modified',
            'order' => 'DESC'
        ));

        $issues = 0;
        $checked = 0;

        foreach ((array) $posts as $post) {
            $post_id = (int) $post->ID;
            $url = get_permalink($post_id);
            if (!$url) {
                continue;
            }
            $checked += 1;

            if ($enable_product && $post->post_type === 'product') {
                if ($this->post_has_schema_type($post_id, array('product'))) {
                    continue;
                }

                $product_schema = $this->build_product_schema($post, $settings);
                if (empty($product_schema)) {
                    continue;
                }

                $impact_score = $this->estimate_impact_score(3, 'SCHEMA_PRODUCT_MISSING', $url, 0, 0);
                $issue_id = (int) $this->db->upsert_open_issue(array(
                    'snapshot_id' => 0,
                    'issue_type' => 'SCHEMA_PRODUCT_MISSING',
                    'severity' => 3,
                    'url' => $url,
                    'evidence' => array(
                        'source' => 'schema_detector',
                        'post_id' => $post_id,
                        'schema_type' => 'Product',
                        'schema_preview' => $product_schema,
                        'impact_score' => $impact_score,
                        'human_explanation' => __('Product schema is missing. Add Product and Offer fields for rich results.', 'ai-seo-autofix')
                    ),
                    'recommended_fix_type' => 'SCHEMA_PRODUCT',
                    'status' => 'new'
                ));
                if ($issue_id > 0) {
                    $issues += 1;
                    $this->ensure_pending_fix(
                        $issue_id,
                        'SCHEMA_PRODUCT',
                        array(
                            'target_url' => $url,
                            'post_id' => $post_id,
                            'schema_jsonld' => $product_schema,
                            'notes_for_fix_engine' => __('Generated Product schema suggestion (WooCommerce aware).', 'ai-seo-autofix')
                        )
                    );
                }
                continue;
            }

            $surface = AISEO_Utils::page_surface($post_id, $url);
            if (in_array($surface, array('store', 'collection'), true)) {
                continue;
            }

            if ($this->post_has_schema_type($post_id, array('article', 'blogposting', 'faqpage'))) {
                continue;
            }

            $faq_items = $this->extract_faq_items($post->post_content);
            $schema_type = count($faq_items) >= 2 ? 'FAQPage' : ($post->post_type === 'post' ? 'BlogPosting' : 'Article');
            $schema = $schema_type === 'FAQPage'
                ? $this->build_faq_schema($post, $faq_items)
                : $this->build_article_schema($post);

            $issue_type = $schema_type === 'FAQPage' ? 'SCHEMA_MISSING_FAQ' : 'SCHEMA_MISSING_ARTICLE';
            $severity = $schema_type === 'FAQPage' ? 3 : 2;
            $impact_score = $this->estimate_impact_score($severity, $issue_type, $url, 0, 0);
            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => $issue_type,
                'severity' => $severity,
                'url' => $url,
                'evidence' => array(
                    'source' => 'schema_detector',
                    'post_id' => $post_id,
                    'schema_type' => $schema_type,
                    'schema_preview' => $schema,
                    'impact_score' => $impact_score,
                    'human_explanation' => $schema_type === 'FAQPage'
                        ? __('FAQ content was found. Adding FAQ schema can improve the chance of a rich result.', 'ai-seo-autofix')
                        : __('Article schema is missing. Adding structured data can improve click-through rate.', 'ai-seo-autofix')
                ),
                'recommended_fix_type' => 'SCHEMA_JSONLD',
                'status' => 'new'
            ));
            if ($issue_id > 0) {
                $issues += 1;
                $this->ensure_pending_fix(
                    $issue_id,
                    'SCHEMA_JSONLD',
                    array(
                        'target_url' => $url,
                        'post_id' => $post_id,
                        'schema_jsonld' => $schema,
                        'notes_for_fix_engine' => __('Generated schema suggestion. Approval recommended.', 'ai-seo-autofix')
                    )
                );
            }
        }

        if ($enable_localbiz) {
            $local_targets = $this->get_localbiz_target_posts($settings);
            foreach ($local_targets as $target) {
                $target_id = isset($target['post_id']) ? (int) $target['post_id'] : 0;
                $target_url = isset($target['url']) ? (string) $target['url'] : '';
                if ($target_id <= 0 || $target_url === '') {
                    continue;
                }
                $checked += 1;
                if ($this->post_has_schema_type($target_id, array('localbusiness'))) {
                    continue;
                }

                $local_schema = $this->build_localbusiness_schema($settings, $target_url);
                if (empty($local_schema['schema'])) {
                    $missing_fields = isset($local_schema['missing_fields']) && is_array($local_schema['missing_fields']) ? $local_schema['missing_fields'] : array();
                    $impact_score = $this->estimate_impact_score(4, 'SCHEMA_LOCALBIZ_DATA_MISSING', $target_url, 0, 0);
                    $this->db->upsert_open_issue(array(
                        'snapshot_id' => 0,
                        'issue_type' => 'SCHEMA_LOCALBIZ_DATA_MISSING',
                        'severity' => 4,
                        'url' => $target_url,
                        'evidence' => array(
                            'source' => 'schema_detector',
                            'post_id' => $target_id,
                            'schema_type' => 'LocalBusiness',
                            'missing_fields' => $missing_fields,
                            'impact_score' => $impact_score,
                            'human_explanation' => __('Business settings for LocalBusiness schema are incomplete. Save the missing fields.', 'ai-seo-autofix')
                        ),
                        'recommended_fix_type' => 'NO_ACTION',
                        'status' => 'new'
                    ));
                    continue;
                }

                $impact_score = $this->estimate_impact_score(3, 'SCHEMA_LOCALBIZ_MISSING', $target_url, 0, 0);
                $issue_id = (int) $this->db->upsert_open_issue(array(
                    'snapshot_id' => 0,
                    'issue_type' => 'SCHEMA_LOCALBIZ_MISSING',
                    'severity' => 3,
                    'url' => $target_url,
                    'evidence' => array(
                        'source' => 'schema_detector',
                        'post_id' => $target_id,
                        'schema_type' => 'LocalBusiness',
                        'schema_preview' => $local_schema['schema'],
                        'impact_score' => $impact_score,
                        'human_explanation' => __('LocalBusiness schema is missing. Adding it improves local SEO signals.', 'ai-seo-autofix')
                    ),
                    'recommended_fix_type' => 'SCHEMA_LOCALBIZ',
                    'status' => 'new'
                ));
                if ($issue_id > 0) {
                    $issues += 1;
                    $this->ensure_pending_fix(
                        $issue_id,
                        'SCHEMA_LOCALBIZ',
                        array(
                            'target_url' => $target_url,
                            'post_id' => $target_id,
                            'schema_jsonld' => $local_schema['schema'],
                            'notes_for_fix_engine' => __('Generated LocalBusiness schema from plugin settings.', 'ai-seo-autofix')
                        )
                    );
                }
            }
        }

        return array('ok' => true, 'checked' => $checked, 'issues' => $issues);
    }

    public function run_missing_meta_detection() {
        $posts = $this->get_recent_posts_for_checks(12);
        if (empty($posts)) {
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $issues = 0;
        $checked = 0;
        foreach ($posts as $post) {
            $post_id = (int) $post->ID;
            $url = get_permalink($post_id);
            if (!$url) {
                continue;
            }
            $checked += 1;

            $existing_title = $this->get_effective_title_meta($post_id);
            $existing_desc = $this->get_effective_meta_description($post_id);
            $yoast_title = $this->get_yoast_meta_value($post_id, 'title');
            $yoast_desc = $this->get_yoast_meta_value($post_id, 'metadesc');
            $focus_keyword = $this->get_yoast_focus_keyword($post_id);

            $needs_title = ($yoast_title === '' && $existing_title === '');
            $needs_desc = ($yoast_desc === '' && $existing_desc === '');
            if (!$needs_title && !$needs_desc) {
                continue;
            }

            $suggested_title = $needs_title ? $this->build_seo_title($post, $focus_keyword) : '';
            $suggested_desc = $needs_desc ? $this->build_meta_description($post, $focus_keyword) : '';
            if ($suggested_title === '' && $suggested_desc === '') {
                continue;
            }

            $severity = $needs_desc ? 3 : 2;
            $impact_score = $this->estimate_impact_score($severity, 'META_MISSING_OR_WEAK', $url, 0, 0);

            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'META_MISSING_OR_WEAK',
                'severity' => $severity,
                'url' => $url,
                'evidence' => array(
                    'source' => 'meta_detector',
                    'post_id' => $post_id,
                    'existing_title' => $existing_title,
                    'existing_description' => $existing_desc,
                    'yoast_title' => $yoast_title,
                    'yoast_metadesc' => $yoast_desc,
                    'focus_keyword' => $focus_keyword,
                    'suggested_title' => $suggested_title,
                    'suggested_description' => $suggested_desc,
                    'impact_score' => $impact_score,
                    'human_explanation' => __('The meta title or description is weak or missing. A clearer snippet can improve click-through rate.', 'ai-seo-autofix')
                ),
                'recommended_fix_type' => 'META_TAG_UPDATE',
                'status' => 'new'
            ));
            if ($issue_id <= 0) {
                continue;
            }
            $issues += 1;

            $this->ensure_pending_fix(
                $issue_id,
                'META_TAG_UPDATE',
                array(
                    'target_url' => $url,
                    'post_id' => $post_id,
                    'seo_title' => $suggested_title,
                    'meta_description' => $suggested_desc,
                    'notes_for_fix_engine' => __('Generated meta tag suggestion. Approval recommended.', 'ai-seo-autofix')
                )
            );
        }

        $image_alt = $this->run_image_alt_detection($posts);
        if (!empty($image_alt['issues'])) {
            $issues += (int) $image_alt['issues'];
        }
        if (!empty($image_alt['checked'])) {
            $checked += (int) $image_alt['checked'];
        }

        $anchor_text = $this->run_anchor_text_detection($posts);
        if (!empty($anchor_text['issues'])) {
            $issues += (int) $anchor_text['issues'];
        }
        if (!empty($anchor_text['checked'])) {
            $checked += (int) $anchor_text['checked'];
        }

        return array('ok' => true, 'checked' => $checked, 'issues' => $issues);
    }

    public function run_performance_issue_detection($days = 28) {
        $days = max(7, (int) $days);
        if (!$this->gsc || !method_exists($this->gsc, 'get_performance_data')) {
            return array('ok' => false, 'error' => __('Missing GSC performance client', 'ai-seo-autofix'));
        }
        $property = $this->get_primary_gsc_property();
        if ($property === '') {
            return array('ok' => false, 'error' => __('Missing GSC property', 'ai-seo-autofix'));
        }

        $recent = $this->gsc->get_performance_data($days);
        if (empty($recent['ok'])) {
            return array('ok' => false, 'error' => isset($recent['error']) ? $recent['error'] : __('GSC performance fetch failed', 'ai-seo-autofix'));
        }
        if (empty($recent['rows']) || !is_array($recent['rows'])) {
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $window = AISEO_GSC_Client::reporting_window($days);
        $previous_window = AISEO_GSC_Client::previous_window($days);
        $prev_start = $previous_window['startDate'];
        $prev_end = $previous_window['endDate'];
        $previous = $this->gsc->get_performance_data($days, array(
            'startDate' => $prev_start,
            'endDate' => $prev_end,
            'rowLimit' => 1000
        ));

        $prev_map = array();
        if (!empty($previous['ok']) && !empty($previous['rows']) && is_array($previous['rows'])) {
            foreach ($previous['rows'] as $row) {
                if (!isset($row['keys'][0], $row['keys'][1])) {
                    continue;
                }
                $query_key = strtolower(trim((string) $row['keys'][0]));
                $url = AISEO_Utils::normalize_url((string) $row['keys'][1]);
                if ($query_key === '' || $url === '') {
                    continue;
                }
                $prev_map[$query_key . '|' . $url] = array(
                    'clicks' => isset($row['clicks']) ? (float) $row['clicks'] : 0.0,
                    'impressions' => isset($row['impressions']) ? (float) $row['impressions'] : 0.0,
                    'ctr' => isset($row['ctr']) ? (float) $row['ctr'] : 0.0,
                    'position' => isset($row['position']) ? (float) $row['position'] : 0.0
                );
            }
        }

        $decay = array();
        $min_impressions = 100;

        foreach ($recent['rows'] as $row) {
            if (!isset($row['keys'][0], $row['keys'][1])) {
                continue;
            }
            $query = (string) $row['keys'][0];
            $query_key = strtolower(trim($query));
            $url = AISEO_Utils::normalize_url((string) $row['keys'][1]);
            if ($query_key === '' || $url === '') {
                continue;
            }
            $post_id = (int) AISEO_Utils::url_to_post_id($url);
            if ($post_id <= 0) {
                continue;
            }

            $clicks = isset($row['clicks']) ? (float) $row['clicks'] : 0.0;
            $impressions = isset($row['impressions']) ? (float) $row['impressions'] : 0.0;
            $ctr = isset($row['ctr']) ? (float) $row['ctr'] : 0.0;
            if ($ctr <= 0 && $impressions > 0) {
                $ctr = $clicks / $impressions;
            }
            $position = isset($row['position']) ? (float) $row['position'] : 0.0;

            $prev_key = $query_key . '|' . $url;
            if (isset($prev_map[$prev_key])) {
                $prev = $prev_map[$prev_key];
                $prev_impressions = isset($prev['impressions']) ? (float) $prev['impressions'] : 0.0;
                $prev_position = isset($prev['position']) ? (float) $prev['position'] : 0.0;
                if ($prev_impressions > 0) {
                    $drop_pct = ($prev_impressions - $impressions) / $prev_impressions;
                    $pos_delta = $position - $prev_position;
                    if ($prev_impressions >= $min_impressions && $drop_pct >= 0.30 && $pos_delta >= 3) {
                        $candidate = array(
                            'query' => $query,
                            'post_id' => $post_id,
                            'clicks' => $clicks,
                            'impressions' => $impressions,
                            'ctr' => $ctr,
                            'position' => $position,
                            'prev_clicks' => isset($prev['clicks']) ? (float) $prev['clicks'] : 0.0,
                            'prev_impressions' => $prev_impressions,
                            'prev_ctr' => isset($prev['ctr']) ? (float) $prev['ctr'] : 0.0,
                            'prev_position' => $prev_position,
                            'drop_pct' => $drop_pct,
                            'pos_delta' => $pos_delta
                        );
                        if (!isset($decay[$url]) || $candidate['drop_pct'] > $decay[$url]['drop_pct']) {
                            $decay[$url] = $candidate;
                        }
                    }
                }
            }
        }

        $issues = 0;
        $saved_urls = array();
        $window_start = isset($recent['startDate']) ? (string) $recent['startDate'] : $window['startDate'];
        $window_end = isset($recent['endDate']) ? (string) $recent['endDate'] : $window['endDate'];
        $metrics_caution = !empty($recent['metricsCaution']) || AISEO_GSC_Client::metrics_need_caution($window_start, $window_end);

        foreach ($decay as $url => $candidate) {
            $severity = $candidate['prev_impressions'] >= 1000 ? 4 : 3;
            $impact_score = $this->estimate_impact_score($severity, 'CONTENT_DECAY', $url, $candidate['clicks'], $candidate['impressions']);
            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'CONTENT_DECAY',
                'severity' => $severity,
                'url' => $url,
                'evidence' => array(
                    'source' => 'gsc_search_analytics',
                    'query' => $candidate['query'],
                    'post_id' => $candidate['post_id'],
                    'clicks_28d' => $candidate['clicks'],
                    'impressions_28d' => $candidate['impressions'],
                    'ctr' => $candidate['ctr'],
                    'avg_position' => $candidate['position'],
                    'prev_clicks' => $candidate['prev_clicks'],
                    'prev_impressions' => $candidate['prev_impressions'],
                    'prev_ctr' => $candidate['prev_ctr'],
                    'prev_position' => $candidate['prev_position'],
                    'drop_pct' => $candidate['drop_pct'],
                    'pos_delta' => $candidate['pos_delta'],
                    'window_start' => $window_start,
                    'window_end' => $window_end,
                    'prev_window_start' => $prev_start,
                    'prev_window_end' => $prev_end,
                    'metrics_caution' => $metrics_caution,
                    'impact_score' => $impact_score,
                    'human_explanation' => __('Traffic and rankings dropped versus previous period. Refresh content and add new sections to recover.', 'ai-seo-autofix')
                ),
                'recommended_fix_type' => 'CONTENT_EXPANSION',
                'status' => 'new'
            ));
            if ($issue_id > 0) {
                $issues += 1;
                $saved_urls[] = $url;
            }
        }

        return array(
            'ok' => true,
            'kind' => 'search_console_decay',
            'issue_type' => 'CONTENT_DECAY',
            'checked' => count($recent['rows']),
            'issues' => $issues,
            'urls' => $saved_urls,
            'note' => 'Search Console traffic decay, not page speed. Use the cwv or speed scan for Core Web Vitals.'
        );
    }

    public function detect_striking_distance_keywords($days = 30, $min_impressions = 100, $force = false) {
        $days = max(7, (int) $days);
        $min_impressions = max(1, (int) $min_impressions);

        if (!$this->gsc || !method_exists($this->gsc, 'get_performance_data')) {
            return array('ok' => false, 'error' => __('Missing GSC performance client', 'ai-seo-autofix'));
        }

        $cache_key = 'aiseo_gsc_perf_cache_' . $days;
        $cached = (!$force) ? get_transient($cache_key) : false;
        $items = array();
        $result = array();

        if (is_array($cached) && !empty($cached['items'])) {
            $items = $cached['items'];
        } else {
            $result = $this->gsc->get_performance_data($days);
            if (empty($result['ok'])) {
                return array(
                    'ok' => false,
                    'error' => isset($result['error']) ? $result['error'] : __('GSC performance fetch failed', 'ai-seo-autofix'),
                    'http_code' => isset($result['http_code']) ? (int) $result['http_code'] : 0
                );
            }
            $items = isset($result['items']) && is_array($result['items']) ? $result['items'] : array();
            set_transient($cache_key, array('items' => $items, 'ts' => time()), 6 * HOUR_IN_SECONDS);
        }

        if (empty($items)) {
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $per_post = array();

        foreach ($items as $item) {
            $query = isset($item['query']) ? (string) $item['query'] : '';
            $url = isset($item['page']) ? AISEO_Utils::normalize_url((string) $item['page']) : '';
            if ($query === '' || $url === '') {
                continue;
            }

            $post_id = (int) AISEO_Utils::url_to_post_id($url);
            if ($post_id <= 0) {
                continue;
            }

            $clicks = isset($item['clicks']) ? (float) $item['clicks'] : 0.0;
            $impressions = isset($item['impressions']) ? (float) $item['impressions'] : 0.0;
            $ctr = isset($item['ctr']) ? (float) $item['ctr'] : 0.0;
            $position = isset($item['position']) ? (float) $item['position'] : 0.0;

            $row = array(
                'query' => $query,
                'url' => $url,
                'post_id' => $post_id,
                'clicks' => $clicks,
                'impressions' => $impressions,
                'ctr' => $ctr,
                'position' => $position
            );

            if (!isset($per_post[$post_id])) {
                $per_post[$post_id] = array();
            }
            if (count($per_post[$post_id]) < 20) {
                $per_post[$post_id][] = $row;
            }
        }

        foreach ($per_post as $post_id => $rows) {
            update_post_meta(
                (int) $post_id,
                '_aiseo_gsc_perf_cache',
                array(
                    'ts' => current_time('timestamp'),
                    'days' => $days,
                    'rows' => $rows
                )
            );
        }

        $issues = 0;
        $raw_rows = $items;
        if (!empty($result['rows']) && is_array($result['rows'])) {
            $raw_rows = $result['rows'];
        }
        $opp_result = $this->detect_content_opportunities($raw_rows);
        if (!empty($opp_result['issues'])) {
            $issues += (int) $opp_result['issues'];
        }

        return array('ok' => true, 'checked' => count($items), 'issues' => $issues);
    }

    public function detect_content_opportunities($gsc_rows) {
        if (empty($gsc_rows) || !is_array($gsc_rows)) {
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $checked = 0;
        $issues = 0;
        $per_post_rows = array();

        foreach ($gsc_rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $query = '';
            $url = '';
            if (isset($row['keys'][0], $row['keys'][1])) {
                $query = (string) $row['keys'][0];
                $url = (string) $row['keys'][1];
            } else {
                $query = isset($row['query']) ? (string) $row['query'] : '';
                $url = isset($row['page']) ? (string) $row['page'] : (isset($row['url']) ? (string) $row['url'] : '');
            }

            $query = trim($query);
            $url = AISEO_Utils::normalize_url($url);
            if ($query === '' || $url === '') {
                continue;
            }

            $post_id = (int) AISEO_Utils::url_to_post_id($url);
            if ($post_id <= 0) {
                continue;
            }

            $clicks = isset($row['clicks']) ? (float) $row['clicks'] : 0.0;
            $impressions = isset($row['impressions']) ? (float) $row['impressions'] : 0.0;
            $ctr = isset($row['ctr']) ? (float) $row['ctr'] : 0.0;
            if ($ctr <= 0 && $impressions > 0) {
                $ctr = $clicks / $impressions;
            }
            $position = isset($row['position']) ? (float) $row['position'] : 0.0;

            $checked += 1;
            if (!isset($per_post_rows[$post_id])) {
                $per_post_rows[$post_id] = array();
            }
            $per_post_rows[$post_id][] = array(
                'query' => $query,
                'url' => $url,
                'clicks' => $clicks,
                'impressions' => $impressions,
                'ctr' => $ctr,
                'position' => $position
            );
        }

        if (empty($per_post_rows)) {
            return array('ok' => true, 'checked' => $checked, 'issues' => 0);
        }

        foreach ($per_post_rows as $post_id => $rows) {
            usort($rows, function ($a, $b) {
                $a_imp = isset($a['impressions']) ? (float) $a['impressions'] : 0.0;
                $b_imp = isset($b['impressions']) ? (float) $b['impressions'] : 0.0;
                if ($a_imp === $b_imp) {
                    return 0;
                }
                return ($a_imp < $b_imp) ? 1 : -1;
            });

            $gap_issues = $this->analyze_content_gaps($post_id, $rows);
            if (empty($gap_issues)) {
                $gap_issues = array();
            }

            $striking_issues = $this->analyze_striking_distance($post_id, $rows);
            if (!is_array($striking_issues)) {
                $striking_issues = array();
            }

            $low_ctr_issues = $this->analyze_low_ctr($post_id, $rows);
            if (!is_array($low_ctr_issues)) {
                $low_ctr_issues = array();
            }

            $combined = array_merge($gap_issues, $striking_issues, $low_ctr_issues);
            if (empty($combined)) {
                continue;
            }

            foreach ($combined as $gap) {
                $issue_type = isset($gap['type']) ? strtoupper((string) $gap['type']) : '';
                if ($issue_type === '') {
                    continue;
                }
                $url = isset($gap['url']) ? (string) $gap['url'] : '';
                if ($url === '') {
                    $url = get_permalink((int) $post_id);
                }
                if ($url === '') {
                    continue;
                }

                $impressions = isset($gap['impressions']) ? (float) $gap['impressions'] : 0.0;
                $clicks = isset($gap['clicks']) ? (float) $gap['clicks'] : 0.0;
                $ctr = isset($gap['ctr']) ? (float) $gap['ctr'] : 0.0;
                $position = isset($gap['current_pos']) ? (float) $gap['current_pos'] : 0.0;
                $potential_clicks = $impressions > 0 ? (int) max(1, round($impressions * 0.03)) : 0;

                $severity = $impressions >= 1000 ? 4 : 3;
                if ($issue_type === 'CTR_OPTIMIZATION_NEEDED' && $impressions < 200) {
                    $severity = 2;
                }

                $impact_score = $this->estimate_impact_score($severity, $issue_type, $url, $clicks, $impressions);
                $fix_type = 'CONTENT_EXPANSION';
                if ($issue_type === 'CTR_OPTIMIZATION_NEEDED' || $issue_type === 'OPPORTUNITY_LOW_CTR' || in_array($issue_type, array('STRIKING_DISTANCE_TITLE_FIX', 'SD_MISSING_IN_TITLE'), true)) {
                    $fix_type = 'META_TAG_UPDATE';
                } elseif (in_array($issue_type, array('STRIKING_DISTANCE_INTRO_FIX', 'SD_MISSING_IN_INTRO'), true)) {
                    $fix_type = 'INTRO_UPDATE';
                } elseif (in_array($issue_type, array('STRIKING_DISTANCE_DEPTH_BOOST', 'SD_CONTENT_DEPTH'), true)) {
                    $fix_type = 'CONTENT_EXPANSION';
                }
                $explanation = isset($gap['recommendation']) ? (string) $gap['recommendation'] : '';
                if ($explanation === '') {
                    if ($issue_type === 'MISSING_CONTENT_GAP') {
                        $explanation = __('High-impression keyword missing from content. Add a new section covering this query.', 'ai-seo-autofix');
                    } elseif ($issue_type === 'STRIKING_DISTANCE') {
                        $explanation = __('Keyword is close to page 1. Strengthen on-page usage to push rankings.', 'ai-seo-autofix');
                    } elseif ($issue_type === 'STRIKING_DISTANCE_TITLE_FIX' || $issue_type === 'SD_MISSING_IN_TITLE') {
                        $explanation = __('Keyword missing from title. Add it near the beginning for relevance.', 'ai-seo-autofix');
                    } elseif ($issue_type === 'STRIKING_DISTANCE_INTRO_FIX' || $issue_type === 'SD_MISSING_IN_INTRO') {
                        $explanation = __('Keyword missing from intro. Add it in the first sentence.', 'ai-seo-autofix');
                    } elseif ($issue_type === 'STRIKING_DISTANCE_DEPTH_BOOST' || $issue_type === 'SD_CONTENT_DEPTH') {
                        $explanation = __('Keyword needs more depth. Add a FAQ or dedicated H2 section.', 'ai-seo-autofix');
                    } elseif ($issue_type === 'CTR_OPTIMIZATION_NEEDED' || $issue_type === 'OPPORTUNITY_LOW_CTR') {
                        $explanation = __('High impressions but low CTR. Improve title and meta description.', 'ai-seo-autofix');
                    }
                }

                $issue_id = (int) $this->db->upsert_open_issue(array(
                    'snapshot_id' => 0,
                    'issue_type' => $issue_type,
                    'severity' => $severity,
                    'url' => $url,
                    'evidence' => array(
                        'source' => 'gsc_search_analytics',
                        'query' => isset($gap['keyword']) ? (string) $gap['keyword'] : '',
                        'post_id' => (int) $post_id,
                        'clicks_28d' => $clicks,
                        'impressions_28d' => $impressions,
                        'ctr' => $ctr,
                        'avg_position' => $position,
                        'potential_clicks' => $potential_clicks,
                        'impact_score' => $impact_score,
                        'human_explanation' => $explanation
                    ),
                    'recommended_fix_type' => $fix_type,
                    'status' => 'new'
                ));
                if ($issue_id > 0) {
                    $issues += 1;
                }
            }
        }

        return array('ok' => true, 'checked' => $checked, 'issues' => $issues);
    }

    public function analyze_content_gaps($post_id, $gsc_queries) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || empty($gsc_queries) || !is_array($gsc_queries)) {
            return array();
        }

        $content = (string) get_post_field('post_content', $post_id);
        if (get_post_type($post_id) === 'product') {
            $content .= ' ' . (string) get_post_field('post_excerpt', $post_id);
        }
        $content_plain = strtolower(wp_strip_all_tags($content));
        $content_plain = preg_replace('/\s+/', ' ', $content_plain);
        $content_normalized = $this->normalize_content_for_match($content_plain);

        $rows = $gsc_queries;
        usort($rows, function ($a, $b) {
            $a_imp = isset($a['impressions']) ? (float) $a['impressions'] : 0.0;
            $b_imp = isset($b['impressions']) ? (float) $b['impressions'] : 0.0;
            if ($a_imp === $b_imp) {
                return 0;
            }
            return ($a_imp < $b_imp) ? 1 : -1;
        });

        $issues = array();
        $found_types = array();

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $keyword = '';
            $url = '';
            if (isset($row['query'])) {
                $keyword = (string) $row['query'];
            } elseif (isset($row['keys'][0])) {
                $keyword = (string) $row['keys'][0];
            }
            if (isset($row['url'])) {
                $url = (string) $row['url'];
            } elseif (isset($row['page'])) {
                $url = (string) $row['page'];
            } elseif (isset($row['keys'][1])) {
                $url = (string) $row['keys'][1];
            }

            $keyword = trim($keyword);
            $url = AISEO_Utils::normalize_url($url);
            if ($keyword === '') {
                continue;
            }

            $clicks = isset($row['clicks']) ? (float) $row['clicks'] : 0.0;
            $impressions = isset($row['impressions']) ? (float) $row['impressions'] : 0.0;
            $ctr = isset($row['ctr']) ? (float) $row['ctr'] : 0.0;
            if ($ctr <= 0 && $impressions > 0) {
                $ctr = $clicks / $impressions;
            }
            $position = isset($row['position']) ? (float) $row['position'] : 0.0;

            if ($impressions <= 0) {
                continue;
            }

            $found = false;
            if ($content_plain !== '') {
                if (stripos($content_plain, $keyword) !== false) {
                    $found = true;
                } else {
                    $needle = $this->normalize_query_for_match($keyword);
                    if ($needle !== '' && $content_normalized !== '' && strpos($content_normalized, $needle) !== false) {
                        $found = true;
                    }
                }
            }

            if (!$found && $impressions > 50 && !isset($found_types['MISSING_CONTENT_GAP'])) {
                $surface = AISEO_Utils::page_surface($post_id, $url);
                if ($surface === 'product') {
                    $gap_recommendation = sprintf(/* translators: %s: text */ __('Add "%s" to the product short description or a spec line. Do not add a blog heading.', 'ai-seo-autofix'), $keyword);
                } elseif (AISEO_Utils::is_commerce_surface($surface)) {
                    $gap_recommendation = sprintf(/* translators: %s: text */ __('Add "%s" to the collection description in one short shopping paragraph. Do not add a blog heading.', 'ai-seo-autofix'), $keyword);
                } else {
                    $gap_recommendation = sprintf(/* translators: %s: text */ __('Add a paragraph about "%s" and include it in an H2 heading.', 'ai-seo-autofix'), $keyword);
                }
                $issues[] = array(
                    'type' => 'MISSING_CONTENT_GAP',
                    'keyword' => $keyword,
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'ctr' => $ctr,
                    'current_pos' => $position,
                    'url' => $url,
                    'recommendation' => $gap_recommendation
                );
                $found_types['MISSING_CONTENT_GAP'] = true;
            }

            if (count($found_types) >= 1) {
                break;
            }
        }

        return $issues;
    }

    public function analyze_low_ctr($post_id, $gsc_rows) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || empty($gsc_rows) || !is_array($gsc_rows)) {
            return array();
        }

        $title = $this->get_effective_title_meta($post_id);
        if ($title === '') {
            $title = (string) get_the_title($post_id);
        }

        $rows = $gsc_rows;
        usort($rows, function ($a, $b) {
            $a_imp = isset($a['impressions']) ? (float) $a['impressions'] : 0.0;
            $b_imp = isset($b['impressions']) ? (float) $b['impressions'] : 0.0;
            if ($a_imp === $b_imp) {
                return 0;
            }
            return ($a_imp < $b_imp) ? 1 : -1;
        });
        $issues = array();

        $avg_ctr = 0.0;
        $avg_count = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $impressions = isset($row['impressions']) ? (float) $row['impressions'] : 0.0;
            $position = isset($row['position']) ? (float) $row['position'] : 0.0;
            if ($impressions <= 0 || $position <= 0 || $position > 10) {
                continue;
            }
            $ctr = isset($row['ctr']) ? (float) $row['ctr'] : 0.0;
            if ($ctr <= 0 && $impressions > 0) {
                $clicks = isset($row['clicks']) ? (float) $row['clicks'] : 0.0;
                $ctr = $clicks / $impressions;
            }
            if ($ctr > 0) {
                $avg_ctr += $ctr;
                $avg_count += 1;
            }
        }
        if ($avg_count > 0) {
            $avg_ctr = $avg_ctr / $avg_count;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $keyword = isset($row['query']) ? (string) $row['query'] : (isset($row['keys'][0]) ? (string) $row['keys'][0] : '');
            $url = isset($row['url']) ? (string) $row['url'] : (isset($row['page']) ? (string) $row['page'] : (isset($row['keys'][1]) ? (string) $row['keys'][1] : ''));

            $keyword = trim($keyword);
            if ($keyword === '') {
                continue;
            }

            $impressions = isset($row['impressions']) ? (float) $row['impressions'] : 0.0;
            $position = isset($row['position']) ? (float) $row['position'] : 0.0;
            if ($impressions <= 50 || $position <= 0 || $position > 10) {
                continue;
            }

            $clicks = isset($row['clicks']) ? (float) $row['clicks'] : 0.0;
            $ctr = isset($row['ctr']) ? (float) $row['ctr'] : 0.0;
            if ($ctr <= 0 && $impressions > 0) {
                $ctr = $clicks / $impressions;
            }

            $expected = $this->expected_ctr_for_position($position);
            $low_ctr = $ctr < 0.015 || $ctr < ($expected * 0.5);
            if (!$low_ctr && $avg_ctr > 0 && $position <= 10 && $ctr < ($avg_ctr * 0.6) && $ctr < $expected) {
                $low_ctr = true;
            }
            if (!$low_ctr) {
                continue;
            }

            $in_title = $this->keyword_in_text($keyword, $title);
            $surface = AISEO_Utils::page_surface($post_id, $url);
            if (AISEO_Utils::is_commerce_surface($surface)) {
                $recommendation = $in_title
                    ? sprintf(/* translators: %s: text */ __('"%s" is on page 1 with a weak click rate. Rewrite the title and meta as a product offer: what is sold, the price or delivery, and a buy action.', 'ai-seo-autofix'), $keyword)
                    : sprintf(/* translators: %s: text */ __('High impressions but low CTR for "%s". Put the product query in the title and write a meta description that sells this page.', 'ai-seo-autofix'), $keyword);
            } else {
                $recommendation = $in_title
                    ? sprintf(/* translators: %s: text */ __('"%s" is on page 1 with a weak click rate. Rewrite the title and meta description so the result is more specific and clickable.', 'ai-seo-autofix'), $keyword)
                    : sprintf(/* translators: %s: text */ __('High impressions but low CTR for "%s". Add the query to the title and write a clearer meta description.', 'ai-seo-autofix'), $keyword);
            }

            $issues[] = array(
                'type' => 'OPPORTUNITY_LOW_CTR',
                'keyword' => $keyword,
                'impressions' => $impressions,
                'clicks' => $clicks,
                'ctr' => $ctr,
                'current_pos' => $position,
                'url' => $url,
                'recommendation' => $recommendation
            );
            if (count($issues) >= 5) {
                break;
            }
        }

        return $issues;
    }

    public function analyze_striking_distance($post_id, $gsc_rows) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || empty($gsc_rows) || !is_array($gsc_rows)) {
            return array();
        }

        $post = get_post($post_id);
        if (!$post) {
            return array();
        }

        $rows = $gsc_rows;
        usort($rows, function ($a, $b) {
            $a_imp = isset($a['impressions']) ? (float) $a['impressions'] : 0.0;
            $b_imp = isset($b['impressions']) ? (float) $b['impressions'] : 0.0;
            if ($a_imp === $b_imp) {
                return 0;
            }
            return ($a_imp < $b_imp) ? 1 : -1;
        });

        $title = $this->get_effective_title_meta($post_id);
        if ($title === '') {
            $title = (string) get_the_title($post_id);
        }

        $intro_text = $this->get_intro_text_for_post($post, 150);
        $h1_text = $this->extract_heading_text((string) $post->post_content, '1');
        $headings_text = $this->extract_heading_text((string) $post->post_content, '23');
        $title_text = trim($title . ' ' . $h1_text);

        $issues = array();
        $found_types = array();
        $surface = AISEO_Utils::page_surface($post_id, get_permalink($post_id));

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $keyword = isset($row['query']) ? (string) $row['query'] : (isset($row['keys'][0]) ? (string) $row['keys'][0] : '');
            $url = isset($row['url']) ? (string) $row['url'] : (isset($row['page']) ? (string) $row['page'] : (isset($row['keys'][1]) ? (string) $row['keys'][1] : ''));

            $keyword = trim($keyword);
            if ($keyword === '') {
                continue;
            }
            if ($this->is_brand_keyword($keyword)) {
                continue;
            }

            $impressions = isset($row['impressions']) ? (float) $row['impressions'] : 0.0;
            $clicks = isset($row['clicks']) ? (float) $row['clicks'] : 0.0;
            $ctr = isset($row['ctr']) ? (float) $row['ctr'] : 0.0;
            if ($ctr <= 0 && $impressions > 0) {
                $ctr = $clicks / $impressions;
            }
            $position = isset($row['position']) ? (float) $row['position'] : 0.0;

            if ($impressions <= 20 || $position < 10.0 || $position > 30.0) {
                continue;
            }

            $title_has = $this->keyword_in_text($keyword, $title_text);
            $intro_has = $this->keyword_in_text($keyword, $intro_text);
            $heading_has = $this->keyword_in_text($keyword, $headings_text);

            if (!$title_has && empty($found_types['SD_MISSING_IN_TITLE'])) {
                $issues[] = array(
                    'type' => 'SD_MISSING_IN_TITLE',
                    'keyword' => $keyword,
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'ctr' => $ctr,
                    'current_pos' => $position,
                    'url' => $url,
                    'recommendation' => $this->striking_recommendation($surface, 'title', $keyword)
                );
                $found_types['SD_MISSING_IN_TITLE'] = true;
                continue;
            }

            if (!$intro_has && empty($found_types['SD_MISSING_IN_INTRO'])) {
                $issues[] = array(
                    'type' => 'SD_MISSING_IN_INTRO',
                    'keyword' => $keyword,
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'ctr' => $ctr,
                    'current_pos' => $position,
                    'url' => $url,
                    'recommendation' => $this->striking_recommendation($surface, 'intro', $keyword)
                );
                $found_types['SD_MISSING_IN_INTRO'] = true;
                continue;
            }

            if (!$heading_has && empty($found_types['SD_CONTENT_DEPTH'])) {
                $issues[] = array(
                    'type' => 'SD_CONTENT_DEPTH',
                    'keyword' => $keyword,
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'ctr' => $ctr,
                    'current_pos' => $position,
                    'url' => $url,
                    'recommendation' => $this->striking_recommendation($surface, 'depth', $keyword)
                );
                $found_types['SD_CONTENT_DEPTH'] = true;
                continue;
            }

            if (empty($found_types['STRIKING_DISTANCE_OPTIMIZATION'])) {
                $issues[] = array(
                    'type' => 'STRIKING_DISTANCE_OPTIMIZATION',
                    'keyword' => $keyword,
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'ctr' => $ctr,
                    'current_pos' => $position,
                    'url' => $url,
                    'recommendation' => $this->striking_recommendation($surface, 'striking', $keyword)
                );
                $found_types['STRIKING_DISTANCE_OPTIMIZATION'] = true;
            }

            if (count($found_types) >= 4) {
                break;
            }
        }

        return $issues;
    }

    private function striking_recommendation($surface, $kind, $keyword) {
        $commerce = AISEO_Utils::is_commerce_surface($surface);
        if ($kind === 'title') {
            if ($surface === 'product') {
                return sprintf(/* translators: %s: text */ __('"%s" is missing from the product title. Put the product query near the start, with price, delivery, or warranty.', 'ai-seo-autofix'), $keyword);
            }
            if ($commerce) {
                return sprintf(/* translators: %s: text */ __('"%s" is missing from the shop title. Put the product range near the start.', 'ai-seo-autofix'), $keyword);
            }
            return sprintf(/* translators: %s: text */ __('Keyword "%s" missing from title. Add it near the beginning.', 'ai-seo-autofix'), $keyword);
        }
        if ($kind === 'intro') {
            if ($surface === 'product') {
                return sprintf(/* translators: %s: text */ __('"%s" is missing from the product short description. Add it in the first sentence, with a buy or delivery detail.', 'ai-seo-autofix'), $keyword);
            }
            if ($commerce) {
                return sprintf(/* translators: %s: text */ __('"%s" is missing from the collection description. Add it in the first sentence of what this shop sells.', 'ai-seo-autofix'), $keyword);
            }
            return sprintf(/* translators: %s: text */ __('Keyword "%s" missing in the intro. Add it in the first sentence.', 'ai-seo-autofix'), $keyword);
        }
        if ($kind === 'depth') {
            if ($surface === 'product') {
                return sprintf(/* translators: %s: text */ __('Add a short product answer for "%s" covering specs, delivery, or warranty. Do not add a blog section.', 'ai-seo-autofix'), $keyword);
            }
            if ($commerce) {
                return sprintf(/* translators: %s: text */ __('Add one short collection paragraph for "%s" naming the products and the offer. Do not add a blog article.', 'ai-seo-autofix'), $keyword);
            }
            return sprintf(/* translators: %s: text */ __('Add a dedicated H2 or FAQ for "%s" to deepen relevance.', 'ai-seo-autofix'), $keyword);
        }
        if ($surface === 'product') {
            return sprintf(/* translators: %s: text */ __('"%s" is ranking between positions 10 and 30. Put it in the product title and the short description.', 'ai-seo-autofix'), $keyword);
        }
        if ($commerce) {
            return sprintf(/* translators: %s: text */ __('"%s" is ranking between positions 10 and 30. Put it in the shop title and a short collection description.', 'ai-seo-autofix'), $keyword);
        }
        return sprintf(/* translators: %s: text */ __('"%s" is ranking between positions 10 and 30. Strengthen the title, intro, and a dedicated section to push it onto page 1.', 'ai-seo-autofix'), $keyword);
    }

    private function get_intro_text_for_post($post, $limit = 100) {
        if (!is_object($post)) {
            return '';
        }
        if ($post->post_type === 'product') {
            $excerpt = (string) $post->post_excerpt;
            return trim(wp_strip_all_tags($excerpt));
        }
        $content = (string) $post->post_content;
        if ($content === '') {
            return '';
        }
        $limit = max(50, (int) $limit);
        $intro = wp_trim_words(wp_strip_all_tags($content), $limit, '');
        return trim($intro);
    }

    private function extract_heading_text($content, $levels = '23') {
        $content = (string) $content;
        if ($content === '') {
            return '';
        }
        $levels = preg_replace('/[^0-6]/', '', (string) $levels);
        if ($levels === '') {
            $levels = '23';
        }
        $matches = array();
        preg_match_all('/<h[' . $levels . '][^>]*>(.*?)<\/h[' . $levels . ']>/is', $content, $matches);
        if (empty($matches[1])) {
            return '';
        }
        $joined = implode(' ', array_map('wp_strip_all_tags', $matches[1]));
        return trim($joined);
    }

    private function is_brand_keyword($keyword) {
        $keyword = strtolower(trim((string) $keyword));
        if ($keyword === '') {
            return false;
        }

        $site_name = strtolower(trim((string) get_bloginfo('name')));
        $site_domain = strtolower(trim((string) AISEO_Utils::site_domain()));
        $brand_terms = array();

        if ($site_name !== '') {
            $brand_terms[] = $site_name;
            foreach (preg_split('/\s+/', $site_name) as $part) {
                $part = trim($part);
                if (strlen($part) > 2) {
                    $brand_terms[] = $part;
                }
            }
        }

        if ($site_domain !== '') {
            $brand_terms[] = $site_domain;
            $root = explode('.', $site_domain);
            if (!empty($root[0])) {
                $brand_terms[] = $root[0];
            }
        }

        $brand_terms = array_unique(array_filter($brand_terms));
        foreach ($brand_terms as $term) {
            if ($term !== '' && stripos($keyword, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    private function keyword_in_text($keyword, $text) {
        $keyword = trim((string) $keyword);
        $text = (string) $text;
        if ($keyword === '' || $text === '') {
            return false;
        }
        if (stripos($text, $keyword) !== false) {
            return true;
        }
        $keyword_norm = strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $keyword));
        $text_norm = strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $text));
        $keyword_norm = trim(preg_replace('/\s+/', ' ', $keyword_norm));
        $text_norm = trim(preg_replace('/\s+/', ' ', $text_norm));
        if ($keyword_norm === '' || $text_norm === '') {
            return false;
        }
        return strpos($text_norm, $keyword_norm) !== false;
    }

    private function is_query_missing_from_post_content($post_id, $query, &$cache) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return false;
        }
        $needle = $this->normalize_query_for_match($query);
        if ($needle === '' || strlen($needle) < 3) {
            return false;
        }
        if (!isset($cache[$post_id])) {
            $content = (string) get_post_field('post_content', $post_id);
            $cache[$post_id] = $this->normalize_content_for_match($content);
        }
        if ($cache[$post_id] === '') {
            return true;
        }
        return strpos($cache[$post_id], $needle) === false;
    }

    private function normalize_query_for_match($query) {
        $query = strtolower(trim((string) $query));
        $query = preg_replace('/\s+/', ' ', $query);
        return trim($query);
    }

    private function normalize_content_for_match($content) {
        $content = strtolower(wp_strip_all_tags((string) $content));
        $content = preg_replace('/\s+/', ' ', $content);
        return trim($content);
    }

    public function run_orphan_page_detection() {
        $posts = $this->get_recent_posts_for_checks(15);
        if (empty($posts)) {
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $issues = 0;
        foreach ($posts as $post) {
            $post_id = (int) $post->ID;
            $url = get_permalink($post_id);
            if (!$url) {
                continue;
            }

            $inbound_links = $this->count_internal_inbound_links($post_id, $url);
            if ($inbound_links > 0) {
                $this->resolve_issue_if_open('ORPHAN_PAGE', $url);
                continue;
            }

            $suggestions = $this->build_internal_link_suggestions($post);
            $impact_score = $this->estimate_impact_score(2, 'ORPHAN_PAGE', $url, 0, 0);
            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'ORPHAN_PAGE',
                'severity' => 2,
                'url' => $url,
                'evidence' => array(
                    'source' => 'orphan_detector',
                    'post_id' => $post_id,
                    'inbound_links' => 0,
                    'link_suggestions' => $suggestions,
                    'impact_score' => $impact_score,
                    'human_explanation' => __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix')
                ),
                'recommended_fix_type' => 'NO_ACTION',
                'status' => 'new'
            ));
            if ($issue_id > 0) {
                $issues += 1;
            }
        }

        return array('ok' => true, 'checked' => count($posts), 'issues' => $issues);
    }

    public function get_ctr_change_summary($days = 28, $force = false) {
        $days = max(7, (int) $days);
        if (!$this->gsc || !method_exists($this->gsc, 'fetch_search_analytics')) {
            return array('ok' => false, 'error' => __('Missing GSC client', 'ai-seo-autofix'));
        }

        $property = $this->get_primary_gsc_property();
        if ($property === '') {
            return array('ok' => false, 'error' => __('Missing GSC property', 'ai-seo-autofix'));
        }

        $cache_key = 'aiseo_ctr_change_' . $days;
        $cached = (!$force) ? get_transient($cache_key) : false;
        if (is_array($cached) && isset($cached['ok'])) {
            return $cached;
        }

        $window = AISEO_GSC_Client::reporting_window($days);
        $previous_window = AISEO_GSC_Client::previous_window($days);
        $current = $this->gsc->fetch_search_analytics($property, array(
            'startDate' => $window['startDate'],
            'endDate' => $window['endDate'],
            'dimensions' => array(),
            'rowLimit' => 1,
            'type' => 'web'
        ));
        $previous = $this->gsc->fetch_search_analytics($property, array(
            'startDate' => $previous_window['startDate'],
            'endDate' => $previous_window['endDate'],
            'dimensions' => array(),
            'rowLimit' => 1,
            'type' => 'web'
        ));

        $sum_current = $this->sum_ctr_rows($current);
        $sum_previous = $this->sum_ctr_rows($previous);

        $ctr_current = $sum_current['impressions'] > 0 ? ($sum_current['clicks'] / $sum_current['impressions']) : 0.0;
        $ctr_previous = $sum_previous['impressions'] > 0 ? ($sum_previous['clicks'] / $sum_previous['impressions']) : 0.0;
        $delta_pp = ($ctr_current - $ctr_previous) * 100;

        $payload = array(
            'ok' => true,
            'ctr_current' => $ctr_current,
            'ctr_previous' => $ctr_previous,
            'delta_pp' => $delta_pp,
            'current' => $sum_current,
            'previous' => $sum_previous,
            'window_start' => $window['startDate'],
            'window_end' => $window['endDate'],
            'prev_window_start' => $previous_window['startDate'],
            'prev_window_end' => $previous_window['endDate'],
            'totals_complete' => true,
            'metrics_caution' => AISEO_GSC_Client::metrics_need_caution($previous_window['startDate'], $window['endDate'])
        );
        set_transient($cache_key, $payload, 6 * HOUR_IN_SECONDS);
        return $payload;
    }

    public function get_pagespeed_score_snapshot($url = '', $force = false) {
        $settings = $this->get_settings();
        $api_key = isset($settings['pagespeed_api_key']) ? trim((string) $settings['pagespeed_api_key']) : '';

        $url = $url !== '' ? (string) $url : home_url('/');
        $cache_key = 'aiseo_pagespeed_score_' . md5($url);
        $cached = (!$force) ? get_transient($cache_key) : false;
        if (is_array($cached) && isset($cached['ok'])) {
            return $cached;
        }

        $psi = $this->fetch_pagespeed_metrics($url, $api_key);
        if (empty($psi['ok'])) {
            return array('ok' => false, 'error' => isset($psi['error']) ? $psi['error'] : __('PageSpeed API error', 'ai-seo-autofix'));
        }

        $score = null;
        $raw = isset($psi['raw']) ? $psi['raw'] : array();
        if (isset($raw['lighthouseResult']['categories']['performance']['score'])) {
            $score = (float) $raw['lighthouseResult']['categories']['performance']['score'];
        }
        if ($score === null) {
            return array('ok' => false, 'error' => __('Missing PSI score', 'ai-seo-autofix'));
        }

        $payload = array(
            'ok' => true,
            'score' => (int) round($score * 100),
            'lcp_ms' => isset($psi['lcp_ms']) ? (int) $psi['lcp_ms'] : 0,
            'cls' => isset($psi['cls']) ? (float) $psi['cls'] : 0.0
        );
        set_transient($cache_key, $payload, 6 * HOUR_IN_SECONDS);
        return $payload;
    }

    public function run_cwv_detection($url = '', $max_urls = 1) {
        $settings = $this->get_settings();
        $api_key = isset($settings['pagespeed_api_key']) ? trim((string) $settings['pagespeed_api_key']) : '';
        $max_urls = max(1, min(4, (int) $max_urls));

        $urls = array();
        $url = is_string($url) ? trim($url) : '';
        if ($url !== '') {
            $urls[] = $url;
        } else {
            $urls[] = home_url('/');
            if ($max_urls > 1) {
                foreach ($this->get_recent_post_urls($max_urls - 1) as $extra) {
                    $urls[] = $extra;
                }
            }
        }
        $urls = array_slice(array_values(array_unique(array_filter($urls))), 0, $max_urls);

        $issues = 0;
        $checked = 0;
        $rows = array();
        $errors = array();
        foreach ($urls as $one) {
            $psi = $this->fetch_pagespeed_metrics($one, $api_key);
            if (empty($psi['ok'])) {
                $errors[] = array(
                    'url' => $one,
                    'error' => isset($psi['error']) ? (string) $psi['error'] : __('PageSpeed API error', 'ai-seo-autofix')
                );
                $psi_error = isset($psi['error']) ? strtolower((string) $psi['error']) : '';
                if ($psi_error !== '' && (strpos($psi_error, 'quota') !== false || strpos($psi_error, 'rate') !== false)) {
                    break;
                }
                continue;
            }
            $checked += 1;
            $created = $this->store_cwv_issues($one, $psi);
            $issues += count($created);
            $rows[] = array(
                'url' => $one,
                'score' => isset($psi['score']) ? (int) $psi['score'] : 0,
                'lcp_ms' => isset($psi['lcp_ms']) ? (int) $psi['lcp_ms'] : 0,
                'cls' => isset($psi['cls']) ? (float) $psi['cls'] : 0.0,
                'inp_ms' => isset($psi['inp_ms']) ? (int) $psi['inp_ms'] : 0,
                'field_data' => !empty($psi['field_data']),
                'issue_ids' => $created
            );
        }

        $ok = $checked > 0;
        return array(
            'ok' => $ok,
            'kind' => 'page_speed',
            'checked' => $checked,
            'issues' => $issues,
            'results' => $rows,
            'errors' => $errors,
            'error' => $ok ? '' : (isset($errors[0]['error']) ? (string) $errors[0]['error'] : __('PageSpeed API error', 'ai-seo-autofix'))
        );
    }

    private function store_cwv_issues($url, $psi) {
        $lcp_ms = isset($psi['lcp_ms']) ? (int) $psi['lcp_ms'] : 0;
        $cls = isset($psi['cls']) ? (float) $psi['cls'] : 0.0;
        $inp_ms = isset($psi['inp_ms']) ? (int) $psi['inp_ms'] : 0;
        $score = isset($psi['score']) ? (int) $psi['score'] : 0;
        $ids = array();

        if ($lcp_ms > 2500) {
            $ids[] = $this->upsert_cwv_issue(
                'CWV_LCP_HIGH',
                $url,
                $lcp_ms > 4000 ? 4 : 3,
                $psi,
                __('LCP is slow. Optimize the hero image, render-blocking CSS and JavaScript, and server response time.', 'ai-seo-autofix'),
                array(
                    __('Compress the hero image and convert it to WebP.', 'ai-seo-autofix'),
                    __('Inline critical CSS and defer the rest.', 'ai-seo-autofix'),
                    __('Delay third-party scripts.', 'ai-seo-autofix')
                )
            );
        } else {
            $this->resolve_issue_if_open('CWV_LCP_HIGH', $url);
        }

        if ($cls > 0.10) {
            $ids[] = $this->upsert_cwv_issue(
                'CWV_CLS_HIGH',
                $url,
                $cls > 0.25 ? 4 : 3,
                $psi,
                __('CLS is high. Set media dimensions and use stable containers to prevent layout shift.', 'ai-seo-autofix'),
                array(
                    __('Set width and height attributes on images and iframes.', 'ai-seo-autofix'),
                    __('Reserve space for ads and embeds.', 'ai-seo-autofix'),
                    __('Avoid dynamic inserts above the fold.', 'ai-seo-autofix')
                )
            );
        } else {
            $this->resolve_issue_if_open('CWV_CLS_HIGH', $url);
        }

        if ($inp_ms > 200) {
            $ids[] = $this->upsert_cwv_issue(
                'CWV_INP_HIGH',
                $url,
                $inp_ms > 500 ? 4 : 3,
                $psi,
                __('INP is slow. Reduce main-thread JavaScript and break up long tasks.', 'ai-seo-autofix'),
                array(
                    __('Delay third-party scripts until after interaction.', 'ai-seo-autofix'),
                    __('Remove unused JavaScript.', 'ai-seo-autofix')
                )
            );
        } else {
            $this->resolve_issue_if_open('CWV_INP_HIGH', $url);
        }

        if ($score > 0 && $score < 90) {
            $ids[] = $this->upsert_cwv_issue(
                'CWV_SCORE_LOW',
                $url,
                $score < 50 ? 4 : 3,
                $psi,
                sprintf(/* translators: %d: number */ __('Mobile performance score is %d. Improve LCP, CLS, and JavaScript before the page can pass Core Web Vitals.', 'ai-seo-autofix'), $score),
                array(
                    __('Compress the hero image and convert it to WebP.', 'ai-seo-autofix'),
                    __('Defer render-blocking CSS and JavaScript.', 'ai-seo-autofix')
                )
            );
        } elseif ($score >= 90) {
            $this->resolve_issue_if_open('CWV_SCORE_LOW', $url);
        }

        return array_values(array_filter(array_map('intval', $ids)));
    }

    private function upsert_cwv_issue($issue_type, $url, $severity, $psi, $explanation, $fixes) {
        $lcp_ms = isset($psi['lcp_ms']) ? (int) $psi['lcp_ms'] : 0;
        $cls = isset($psi['cls']) ? (float) $psi['cls'] : 0.0;
        $inp_ms = isset($psi['inp_ms']) ? (int) $psi['inp_ms'] : 0;
        $score = isset($psi['score']) ? (int) $psi['score'] : 0;
        $impact_score = $this->estimate_impact_score($severity, $issue_type, $url, 0, 0);
        return (int) $this->db->upsert_open_issue(array(
            'snapshot_id' => 0,
            'issue_type' => $issue_type,
            'severity' => $severity,
            'url' => $url,
            'evidence' => array(
                'source' => 'pagespeed_insights',
                'performance_score' => $score,
                'lcp_ms' => $lcp_ms,
                'cls' => $cls,
                'inp_ms' => $inp_ms,
                'field_data' => !empty($psi['field_data']),
                'impact_score' => $impact_score,
                'human_explanation' => $explanation,
                'suggested_fixes' => $fixes
            ),
            'recommended_fix_type' => 'NO_ACTION',
            'status' => 'new'
        ));
    }

    public function run_sitemap_submit($force = false) {
        $property = $this->get_primary_gsc_property();
        if ($property === '' || !$this->gsc) {
            return array('ok' => false, 'error' => __('Missing GSC property', 'ai-seo-autofix'));
        }

        $sitemap_url = $this->detect_sitemap_url();
        if ($sitemap_url === '') {
            return array('ok' => false, 'error' => __('Could not detect sitemap URL', 'ai-seo-autofix'));
        }

        $result = $this->gsc->submit_sitemap($property, $sitemap_url);
        if (empty($result['ok'])) {
            $error_text = isset($result['error']) ? (string) $result['error'] : '';
            if ($this->is_gsc_write_scope_error($error_text)) {
                update_option('aiseo_gsc_write_scope_missing', '1', false);
            }
            $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'SITEMAP_SUBMIT_ERROR',
                'severity' => 4,
                'url' => $sitemap_url,
                'evidence' => array(
                    'source' => 'gsc_sitemap_submit',
                    'property' => $property,
                    'error' => $error_text !== '' ? $error_text : __('Unknown error', 'ai-seo-autofix'),
                    'impact_score' => 75,
                    'human_explanation' => __('Sitemap submission failed. Check Search Console permissions and the selected property.', 'ai-seo-autofix')
                ),
                'recommended_fix_type' => 'NO_ACTION',
                'status' => 'new'
            ));
            return array('ok' => false, 'error' => isset($result['error']) ? $result['error'] : __('Sitemap submit failed', 'ai-seo-autofix'));
        }

        update_option('aiseo_gsc_write_scope_missing', '0', false);
        $this->resolve_issue_if_open('SITEMAP_SUBMIT_ERROR', $sitemap_url);
        return array('ok' => true, 'property' => $property, 'sitemap_url' => $sitemap_url);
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

        // RSS/Feed bloat (low value feeds)
        if ($type === 'coverage' && strpos($label, 'crawled') !== false && strpos($label, 'not indexed') !== false && $this->is_feed_url($url)) {
            $result['issue_type'] = 'GSC_LOW_VALUE_FEED';
            $result['severity'] = 2;
            $result['recommended']['primary_fix_type'] = 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'NO_ACTION';
            $result['recommended']['action']['notes_for_fix_engine'] = __('Feed URLs are low-value for indexing. Consider noindexing feeds or redirecting feeds to the parent URL.', 'ai-seo-autofix');
            $result['confidence'] = 0.82;
            $result['explanation'] = array(
                'roman_urdu' => __('Feed URLs are low-value for indexing. Noindex feeds or redirect to the parent page.', 'ai-seo-autofix'),
                'english' => __('Feed URLs are low-value for indexing. Noindex feeds or redirect to the parent page.', 'ai-seo-autofix')
            );
            $result['feed_fix_snippet'] = $this->get_feed_block_snippet();
            return $result;
        }

        // Crawled - currently not indexed
        if ($type === 'coverage' && $subtype === 'excluded' && strpos($label, 'crawled') !== false && strpos($label, 'not indexed') !== false) {
            $intent = isset($wp_context['is_indexable_intent']) ? $wp_context['is_indexable_intent'] : 'unknown';
            $canonical = isset($wp_context['canonical_current']) ? AISEO_Utils::normalize_url($wp_context['canonical_current']) : '';
            $robots = isset($wp_context['robots_meta_current']) ? (array) $wp_context['robots_meta_current'] : array();
            $has_noindex = in_array('noindex', $robots, true);
            $variant = $this->classify_url_variant($url);
            $post_id = isset($wp_context['post_id']) ? (int) $wp_context['post_id'] : 0;
            $word_count = isset($wp_context['content_word_count']) ? (int) $wp_context['content_word_count'] : 0;
            $internal_links = $post_id > 0 ? $this->count_internal_inbound_links($post_id, $url) : 0;

            if ($has_noindex && $intent === 'index' && !AISEO_Utils::should_stay_noindex($post_id, $url)) {
                $result['issue_type'] = 'ACCIDENTAL_NOINDEX';
                $result['severity'] = 3;
                $result['recommended']['primary_fix_type'] = 'NOINDEX_TO_INDEX';
                $result['recommended']['secondary_fix_type'] = '';
                $result['recommended']['apply_mode'] = AISEO_Utils::is_yoast_active() ? 'AUTO_APPLY_SAFE' : 'REQUIRES_APPROVAL';
                $result['recommended']['action']['robots_change'] = array('add' => array('index'), 'remove' => array('noindex'));
                $result['recommended']['action']['notes_for_fix_engine'] = __('Page is noindex but appears in Crawled - not indexed. Switch to index.', 'ai-seo-autofix');
                $result['confidence'] = 0.85;
                $result['explanation'] = array(
                    'roman_urdu' => __('The page is noindexed but should be indexable. Switch to index.', 'ai-seo-autofix'),
                    'english' => __('The page is noindexed but should be indexable. Switch to index.', 'ai-seo-autofix')
                );
                $result['rollback'] = sprintf(/* translators: %s: text */ __('Restore previous robots meta for %s.', 'ai-seo-autofix'), $url);
                $result['checks'] = array(
                    __('Confirm this URL should be indexable.', 'ai-seo-autofix'),
                    __('Ensure it is not a thin or duplicate page.', 'ai-seo-autofix')
                );
                return $result;
            }

            if ($canonical && $url && $canonical !== $url && $intent === 'index' && empty($variant['is_variant'])) {
                $result['issue_type'] = 'CANONICAL_MISMATCH';
                $result['severity'] = 3;
                $result['recommended']['primary_fix_type'] = 'CANONICAL_OVERRIDE';
                $result['recommended']['secondary_fix_type'] = '';
                $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
                $result['recommended']['action']['new_canonical'] = $url;
                $result['recommended']['action']['notes_for_fix_engine'] = sprintf(/* translators: %s: text */ __('Canonical currently points to %s. Set a self-referencing canonical if this is the preferred URL.', 'ai-seo-autofix'), $canonical);
                $result['confidence'] = 0.80;
                $result['explanation'] = array(
                    'roman_urdu' => __('A canonical mismatch was detected. If this URL is preferred, set a self-canonical.', 'ai-seo-autofix'),
                    'english' => __('A canonical mismatch was detected. If this URL is preferred, set a self-canonical.', 'ai-seo-autofix')
                );
                $result['checks'] = array(
                    __('Preferred URL is correct and indexable.', 'ai-seo-autofix'),
                    __('No parameter/pagination intent on this URL.', 'ai-seo-autofix'),
                    __('Remove duplicates from sitemap and internal links.', 'ai-seo-autofix')
                );
                return $result;
            }

            $result['issue_type'] = 'GSC_EXCLUDED_CRAWLED_NOT_INDEXED';
            $result['severity'] = ($word_count > 0 && $word_count < 250) ? 4 : 3;
            $result['recommended']['primary_fix_type'] = ($word_count > 0 && $word_count < 250) ? 'CONTENT_EXPANSION' : 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = 'NO_ACTION';
            $result['recommended']['apply_mode'] = ($word_count > 0 && $word_count < 250) ? 'REQUIRES_APPROVAL' : 'NO_ACTION';
            $notes = array();
            if (!empty($variant['is_variant'])) {
                $notes[] = sprintf(/* translators: %s: text */ __('URL looks like a variant (%s). Keep only the canonical URL in sitemap and internal links.', 'ai-seo-autofix'), $variant['label']);
            }
            if ($canonical !== '' && $canonical !== $url) {
                $notes[] = sprintf(/* translators: %s: text */ __('Current canonical points to %s.', 'ai-seo-autofix'), $canonical);
            }
            if ($word_count > 0 && $word_count < 250) {
                $notes[] = sprintf(/* translators: %d: number */ __('Thin content detected (~%d words).', 'ai-seo-autofix'), $word_count);
            }
            if ($post_id > 0 && $internal_links < 1) {
                $notes[] = __('No internal links pointing to this page.', 'ai-seo-autofix');
            }
            $result['recommended']['action']['notes_for_fix_engine'] = !empty($notes)
                ? implode(' ', $notes)
                : __('Strengthen internal links and content quality before revalidation.', 'ai-seo-autofix');
            $result['confidence'] = 0.62;
            $result['explanation'] = array(
                'roman_urdu' => __('The page is crawled but not indexed. Strengthen internal links, content depth, and canonical signals.', 'ai-seo-autofix'),
                'english' => __('The page is crawled but not indexed. Strengthen internal links, content depth, and canonical signals.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('HTTP status 200 and no soft 404.', 'ai-seo-autofix'),
                __('Meta robots is index/follow.', 'ai-seo-autofix'),
                __('Canonical is self and returns 200.', 'ai-seo-autofix'),
                __('Remove parameter/AMP/mobile variants from sitemap.', 'ai-seo-autofix'),
                __('Add internal links from indexable pages.', 'ai-seo-autofix'),
                __('Improve content uniqueness and depth.', 'ai-seo-autofix')
            );
            return $result;
        }

        // Redirect error (protocol/WWW/trailing slash mismatch)
        if ($type === 'coverage' && (strpos($label, 'redirect error') !== false || strpos($label, 'redirect') !== false)) {
            $mismatch = $this->detect_redirect_mismatch($url);
            if (!empty($mismatch)) {
                $result['issue_type'] = 'GSC_REDIRECT_MISMATCH';
                $result['severity'] = 4;
                $result['recommended']['primary_fix_type'] = 'GLOBAL_SITE_HEALTH';
                $result['recommended']['secondary_fix_type'] = '';
                $result['recommended']['apply_mode'] = 'NO_ACTION';
                $result['recommended']['action']['notes_for_fix_engine'] = __('Redirect mismatch detected. Force preferred protocol/host/trailing slash via site_url/home_url or server rules.', 'ai-seo-autofix');
                $result['confidence'] = 0.70;
                $result['explanation'] = array(
                    'roman_urdu' => __('A redirect mismatch was detected. Make protocol, host, and trailing slash consistent.', 'ai-seo-autofix'),
                    'english' => __('A redirect mismatch was detected. Make protocol/host/trailing slash consistent.', 'ai-seo-autofix')
                );
                $result['redirect_mismatch'] = $mismatch;
                return $result;
            }
        }

        // Discovered - currently not indexed
        if ($type === 'coverage' && strpos($label, 'discovered') !== false && strpos($label, 'not indexed') !== false) {
            $intent = isset($wp_context['is_indexable_intent']) ? $wp_context['is_indexable_intent'] : 'unknown';
            $canonical = isset($wp_context['canonical_current']) ? AISEO_Utils::normalize_url($wp_context['canonical_current']) : '';
            $variant = $this->classify_url_variant($url);
            $post_id = isset($wp_context['post_id']) ? (int) $wp_context['post_id'] : 0;
            $word_count = isset($wp_context['content_word_count']) ? (int) $wp_context['content_word_count'] : 0;
            $internal_links = $post_id > 0 ? $this->count_internal_inbound_links($post_id, $url) : 0;

            $result['issue_type'] = 'GSC_DISCOVERED_NOT_INDEXED';
            $result['severity'] = ($word_count > 0 && $word_count < 200) ? 4 : 3;
            $result['recommended']['primary_fix_type'] = ($word_count > 0 && $word_count < 200) ? 'CONTENT_EXPANSION' : 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = 'NO_ACTION';
            $result['recommended']['apply_mode'] = ($word_count > 0 && $word_count < 200) ? 'REQUIRES_APPROVAL' : 'NO_ACTION';
            $notes = array();
            if (!empty($variant['is_variant'])) {
                $notes[] = sprintf(/* translators: %s: text */ __('URL looks like a variant (%s). Keep only the canonical URL in sitemap.', 'ai-seo-autofix'), $variant['label']);
            }
            if ($canonical !== '' && $canonical !== $url && $intent === 'index') {
                $notes[] = sprintf(/* translators: %s: text */ __('Canonical currently points to %s.', 'ai-seo-autofix'), $canonical);
            }
            if ($word_count > 0 && $word_count < 200) {
                $notes[] = sprintf(/* translators: %d: number */ __('Thin content detected (~%d words).', 'ai-seo-autofix'), $word_count);
            }
            if ($post_id > 0 && $internal_links < 1) {
                $notes[] = __('No internal links pointing to this page.', 'ai-seo-autofix');
            }
            $result['recommended']['action']['notes_for_fix_engine'] = !empty($notes)
                ? implode(' ', $notes)
                : __('Strengthen internal links, freshness, and uniqueness before requesting indexing.', 'ai-seo-autofix');
            $result['confidence'] = 0.60;
            $result['explanation'] = array(
                'roman_urdu' => __('Google discovered the URL but has not indexed it yet. Improve internal links and content quality.', 'ai-seo-autofix'),
                'english' => __('Google discovered the URL but has not indexed it yet. Improve internal links and content quality.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('URL is indexable and returns 200.', 'ai-seo-autofix'),
                __('Only canonical URLs are in the sitemap.', 'ai-seo-autofix'),
                __('Internal links exist from key pages.', 'ai-seo-autofix'),
                __('Content is unique and helpful.', 'ai-seo-autofix')
            );
            return $result;
        }

        // Page with redirect
        if ($type === 'coverage' && strpos($label, 'redirect') !== false) {
            $redirect_target = '';
            if (AISEO_Utils::external_requests_allowed()) {
                $redirect_info = $this->resolve_redirect_target($url);
                if (!empty($redirect_info['target'])) {
                    $candidate = (string) $redirect_info['target'];
                    $host = AISEO_Utils::get_domain($candidate);
                    if ($host !== '' && AISEO_Utils::host_matches_domain($host, AISEO_Utils::site_domain())) {
                        $redirect_target = $candidate;
                    }
                }
            }

            $result['issue_type'] = 'GSC_PAGE_WITH_REDIRECT';
            $result['severity'] = 2;
            $result['recommended']['primary_fix_type'] = $redirect_target !== '' ? 'REDIRECT_301' : 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = $redirect_target !== '' ? 'REQUIRES_APPROVAL' : 'NO_ACTION';
            if ($redirect_target !== '') {
                $result['recommended']['action']['redirect_target'] = $redirect_target;
                $result['recommended']['action']['notes_for_fix_engine'] = __('Ensure internal links and sitemap use the final URL to avoid redirect chains.', 'ai-seo-autofix');
            } else {
                $result['recommended']['action']['notes_for_fix_engine'] = __('Update internal links and sitemap to the final URL. Avoid redirect chains.', 'ai-seo-autofix');
            }
            $result['confidence'] = $redirect_target !== '' ? 0.72 : 0.55;
            $result['explanation'] = array(
                'roman_urdu' => __('The URL redirects. Update internal links and the sitemap to the final URL.', 'ai-seo-autofix'),
                'english' => __('The URL redirects. Update internal links and the sitemap to the final URL.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('Final URL returns 200 and is the preferred canonical.', 'ai-seo-autofix'),
                __('No redirect chain (max 1 hop).', 'ai-seo-autofix')
            );
            return $result;
        }

        // Soft 404
        if ($type === 'coverage' && strpos($label, 'soft 404') !== false) {
            $result['issue_type'] = 'GSC_SOFT_404';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'NO_ACTION';
            $result['recommended']['action']['notes_for_fix_engine'] = __('Add meaningful content or redirect to a relevant page if the URL should not exist.', 'ai-seo-autofix');
            $result['confidence'] = 0.62;
            $result['explanation'] = array(
                'roman_urdu' => __('Soft 404 means the content or intent looks weak. Add meaningful content or redirect to a relevant page.', 'ai-seo-autofix'),
                'english' => __('Soft 404 means the content or intent looks weak. Add meaningful content or redirect to a relevant page.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('If URL should exist, expand content and add internal links.', 'ai-seo-autofix'),
                __('If URL is retired, 301 redirect to the closest match.', 'ai-seo-autofix')
            );
            return $result;
        }

        // Server error (5xx)
        if (
            ($type === 'coverage' && $subtype === 'error' && strpos($label, 'server error') !== false)
            || ($http_status >= 500 && $http_status <= 599)
        ) {
            $result['issue_type'] = 'GSC_SERVER_ERROR';
            $result['severity'] = 5;
            $result['recommended']['primary_fix_type'] = 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'NO_ACTION';
            $result['recommended']['action']['notes_for_fix_engine'] = __('Investigate server logs, caching, and PHP errors. Fix the 5xx before revalidating.', 'ai-seo-autofix');
            $result['confidence'] = 0.70;
            $result['explanation'] = array(
                'roman_urdu' => __('A server error (5xx) was reported. Check hosting and logs, then revalidate.', 'ai-seo-autofix'),
                'english' => __('A server error (5xx) was reported. Check hosting/logs and fix before revalidating.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('Check error logs for the failing URL.', 'ai-seo-autofix'),
                __('Verify PHP memory/timeouts and caching.', 'ai-seo-autofix'),
                __('Confirm 200 response after fix.', 'ai-seo-autofix')
            );
            return $result;
        }

        // Duplicate, Google chose different canonical
        if ($type === 'coverage' && strpos($label, 'duplicate') !== false && strpos($label, 'canonical') !== false) {
            $intent = isset($wp_context['is_indexable_intent']) ? $wp_context['is_indexable_intent'] : 'unknown';
            $canonical = isset($wp_context['canonical_current']) ? AISEO_Utils::normalize_url($wp_context['canonical_current']) : '';
            $variant = $this->classify_url_variant($url);

            $result['issue_type'] = 'CANONICAL_MISMATCH';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'NO_ACTION';

            $notes = array();
            if (!empty($variant['is_variant'])) {
                $notes[] = sprintf(/* translators: %s: text */ __('URL looks like a variant (%s). Keep only the canonical URL in sitemap and internal links.', 'ai-seo-autofix'), $variant['label']);
            }
            if ($canonical !== '' && $canonical !== $url) {
                $notes[] = sprintf(/* translators: %s: text */ __('Current canonical points to %s.', 'ai-seo-autofix'), $canonical);
            }

            if ($intent === 'index' && empty($variant['is_variant'])) {
                $result['recommended']['primary_fix_type'] = 'CANONICAL_OVERRIDE';
                $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
                $result['recommended']['action']['new_canonical'] = $url;
                $notes[] = __('Set self-referencing canonical and align internal links/sitemap to the preferred URL.', 'ai-seo-autofix');
            }

            $result['recommended']['action']['notes_for_fix_engine'] = !empty($notes)
                ? implode(' ', $notes)
                : __('Strengthen canonical signals by aligning internal links and sitemap.', 'ai-seo-autofix');
            $result['confidence'] = 0.72;
            $result['explanation'] = array(
                'roman_urdu' => __('Google chose a different canonical. Strengthen canonical signals.', 'ai-seo-autofix'),
                'english' => __('Google chose a different canonical. Strengthen canonical signals.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('Self-canonical returns 200 and is indexable.', 'ai-seo-autofix'),
                __('Remove duplicates and parameters from sitemap.', 'ai-seo-autofix'),
                __('Internal links point to the canonical URL.', 'ai-seo-autofix')
            );
            return $result;
        }

        // Alternate page with proper canonical tag
        if ($type === 'coverage' && strpos($label, 'alternate') !== false && strpos($label, 'canonical') !== false) {
            $intent = isset($wp_context['is_indexable_intent']) ? $wp_context['is_indexable_intent'] : 'unknown';
            $canonical = isset($wp_context['canonical_current']) ? AISEO_Utils::normalize_url($wp_context['canonical_current']) : '';
            $variant = $this->classify_url_variant($url);

            $result['issue_type'] = 'GSC_ALTERNATE_CANONICAL';
            $result['severity'] = !empty($variant['is_variant']) ? 1 : 2;
            $result['recommended']['primary_fix_type'] = 'NO_ACTION';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'NO_ACTION';
            $notes = array();
            if (!empty($variant['is_variant'])) {
                $notes[] = sprintf(/* translators: %s: text */ __('URL looks like a variant (%s). This is usually normal.', 'ai-seo-autofix'), $variant['label']);
            }
            if ($canonical !== '' && $canonical !== $url) {
                $notes[] = sprintf(/* translators: %s: text */ __('Canonical currently points to %s.', 'ai-seo-autofix'), $canonical);
            }
            $auto_redirect = $this->auto_redirect_canonical_enabled();
            $redirect_safe = $this->is_safe_canonical_redirect_variant($variant);
            $canonical_internal = $canonical !== '' && $canonical !== $url && $this->is_internal_canonical_url($canonical);

            if ($auto_redirect && $redirect_safe && $canonical_internal) {
                $result['recommended']['primary_fix_type'] = 'REDIRECT_301';
                $result['recommended']['apply_mode'] = 'AUTO_APPLY_SAFE';
                $result['recommended']['action']['redirect_target'] = $canonical;
                $notes[] = __('Auto 301 redirect enabled: sending variant to the canonical URL.', 'ai-seo-autofix');
            } elseif ($intent === 'index' && empty($variant['is_variant'])) {
                $result['recommended']['primary_fix_type'] = 'CANONICAL_OVERRIDE';
                $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
                $result['recommended']['action']['new_canonical'] = $url;
                $notes[] = __('If this page should be the primary version, set a self-canonical and update internal links/sitemap.', 'ai-seo-autofix');
                $notes[] = __('If this page is not needed, 301 redirect it to the preferred canonical.', 'ai-seo-autofix');
            }
            $result['recommended']['action']['notes_for_fix_engine'] = !empty($notes)
                ? implode(' ', $notes)
                : __('Ensure the canonical points to the preferred URL and internal links use the canonical version.', 'ai-seo-autofix');
            $result['confidence'] = !empty($variant['is_variant']) ? 0.78 : 0.70;
            $result['explanation'] = array(
                'roman_urdu' => __('This is an alternate page with a proper canonical. Redirect it if it should not be primary; otherwise set a self-canonical.', 'ai-seo-autofix'),
                'english' => __('Alternate page with proper canonical. If this should be primary, set self-canonical; otherwise redirect to the preferred canonical.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('Confirm the preferred canonical in GSC URL Inspection.', 'ai-seo-autofix'),
                __('Remove alternate URLs from sitemap.', 'ai-seo-autofix'),
                __('Make internal links point to the canonical URL.', 'ai-seo-autofix')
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
                $result['recommended']['action']['notes_for_fix_engine'] = __('No high-confidence replacement found. Recommend manual mapping.', 'ai-seo-autofix');
                $result['confidence'] = 0.60;
                $result['explanation'] = array(
                    'roman_urdu' => __('The URL is 404 and no strong replacement was found.', 'ai-seo-autofix'),
                    'english' => __('The URL is 404 and no strong replacement was found.', 'ai-seo-autofix')
                );
                $result['checks'] = array(
                    __('Confirm the URL should redirect to a specific replacement.', 'ai-seo-autofix'),
                    __('Check if the URL is intentionally retired.', 'ai-seo-autofix')
                );
                return $result;
            }

            $auto_ok = ($exists_in_wp === false && $similarity >= 0.92 && $target_status === 200);
            $result['issue_type'] = 'GSC_404';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'REDIRECT_301';
            $result['recommended']['secondary_fix_type'] = 'NO_ACTION';
            $result['recommended']['action']['redirect_target'] = $redirect_target;
            $result['recommended']['action']['notes_for_fix_engine'] = __('Auto-apply only if: exists_in_wp=false, similarity>=0.92, target returns 200, target is indexable intent, and no existing redirect or loop.', 'ai-seo-autofix');
            $result['recommended']['apply_mode'] = $auto_ok ? 'AUTO_APPLY_SAFE' : 'REQUIRES_APPROVAL';
            $result['confidence'] = $similarity >= 0.92 ? 0.88 : 0.70;
            $result['explanation'] = array(
                'roman_urdu' => __('The old URL is 404 and a strong replacement exists. A 301 redirect is a safe recovery.', 'ai-seo-autofix'),
                'english' => __('The old URL is 404 and a strong match replacement exists. A 301 redirect is a safe recovery path.', 'ai-seo-autofix')
            );
            $result['rollback'] = sprintf(/* translators: %s: text */ __('Remove the single 301 redirect rule for %s.', 'ai-seo-autofix'), $url);
            $result['checks'] = array(
                __('Target URL returns 200 and is indexable intent.', 'ai-seo-autofix'),
                __('Similarity >= 0.92 and no closer match exists.', 'ai-seo-autofix'),
                __('No existing redirect or loop for the old URL.', 'ai-seo-autofix'),
                __('If backlinks or traffic high, raise severity to 4.', 'ai-seo-autofix')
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
            $result['recommended']['action']['notes_for_fix_engine'] = __('Run live check with Googlebot UA. If 401/403 persists, show WAF/auth allowlist steps or hosting rules fix. After access is fixed, resubmit or ping sitemap.', 'ai-seo-autofix');
            $result['confidence'] = 0.87;
            $result['explanation'] = array(
                'roman_urdu' => __('The sitemap returns 401 or 403, so Search Console cannot read it. Allow access, then resubmit.', 'ai-seo-autofix'),
                'english' => __('The sitemap returns 401/403, so GSC cannot read it. Fix access first, then resubmit.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('Test sitemap as Googlebot UA; confirm 200 response.', 'ai-seo-autofix'),
                __('Check WAF or Basic Auth blocking.', 'ai-seo-autofix'),
                __('Verify robots.txt does not disallow the sitemap URL.', 'ai-seo-autofix'),
                __('Confirm server rules are not blocking *.xml.', 'ai-seo-autofix'),
                __('Ensure Yoast sitemap is enabled and URL is correct.', 'ai-seo-autofix')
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
            $result['recommended']['action']['notes_for_fix_engine'] = __('Verify sitemap is accessible and valid, then resubmit or ping in GSC.', 'ai-seo-autofix');
            $result['confidence'] = 0.85;
            $result['explanation'] = array(
                'roman_urdu' => __('A sitemap error was reported. Check access and validity, then resubmit.', 'ai-seo-autofix'),
                'english' => __('A sitemap error was reported. Check access and validity, then resubmit.', 'ai-seo-autofix')
            );
            $result['checks'] = array(
                __('HTTP status 200 for sitemap URL.', 'ai-seo-autofix'),
                __('Valid XML and correct sitemap index format.', 'ai-seo-autofix'),
                __('No robots.txt block for sitemap URL.', 'ai-seo-autofix')
            );
            return $result;
        }

        // Canonical mismatch
        $canonical = isset($wp_context['canonical_current']) ? AISEO_Utils::normalize_url($wp_context['canonical_current']) : '';
        $intent = isset($wp_context['is_indexable_intent']) ? $wp_context['is_indexable_intent'] : 'unknown';
        $variant = $this->classify_url_variant($url);
        if ($canonical && $url && $canonical !== $url && $intent === 'index' && empty($variant['is_variant'])) {
            $result['issue_type'] = 'CANONICAL_MISMATCH';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'CANONICAL_OVERRIDE';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $result['recommended']['action']['new_canonical'] = $url;
            $result['recommended']['action']['notes_for_fix_engine'] = __('Apply URL-level canonical override only after confirming preferred URL.', 'ai-seo-autofix');
            $result['confidence'] = 0.78;
            $result['explanation'] = array(
                'roman_urdu' => __('A canonical mismatch was detected. Override only after confirming the preferred URL.', 'ai-seo-autofix'),
                'english' => __('A canonical mismatch was detected. Override only after confirming the preferred URL.', 'ai-seo-autofix')
            );
            $result['rollback'] = sprintf(/* translators: %s: text */ __('Remove the canonical override for %s.', 'ai-seo-autofix'), $url);
            $result['checks'] = array(
                __('Preferred URL is correct and indexable.', 'ai-seo-autofix'),
                __('No parameter or pagination intent on this URL.', 'ai-seo-autofix'),
                __('No conflicting canonicals from theme or plugins.', 'ai-seo-autofix')
            );
            return $result;
        }

        // Accidental noindex
        $robots = isset($wp_context['robots_meta_current']) ? (array) $wp_context['robots_meta_current'] : array();
        $has_noindex = in_array('noindex', $robots, true);
        $intent_post_id = isset($wp_context['post_id']) ? (int) $wp_context['post_id'] : 0;
        if ($has_noindex && $intent === 'index' && !AISEO_Utils::should_stay_noindex($intent_post_id, $url)) {
            $result['issue_type'] = 'ACCIDENTAL_NOINDEX';
            $result['severity'] = 3;
            $result['recommended']['primary_fix_type'] = 'NOINDEX_TO_INDEX';
            $result['recommended']['secondary_fix_type'] = '';
            $result['recommended']['apply_mode'] = AISEO_Utils::is_yoast_active() ? 'AUTO_APPLY_SAFE' : 'REQUIRES_APPROVAL';
            $result['recommended']['action']['robots_change'] = array('add' => array('index'), 'remove' => array('noindex'));
            $result['recommended']['action']['notes_for_fix_engine'] = __('Switch robots to index for this URL. Use Yoast meta if active.', 'ai-seo-autofix');
            $result['confidence'] = 0.85;
            $result['explanation'] = array(
                'roman_urdu' => __('The page is noindexed but should be indexed. Switch it back to index.', 'ai-seo-autofix'),
                'english' => __('The page is noindexed but intent is to index. Switch to index.', 'ai-seo-autofix')
            );
            $result['rollback'] = sprintf(/* translators: %s: text */ __('Restore previous robots meta for %s.', 'ai-seo-autofix'), $url);
            $result['checks'] = array(
                __('Confirm this URL should be indexable.', 'ai-seo-autofix'),
                __('Ensure it is not a search, tag, or author archive unless intended.', 'ai-seo-autofix')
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
            $result['recommended']['action']['notes_for_fix_engine'] = __('Apply noindex to align with intent.', 'ai-seo-autofix');
            $result['confidence'] = 0.75;
            $result['explanation'] = array(
                'roman_urdu' => __('The intent is noindex, but the robots directive does not include noindex.', 'ai-seo-autofix'),
                'english' => __('Intent is noindex but robots do not include noindex.', 'ai-seo-autofix')
            );
            $result['rollback'] = sprintf(/* translators: %s: text */ __('Restore previous robots meta for %s.', 'ai-seo-autofix'), $url);
            $result['checks'] = array(
                __('Confirm this template should be noindex by policy.', 'ai-seo-autofix')
            );
            return $result;
        }

        return $result;
    }

    public function llm_analyze_issue($issue, $options = array()) {
        $issue = $this->normalize_issue($issue);
        if (empty($issue['id'])) {
            return array('ok' => false, 'error' => __('Missing issue id', 'ai-seo-autofix'));
        }

        $issue_type_key = strtoupper((string) (isset($issue['issue_type']) ? $issue['issue_type'] : ''));
        if ($issue_type_key === 'ORPHAN_PAGE') {
            $evidence = $this->decode_evidence(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
            $analysis = $this->build_orphan_issue_analysis($issue, $evidence);
            return array(
                'ok' => true,
                'analysis' => $analysis,
                'raw_text' => '',
                'provider' => 'local',
                'model' => 'rule_orphan_page'
            );
        }

        $evidence = $this->decode_evidence(isset($issue['evidence_json']) ? $issue['evidence_json'] : '');
        $local_analysis = $this->build_evidence_fix_analysis($issue, $evidence);
        if (is_array($local_analysis)) {
            return array(
                'ok' => true,
                'analysis' => $local_analysis,
                'raw_text' => '',
                'provider' => 'local',
                'model' => 'evidence_fix'
            );
        }

        $client = $this->llm ? $this->llm : new AISEO_LLM_Client();
        $prompt = $this->build_llm_prompt($issue, $evidence);
        $call_options = is_array($options) ? $options : array();
        if (!empty($call_options['prompt_suffix'])) {
            $prompt .= "\n" . (string) $call_options['prompt_suffix'];
            unset($call_options['prompt_suffix']);
        }

        $result = $client->generate($prompt, $call_options);
        if (empty($result['ok'])) {
            return array(
                'ok' => false,
                'error' => isset($result['error']) ? $result['error'] : __('AI request failed', 'ai-seo-autofix')
            );
        }

        $raw_text = isset($result['text']) ? (string) $result['text'] : '';
        $parsed = $this->parse_json_from_text($raw_text);
        if (empty($parsed)) {
            if (empty($call_options['_json_retry'])) {
                $retry_options = $call_options;
                $retry_options['_json_retry'] = 1;
                if (!isset($retry_options['temperature'])) {
                    $retry_options['temperature'] = 0.1;
                }
                $retry_prompt = $prompt . "\n" . __('Return ONLY valid JSON. Do not add any extra text or formatting.', 'ai-seo-autofix');
                $retry = $client->generate($retry_prompt, $retry_options);
                if (!empty($retry['ok'])) {
                    $retry_text = isset($retry['text']) ? (string) $retry['text'] : '';
                    $parsed = $this->parse_json_from_text($retry_text);
                    if (!empty($parsed)) {
                        $analysis = $this->sanitize_llm_analysis($parsed, $issue);
                        return array(
                            'ok' => true,
                            'analysis' => $analysis,
                            'raw_text' => $this->truncate_text($retry_text, 4000),
                            'provider' => isset($retry['provider']) ? $retry['provider'] : (isset($result['provider']) ? $result['provider'] : ''),
                            'model' => isset($retry['model']) ? $retry['model'] : (isset($result['model']) ? $result['model'] : '')
                        );
                    }
                }
            }
            return array(
                'ok' => false,
                'error' => __('AI response did not contain valid JSON', 'ai-seo-autofix'),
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
            return array('ok' => false, 'error' => __('AI not configured', 'ai-seo-autofix'));
        }

        $issues = $this->db->get_recent_issues($limit);
        if (empty($issues)) {
            return array('ok' => true, 'skipped' => __('No issues', 'ai-seo-autofix'));
        }

        $auto_apply = isset($settings['ai_auto_apply']) && $settings['ai_auto_apply'] === '1';
        $processed = 0;
        $created = 0;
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
            $proposed = $this->propose_or_apply_llm_fix($issue, $result['analysis'], $auto_apply);
            if (!empty($proposed['created'])) {
                $created += 1;
            }
            if (!empty($proposed['applied'])) {
                $applied += 1;
            }
        }

        return array('ok' => true, 'processed' => $processed, 'created' => $created, 'applied' => $applied);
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
                    'notes_for_fix_engine' => __('No safe action identified.', 'ai-seo-autofix')
                ),
                'apply_mode' => 'NO_ACTION'
            ),
            'confidence' => 0.50,
            'explanation' => array(
                'roman_urdu' => __('The signal is ambiguous.', 'ai-seo-autofix'),
                'english' => __('Signal is ambiguous.', 'ai-seo-autofix')
            ),
            'rollback' => __('No changes applied; nothing to rollback.', 'ai-seo-autofix'),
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
            return array('ok' => false, 'error' => __('Missing fix engine', 'ai-seo-autofix'));
        }
        $fix_data = $this->extract_fix_from_analysis($analysis, isset($issue['url']) ? $issue['url'] : '');
        if (!$fix_data) {
            return array('ok' => false, 'error' => __('No valid fix', 'ai-seo-autofix'));
        }

        $fix_type = $fix_data['fix_type'];
        $action = $fix_data['action'];

        $result = $this->fix_engine->apply_fix_record(array(
            'fix_type' => $fix_type,
            'action_json' => AISEO_Utils::json_encode($action)
        ));

        if (empty($result['ok'])) {
            $error = isset($result['error']) ? $result['error'] : __('Apply failed', 'ai-seo-autofix');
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

        if ($this->fix_engine && method_exists($this->fix_engine, 'mark_issue_resolved')) {
            $this->fix_engine->mark_issue_resolved((int) $issue['id'], __('Fix applied.', 'ai-seo-autofix'));
        }

        return array('ok' => true);
    }

    private function propose_or_apply_llm_fix($issue, $analysis, $auto_apply) {
        $issue = $this->normalize_issue($issue);
        $issue_id = isset($issue['id']) ? (int) $issue['id'] : 0;
        $issue_url = isset($issue['url']) ? (string) $issue['url'] : '';
        if ($issue_id <= 0) {
            return array('created' => false, 'applied' => false);
        }

        $fix_data = $this->extract_fix_from_analysis($analysis, $issue_url);
        if (!$fix_data) {
            return array('created' => false, 'applied' => false);
        }

        $fix_type = $fix_data['fix_type'];
        if ($this->has_active_fix_record($issue_id, $fix_type)) {
            return array('created' => false, 'applied' => false, 'skipped' => __('Fix already exists', 'ai-seo-autofix'));
        }

        $apply_mode = isset($analysis['recommended']['apply_mode']) ? strtoupper((string) $analysis['recommended']['apply_mode']) : 'REQUIRES_APPROVAL';
        $can_auto_apply = !empty($auto_apply) && $apply_mode === 'AUTO_APPLY_SAFE';

        if ($can_auto_apply) {
            $applied = $this->apply_llm_fix_to_issue($issue, $analysis);
            if (!empty($applied['ok'])) {
                return array('created' => true, 'applied' => true);
            }
            return array('created' => false, 'applied' => false, 'error' => isset($applied['error']) ? $applied['error'] : __('Apply failed', 'ai-seo-autofix'));
        }

        $this->db->insert_fix($issue_id, $fix_type, $fix_data['action'], 'pending');
        return array('created' => true, 'applied' => false);
    }

    private function maybe_queue_fix_from_analysis($issue_id, $analysis, $issue_url) {
        $fix_data = $this->extract_fix_from_analysis($analysis, $issue_url);
        if (!$fix_data) {
            return false;
        }
        return $this->ensure_pending_fix((int) $issue_id, $fix_data['fix_type'], $fix_data['action']);
    }

    private function ensure_pending_fix($issue_id, $fix_type, $action) {
        $issue_id = (int) $issue_id;
        $fix_type = (string) $fix_type;
        if ($issue_id <= 0 || $fix_type === '' || !is_array($action) || empty($action)) {
            return false;
        }
        if ($this->has_active_fix_record($issue_id, $fix_type)) {
            return false;
        }
        $this->db->insert_fix($issue_id, $fix_type, $action, 'pending');
        return true;
    }

    private function has_active_fix_record($issue_id, $fix_type) {
        $issue_id = (int) $issue_id;
        $fix_type = (string) $fix_type;
        if ($issue_id <= 0 || $fix_type === '') {
            return false;
        }
        $statuses = array('pending', 'approved', 'applied');
        foreach ($statuses as $status) {
            $existing = $this->db->get_fix_for_issue_type($issue_id, $fix_type, $status);
            if (!empty($existing)) {
                return true;
            }
        }
        return false;
    }

    private function get_primary_gsc_property() {
        $settings = $this->get_settings();
        $property = isset($settings['gsc_primary_property']) ? trim((string) $settings['gsc_primary_property']) : '';
        if ($property !== '') {
            return $property;
        }
        return '';
    }

    private function get_top_gsc_pages($property, $limit = 8) {
        $property = (string) $property;
        $limit = max(1, (int) $limit);
        if ($property === '' || !$this->gsc || !method_exists($this->gsc, 'fetch_search_analytics')) {
            return array();
        }

        $window = AISEO_GSC_Client::reporting_window(28);
        $result = $this->gsc->fetch_search_analytics($property, array(
            'startDate' => $window['startDate'],
            'endDate' => $window['endDate'],
            'dimensions' => array('page'),
            'rowLimit' => $limit,
            'type' => 'web'
        ));
        if (empty($result['ok']) || empty($result['rows']) || !is_array($result['rows'])) {
            return array();
        }

        $pages = array();
        foreach ($result['rows'] as $row) {
            if (!is_array($row) || empty($row['keys'][0])) {
                continue;
            }
            $url = AISEO_Utils::normalize_url((string) $row['keys'][0]);
            if ($url === '') {
                continue;
            }
            $pages[$url] = array(
                'clicks' => isset($row['clicks']) ? (float) $row['clicks'] : 0.0,
                'impressions' => isset($row['impressions']) ? (float) $row['impressions'] : 0.0
            );
        }
        return $pages;
    }

    private function get_robots_scan_candidates($property, $limit = 50) {
        $limit = max(1, (int) $limit);
        $urls = array();

        $top_pages = $this->get_top_gsc_pages($property, $limit);
        if (!empty($top_pages)) {
            $urls = array_merge($urls, array_keys($top_pages));
        }

        foreach ($this->get_recent_post_urls($limit) as $url) {
            $urls[] = $url;
        }
        $urls[] = home_url('/');

        $normalized = array();
        foreach ($urls as $url) {
            $clean = AISEO_Utils::normalize_url((string) $url);
            if ($clean !== '') {
                $normalized[] = $clean;
            }
        }

        $normalized = array_values(array_unique($normalized));
        if (count($normalized) > $limit) {
            $normalized = array_slice($normalized, 0, $limit);
        }

        return $normalized;
    }

    private function get_recent_post_urls($limit = 10) {
        $posts = $this->get_recent_posts_for_checks($limit);
        $urls = array();
        foreach ($posts as $post) {
            $url = get_permalink((int) $post->ID);
            if ($url) {
                $urls[] = $url;
            }
        }
        return $urls;
    }

    private function get_recent_posts_for_checks($limit = 10) {
        $limit = max(1, (int) $limit);
        $args = array(
            'post_type' => array('post', 'page'),
            'post_status' => 'publish',
            'numberposts' => $limit,
            'orderby' => 'modified',
            'order' => 'DESC'
        );
        $posts = get_posts($args);
        return is_array($posts) ? $posts : array();
    }

    private function is_feed_url($url) {
        $url = AISEO_Utils::normalize_url((string) $url);
        if ($url === '') {
            return false;
        }
        $path = wp_parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? strtolower(rtrim($path, '/')) : '';
        if ($path === '') {
            return false;
        }
        $feed_endings = array('/feed', '/feed/atom', '/feed/rss', '/feed/rss2', '/feed/rdf');
        foreach ($feed_endings as $ending) {
            if (substr($path, -strlen($ending)) === $ending) {
                return true;
            }
        }
        return false;
    }

    private function get_feed_block_snippet() {
        return "add_action('template_redirect', function () {\n"
            . "    if (is_feed()) {\n"
            . "        // Option A: noindex via header\n"
            . "        header('X-Robots-Tag: noindex, follow', true);\n"
            . "        // Option B: redirect feeds to parent/home\n"
            . "        wp_redirect(home_url('/'), 301);\n"
            . "        exit;\n"
            . "    }\n"
            . "});";
    }

    private function detect_redirect_mismatch($url) {
        $url = AISEO_Utils::normalize_url((string) $url);
        if ($url === '') {
            return array();
        }

        $target = '';
        if (AISEO_Utils::external_requests_allowed()) {
            $resolved = $this->resolve_redirect_target($url);
            if (!empty($resolved['target'])) {
                $target = (string) $resolved['target'];
            }
        }

        $home = home_url('/');
        $base = $target !== '' ? $target : $home;

        $u = wp_parse_url($url);
        $b = wp_parse_url($base);
        if (!is_array($u) || !is_array($b)) {
            return array();
        }

        $mismatch = array();
        $u_scheme = isset($u['scheme']) ? strtolower((string) $u['scheme']) : '';
        $b_scheme = isset($b['scheme']) ? strtolower((string) $b['scheme']) : '';
        if ($u_scheme !== '' && $b_scheme !== '' && $u_scheme !== $b_scheme) {
            $mismatch['type'] = 'protocol';
        }

        $u_host = isset($u['host']) ? strtolower((string) $u['host']) : '';
        $b_host = isset($b['host']) ? strtolower((string) $b['host']) : '';
        if ($u_host !== '' && $b_host !== '' && $u_host !== $b_host) {
            $u_host_norm = preg_replace('/^www\./', '', $u_host);
            $b_host_norm = preg_replace('/^www\./', '', $b_host);
            if ($u_host_norm === $b_host_norm) {
                $mismatch['type'] = 'host';
            }
        }

        $u_path = isset($u['path']) ? rtrim((string) $u['path'], '/') : '';
        $b_path = isset($b['path']) ? rtrim((string) $b['path'], '/') : '';
        if ($u_path !== '' && $b_path !== '' && $u_path === $b_path && substr((string) $url, -1) !== substr((string) $base, -1)) {
            $mismatch['type'] = 'trailing_slash';
        }

        if (empty($mismatch['type'])) {
            return array();
        }

        $mismatch['url'] = $url;
        $mismatch['target'] = $target !== '' ? $target : $home;
        return $mismatch;
    }

    private function detect_hacked_url_spikes($limit = 200, $threshold = 150) {
        if (!$this->gsc || !method_exists($this->gsc, 'fetch_crawl_error_samples')) {
            return array('ok' => false, 'error' => __('Missing GSC client for crawl errors', 'ai-seo-autofix'));
        }
        $property = $this->get_primary_gsc_property();
        if ($property === '') {
            return array('ok' => false, 'error' => __('Missing GSC property', 'ai-seo-autofix'));
        }

        $samples = $this->gsc->fetch_crawl_error_samples($property, 'notFound', 'web');
        if (empty($samples['ok'])) {
            return array('ok' => false, 'error' => isset($samples['error']) ? $samples['error'] : __('Failed to fetch crawl errors', 'ai-seo-autofix'));
        }

        $items = isset($samples['items']) && is_array($samples['items']) ? $samples['items'] : array();
        if (empty($items)) {
            delete_transient('aiseo_security_alert');
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $keywords = array('viagra', 'cialis', 'levitra', 'kamagra', 'pharmacy', 'casino', 'poker', 'payday', 'loan', 'porn', 'xxx', 'sex');
        $regex_jp = '/[\x{3040}-\x{30ff}\x{4e00}-\x{9faf}]/u';
        $suspicious = 0;
        $samples_list = array();

        foreach ($items as $item) {
            $page_url = '';
            if (is_array($item)) {
                $page_url = isset($item['pageUrl']) ? (string) $item['pageUrl'] : (isset($item['url']) ? (string) $item['url'] : '');
            } elseif (is_object($item)) {
                if (method_exists($item, 'getPageUrl')) {
                    $page_url = (string) $item->getPageUrl();
                } elseif (isset($item->pageUrl)) {
                    $page_url = (string) $item->pageUrl;
                }
            }
            if ($page_url === '') {
                continue;
            }
            $path = strtolower((string) wp_parse_url($page_url, PHP_URL_PATH));
            $hit = false;
            foreach ($keywords as $kw) {
                if (strpos($path, $kw) !== false) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit && preg_match($regex_jp, $path)) {
                $hit = true;
            }
            if ($hit) {
                $suspicious += 1;
                if (count($samples_list) < 10) {
                    $samples_list[] = $page_url;
                }
            }
        }

        if ($suspicious >= (int) $threshold) {
            $alert_text = sprintf(/* translators: %d: number */ __('Potential Hacked Content Detected. %d+ suspicious URLs found. Please scan your site with Wordfence or Sucuri immediately.', 'ai-seo-autofix'), (int) $threshold);
            set_transient('aiseo_security_alert', array('ok' => false, 'message' => $alert_text, 'count' => $suspicious, 'samples' => $samples_list), 6 * HOUR_IN_SECONDS);

            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'SECURITY_HACKED_URLS',
                'severity' => 5,
                'url' => home_url('/'),
                'evidence' => array(
                    'source' => 'gsc_crawl_errors',
                    'suspicious_count' => $suspicious,
                    'samples' => $samples_list,
                    'human_explanation' => $alert_text
                ),
                'recommended_fix_type' => 'NO_ACTION',
                'status' => 'new'
            ));

            return array('ok' => true, 'checked' => count($items), 'issues' => $issue_id > 0 ? 1 : 0);
        }

        delete_transient('aiseo_security_alert');
        return array('ok' => true, 'checked' => count($items), 'issues' => 0);
    }

    public function ping_sitemap_and_flush() {
        $sitemap_url = $this->detect_sitemap_url();
        if ($sitemap_url === '') {
            return array('ok' => false, 'error' => __('Could not detect sitemap URL', 'ai-seo-autofix'));
        }
        flush_rewrite_rules();
        $ping_url = 'https://www.google.com/ping?sitemap=' . rawurlencode($sitemap_url);
        if (!AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External requests disabled; cannot ping Google.', 'ai-seo-autofix'), 'sitemap' => $sitemap_url);
        }
        $resp = wp_remote_get($ping_url, array('timeout' => 15));
        if (is_wp_error($resp)) {
            return array('ok' => false, 'error' => $resp->get_error_message(), 'sitemap' => $sitemap_url);
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        return array('ok' => $code >= 200 && $code < 300, 'http_code' => $code, 'sitemap' => $sitemap_url);
    }

    private function coverage_indicates_problem($coverage, $indexing_state, $page_fetch_state, $robots_state) {
        $coverage_l = strtolower(trim((string) $coverage));
        $indexing_l = strtolower(trim((string) $indexing_state));
        $fetch_l = strtolower(trim((string) $page_fetch_state));
        $robots_l = strtolower(trim((string) $robots_state));

        if ($coverage_l === '' && $indexing_l === '' && $fetch_l === '') {
            return false;
        }

        if ($coverage_l !== '') {
            $positive = (strpos($coverage_l, 'submitted and indexed') !== false);
            if (!$positive && strpos($coverage_l, 'indexed') !== false) {
                $has_issue_word = (
                    strpos($coverage_l, 'not indexed') !== false
                    || strpos($coverage_l, 'error') !== false
                    || strpos($coverage_l, 'blocked') !== false
                    || strpos($coverage_l, 'duplicate') !== false
                    || strpos($coverage_l, 'excluded') !== false
                    || strpos($coverage_l, 'alternate') !== false
                );
                $positive = !$has_issue_word;
            }
            if ($positive) {
                return false;
            }
        }

        if ($robots_l !== '' && strpos($robots_l, 'allowed') === false) {
            return true;
        }
        if ($indexing_l !== '' && strpos($indexing_l, 'allowed') === false) {
            return true;
        }
        if ($fetch_l !== '' && (strpos($fetch_l, 'success') === false && strpos($fetch_l, 'complete') === false)) {
            return true;
        }

        return $coverage_l !== '';
    }

    private function canonicals_conflict($google_canonical, $user_canonical) {
        $google_canonical = $this->normalize_comparable_url($google_canonical);
        $user_canonical = $this->normalize_comparable_url($user_canonical);
        if ($google_canonical === '' || $user_canonical === '') {
            return false;
        }
        return $google_canonical !== $user_canonical;
    }

    private function normalize_comparable_url($url) {
        $url = strtolower(trim((string) $url));
        if ($url === '') {
            return '';
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return untrailingslashit($url);
        }
        $host = $parts['host'];
        if (strpos($host, 'www.') === 0) {
            $host = substr($host, 4);
        }
        $path = isset($parts['path']) ? untrailingslashit($parts['path']) : '';
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        return 'https://' . $host . $path . $query;
    }

    private function expected_ctr_for_position($position) {
        $position = (float) $position;
        if ($position <= 1) {
            return 0.28;
        }
        if ($position <= 2) {
            return 0.15;
        }
        if ($position <= 3) {
            return 0.11;
        }
        if ($position <= 4) {
            return 0.08;
        }
        if ($position <= 5) {
            return 0.06;
        }
        if ($position <= 6) {
            return 0.045;
        }
        if ($position <= 7) {
            return 0.035;
        }
        if ($position <= 8) {
            return 0.028;
        }
        if ($position <= 10) {
            return 0.02;
        }
        return 0.01;
    }

    private function map_coverage_to_subtype($coverage) {
        $coverage = strtolower((string) $coverage);
        if (strpos($coverage, '404') !== false || strpos($coverage, 'not found') !== false || strpos($coverage, 'error') !== false) {
            return 'error';
        }
        if (
            strpos($coverage, 'not indexed') !== false
            || strpos($coverage, 'excluded') !== false
            || strpos($coverage, 'blocked') !== false
            || strpos($coverage, 'duplicate') !== false
            || strpos($coverage, 'alternate') !== false
        ) {
            return 'excluded';
        }
        return '';
    }

    private function map_http_status_from_inspection($coverage, $page_fetch_state) {
        $combined = strtolower((string) $coverage . ' ' . (string) $page_fetch_state);
        if (strpos($combined, '404') !== false || strpos($combined, 'not found') !== false) {
            return 404;
        }
        if (strpos($combined, '403') !== false || strpos($combined, 'forbidden') !== false) {
            return 403;
        }
        if (strpos($combined, '401') !== false || strpos($combined, 'unauthorized') !== false) {
            return 401;
        }
        if (strpos($combined, 'server error') !== false || strpos($combined, '5xx') !== false) {
            return 500;
        }
        return 0;
    }

    private function normalize_coverage_analysis($analysis, $coverage, $indexing_state, $page_fetch_state) {
        if (!is_array($analysis)) {
            $analysis = $this->empty_result('');
        }

        $coverage_l = strtolower((string) $coverage);
        $indexing_l = strtolower((string) $indexing_state);
        $fetch_l = strtolower((string) $page_fetch_state);
        $issue_type = isset($analysis['issue_type']) ? (string) $analysis['issue_type'] : 'OTHER';

        if ($issue_type !== 'OTHER') {
            return $analysis;
        }

        if (strpos($coverage_l, 'crawled') !== false && strpos($coverage_l, 'not indexed') !== false) {
            $analysis['issue_type'] = 'GSC_EXCLUDED_CRAWLED_NOT_INDEXED';
            $analysis['severity'] = 4;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('Google crawled the page but did not index it. Improve content uniqueness and internal links.', 'ai-seo-autofix'),
                'roman_urdu' => __('Google crawled the page but did not index it. Improve content quality and internal links.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'redirect error') !== false) {
            $analysis['issue_type'] = 'GSC_REDIRECT_MISMATCH';
            $analysis['severity'] = 4;
            $analysis['recommended']['primary_fix_type'] = 'GLOBAL_SITE_HEALTH';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('Redirect error detected. Normalize protocol/host/trailing slash.', 'ai-seo-autofix'),
                'roman_urdu' => __('A redirect error was detected. Make protocol, host, and trailing slash consistent.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'discovered') !== false && strpos($coverage_l, 'not indexed') !== false) {
            $analysis['issue_type'] = 'GSC_DISCOVERED_NOT_INDEXED';
            $analysis['severity'] = 3;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('Google discovered the URL but has not indexed it yet. Improve internal links and content quality.', 'ai-seo-autofix'),
                'roman_urdu' => __('Google discovered the URL but has not indexed it. Improve internal links and content quality.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'redirect') !== false) {
            $analysis['issue_type'] = 'GSC_PAGE_WITH_REDIRECT';
            $analysis['severity'] = 2;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('The URL redirects. Update internal links and sitemap to the final URL.', 'ai-seo-autofix'),
                'roman_urdu' => __('The URL redirects. Update internal links and the sitemap to the final URL.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'soft 404') !== false) {
            $analysis['issue_type'] = 'GSC_SOFT_404';
            $analysis['severity'] = 3;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('Soft 404 indicates thin content or a missing page. Add content or redirect to a relevant page.', 'ai-seo-autofix'),
                'roman_urdu' => __('A soft 404 means the content is thin or missing. Add content or redirect to a relevant page.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'server error') !== false || (strpos($fetch_l, 'server error') !== false)) {
            $analysis['issue_type'] = 'GSC_SERVER_ERROR';
            $analysis['severity'] = 5;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('Server error (5xx) reported. Fix server or PHP errors first.', 'ai-seo-autofix'),
                'roman_urdu' => __('A server error (5xx) was reported. Fix server or PHP errors first.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'alternate') !== false && strpos($coverage_l, 'canonical') !== false) {
            $analysis['issue_type'] = 'GSC_ALTERNATE_CANONICAL';
            $analysis['severity'] = 1;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'NO_ACTION';
            $analysis['explanation'] = array(
                'english' => __('Alternate page with proper canonical is expected. Keep internal links on the canonical URL.', 'ai-seo-autofix'),
                'roman_urdu' => __('This is an alternate page with a proper canonical. Keep internal links on the canonical URL.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'blocked') !== false || strpos($fetch_l, 'blocked') !== false || strpos($indexing_l, 'blocked') !== false) {
            $analysis['issue_type'] = 'ROBOTS_TXT_BLOCKED';
            $analysis['severity'] = 4;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('The page is blocked by the robots policy.', 'ai-seo-autofix'),
                'roman_urdu' => __('The page is blocked by the robots policy.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'not found') !== false || strpos($coverage_l, '404') !== false || strpos($fetch_l, 'not found') !== false) {
            $analysis['issue_type'] = 'GSC_404';
            $analysis['severity'] = 4;
            $analysis['recommended']['primary_fix_type'] = 'REDIRECT_301';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            return $analysis;
        }

        if (strpos($indexing_l, 'noindex') !== false) {
            $target_url = '';
            if (isset($analysis['recommended']['action']['target_url'])) {
                $target_url = (string) $analysis['recommended']['action']['target_url'];
            }
            if (AISEO_Utils::should_stay_noindex(0, $target_url)) {
                $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
                $analysis['recommended']['apply_mode'] = 'NO_ACTION';
                return $analysis;
            }
            $analysis['issue_type'] = 'ACCIDENTAL_NOINDEX';
            $analysis['severity'] = 3;
            $analysis['recommended']['primary_fix_type'] = 'NOINDEX_TO_INDEX';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            return $analysis;
        }

        if (strpos($coverage_l, 'duplicate') !== false || strpos($coverage_l, 'canonical') !== false) {
            $analysis['issue_type'] = 'CANONICAL_MISMATCH';
            $analysis['severity'] = 3;
            $analysis['recommended']['primary_fix_type'] = 'CANONICAL_OVERRIDE';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            return $analysis;
        }

        if (strpos($coverage_l, 'not indexed') !== false) {
            $analysis['issue_type'] = 'GSC_NOT_INDEXED_GENERIC';
            $analysis['severity'] = 3;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => __('The page is not in the Google index. Review technical signals and content quality.', 'ai-seo-autofix'),
                'roman_urdu' => __('The page is not being indexed. Improve technical checks and content quality.', 'ai-seo-autofix')
            );
            return $analysis;
        }

        return $analysis;
    }

    private function build_wp_context($url) {
        $url = AISEO_Utils::normalize_url((string) $url);
        $post_id = AISEO_Utils::url_to_post_id($url);
        $exists = $post_id > 0;
        $context = array(
            'url' => $url,
            'http_status' => $exists ? 200 : AISEO_Utils::remote_status($url),
            'exists_in_wp' => $exists,
            'post_id' => $post_id,
            'canonical_current' => $exists ? get_permalink($post_id) : $url,
            'robots_meta_current' => array(),
            'is_indexable_intent' => 'unknown',
            'possible_replacements' => array(),
            'content_word_count' => 0
        );

        if ($exists) {
            $post = get_post($post_id);
            if ($post && $post->post_status === 'publish') {
                $indexable_types = array('post', 'page', 'product');
                $context['is_indexable_intent'] = in_array($post->post_type, $indexable_types, true) ? 'index' : 'noindex';
            }
            if (AISEO_Utils::should_stay_noindex($post_id, $url)) {
                $context['is_indexable_intent'] = 'noindex';
            }
            $canonical_override = '';
            if (AISEO_Utils::is_yoast_active()) {
                $canonical_override = $this->get_yoast_meta_value($post_id, 'canonical');
            }
            if (is_string($canonical_override) && trim($canonical_override) !== '') {
                $context['canonical_current'] = trim($canonical_override);
            } else {
                $context['canonical_current'] = get_permalink($post_id);
            }
            $content = (string) get_post_field('post_content', $post_id);
            $context['content_word_count'] = (int) str_word_count(wp_strip_all_tags($content));
            if (AISEO_Utils::is_yoast_active()) {
                $noindex = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);
                if ((string) $noindex === '1') {
                    $context['robots_meta_current'][] = 'noindex';
                } else {
                    $context['robots_meta_current'][] = 'index';
                }
            }
            return $context;
        }

        $path = wp_parse_url($url, PHP_URL_PATH);
        $slug = is_string($path) ? basename(trim($path, '/')) : '';
        if ($slug !== '') {
            $best = $this->find_best_redirect_candidate($url);
            if (!empty($best['url']) && !empty($best['similarity'])) {
                $context['possible_replacements'][] = array(
                    'url' => (string) $best['url'],
                    'similarity' => (float) $best['similarity']
                );
            }
        }

        return $context;
    }

    private function classify_url_variant($url) {
        $url = (string) $url;
        $parts = wp_parse_url($url);
        $query = isset($parts['query']) ? (string) $parts['query'] : '';
        $path = isset($parts['path']) ? (string) $parts['path'] : '';

        $signals = array();
        if ($query !== '') {
            $signals[] = 'params';
            $params = array();
            parse_str($query, $params);
            $tracking_keys = array('gclid', 'fbclid', 'msclkid', 'yclid', 'igshid', 'ref', 'refid', 'ref_id', 'source', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content');
            $mobile_keys = array('m', 'mobile');
            $amp_keys = array('amp', 'amphtml');
            $pagination_keys = array('page', 'paged', 'p');
            $filter_keys = array('sort', 'orderby', 'order', 'filter', 'filters', 'color', 'size', 'price', 'min_price', 'max_price', 'attribute', 'variation_id');

            foreach ($params as $key => $value) {
                $key = strtolower((string) $key);
                if ($key === '') {
                    continue;
                }
                if (strpos($key, 'utm_') === 0 || in_array($key, $tracking_keys, true)) {
                    $signals[] = 'tracking';
                }
                if (in_array($key, $mobile_keys, true)) {
                    $signals[] = 'mobile';
                }
                if (in_array($key, $amp_keys, true)) {
                    $signals[] = 'amp';
                }
                if (in_array($key, $pagination_keys, true)) {
                    $signals[] = 'pagination';
                }
                if (in_array($key, $filter_keys, true)) {
                    $signals[] = 'filters';
                }
            }
        }

        if ($path !== '') {
            if (preg_match('~/(amp|amphtml)/?$~i', $path)) {
                $signals[] = 'amp';
            }
            if (preg_match('~/page/\\d+/?$~i', $path)) {
                $signals[] = 'pagination';
            }
        }

        $signals = array_values(array_unique($signals));
        return array(
            'is_variant' => !empty($signals),
            'signals' => $signals,
            'label' => !empty($signals) ? implode(', ', $signals) : ''
        );
    }

    private function is_internal_canonical_url($url) {
        $url = (string) $url;
        if ($url === '') {
            return false;
        }
        $host = AISEO_Utils::get_domain($url);
        if ($host === '') {
            return false;
        }
        return AISEO_Utils::host_matches_domain($host, AISEO_Utils::site_domain());
    }

    private function is_safe_canonical_redirect_variant($variant) {
        if (empty($variant) || empty($variant['is_variant'])) {
            return false;
        }
        $signals = isset($variant['signals']) && is_array($variant['signals']) ? $variant['signals'] : array();
        if (empty($signals)) {
            return false;
        }
        if (!empty(array_intersect($signals, array('pagination', 'filters')))) {
            return false;
        }
        $safe = array_intersect($signals, array('tracking', 'amp', 'mobile'));
        return !empty($safe);
    }

    private function resolve_redirect_target($url) {
        $url = AISEO_Utils::normalize_url((string) $url);
        if ($url === '') {
            return array('ok' => false, 'error' => __('Missing URL', 'ai-seo-autofix'));
        }
        if (!AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External requests disabled', 'ai-seo-autofix'));
        }

        $response = wp_remote_head($url, array(
            'timeout' => 8,
            'redirection' => 0,
            'user-agent' => 'AISEO-AutoFix/0.1'
        ));
        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $location = wp_remote_retrieve_header($response, 'location');
        if (is_array($location)) {
            $location = reset($location);
        }
        $location = is_string($location) ? trim($location) : '';
        if ($location !== '' && strpos($location, 'http') !== 0) {
            $location = home_url($location);
        }
        $ok = ($code >= 300 && $code < 400 && $location !== '');
        return array(
            'ok' => $ok,
            'code' => $code,
            'target' => $location
        );
    }

    private function find_best_redirect_candidate($missing_url) {
        $missing_url = AISEO_Utils::normalize_url((string) $missing_url);
        if ($missing_url === '') {
            return array();
        }
        $path = wp_parse_url($missing_url, PHP_URL_PATH);
        $slug = sanitize_title((string) basename(trim((string) $path, '/')));
        if ($slug === '') {
            return array();
        }

        $candidate_ids = array();
        $exact = get_posts(array(
            'name' => $slug,
            'post_type' => array('post', 'page', 'product'),
            'post_status' => 'publish',
            'numberposts' => 5,
            'fields' => 'ids'
        ));
        foreach ((array) $exact as $id) {
            $candidate_ids[] = (int) $id;
        }

        $search = get_posts(array(
            'post_type' => array('post', 'page', 'product'),
            'post_status' => 'publish',
            'numberposts' => 20,
            's' => str_replace('-', ' ', $slug),
            'fields' => 'ids'
        ));
        foreach ((array) $search as $id) {
            $candidate_ids[] = (int) $id;
        }

        $candidate_ids = array_values(array_unique(array_filter($candidate_ids)));
        if (empty($candidate_ids)) {
            return array();
        }

        $best = array('url' => '', 'similarity' => 0.0);
        foreach ($candidate_ids as $id) {
            $candidate_url = get_permalink($id);
            if (!$candidate_url) {
                continue;
            }
            $candidate_slug = sanitize_title((string) get_post_field('post_name', $id));
            similar_text($slug, $candidate_slug, $slug_pct);
            $score = ((float) $slug_pct) / 100;

            $title = strtolower((string) get_the_title($id));
            if ($title !== '' && strpos($title, str_replace('-', ' ', $slug)) !== false) {
                $score += 0.05;
            }
            if ($score > 1) {
                $score = 1.0;
            }
            if ($score > $best['similarity']) {
                $best = array(
                    'url' => $candidate_url,
                    'similarity' => $score
                );
            }
        }

        return $best;
    }

    private function run_anchor_text_detection($posts) {
        $issues = 0;
        $checked = 0;

        foreach ((array) $posts as $post) {
            $post_id = (int) $post->ID;
            $post_url = get_permalink($post_id);
            $content = isset($post->post_content) ? (string) $post->post_content : '';
            if ($post_id <= 0 || !$post_url || $content === '') {
                continue;
            }

            preg_match_all('~<a\b[^>]*href\s*=\s*([\'"])(.*?)\1[^>]*>(.*?)</a>~is', $content, $matches, PREG_SET_ORDER);
            if (empty($matches)) {
                $this->resolve_issue_if_open('LINKS_NO_ANCHOR_TEXT', $post_url);
                continue;
            }

            $problem_links = 0;
            $scanned_links = 0;
            $samples = array();

            foreach ($matches as $match) {
                if (!isset($match[2])) {
                    continue;
                }
                $href = trim(html_entity_decode((string) $match[2], ENT_QUOTES, 'UTF-8'));
                if ($href === '' || !$this->is_crawlable_anchor_href($href)) {
                    continue;
                }

                $scanned_links += 1;
                $checked += 1;

                $anchor_text = isset($match[3]) ? (string) $match[3] : '';
                $anchor_text = html_entity_decode(wp_strip_all_tags($anchor_text), ENT_QUOTES, 'UTF-8');
                $anchor_text = trim((string) preg_replace('/\s+/', ' ', $anchor_text));

                $reason = '';
                if ($anchor_text === '') {
                    $reason = 'empty_anchor_text';
                } else {
                    $normalized_anchor = $this->normalize_anchor_compare_value($anchor_text);
                    $normalized_href = $this->normalize_anchor_compare_value($href);
                    $looks_like_url = preg_match('/^(https?:\/\/|www\.|[a-z0-9.-]+\.[a-z]{2,})(\/\S*)?$/i', $anchor_text) === 1;
                    $has_word_chars = preg_match('/[\p{L}\p{N}]/u', $anchor_text) === 1;

                    if ($normalized_anchor !== '' && $normalized_href !== '' && ($normalized_anchor === $normalized_href || $looks_like_url)) {
                        $reason = 'naked_anchor_text';
                    } elseif (!$has_word_chars) {
                        $reason = 'special_chars_only';
                    }
                }

                if ($reason === '') {
                    continue;
                }

                $problem_links += 1;
                if (count($samples) < 5) {
                    $samples[] = array(
                        'href' => $href,
                        'anchor_text' => $anchor_text,
                        'reason' => $reason
                    );
                }
            }

            if ($problem_links <= 0) {
                $this->resolve_issue_if_open('LINKS_NO_ANCHOR_TEXT', $post_url);
                continue;
            }

            $severity = $problem_links >= 3 ? 3 : 2;
            $impact_score = $this->estimate_impact_score($severity, 'LINKS_NO_ANCHOR_TEXT', $post_url, 0, 0);

            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'LINKS_NO_ANCHOR_TEXT',
                'severity' => $severity,
                'url' => $post_url,
                'evidence' => array(
                    'source' => 'anchor_text_detector',
                    'post_id' => $post_id,
                    'problem_links' => $problem_links,
                    'scanned_links' => $scanned_links,
                    'sample_links' => $samples,
                    'about_issue' => __('The issue is triggered when a link has empty anchor text, uses a naked URL, or contains only special characters. This weakens crawl context and makes the destination harder to understand.', 'ai-seo-autofix'),
                    'ai_search_impact' => __('AI search engines map relationships between pages. Missing anchor text can weaken those links in the knowledge graph and reduce related-page discovery in AI answers.', 'ai-seo-autofix'),
                    'how_to_fix' => __('Use short, descriptive anchor text that explains what the destination page is about. Replace empty or raw-URL anchors with meaningful text.', 'ai-seo-autofix'),
                    'category' => __('Links, Crawlability, AI Search', 'ai-seo-autofix'),
                    'learn_more_url' => 'https://developers.google.com/search/docs/crawling-indexing/links-crawlable#anchor-text-placement',
                    'project_note' => __('Work on the project with co-workers and keep everything organized', 'ai-seo-autofix'),
                    'impact_score' => $impact_score,
                    'human_explanation' => __('Links with empty, naked, or symbol-only anchor text were detected. Add descriptive anchor text so users and search engines can understand each target page.', 'ai-seo-autofix')
                ),
                'recommended_fix_type' => 'NO_ACTION',
                'status' => 'new'
            ));
            if ($issue_id > 0) {
                $issues += 1;
            }
        }

        return array('checked' => $checked, 'issues' => $issues);
    }

    private function is_crawlable_anchor_href($href) {
        $href = trim((string) $href);
        if ($href === '') {
            return false;
        }

        $lower = strtolower($href);
        if (
            strpos($lower, 'javascript:') === 0
            || strpos($lower, 'mailto:') === 0
            || strpos($lower, 'tel:') === 0
            || strpos($lower, 'sms:') === 0
            || strpos($href, '#') === 0
        ) {
            return false;
        }
        return true;
    }

    private function normalize_anchor_compare_value($value) {
        $value = html_entity_decode((string) $value, ENT_QUOTES, 'UTF-8');
        $value = wp_strip_all_tags($value);
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        if (strpos($value, '/') === 0) {
            $relative = preg_replace('/[#?].*$/', '', $value);
            return rtrim((string) $relative, '/');
        }

        if (strpos($value, '//') === 0) {
            $value = 'https:' . $value;
        } elseif (strpos($value, 'www.') === 0) {
            $value = 'https://' . $value;
        }

        $parsed = wp_parse_url($value);
        if (is_array($parsed) && !empty($parsed['host'])) {
            $host = strtolower((string) $parsed['host']);
            $host = preg_replace('/^www\./', '', $host);
            $path = isset($parsed['path']) ? strtolower((string) $parsed['path']) : '/';
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
            return $host . $path;
        }

        $value = preg_replace('/[#?].*$/', '', $value);
        return rtrim((string) $value, '/');
    }

    private function run_image_alt_detection($posts) {
        $issues = 0;
        $checked = 0;
        $seen = array();

        foreach ((array) $posts as $post) {
            $post_id = (int) $post->ID;
            $post_url = get_permalink($post_id);
            $content = isset($post->post_content) ? (string) $post->post_content : '';
            if ($post_id <= 0 || $content === '') {
                continue;
            }

            preg_match_all('/<img\s+[^>]*>/i', $content, $matches);
            $img_tags = isset($matches[0]) ? $matches[0] : array();
            foreach ((array) $img_tags as $tag) {
                $checked += 1;
                $has_alt = preg_match('/\balt\s*=\s*([\'"])(.*?)\1/i', $tag, $alt_match);
                $alt_val = $has_alt ? trim((string) $alt_match[2]) : '';
                $attachment_id = 0;
                if (preg_match('/wp-image-([0-9]+)/i', $tag, $id_match)) {
                    $attachment_id = (int) $id_match[1];
                }
                if ($attachment_id <= 0 && preg_match('/\bsrc\s*=\s*([\'"])(.*?)\1/i', $tag, $src_match)) {
                    $src = esc_url_raw((string) $src_match[2]);
                    if ($src !== '') {
                        $attachment_id = (int) attachment_url_to_postid($src);
                    }
                }
                if ($alt_val !== '') {
                    if ($attachment_id > 0) {
                        $issue_url = wp_get_attachment_url($attachment_id);
                        if ($issue_url) {
                            $this->resolve_issue_if_open('IMAGE_ALT_MISSING', $issue_url);
                        }
                    }
                    continue;
                }
                if ($attachment_id <= 0 || isset($seen[$attachment_id])) {
                    continue;
                }
                $seen[$attachment_id] = true;

                $current_alt = trim((string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true));
                if ($current_alt !== '') {
                    continue;
                }

                $filename = pathinfo((string) wp_get_attachment_url($attachment_id), PATHINFO_FILENAME);
                $fallback = trim(str_replace(array('-', '_'), ' ', (string) $filename));
                $suggested_alt = $this->truncate_chars(trim($post->post_title . ' ' . $fallback), 120);
                if ($suggested_alt === '') {
                    $suggested_alt = $this->truncate_chars((string) $post->post_title, 80);
                }
                if ($suggested_alt === '') {
                    continue;
                }

                $impact_score = $this->estimate_impact_score(2, 'IMAGE_ALT_MISSING', $post_url, 0, 0);
                $issue_url = wp_get_attachment_url($attachment_id);
                if (!$issue_url) {
                    $issue_url = $post_url;
                }
                $issue_id = (int) $this->db->upsert_open_issue(array(
                    'snapshot_id' => 0,
                    'issue_type' => 'IMAGE_ALT_MISSING',
                    'severity' => 2,
                    'url' => $issue_url,
                    'evidence' => array(
                        'source' => 'image_alt_detector',
                        'post_id' => $post_id,
                        'attachment_id' => $attachment_id,
                        'suggested_alt' => $suggested_alt,
                        'impact_score' => $impact_score,
                        'human_explanation' => __('Image alt text is missing. Add accessible, descriptive alt text.', 'ai-seo-autofix')
                    ),
                    'recommended_fix_type' => 'IMAGE_ALT_UPDATE',
                    'status' => 'new'
                ));
                if ($issue_id <= 0) {
                    continue;
                }

                $issues += 1;
                $this->ensure_pending_fix(
                    $issue_id,
                    'IMAGE_ALT_UPDATE',
                    array(
                        'target_url' => $issue_url,
                        'post_id' => $post_id,
                        'attachment_id' => $attachment_id,
                        'image_alt' => $suggested_alt,
                        'notes_for_fix_engine' => __('Generated image ALT suggestion.', 'ai-seo-autofix')
                    )
                );
            }
        }

        return array('checked' => $checked, 'issues' => $issues);
    }

    private function post_has_schema_type($post_id, $types) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return false;
        }
        $types = array_map('strtolower', (array) $types);

        $raw = get_post_meta($post_id, '_aiseo_schema_jsonld', true);
        if (is_string($raw) && trim($raw) !== '') {
            $data = AISEO_Utils::json_decode($raw);
            $found = $this->extract_schema_types($data);
            if (!empty(array_intersect($types, $found))) {
                return true;
            }
        }

        $url = get_permalink($post_id);
        if (!$url) {
            return false;
        }
        $fix_types = array('SCHEMA_JSONLD', 'SCHEMA_PRODUCT', 'SCHEMA_LOCALBIZ');
        foreach ($fix_types as $fix_type) {
            $fix = $this->db->get_fix_for_url($url, $fix_type);
            if (!$fix) {
                continue;
            }
            $action = AISEO_Utils::json_decode($fix->action_json);
            $schema = isset($action['schema_jsonld']) ? $action['schema_jsonld'] : array();
            if (is_string($schema)) {
                $schema = AISEO_Utils::json_decode($schema);
            }
            $found = $this->extract_schema_types($schema);
            if (!empty(array_intersect($types, $found))) {
                return true;
            }
        }

        return false;
    }

    private function extract_schema_types($schema) {
        $found = array();
        if (!is_array($schema)) {
            return $found;
        }

        if (isset($schema['@type']) && is_string($schema['@type'])) {
            $found[] = strtolower($schema['@type']);
        }
        if (isset($schema['@graph']) && is_array($schema['@graph'])) {
            foreach ($schema['@graph'] as $item) {
                if (is_array($item) && isset($item['@type']) && is_string($item['@type'])) {
                    $found[] = strtolower($item['@type']);
                }
            }
        }
        if (isset($schema[0]) && is_array($schema)) {
            foreach ($schema as $item) {
                if (is_array($item) && isset($item['@type']) && is_string($item['@type'])) {
                    $found[] = strtolower($item['@type']);
                }
            }
        }
        return array_values(array_unique($found));
    }

    private function build_product_schema($post, $settings) {
        $post_id = (int) $post->ID;
        $url = get_permalink($post_id);
        if (!$url) {
            return array();
        }

        $title = wp_strip_all_tags((string) $post->post_title);
        $desc = trim((string) $post->post_excerpt);
        if ($desc === '') {
            $desc = wp_trim_words(wp_strip_all_tags((string) $post->post_content), 45, '');
        }
        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $title,
            'description' => $this->truncate_chars($desc, 400),
            'url' => $url
        );

        if (has_post_thumbnail($post_id)) {
            $img = wp_get_attachment_image_url(get_post_thumbnail_id($post_id), 'full');
            if ($img) {
                $schema['image'] = $img;
            }
        }

        $brand = '';
        $mpn = '';
        $material = '';
        $color = '';
        $currency = 'USD';
        if (function_exists('get_woocommerce_currency')) {
            $currency = (string) get_woocommerce_currency();
        } elseif (function_exists('get_option')) {
            $wc_currency = (string) get_option('woocommerce_currency', 'USD');
            if ($wc_currency !== '') {
                $currency = $wc_currency;
            }
        }
        $price = '';
        $availability = 'https://schema.org/InStock';
        $sku = get_post_meta($post_id, '_sku', true);

        if (function_exists('wc_get_product')) {
            $wc_product = wc_get_product($post_id);
            if ($wc_product) {
                $price = (string) $wc_product->get_price();
                $sku_wc = (string) $wc_product->get_sku();
                if ($sku_wc !== '') {
                    $sku = $sku_wc;
                }
                $availability = $wc_product->is_in_stock() ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock';
                $brand = (string) $wc_product->get_attribute('pa_brand');
                $material = (string) $wc_product->get_attribute('pa_material');
                $color = (string) $wc_product->get_attribute('pa_color');
            }
        }

        $brand_meta = get_post_meta($post_id, '_brand', true);
        if ($brand === '' && is_string($brand_meta)) {
            $brand = $brand_meta;
        }
        $mpn_meta = get_post_meta($post_id, '_mpn', true);
        if (is_string($mpn_meta)) {
            $mpn = trim($mpn_meta);
        }

        if (is_string($sku) && trim($sku) !== '') {
            $schema['sku'] = trim($sku);
        }
        if ($brand !== '') {
            $schema['brand'] = array(
                '@type' => 'Brand',
                'name' => trim($brand)
            );
        }
        if ($mpn !== '') {
            $schema['mpn'] = $mpn;
        }

        $additional = array();
        if (trim($material) !== '') {
            $additional[] = array('@type' => 'PropertyValue', 'name' => 'Material', 'value' => trim($material));
        }
        if (trim($color) !== '') {
            $additional[] = array('@type' => 'PropertyValue', 'name' => 'Color', 'value' => trim($color));
        }
        if (!empty($additional)) {
            $schema['additionalProperty'] = $additional;
        }

        if ($price !== '' && is_numeric($price)) {
            $schema['offers'] = array(
                '@type' => 'Offer',
                'url' => $url,
                'priceCurrency' => strtoupper((string) $currency !== '' ? (string) $currency : 'USD'),
                'price' => (string) $price,
                'availability' => $availability
            );
        }

        return $schema;
    }

    private function get_localbiz_target_posts($settings) {
        $targets = array();
        $seen = array();

        $front_id = (int) get_option('page_on_front');
        if ($front_id > 0 && get_post_status($front_id) === 'publish') {
            $targets[] = array(
                'post_id' => $front_id,
                'url' => get_permalink($front_id)
            );
            $seen[$front_id] = true;
        }

        $slug = isset($settings['localbiz_contact_slug']) ? sanitize_title((string) $settings['localbiz_contact_slug']) : 'contact';
        if ($slug === '') {
            $slug = 'contact';
        }
        $contact = get_page_by_path($slug, OBJECT, 'page');
        if ($contact && !empty($contact->ID) && get_post_status((int) $contact->ID) === 'publish' && !isset($seen[(int) $contact->ID])) {
            $targets[] = array(
                'post_id' => (int) $contact->ID,
                'url' => get_permalink((int) $contact->ID)
            );
            $seen[(int) $contact->ID] = true;
        }

        return $targets;
    }

    private function build_localbusiness_schema($settings, $target_url) {
        $name = trim((string) (isset($settings['localbiz_name']) ? $settings['localbiz_name'] : get_bloginfo('name')));
        $phone = trim((string) (isset($settings['localbiz_phone']) ? $settings['localbiz_phone'] : ''));
        $street = trim((string) (isset($settings['localbiz_street']) ? $settings['localbiz_street'] : ''));
        $city = trim((string) (isset($settings['localbiz_city']) ? $settings['localbiz_city'] : ''));
        $region = trim((string) (isset($settings['localbiz_region']) ? $settings['localbiz_region'] : ''));
        $postal = trim((string) (isset($settings['localbiz_postal_code']) ? $settings['localbiz_postal_code'] : ''));
        $country = strtoupper(trim((string) (isset($settings['localbiz_country']) ? $settings['localbiz_country'] : '')));
        $hours = trim((string) (isset($settings['localbiz_opening_hours']) ? $settings['localbiz_opening_hours'] : ''));
        $price_range = trim((string) (isset($settings['localbiz_price_range']) ? $settings['localbiz_price_range'] : ''));
        $lat = trim((string) (isset($settings['localbiz_latitude']) ? $settings['localbiz_latitude'] : ''));
        $lng = trim((string) (isset($settings['localbiz_longitude']) ? $settings['localbiz_longitude'] : ''));

        $missing = array();
        if ($name === '') {
            $missing[] = 'business_name';
        }
        if ($phone === '') {
            $missing[] = 'phone';
        }
        if ($street === '') {
            $missing[] = 'street_address';
        }
        if ($city === '') {
            $missing[] = 'city';
        }
        if ($country === '') {
            $missing[] = 'country';
        }
        if (!empty($missing)) {
            return array('schema' => array(), 'missing_fields' => $missing);
        }

        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            'name' => $name,
            'url' => $target_url,
            'telephone' => $phone,
            'address' => array(
                '@type' => 'PostalAddress',
                'streetAddress' => $street,
                'addressLocality' => $city,
                'addressRegion' => $region,
                'postalCode' => $postal,
                'addressCountry' => $country
            )
        );
        if ($hours !== '') {
            $schema['openingHours'] = $hours;
        }
        if ($price_range !== '') {
            $schema['priceRange'] = $price_range;
        }
        if ($lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng)) {
            $schema['geo'] = array(
                '@type' => 'GeoCoordinates',
                'latitude' => (float) $lat,
                'longitude' => (float) $lng
            );
        }

        return array('schema' => $schema, 'missing_fields' => array());
    }

    private function is_gsc_write_scope_error($error_text) {
        $text = strtolower((string) $error_text);
        if ($text === '') {
            return false;
        }
        return (
            strpos($text, 'insufficient') !== false
            || strpos($text, 'permission') !== false
            || strpos($text, 'forbidden') !== false
            || strpos($text, 'http 403') !== false
            || strpos($text, 'scope') !== false
        );
    }

    private function estimate_impact_score($severity, $issue_type, $url, $clicks = 0.0, $impressions = 0.0) {
        $severity = max(1, min(5, (int) $severity));
        $score = $severity * 18;
        $issue_type = strtoupper((string) $issue_type);

        if (in_array($issue_type, array('GSC_EXCLUDED_CRAWLED_NOT_INDEXED', 'GSC_DISCOVERED_NOT_INDEXED', 'ACCIDENTAL_NOINDEX', 'GSC_404', 'GSC_SOFT_404', 'GSC_SERVER_ERROR', 'SITEMAP_SUBMIT_ERROR'), true)) {
            $score += 22;
        } elseif (in_array($issue_type, array('CWV_LCP_HIGH', 'CWV_CLS_HIGH', 'CANONICAL_MISMATCH', 'GSC_REDIRECT_MISMATCH', 'SITEMAP_FETCH_FAILED', 'SECURITY_HACKED_URLS'), true)) {
            $score += 14;
        } elseif (in_array($issue_type, array('SCHEMA_MISSING_ARTICLE', 'SCHEMA_MISSING_FAQ', 'SCHEMA_PRODUCT_MISSING', 'SCHEMA_LOCALBIZ_MISSING', 'META_MISSING_OR_WEAK', 'IMAGE_ALT_MISSING', 'LINKS_NO_ANCHOR_TEXT'), true)) {
            $score += 10;
        }

        $score += min(25, (int) round(((float) $clicks * 2.0) + ((float) $impressions / 50.0)));
        $path = wp_parse_url((string) $url, PHP_URL_PATH);
        if ($path === '/' || $path === '' || $url === home_url('/') || $url === home_url()) {
            $score += 8;
        }

        if ($score < 1) {
            $score = 1;
        }
        if ($score > 100) {
            $score = 100;
        }
        return $score;
    }

    private function build_human_explanation($analysis, $coverage, $indexing_state, $page_fetch_state) {
        if (is_array($analysis) && !empty($analysis['explanation']['english'])) {
            return (string) $analysis['explanation']['english'];
        }
        $parts = array();
        if ($coverage !== '') {
            $parts[] = sprintf(/* translators: %s: text */ __('Coverage: %s', 'ai-seo-autofix'), $coverage);
        }
        if ($indexing_state !== '') {
            $parts[] = sprintf(/* translators: %s: text */ __('Indexing: %s', 'ai-seo-autofix'), $indexing_state);
        }
        if ($page_fetch_state !== '') {
            $parts[] = sprintf(/* translators: %s: text */ __('Fetch: %s', 'ai-seo-autofix'), $page_fetch_state);
        }
        if (empty($parts)) {
            return __('A Google indexing signal was found. Review the details, then apply the fix.', 'ai-seo-autofix');
        }
        return implode(' | ', $parts);
    }

    private function detect_sitemap_url() {
        $candidates = array(
            home_url('/sitemap_index.xml'),
            home_url('/wp-sitemap.xml')
        );
        foreach ($candidates as $candidate) {
            $status = AISEO_Utils::remote_status($candidate);
            if (in_array($status, array(200, 301, 302), true)) {
                return $candidate;
            }
        }
        return $candidates[0];
    }

    private function resolve_issue_if_open($issue_type, $url) {
        $open = $this->db->get_open_issue_by_type_url((string) $issue_type, (string) $url);
        if (!empty($open['id'])) {
            $this->db->update_issue((int) $open['id'], array('status' => 'resolved'));
        }
    }

    private function post_has_schema($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return false;
        }
        $schema = get_post_meta($post_id, '_aiseo_schema_jsonld', true);
        if (is_string($schema) && trim($schema) !== '') {
            return true;
        }
        $url = get_permalink($post_id);
        if ($url) {
            $fix = $this->db->get_fix_for_url($url, 'SCHEMA_JSONLD');
            if (!empty($fix)) {
                return true;
            }
        }
        return false;
    }

    private function extract_faq_items($content) {
        $text = wp_strip_all_tags((string) $content);
        $text = preg_replace('/\r\n|\r/', "\n", $text);
        $lines = array_filter(array_map('trim', explode("\n", $text)));
        if (empty($lines)) {
            return array();
        }

        $items = array();
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = (string) $lines[$i];
            if ($line === '' || substr($line, -1) !== '?') {
                continue;
            }
            $answer = '';
            for ($j = $i + 1; $j < $count; $j++) {
                if ($lines[$j] !== '') {
                    $answer = (string) $lines[$j];
                    break;
                }
            }
            if ($answer === '') {
                continue;
            }
            $items[] = array(
                'question' => $this->truncate_text($line, 180),
                'answer' => $this->truncate_text($answer, 300)
            );
            if (count($items) >= 5) {
                break;
            }
        }
        return $items;
    }

    private function build_article_schema($post) {
        $post_id = (int) $post->ID;
        $url = get_permalink($post_id);
        $author_name = get_the_author_meta('display_name', (int) $post->post_author);
        $schema_type = $post->post_type === 'post' ? 'BlogPosting' : 'Article';
        $schema = array(
            '@context' => 'https://schema.org',
            '@type' => $schema_type,
            'headline' => wp_strip_all_tags(get_the_title($post_id)),
            'datePublished' => get_post_time('c', true, $post_id),
            'dateModified' => get_post_modified_time('c', true, $post_id),
            'mainEntityOfPage' => array(
                '@type' => 'WebPage',
                '@id' => $url
            ),
            'author' => array(
                '@type' => 'Person',
                'name' => $author_name !== '' ? $author_name : get_bloginfo('name')
            ),
            'publisher' => array(
                '@type' => 'Organization',
                'name' => get_bloginfo('name')
            )
        );

        if (has_post_thumbnail($post_id)) {
            $image = wp_get_attachment_image_url(get_post_thumbnail_id($post_id), 'full');
            if ($image) {
                $schema['image'] = $image;
            }
        }

        return $schema;
    }

    private function build_faq_schema($post, $faq_items) {
        $post_id = (int) $post->ID;
        $url = get_permalink($post_id);
        $entities = array();
        foreach ((array) $faq_items as $item) {
            $question = isset($item['question']) ? trim((string) $item['question']) : '';
            $answer = isset($item['answer']) ? trim((string) $item['answer']) : '';
            if ($question === '' || $answer === '') {
                continue;
            }
            $entities[] = array(
                '@type' => 'Question',
                'name' => $question,
                'acceptedAnswer' => array(
                    '@type' => 'Answer',
                    'text' => $answer
                )
            );
        }

        return array(
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => $entities,
            'url' => $url
        );
    }

    private function get_effective_title_meta($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        $custom = get_post_meta($post_id, '_aiseo_override_title', true);
        if (is_string($custom) && trim($custom) !== '') {
            return trim($custom);
        }
        $yoast = $this->get_yoast_meta_value($post_id, 'title');
        if (is_string($yoast) && trim($yoast) !== '') {
            return trim($yoast);
        }
        return '';
    }

    private function get_yoast_focus_keyword($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        if (class_exists('AISEO_Yoast_Integration') && method_exists('AISEO_Yoast_Integration', 'get_yoast_focus_keyword')) {
            return (string) AISEO_Yoast_Integration::get_yoast_focus_keyword($post_id);
        }
        return '';
    }

    private function get_yoast_meta_value($post_id, $key) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        if (class_exists('AISEO_Yoast_Integration') && method_exists('AISEO_Yoast_Integration', 'get_yoast_meta_value')) {
            return (string) AISEO_Yoast_Integration::get_yoast_meta_value($post_id, $key);
        }
        $meta_key = '_yoast_wpseo_' . sanitize_key((string) $key);
        return (string) get_post_meta($post_id, $meta_key, true);
    }

    private function get_effective_meta_description($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return '';
        }
        $custom = get_post_meta($post_id, '_aiseo_override_metadesc', true);
        if (is_string($custom) && trim($custom) !== '') {
            return trim($custom);
        }
        $yoast = $this->get_yoast_meta_value($post_id, 'metadesc');
        if (is_string($yoast) && trim($yoast) !== '') {
            return trim($yoast);
        }
        return '';
    }

    private function text_length($text) {
        $text = (string) $text;
        if (function_exists('mb_strlen')) {
            return (int) mb_strlen($text, 'UTF-8');
        }
        return (int) strlen($text);
    }

    private function truncate_chars($text, $limit) {
        $text = trim((string) $text);
        $limit = (int) $limit;
        if ($limit <= 0) {
            return '';
        }
        if (function_exists('mb_substr') && function_exists('mb_strlen')) {
            if (mb_strlen($text, 'UTF-8') <= $limit) {
                return $text;
            }
            return trim(mb_substr($text, 0, $limit, 'UTF-8'));
        }
        if (strlen($text) <= $limit) {
            return $text;
        }
        return trim(substr($text, 0, $limit));
    }

    private function build_seo_title($post, $focus_keyword = '') {
        $title = trim(wp_strip_all_tags((string) $post->post_title));
        if ($title === '') {
            return '';
        }
        $focus_keyword = trim((string) $focus_keyword);
        if ($focus_keyword !== '') {
            $title_l = strtolower($title);
            $focus_l = strtolower($focus_keyword);
            if (strpos($title_l, $focus_l) === false) {
                $title = trim($focus_keyword . ' - ' . $title);
            }
        }
        $site = trim((string) get_bloginfo('name'));
        $candidate = $title;
        if ($site !== '' && $this->text_length($title) <= 55) {
            $candidate = $title . ' | ' . $site;
        }
        return $this->truncate_chars($candidate, 60);
    }

    private function build_meta_description($post, $focus_keyword = '') {
        $excerpt = trim((string) $post->post_excerpt);
        if ($excerpt === '') {
            $raw = strip_shortcodes((string) $post->post_content);
            $raw = wp_strip_all_tags($raw);
            $raw = preg_replace('/\s+/', ' ', $raw);
            $excerpt = trim((string) $raw);
        }
        if ($excerpt === '') {
            $excerpt = __('Read this page for practical SEO guidance and updates.', 'ai-seo-autofix');
        }

        $excerpt = wp_trim_words($excerpt, 28, '');
        $focus_keyword = trim((string) $focus_keyword);
        if ($focus_keyword !== '' && stripos($excerpt, $focus_keyword) === false) {
            $excerpt = trim($focus_keyword . ': ' . $excerpt);
        }
        $excerpt = $this->truncate_chars($excerpt, 155);
        if ($excerpt !== '' && !preg_match('/[.!?]\s*$/', $excerpt)) {
            $excerpt .= '.';
        }
        return $excerpt;
    }

    private function count_internal_inbound_links($post_id, $url) {
        global $wpdb;
        $post_id = (int) $post_id;
        $url = (string) $url;
        if ($post_id <= 0 || $url === '' || !$wpdb) {
            return 0;
        }

        $posts_table = $wpdb->posts;
        $like = '%' . $wpdb->esc_like($url) . '%';
        $post_types = array('post', 'page', '__none__');
        if (post_type_exists('product')) {
            $post_types[2] = 'product';
        }
        $post_types = array_map('sanitize_key', $post_types);
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE post_status = 'publish' AND post_type IN (%s, %s, %s) AND ID <> %d AND post_content LIKE %s",
            $posts_table,
            $post_types[0],
            $post_types[1],
            $post_types[2],
            $post_id,
            $like
        ));
        if ($count > 0) {
            return $count;
        }

        return $this->count_internal_inbound_links_rendered($post_id, $url, $post_types);
    }

    private function count_internal_inbound_links_rendered($post_id, $url, $post_types = array()) {
        $post_id = (int) $post_id;
        $url = trim((string) $url);
        if ($post_id <= 0 || $url === '') {
            return 0;
        }
        if (empty($post_types)) {
            $post_types = array('post', 'page');
        }
        $post_types = array_map('sanitize_key', $post_types);

        $variants = $this->build_url_variants($url);
        if (empty($variants)) {
            return 0;
        }

        $posts = get_posts(array(
            'post_type' => $post_types,
            'post_status' => 'publish',
            'numberposts' => 60,
            'orderby' => 'modified',
            'order' => 'DESC',
            'post__not_in' => array($post_id),
            'suppress_filters' => false
        ));
        if (empty($posts)) {
            return 0;
        }

        foreach ($posts as $post) {
            $content = apply_filters('the_content', (string) $post->post_content);
            if ($content === '') {
                continue;
            }
            foreach ($variants as $variant) {
                if ($variant === '') {
                    continue;
                }
                $pattern = '~href=[\'"]' . preg_quote($variant, '~') . '[\'"]~i';
                if (preg_match($pattern, $content)) {
                    return 1;
                }
            }
        }

        return 0;
    }

    private function build_url_variants($url) {
        $url = trim((string) $url);
        if ($url === '') {
            return array();
        }
        $variants = array($url);
        $variants[] = rtrim($url, '/');
        $variants[] = rtrim($url, '/') . '/';
        if (strpos($url, 'https://') === 0) {
            $variants[] = 'http://' . substr($url, 8);
        } elseif (strpos($url, 'http://') === 0) {
            $variants[] = 'https://' . substr($url, 7);
        }
        $variants = array_values(array_unique(array_filter($variants)));
        return $variants;
    }

    private function build_internal_link_suggestions($post) {
        $post_id = (int) $post->ID;
        $title = strtolower((string) $post->post_title);
        $tokens = preg_split('/[^a-z0-9]+/i', $title);
        $stop = array('the', 'and', 'for', 'with', 'from', 'that', 'this', 'your', 'you', 'are', 'how', 'what', 'why', 'when', 'where', 'into', 'about');
        $keywords = array();
        foreach ((array) $tokens as $token) {
            $token = trim((string) $token);
            if ($token === '' || strlen($token) < 4 || in_array($token, $stop, true)) {
                continue;
            }
            $keywords[] = $token;
            if (count($keywords) >= 4) {
                break;
            }
        }

        $query = implode(' ', $keywords);
        if ($query === '') {
            $query = trim((string) $post->post_title);
        }

        $candidates = get_posts(array(
            'post_type' => array('post', 'page'),
            'post_status' => 'publish',
            'numberposts' => 8,
            'post__not_in' => array($post_id),
            's' => $query
        ));

        $target_cats = wp_get_post_categories($post_id);
        $suggestions = array();
        foreach ((array) $candidates as $candidate) {
            $candidate_url = get_permalink((int) $candidate->ID);
            if (!$candidate_url) {
                continue;
            }
            $candidate_cats = wp_get_post_categories((int) $candidate->ID);
            $category_match = false;
            if (!empty($target_cats) && !empty($candidate_cats)) {
                $category_match = count(array_intersect($target_cats, $candidate_cats)) > 0;
            }
            // Prefer same-topic (category overlap) links and explicitly mark dofollow intent.
            $suggestions[] = array(
                'source_url' => $candidate_url,
                'anchor_text' => !empty($keywords[0]) ? $keywords[0] : __('related guide', 'ai-seo-autofix'),
                'link_rel' => 'dofollow',
                'category_match' => $category_match ? 1 : 0
            );
            if (count($suggestions) >= 5) {
                break;
            }
        }
        usort($suggestions, function ($a, $b) {
            return (int) $b['category_match'] <=> (int) $a['category_match'];
        });
        return $suggestions;
    }

    private function fetch_pagespeed_metrics($url, $api_key) {
        if (!AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }
        if ($api_key === '') {
            return $this->fetch_pagespeed_via_broker($url);
        }
        $endpoint = add_query_arg(array(
            'url' => $url,
            'strategy' => 'mobile',
            'category' => 'performance',
            'key' => $api_key
        ), 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed');

        $response = wp_remote_get($endpoint, array('timeout' => 25));
        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            $data = array();
        }
        if ($code < 200 || $code >= 300) {
            $message = isset($data['error']['message']) ? (string) $data['error']['message'] : sprintf(/* translators: %d: number */ __('HTTP %d', 'ai-seo-autofix'), $code);
            return array('ok' => false, 'error' => $message);
        }

        $metrics = $this->read_pagespeed_metrics($data);
        return array(
            'ok' => true,
            'lcp_ms' => $metrics['lcp_ms'],
            'cls' => $metrics['cls'],
            'inp_ms' => $metrics['inp_ms'],
            'score' => $metrics['score'],
            'field_data' => $metrics['field_data'],
            'raw' => $data
        );
    }

    private function read_pagespeed_metrics($data) {
        $data = is_array($data) ? $data : array();
        $field = array();
        $has_field = false;
        if (!empty($data['loadingExperience']['metrics']) && is_array($data['loadingExperience']['metrics'])) {
            $field = $data['loadingExperience']['metrics'];
            $has_field = true;
        } elseif (!empty($data['originLoadingExperience']['metrics']) && is_array($data['originLoadingExperience']['metrics'])) {
            $field = $data['originLoadingExperience']['metrics'];
            $has_field = true;
        }

        $lcp_ms = !empty($field['LARGEST_CONTENTFUL_PAINT_MS']['percentile']) ? (int) $field['LARGEST_CONTENTFUL_PAINT_MS']['percentile'] : 0;
        $cls_seen = isset($field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile']);
        $cls = $cls_seen ? (float) $field['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'] : 0.0;
        if ($cls > 1) {
            $cls = $cls / 100;
        }
        $inp_seen = isset($field['INTERACTION_TO_NEXT_PAINT']['percentile']) || isset($field['EXPERIMENTAL_INTERACTION_TO_NEXT_PAINT']['percentile']);
        $inp_ms = 0;
        if (!empty($field['INTERACTION_TO_NEXT_PAINT']['percentile'])) {
            $inp_ms = (int) $field['INTERACTION_TO_NEXT_PAINT']['percentile'];
        } elseif (!empty($field['EXPERIMENTAL_INTERACTION_TO_NEXT_PAINT']['percentile'])) {
            $inp_ms = (int) $field['EXPERIMENTAL_INTERACTION_TO_NEXT_PAINT']['percentile'];
        }

        $audits = array();
        if (!empty($data['lighthouseResult']['audits']) && is_array($data['lighthouseResult']['audits'])) {
            $audits = $data['lighthouseResult']['audits'];
        }
        if ($lcp_ms <= 0 && isset($audits['largest-contentful-paint']['numericValue'])) {
            $lcp_ms = (int) round((float) $audits['largest-contentful-paint']['numericValue']);
        }
        if (!$cls_seen && isset($audits['cumulative-layout-shift']['numericValue'])) {
            $cls = (float) $audits['cumulative-layout-shift']['numericValue'];
        }
        if (!$inp_seen && isset($audits['interaction-to-next-paint']['numericValue'])) {
            $inp_ms = (int) round((float) $audits['interaction-to-next-paint']['numericValue']);
        }

        $score = 0;
        if (isset($data['lighthouseResult']['categories']['performance']['score'])) {
            $score = (int) round(((float) $data['lighthouseResult']['categories']['performance']['score']) * 100);
        }

        return array(
            'lcp_ms' => $lcp_ms,
            'cls' => $cls,
            'inp_ms' => $inp_ms,
            'score' => $score,
            'field_data' => $has_field
        );
    }

    private function fetch_pagespeed_via_broker($url) {
        $base = apply_filters('aiseo_gsc_broker_url', 'https://auth.mudassar.net');
        $base = is_string($base) ? rtrim(trim($base), '/') : '';
        if ($base === '' || stripos($base, 'https://') !== 0) {
            $base = 'https://auth.mudassar.net';
        }
        $response = wp_remote_post($base . '/psi', array(
            'timeout' => 25,
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ),
            'body' => wp_json_encode(array('url' => $url))
        ));
        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            $data = array();
        }
        if ($code < 200 || $code >= 300 || empty($data['ok'])) {
            $message = !empty($data['error']) ? (string) $data['error'] : sprintf(/* translators: %d: number */ __('HTTP %d', 'ai-seo-autofix'), $code);
            return array('ok' => false, 'error' => $message);
        }
        $raw = array(
            'lighthouseResult' => isset($data['lighthouseResult']) && is_array($data['lighthouseResult']) ? $data['lighthouseResult'] : array(),
            'loadingExperience' => isset($data['loadingExperience']) && is_array($data['loadingExperience']) ? $data['loadingExperience'] : array(),
            'originLoadingExperience' => isset($data['originLoadingExperience']) && is_array($data['originLoadingExperience']) ? $data['originLoadingExperience'] : array()
        );
        $metrics = $this->read_pagespeed_metrics($raw);
        if ($metrics['lcp_ms'] <= 0 && isset($data['lcp_ms'])) {
            $metrics['lcp_ms'] = (int) $data['lcp_ms'];
        }
        if ($metrics['cls'] <= 0 && isset($data['cls'])) {
            $metrics['cls'] = (float) $data['cls'];
        }
        if ($metrics['score'] <= 0 && isset($data['score'])) {
            $metrics['score'] = (int) $data['score'];
        }
        return array(
            'ok' => true,
            'lcp_ms' => $metrics['lcp_ms'],
            'cls' => $metrics['cls'],
            'inp_ms' => $metrics['inp_ms'],
            'score' => $metrics['score'],
            'field_data' => $metrics['field_data'],
            'raw' => $raw
        );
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

    private function sum_ctr_rows($result) {
        $clicks = 0.0;
        $impressions = 0.0;
        if (is_array($result) && !empty($result['rows']) && is_array($result['rows'])) {
            foreach ($result['rows'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $clicks += isset($row['clicks']) ? (float) $row['clicks'] : 0.0;
                $impressions += isset($row['impressions']) ? (float) $row['impressions'] : 0.0;
            }
        }
        return array('clicks' => $clicks, 'impressions' => $impressions);
    }

    private function resolve_issue_post_id($issue, $evidence = array()) {
        if (isset($evidence['post_id'])) {
            $post_id = (int) $evidence['post_id'];
            if ($post_id > 0) {
                return $post_id;
            }
        }
        $url = isset($issue['url']) ? (string) $issue['url'] : '';
        if ($url !== '') {
            $post_id = (int) AISEO_Utils::url_to_post_id($url);
            if ($post_id > 0) {
                return $post_id;
            }
        }
        return 0;
    }

    private function get_llm_top_urls($limit = 10) {
        $limit = max(1, (int) $limit);
        $cached = get_transient('aiseo_llm_top_urls');
        if (is_array($cached) && !empty($cached)) {
            $cached = array_values(array_unique(array_filter($cached)));
            return array_slice($cached, 0, $limit);
        }

        $urls = array();
        $property = $this->get_primary_gsc_property();
        if ($property !== '') {
            $pages = $this->get_top_gsc_pages($property, $limit);
            if (!empty($pages)) {
                $urls = array_keys($pages);
            }
        }

        foreach ($this->get_recent_post_urls($limit) as $url) {
            $urls[] = $url;
        }
        $urls[] = home_url('/');

        $urls = array_values(array_unique(array_filter($urls)));
        if (count($urls) > $limit) {
            $urls = array_slice($urls, 0, $limit);
        }

        set_transient('aiseo_llm_top_urls', $urls, 30 * MINUTE_IN_SECONDS);

        return $urls;
    }

    private function get_site_sitemap_urls() {
        $urls = array();
        $detected = $this->detect_sitemap_url();
        if ($detected !== '') {
            $urls[] = $detected;
        }
        $urls[] = home_url('/sitemap_index.xml');
        $urls[] = home_url('/wp-sitemap.xml');
        $urls[] = home_url('/sitemap.xml');
        $urls = array_values(array_unique(array_filter($urls)));
        return $urls;
    }

    private function get_yoast_settings_snapshot() {
        $snapshot = array(
            'active' => AISEO_Utils::is_yoast_active(),
            'meta_keys' => array(
                '_yoast_wpseo_title',
                '_yoast_wpseo_metadesc',
                '_yoast_wpseo_focuskw',
                '_yoast_wpseo_meta-robots-noindex'
            )
        );
        if (!$snapshot['active']) {
            return $snapshot;
        }
        $titles = get_option('wpseo_titles', array());
        if (is_array($titles)) {
            $snapshot['defaults'] = array(
                'title-post' => isset($titles['title-post']) ? (string) $titles['title-post'] : '',
                'metadesc-post' => isset($titles['metadesc-post']) ? (string) $titles['metadesc-post'] : '',
                'title-page' => isset($titles['title-page']) ? (string) $titles['title-page'] : '',
                'metadesc-page' => isset($titles['metadesc-page']) ? (string) $titles['metadesc-page'] : ''
            );
        }
        return $snapshot;
    }

    private function build_orphan_issue_analysis($issue, $evidence) {
        $issue_type = 'ORPHAN_PAGE';
        $severity = isset($issue['severity']) ? (int) $issue['severity'] : 2;
        if ($severity < 1 || $severity > 5) {
            $severity = 2;
        }

        $explanation_en = __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix');
        $explanation_ur = __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix');

        if (is_array($evidence) && !empty($evidence['link_suggestions']) && is_array($evidence['link_suggestions'])) {
            $sources = array();
            foreach ($evidence['link_suggestions'] as $suggestion) {
                if (!is_array($suggestion) || empty($suggestion['source_url'])) {
                    continue;
                }
                $sources[] = (string) $suggestion['source_url'];
                if (count($sources) >= 3) {
                    break;
                }
            }
            if (!empty($sources)) {
                $suggested = implode(', ', $sources);
                $explanation_en .= ' ' . sprintf(/* translators: %s: text */ __('Suggested sources: %s.', 'ai-seo-autofix'), $suggested);
                $explanation_ur .= ' ' . sprintf(/* translators: %s: text */ __('Suggested sources: %s.', 'ai-seo-autofix'), $suggested);
            }
        }

        return array(
            'issue_type' => $issue_type,
            'severity' => $severity,
            'confidence' => 0.85,
            'explanation' => array(
                'english' => sanitize_text_field($explanation_en),
                'roman_urdu' => sanitize_text_field($explanation_ur)
            ),
            'recommended' => array(
                'primary_fix_type' => 'NO_ACTION',
                'apply_mode' => 'NO_ACTION',
                'action' => array()
            )
        );
    }

    private function build_evidence_fix_analysis($issue, $evidence) {
        $issue_type = isset($issue['issue_type']) ? strtoupper((string) $issue['issue_type']) : '';
        if (!in_array($issue_type, array('SCHEMA_MISSING_ARTICLE', 'SCHEMA_MISSING_FAQ', 'SCHEMA_PRODUCT_MISSING', 'SCHEMA_LOCALBIZ_MISSING', 'META_MISSING_OR_WEAK'), true)) {
            return null;
        }

        $issue_url = isset($issue['url']) ? (string) $issue['url'] : '';
        $post_id = $this->resolve_issue_post_id($issue, is_array($evidence) ? $evidence : array());
        if ($issue_url === '' && $post_id > 0) {
            $issue_url = get_permalink($post_id);
        }

        $severity = isset($issue['severity']) ? (int) $issue['severity'] : 2;
        if ($severity < 1 || $severity > 5) {
            $severity = 2;
        }

        $explanation = array(
            'english' => '',
            'roman_urdu' => ''
        );
        if (is_array($evidence) && !empty($evidence['human_explanation'])) {
            $explanation['english'] = sanitize_text_field((string) $evidence['human_explanation']);
            $explanation['roman_urdu'] = sanitize_text_field((string) $evidence['human_explanation']);
        }

        $fix_type = 'NO_ACTION';
        $apply_mode = 'REQUIRES_APPROVAL';
        $action = array();

        if (in_array($issue_type, array('SCHEMA_MISSING_ARTICLE', 'SCHEMA_MISSING_FAQ'), true)) {
            $schema = array();
            if (is_array($evidence) && isset($evidence['schema_preview'])) {
                $schema = $evidence['schema_preview'];
                if (is_string($schema)) {
                    $schema = AISEO_Utils::json_decode($schema);
                }
                if (!is_array($schema)) {
                    $schema = array();
                }
            }
            if (empty($schema) && $post_id > 0) {
                $post = get_post($post_id);
                if ($post) {
                    if ($issue_type === 'SCHEMA_MISSING_FAQ') {
                        $faq_items = $this->extract_faq_items($post->post_content);
                        if (count($faq_items) >= 2) {
                            $schema = $this->build_faq_schema($post, $faq_items);
                        }
                    }
                    if (empty($schema)) {
                        $schema = $this->build_article_schema($post);
                    }
                }
            }
            if (!empty($schema)) {
                $fix_type = 'SCHEMA_JSONLD';
                $action = array(
                    'target_url' => $issue_url,
                    'post_id' => $post_id,
                    'schema_jsonld' => $schema,
                    'notes_for_fix_engine' => __('Generated schema suggestion from evidence.', 'ai-seo-autofix')
                );
                if ($explanation['english'] === '') {
                    $explanation['english'] = __('Schema suggestion generated from detected content.', 'ai-seo-autofix');
                    $explanation['roman_urdu'] = __('Schema suggestion generated from detected content.', 'ai-seo-autofix');
                }
            }
        } elseif ($issue_type === 'SCHEMA_PRODUCT_MISSING') {
            $schema = array();
            if (is_array($evidence) && isset($evidence['schema_preview'])) {
                $schema = $evidence['schema_preview'];
                if (is_string($schema)) {
                    $schema = AISEO_Utils::json_decode($schema);
                }
                if (!is_array($schema)) {
                    $schema = array();
                }
            }
            if (empty($schema) && $post_id > 0) {
                $post = get_post($post_id);
                if ($post) {
                    $settings = $this->get_settings();
                    $schema = $this->build_product_schema($post, $settings);
                }
            }
            if (!empty($schema)) {
                $fix_type = 'SCHEMA_PRODUCT';
                $action = array(
                    'target_url' => $issue_url,
                    'post_id' => $post_id,
                    'schema_jsonld' => $schema,
                    'notes_for_fix_engine' => __('Generated product schema suggestion from evidence.', 'ai-seo-autofix')
                );
                if ($explanation['english'] === '') {
                    $explanation['english'] = __('Product schema suggestion generated from product data.', 'ai-seo-autofix');
                    $explanation['roman_urdu'] = __('Product schema suggestion generated from product data.', 'ai-seo-autofix');
                }
            }
        } elseif ($issue_type === 'SCHEMA_LOCALBIZ_MISSING') {
            $schema = array();
            if (is_array($evidence) && isset($evidence['schema_preview'])) {
                $schema = $evidence['schema_preview'];
                if (is_string($schema)) {
                    $schema = AISEO_Utils::json_decode($schema);
                }
                if (!is_array($schema)) {
                    $schema = array();
                }
            }
            if (empty($schema)) {
                $settings = $this->get_settings();
                $local_schema = $this->build_localbusiness_schema($settings, $issue_url);
                if (!empty($local_schema['schema'])) {
                    $schema = $local_schema['schema'];
                }
            }
            if (!empty($schema)) {
                $fix_type = 'SCHEMA_LOCALBIZ';
                $action = array(
                    'target_url' => $issue_url,
                    'post_id' => $post_id,
                    'schema_jsonld' => $schema,
                    'notes_for_fix_engine' => __('Generated LocalBusiness schema suggestion from settings.', 'ai-seo-autofix')
                );
                if ($explanation['english'] === '') {
                    $explanation['english'] = __('LocalBusiness schema suggestion generated from settings.', 'ai-seo-autofix');
                    $explanation['roman_urdu'] = __('LocalBusiness schema suggestion generated from settings.', 'ai-seo-autofix');
                }
            }
        } elseif ($issue_type === 'META_MISSING_OR_WEAK') {
            $title = '';
            $desc = '';
            $focus_keyword = '';
            if (is_array($evidence)) {
                if (!empty($evidence['suggested_title'])) {
                    $title = sanitize_text_field((string) $evidence['suggested_title']);
                }
                if (!empty($evidence['suggested_description'])) {
                    $desc = sanitize_textarea_field((string) $evidence['suggested_description']);
                }
                if (!empty($evidence['focus_keyword'])) {
                    $focus_keyword = sanitize_text_field((string) $evidence['focus_keyword']);
                }
            }
            if (($title === '' || $desc === '') && $post_id > 0) {
                $post = get_post($post_id);
                if ($post) {
                    if ($focus_keyword === '') {
                        $focus_keyword = $this->get_yoast_focus_keyword($post_id);
                    }
                    if ($title === '') {
                        $title = $this->build_seo_title($post, $focus_keyword);
                    }
                    if ($desc === '') {
                        $desc = $this->build_meta_description($post, $focus_keyword);
                    }
                }
            }
            if ($title !== '' || $desc !== '') {
                $fix_type = 'META_TAG_UPDATE';
                $action = array(
                    'target_url' => $issue_url,
                    'post_id' => $post_id,
                    'seo_title' => $title,
                    'meta_description' => $desc,
                    'notes_for_fix_engine' => __('Generated meta title/description suggestion from evidence.', 'ai-seo-autofix')
                );
                if ($focus_keyword !== '') {
                    $action['yoast_focus_keyword'] = $focus_keyword;
                }
                if ($explanation['english'] === '') {
                    $explanation['english'] = __('Meta title/description suggestion generated from content.', 'ai-seo-autofix');
                    $explanation['roman_urdu'] = __('Meta title and description suggestion generated from the content.', 'ai-seo-autofix');
                }
            }
        }

        if ($fix_type === 'NO_ACTION') {
            return null;
        }

        $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);
        if (empty($action)) {
            return null;
        }

        return array(
            'issue_type' => $issue_type,
            'severity' => $severity,
            'confidence' => 0.85,
            'explanation' => $explanation,
            'recommended' => array(
                'primary_fix_type' => $fix_type,
                'apply_mode' => $apply_mode,
                'action' => $action
            )
        );
    }

    private function build_llm_prompt($issue, $evidence) {
        $issue_data = array(
            'id' => isset($issue['id']) ? (int) $issue['id'] : 0,
            'issue_type' => isset($issue['issue_type']) ? (string) $issue['issue_type'] : '',
            'severity' => isset($issue['severity']) ? (int) $issue['severity'] : 0,
            'url' => isset($issue['url']) ? (string) $issue['url'] : '',
            'recommended_fix_type' => isset($issue['recommended_fix_type']) ? (string) $issue['recommended_fix_type'] : '',
            'status' => isset($issue['status']) ? (string) $issue['status'] : ''
        );
        $post_id = $this->resolve_issue_post_id($issue, $evidence);
        $focus_keyword = $post_id > 0 ? $this->get_yoast_focus_keyword($post_id) : '';
        $issue_data['post_id'] = $post_id;
        $issue_data['yoast_focus_keyword'] = $focus_keyword;

        $site_context = array(
            'home_url' => home_url(),
            'domain' => AISEO_Utils::site_domain()
        );

        $evidence_json = wp_json_encode($evidence, JSON_UNESCAPED_SLASHES);
        $issue_json = wp_json_encode($issue_data, JSON_UNESCAPED_SLASHES);
        $site_json = wp_json_encode($site_context, JSON_UNESCAPED_SLASHES);

        $extra_context = array(
            'issue_url' => $issue_data['url'],
            'top_urls' => $this->get_llm_top_urls(10),
            'sitemap_urls' => $this->get_site_sitemap_urls(),
            'yoast_settings' => $this->get_yoast_settings_snapshot(),
            'yoast_focus_keyword' => $focus_keyword
        );
        if (is_array($evidence)) {
            $clicks = isset($evidence['clicks_28d']) ? (float) $evidence['clicks_28d'] : 0.0;
            $impressions = isset($evidence['impressions_28d']) ? (float) $evidence['impressions_28d'] : 0.0;
            if ($clicks > 0 || $impressions > 0) {
                $performance = array(
                    'clicks' => $clicks,
                    'impressions' => $impressions
                );
                if ($impressions > 0) {
                    $performance['ctr'] = round(($clicks / $impressions) * 100, 2);
                }
                if (isset($evidence['avg_position'])) {
                    $performance['avg_position'] = (float) $evidence['avg_position'];
                }
                $extra_context['performance'] = $performance;
            }
        }
        if ($post_id > 0) {
            $current_title = $this->get_effective_title_meta($post_id);
            if ($current_title === '') {
                $current_title = (string) get_the_title($post_id);
            }
            $current_meta = $this->get_effective_meta_description($post_id);
            $content = (string) get_post_field('post_content', $post_id);
            $excerpt = $content !== '' ? wp_trim_words(wp_strip_all_tags($content), 60, '...') : '';
            $extra_context['current_title'] = $current_title;
            $extra_context['current_meta_desc'] = $current_meta;
            if ($excerpt !== '') {
                $extra_context['content_excerpt'] = $excerpt;
            }
            $post_type = get_post_type($post_id);
            if (is_string($post_type) && $post_type !== '') {
                $extra_context['post_type'] = $post_type;
            }
            if ($post_type === 'product') {
                $short_desc = (string) get_post_field('post_excerpt', $post_id);
                if ($short_desc !== '') {
                    $extra_context['short_description'] = $this->truncate_text(wp_kses_post($short_desc), 400);
                }
            } else {
                $intro = wp_trim_words(wp_strip_all_tags($content), 100, '');
                if ($intro !== '') {
                    $extra_context['intro_text'] = $intro;
                }
            }
            if (AISEO_Utils::is_yoast_active()) {
                $noindex = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);
                $extra_context['robots_meta_current'] = ((string) $noindex === '1') ? array('noindex') : array('index');
            }
            $extra_context['canonical_current'] = get_permalink($post_id);
        }
        $extra_context['page_surface'] = AISEO_Utils::page_surface($post_id, $issue_data['url']);
        $extra_context['woocommerce'] = AISEO_Utils::is_commerce_surface($extra_context['page_surface']);
        if ($issue_data['url'] !== '') {
            $best = $this->find_best_redirect_candidate($issue_data['url']);
            if (!empty($best['url'])) {
                $extra_context['best_redirect_candidate'] = $best;
            }
        }

        $evidence_json = $this->truncate_text($evidence_json, 4000);
        $extra_json = $this->truncate_text(wp_json_encode($extra_context, JSON_UNESCAPED_SLASHES), 4000);

        $issue_type_key = strtoupper((string) $issue_data['issue_type']);
        if (in_array($issue_type_key, array('OPPORTUNITY_STRIKING_DISTANCE', 'OPPORTUNITY_LOW_CTR', 'OPPORTUNITY_CONTENT_GAP', 'MISSING_CONTENT_GAP', 'CTR_OPTIMIZATION_NEEDED', 'STRIKING_DISTANCE', 'STRIKING_DISTANCE_OPTIMIZATION', 'STRIKING_DISTANCE_TITLE_FIX', 'STRIKING_DISTANCE_INTRO_FIX', 'STRIKING_DISTANCE_DEPTH_BOOST', 'SD_MISSING_IN_TITLE', 'SD_MISSING_IN_INTRO', 'SD_CONTENT_DEPTH'), true)) {
            $client = $this->llm ? $this->llm : new AISEO_LLM_Client();
            $sd_types = array('STRIKING_DISTANCE_TITLE_FIX', 'STRIKING_DISTANCE_INTRO_FIX', 'STRIKING_DISTANCE_DEPTH_BOOST', 'SD_MISSING_IN_TITLE', 'SD_MISSING_IN_INTRO', 'SD_CONTENT_DEPTH');
            if (method_exists($client, 'build_striking_distance_prompt') && in_array($issue_type_key, $sd_types, true)) {
                return $client->build_striking_distance_prompt(array(
                    'issue' => $issue_data,
                    'evidence' => $evidence,
                    'site_context' => $site_context,
                    'extra_context' => $extra_context
                ));
            }
            if (in_array($issue_type_key, array('OPPORTUNITY_LOW_CTR', 'CTR_OPTIMIZATION_NEEDED'), true) && method_exists($client, 'build_low_ctr_prompt')) {
                return $client->build_low_ctr_prompt(array(
                    'issue' => $issue_data,
                    'evidence' => $evidence,
                    'site_context' => $site_context,
                    'extra_context' => $extra_context
                ));
            }
            if (method_exists($client, 'build_content_opportunity_prompt')) {
                return $client->build_content_opportunity_prompt(array(
                    'issue' => $issue_data,
                    'evidence' => $evidence,
                    'site_context' => $site_context,
                    'extra_context' => $extra_context
                ));
            }
        }

        $prompt = "You are an expert Technical SEO Specialist and Content Strategist. Your goal is to resolve GSC errors and optimize WordPress content (Yoast SEO).\n";
        $prompt .= "Use the provided data inputs: GSC Error Data, GSC Performance Data, Current Content Context, Site Context (sitemap URLs + Yoast settings).\n";
        $prompt .= "Tasks:\n";
        $prompt .= "1) Technical Error Resolution:\n";
        $prompt .= "- 404 / Soft 404: Pick the most relevant live URL from extra_context.sitemap_urls or extra_context.top_urls and propose a 301 redirect.\n";
        $prompt .= "- Discovered - currently not indexed: Strengthen internal links and propose content expansion.\n";
        $prompt .= "- Noindex: If page is high-value, recommend removing noindex.\n";
        $prompt .= "- Crawled - currently not indexed: Propose a more unique, high-quality Title and Meta Description.\n";
        $prompt .= "- Page with redirect: Suggest the final URL and advise updating internal links/canonical to the final URL.\n";
        $prompt .= "- Server error (5xx): Return NO_ACTION with a brief explanation to fix server issues first.\n";
        $prompt .= "- Alternate page with proper canonical: Return NO_ACTION unless canonical mismatch is confirmed.\n";
        $prompt .= "2) Performance & Growth Optimization:\n";
        $prompt .= "- Low CTR: Rewrite Title/Meta Description to be more click-worthy.\n";
        $prompt .= "- Content decay: Suggest a new paragraph or FAQ addition to regain authority.\n";
        $prompt .= "- Keyword gaps: Suggest missing high-impression keywords and natural placements.\n";
        $surface = isset($extra_context['page_surface']) ? (string) $extra_context['page_surface'] : 'article';
        if (AISEO_Utils::is_commerce_surface($surface)) {
            $prompt .= "- This URL is a WooCommerce " . $surface . " page. Do not write a blog post, guide, roundup, or alternatives article.\n";
            $prompt .= "- Titles and meta descriptions must sell the product or collection. content_addition, when needed, is a short product or collection description, never an H2 article.\n";
            $prompt .= "- If the query is about alternatives or competitors, keep this shop as the place to buy.\n";
        } else {
            $prompt .= "- If issue_type is STRIKING_DISTANCE: start new_title with the high-impression query and add an Expert Tip or FAQ in content_addition.\n";
            $prompt .= "- If issue_type is STRIKING_DISTANCE_OPTIMIZATION: include the query at the start of new_title and add it to the first H2 via content_addition.\n";
            $prompt .= "- If issue_type is CONTENT_DECAY: prioritize content_addition and refresh snippet copy.\n";
        }
        $prompt .= "Operational Constraints:\n";
        $prompt .= "- Yoast compatibility: suggest values for _yoast_wpseo_title and _yoast_wpseo_metadesc.\n";
        $prompt .= "- Safety: Never redirect to an irrelevant page. If no match found, suggest parent category.\n";
        $prompt .= "Return ONLY valid JSON in this exact structure (no extra text):\n";
        $prompt .= "{\n";
        $prompt .= "  \"action_type\": \"REDIRECT | META_UPDATE | CONTENT_EXPANSION | CANONICAL_FIX | NO_ACTION\",\n";
        $prompt .= "  \"target_post_id\": 123,\n";
        $prompt .= "  \"confidence_score\": 0.00,\n";
        $prompt .= "  \"fix_data\": {\n";
        $prompt .= "    \"redirect_url\": \"https://example.com/target-page\",\n";
        $prompt .= "    \"new_title\": \"Optimized Title Here\",\n";
        $prompt .= "    \"new_meta_desc\": \"Optimized Meta Description Here\",\n";
        $prompt .= "    \"content_addition\": \"Suggested text to add to the post body...\",\n";
        $prompt .= "    \"yoast_focus_keyword\": \"Suggested focus keyword\"\n";
        $prompt .= "  },\n";
        $prompt .= "  \"explanation\": \"Brief explanation in natural English of why this change is necessary based on GSC data.\"\n";
        $prompt .= "}\n";
        $prompt .= "Rules:\n";
        $prompt .= "- Output only JSON.\n";
        $prompt .= "- For REDIRECT use fix_data.redirect_url as the 301 target.\n";
        $prompt .= "- For CANONICAL_FIX use fix_data.redirect_url as the canonical URL.\n";
        $prompt .= "- For META_UPDATE include new_title and new_meta_desc.\n";
        $prompt .= "- For CONTENT_EXPANSION include new_title/new_meta_desc AND content_addition.\n";
        $prompt .= "- For NO_ACTION leave fix_data fields empty.\n";
        $prompt .= "- If target_post_id is unknown, return 0.\n";
        $prompt .= "- content_addition should be plain text (no HTML).\n";
        $prompt .= "- Include yoast_focus_keyword when relevant.\n";
        $prompt .= "- Use extra_context.current_title/current_meta_desc/content_excerpt and extra_context.performance to guide improvements.\n";
        $prompt .= "- If a field does not apply, return empty string.\n";
        if ($focus_keyword !== '') {
            $prompt .= "- Focus keyword for optimization: " . $focus_keyword . ".\n";
        }
        $prompt .= "Site context: " . $site_json . "\n";
        $prompt .= "Issue: " . $issue_json . "\n";
        $prompt .= "Evidence: " . $evidence_json . "\n";
        $prompt .= "Extra context: " . $extra_json . "\n";

        return $prompt;
    }

    private function parse_json_from_text($text) {
        $text = trim((string) $text);
        if ($text === '') {
            return array();
        }
        $candidates = array();
        $candidates[] = $text;

        if (preg_match_all('/```(?:json)?\\s*([\\s\\S]*?)```/i', $text, $matches)) {
            foreach ($matches[1] as $block) {
                $block = trim((string) $block);
                if ($block !== '') {
                    $candidates[] = $block;
                }
            }
        }

        $object_slice = $this->extract_json_slice($text, '{', '}');
        if ($object_slice !== '') {
            $candidates[] = $object_slice;
        }
        $array_slice = $this->extract_json_slice($text, '[', ']');
        if ($array_slice !== '') {
            $candidates[] = $array_slice;
        }

        $candidates = array_values(array_unique($candidates));
        foreach ($candidates as $candidate) {
            $data = $this->decode_json_candidate($candidate);
            if (is_array($data)) {
                return $data;
            }
        }

        return array();
    }

    private function decode_json_candidate($candidate) {
        $candidate = trim((string) $candidate);
        if ($candidate === '') {
            return array();
        }
        $data = json_decode($candidate, true);
        if (is_array($data)) {
            return $data;
        }
        $repaired = $this->repair_json_text($candidate);
        if ($repaired !== '' && $repaired !== $candidate) {
            $data = json_decode($repaired, true);
            if (is_array($data)) {
                return $data;
            }
        }
        return array();
    }

    private function extract_json_slice($text, $open, $close) {
        $text = (string) $text;
        $start = strpos($text, $open);
        if ($start === false) {
            return '';
        }
        $depth = 0;
        $in_string = false;
        $escape = false;
        $len = strlen($text);
        for ($i = $start; $i < $len; $i++) {
            $ch = $text[$i];
            if ($in_string) {
                if ($escape) {
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;
                    continue;
                }
                if ($ch === '"') {
                    $in_string = false;
                }
                continue;
            }
            if ($ch === '"') {
                $in_string = true;
                continue;
            }
            if ($ch === $open) {
                $depth += 1;
            } elseif ($ch === $close) {
                $depth -= 1;
                if ($depth === 0) {
                    return substr($text, $start, $i - $start + 1);
                }
            }
        }

        $end = strrpos($text, $close);
        if ($end !== false && $end > $start) {
            return substr($text, $start, $end - $start + 1);
        }

        return '';
    }

    private function repair_json_text($json) {
        $json = trim((string) $json);
        if ($json === '') {
            return '';
        }
        $json = preg_replace('/^\\xEF\\xBB\\xBF/', '', $json);
        $json = $this->escape_json_control_chars($json);
        $json = preg_replace('/,\\s*([}\\]])/', '$1', $json);

        if (strpos($json, '"') === false && strpos($json, "'") !== false) {
            $json = preg_replace("/'([^'\\\\]*(?:\\\\.[^'\\\\]*)*)'/", '\"$1\"', $json);
        }

        return trim((string) $json);
    }

    private function escape_json_control_chars($json) {
        $out = '';
        $in_string = false;
        $escape = false;
        $len = strlen((string) $json);
        for ($i = 0; $i < $len; $i++) {
            $ch = $json[$i];
            if ($in_string) {
                if ($escape) {
                    $out .= $ch;
                    $escape = false;
                    continue;
                }
                if ($ch === '\\') {
                    $out .= $ch;
                    $escape = true;
                    continue;
                }
                if ($ch === '"') {
                    $out .= $ch;
                    $in_string = false;
                    continue;
                }
                if ($ch === "\r") {
                    continue;
                }
                if ($ch === "\n") {
                    $out .= '\\n';
                    continue;
                }
                if ($ch === "\t") {
                    $out .= '\\t';
                    continue;
                }
                $out .= $ch;
                continue;
            }

            if ($ch === '"') {
                $in_string = true;
            }
            $out .= $ch;
        }

        return $out;
    }

    private function sanitize_llm_analysis($analysis, $issue) {
        if ($this->is_striking_distance_llm_response($analysis, $issue)) {
            return $this->sanitize_striking_distance_llm_analysis($analysis, $issue);
        }
        if ($this->is_low_ctr_llm_response($analysis, $issue)) {
            return $this->sanitize_low_ctr_llm_analysis($analysis, $issue);
        }
        if ($this->is_llm_response_v2($analysis)) {
            return $this->sanitize_llm_analysis_v2($analysis, $issue);
        }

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
        $issue_type_key = strtoupper((string) $issue_type);
        if ($issue_type_key === 'ORPHAN_PAGE') {
            $fix_type = 'NO_ACTION';
        }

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
        if ($issue_type_key === 'ORPHAN_PAGE') {
            $apply_mode = 'NO_ACTION';
            $action = array();
            if ($explanation['english'] === '' && $explanation['roman_urdu'] === '') {
                $explanation['english'] = __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix');
                $explanation['roman_urdu'] = __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix');
            }
        } else {
            $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);
        }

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

    private function is_striking_distance_llm_response($analysis, $issue) {
        if (!is_array($analysis)) {
            return false;
        }
        $issue_type = isset($issue['issue_type']) ? strtoupper((string) $issue['issue_type']) : '';
        if (!in_array($issue_type, array('STRIKING_DISTANCE_TITLE_FIX', 'STRIKING_DISTANCE_INTRO_FIX', 'STRIKING_DISTANCE_DEPTH_BOOST', 'SD_MISSING_IN_TITLE', 'SD_MISSING_IN_INTRO', 'SD_CONTENT_DEPTH'), true)) {
            return false;
        }
        return isset($analysis['new_title']) || isset($analysis['new_intro']) || isset($analysis['faq_question']) || isset($analysis['suggested_title']) || isset($analysis['suggested_intro']);
    }

    private function is_low_ctr_llm_response($analysis, $issue) {
        if (!is_array($analysis)) {
            return false;
        }
        $issue_type = isset($issue['issue_type']) ? strtoupper((string) $issue['issue_type']) : '';
        if (!in_array($issue_type, array('OPPORTUNITY_LOW_CTR', 'CTR_OPTIMIZATION_NEEDED'), true)) {
            return false;
        }
        return isset($analysis['suggested_title']) || isset($analysis['suggested_meta']);
    }

    private function sanitize_low_ctr_llm_analysis($analysis, $issue) {
        $issue_url = isset($issue['url']) ? (string) $issue['url'] : '';
        $issue_type = isset($issue['issue_type']) ? sanitize_text_field($issue['issue_type']) : 'OPPORTUNITY_LOW_CTR';
        $severity = isset($issue['severity']) ? (int) $issue['severity'] : 3;
        if ($severity < 1 || $severity > 5) {
            $severity = 3;
        }

        $confidence = 0.7;
        if (isset($analysis['confidence']) && is_numeric($analysis['confidence'])) {
            $confidence = (float) $analysis['confidence'];
        }
        if ($confidence < 0) {
            $confidence = 0.0;
        }
        if ($confidence > 1) {
            $confidence = 1.0;
        }

        $evidence = isset($issue['evidence_json']) ? $this->decode_evidence($issue['evidence_json']) : array();
        $post_id = $this->resolve_issue_post_id($issue, is_array($evidence) ? $evidence : array());
        $post_type = $post_id > 0 ? (string) get_post_type($post_id) : '';
        $focus_keyword = $post_id > 0 ? $this->get_yoast_focus_keyword($post_id) : '';

        $new_title_raw = isset($analysis['suggested_title']) ? $analysis['suggested_title'] : (isset($analysis['new_title']) ? $analysis['new_title'] : '');
        $new_meta_raw = isset($analysis['suggested_meta']) ? $analysis['suggested_meta'] : (isset($analysis['new_meta_desc']) ? $analysis['new_meta_desc'] : '');

        $fix_type = 'NO_ACTION';
        $apply_mode = 'REQUIRES_APPROVAL';
        $action = array(
            'target_url' => $issue_url,
            'post_id' => $post_id
        );

        $new_title = $new_title_raw !== '' ? sanitize_text_field((string) $new_title_raw) : '';
        $new_meta = $new_meta_raw !== '' ? sanitize_textarea_field((string) $new_meta_raw) : '';

        $current_title = '';
        $current_meta = '';
        if ($post_id > 0) {
            $current_title = $this->get_effective_title_meta($post_id);
            if ($current_title === '') {
                $current_title = (string) get_the_title($post_id);
            }
            $current_meta = $this->get_effective_meta_description($post_id);
        }

        if ($focus_keyword !== '') {
            if ($new_title !== '' && stripos($new_title, $focus_keyword) === false) {
                $new_title = trim($focus_keyword . ' - ' . $new_title);
            }
            if ($new_meta !== '' && stripos($new_meta, $focus_keyword) === false) {
                $new_meta = trim($focus_keyword . ': ' . $new_meta);
            }
        }

        if ($post_type === 'product') {
            $commercial_terms = array(
                'buy', 'price', 'free', 'delivery', 'shipping', 'ship', 'sale', 'discount',
                'deal', 'offer', 'warranty', 'uae', 'dubai', 'abu dhabi', 'qatar', 'ksa',
                'saudi', 'pakistan', 'pk', 'shop', 'order', 'now', 'online'
            );
            $has_term = function ($text) use ($commercial_terms) {
                $text = strtolower((string) $text);
                foreach ($commercial_terms as $term) {
                    if ($term !== '' && strpos($text, $term) !== false) {
                        return true;
                    }
                }
                return false;
            };
            $has_commercial_current = $has_term($current_title . ' ' . $current_meta);
            $has_commercial_new = $has_term($new_title . ' ' . $new_meta);
            if ($has_commercial_current && !$has_commercial_new && $current_title !== '') {
                $new_title = $current_title;
                if ($focus_keyword !== '' && stripos($new_title, $focus_keyword) === false) {
                    $new_title = trim($focus_keyword . ' - ' . $new_title);
                }
            }
        }

        $surface = AISEO_Utils::page_surface($post_id, $issue_url);
        if (AISEO_Utils::is_commerce_surface($surface) && AISEO_Utils::is_blog_copy($new_title . ' ' . $new_meta)) {
            $new_title = '';
            $new_meta = '';
        }

        if ($new_title !== '') {
            $new_title = $this->truncate_chars($new_title, 60);
        }
        if ($new_meta !== '') {
            $new_meta = $this->truncate_chars($new_meta, 155);
            if (!preg_match('/[.!?]\s*$/', $new_meta)) {
                $new_meta .= '.';
            }
        }
        if ($new_title !== '' || $new_meta !== '') {
            $fix_type = 'META_TAG_UPDATE';
            if ($new_title !== '') {
                $action['seo_title'] = $new_title;
            }
            if ($new_meta !== '') {
                $action['meta_description'] = $new_meta;
            }
            if ($focus_keyword !== '') {
                $action['yoast_focus_keyword'] = $focus_keyword;
            }
            if (!empty($evidence['query'])) {
                $action['notes_for_fix_engine'] = sprintf(/* translators: %s: text */ __('Optimized Snippet for keyword: %s', 'ai-seo-autofix'), (string) $evidence['query']);
            }
        }

        if ($fix_type === 'NO_ACTION') {
            $apply_mode = 'NO_ACTION';
            $action = array();
        }

        $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);
        if ($fix_type !== 'NO_ACTION' && empty($action)) {
            $fix_type = 'NO_ACTION';
            $apply_mode = 'NO_ACTION';
        }

        return array(
            'issue_type' => $issue_type,
            'severity' => $severity,
            'confidence' => $confidence,
            'explanation' => array(
                'english' => __('Low CTR detected. Optimize title and meta description to improve clicks.', 'ai-seo-autofix'),
                'roman_urdu' => __('Low CTR detected. Optimize the title and meta description to improve clicks.', 'ai-seo-autofix')
            ),
            'recommended' => array(
                'primary_fix_type' => $fix_type,
                'apply_mode' => $apply_mode,
                'action' => $action
            )
        );
    }

    private function sanitize_striking_distance_llm_analysis($analysis, $issue) {
        $issue_url = isset($issue['url']) ? (string) $issue['url'] : '';
        $issue_type = isset($issue['issue_type']) ? sanitize_text_field($issue['issue_type']) : 'OTHER';
        $severity = isset($issue['severity']) ? (int) $issue['severity'] : 3;
        if ($severity < 1 || $severity > 5) {
            $severity = 3;
        }

        $confidence = 0.7;
        if (isset($analysis['confidence']) && is_numeric($analysis['confidence'])) {
            $confidence = (float) $analysis['confidence'];
        }
        if ($confidence < 0) {
            $confidence = 0.0;
        }
        if ($confidence > 1) {
            $confidence = 1.0;
        }

        $evidence = isset($issue['evidence_json']) ? $this->decode_evidence($issue['evidence_json']) : array();
        $post_id = $this->resolve_issue_post_id($issue, is_array($evidence) ? $evidence : array());
        $post_type = $post_id > 0 ? (string) get_post_type($post_id) : '';

        $fix_type = 'NO_ACTION';
        $apply_mode = 'REQUIRES_APPROVAL';
        $action = array(
            'target_url' => $issue_url,
            'post_id' => $post_id
        );

        $issue_key = strtoupper((string) $issue_type);
        if (in_array($issue_key, array('STRIKING_DISTANCE_TITLE_FIX', 'SD_MISSING_IN_TITLE'), true)) {
            $new_title_raw = isset($analysis['new_title']) ? $analysis['new_title'] : (isset($analysis['suggested_title']) ? $analysis['suggested_title'] : '');
            $new_title = $new_title_raw !== '' ? sanitize_text_field((string) $new_title_raw) : '';
            $old_title_raw = isset($analysis['old_title']) ? $analysis['old_title'] : '';
            $old_title = $old_title_raw !== '' ? sanitize_text_field((string) $old_title_raw) : '';
            if ($old_title === '' && $post_id > 0) {
                $old_title = $this->get_effective_title_meta($post_id);
                if ($old_title === '') {
                    $old_title = (string) get_the_title($post_id);
                }
            }
            $surface = AISEO_Utils::page_surface($post_id, $issue_url);
            if ($new_title !== '' && AISEO_Utils::is_commerce_surface($surface) && AISEO_Utils::is_blog_copy($new_title)) {
                $new_title = '';
            }
            if ($new_title !== '') {
                $fix_type = 'META_TAG_UPDATE';
                $action['seo_title'] = $new_title;
                if ($old_title !== '') {
                    $action['old_title'] = $old_title;
                }
            }
        } elseif (in_array($issue_key, array('STRIKING_DISTANCE_INTRO_FIX', 'SD_MISSING_IN_INTRO'), true)) {
            $new_intro_raw = isset($analysis['new_intro']) ? $analysis['new_intro'] : (isset($analysis['suggested_intro']) ? $analysis['suggested_intro'] : '');
            $old_intro_raw = isset($analysis['old_intro']) ? $analysis['old_intro'] : '';
            if ($post_type === 'product') {
                $new_intro = $new_intro_raw !== '' ? wp_kses_post((string) $new_intro_raw) : '';
                $old_intro = $old_intro_raw !== '' ? wp_kses_post((string) $old_intro_raw) : '';
            } else {
                $new_intro = $new_intro_raw !== '' ? sanitize_textarea_field((string) $new_intro_raw) : '';
                $old_intro = $old_intro_raw !== '' ? sanitize_textarea_field((string) $old_intro_raw) : '';
            }
            if ($old_intro === '' && $post_id > 0) {
                if ($post_type === 'product') {
                    $old_intro = (string) get_post_field('post_excerpt', $post_id);
                } else {
                    $content = (string) get_post_field('post_content', $post_id);
                    $old_intro = wp_trim_words(wp_strip_all_tags($content), 60, '...');
                }
            }
            $surface = AISEO_Utils::page_surface($post_id, $issue_url);
            if ($new_intro !== '' && AISEO_Utils::is_commerce_surface($surface) && AISEO_Utils::is_blog_copy($new_intro)) {
                $new_intro = '';
            }
            if ($new_intro !== '') {
                if ($post_type === 'product') {
                    $fix_type = 'SHORT_DESC_UPDATE';
                    $action['short_desc_new'] = $new_intro;
                    if ($old_intro !== '') {
                        $action['short_desc_old'] = $old_intro;
                    }
                } else {
                    $fix_type = 'INTRO_UPDATE';
                    $action['intro_new'] = $new_intro;
                    if ($old_intro !== '') {
                        $action['intro_old'] = $old_intro;
                    }
                }
            }
        } elseif (in_array($issue_key, array('STRIKING_DISTANCE_DEPTH_BOOST', 'SD_CONTENT_DEPTH'), true)) {
            $question = isset($analysis['faq_question']) ? sanitize_text_field((string) $analysis['faq_question']) : '';
            $answer = isset($analysis['faq_answer']) ? sanitize_textarea_field((string) $analysis['faq_answer']) : '';
            $surface = AISEO_Utils::page_surface($post_id, $issue_url);
            if ($question !== '' && $answer !== '' && AISEO_Utils::is_commerce_surface($surface) && AISEO_Utils::is_blog_copy($question . ' ' . $answer)) {
                $question = '';
                $answer = '';
            }
            if ($question !== '' && $answer !== '') {
                $fix_type = 'CONTENT_EXPANSION';
                $action['content_addition'] = "FAQ: " . $question . "\n" . $answer;
                $action['faq_question'] = $question;
                $action['faq_answer'] = $answer;
            }
        }

        if ($fix_type === 'NO_ACTION') {
            $apply_mode = 'NO_ACTION';
            $action = array();
        }

        $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);
        if ($fix_type !== 'NO_ACTION' && empty($action)) {
            $fix_type = 'NO_ACTION';
            $apply_mode = 'NO_ACTION';
        }

        return array(
            'issue_type' => $issue_type,
            'severity' => $severity,
            'confidence' => $confidence,
            'explanation' => array(
                'english' => __('On-page tweak suggestion generated for striking distance keyword.', 'ai-seo-autofix'),
                'roman_urdu' => __('On-page tweak suggestion generated for a striking-distance keyword.', 'ai-seo-autofix')
            ),
            'recommended' => array(
                'primary_fix_type' => $fix_type,
                'apply_mode' => $apply_mode,
                'action' => $action
            )
        );
    }

    private function is_llm_response_v2($analysis) {
        if (!is_array($analysis)) {
            return false;
        }
        return isset($analysis['action_type']) || isset($analysis['fix_data']) || isset($analysis['confidence_score']) || isset($analysis['proposed_action']);
    }

    private function sanitize_llm_analysis_v2($analysis, $issue) {
        $issue_url = isset($issue['url']) ? (string) $issue['url'] : '';
        $issue_type = isset($analysis['issue_type']) ? sanitize_text_field($analysis['issue_type']) : (isset($issue['issue_type']) ? (string) $issue['issue_type'] : 'OTHER');
        $severity = isset($issue['severity']) ? (int) $issue['severity'] : 2;
        if ($severity < 1 || $severity > 5) {
            $severity = 2;
        }

        $confidence = isset($analysis['confidence_score']) && is_numeric($analysis['confidence_score']) ? (float) $analysis['confidence_score'] : 0.5;
        if ($confidence < 0) {
            $confidence = 0.0;
        }
        if ($confidence > 1) {
            $confidence = 1.0;
        }

        $explanation_text = '';
        if (isset($analysis['explanation'])) {
            if (is_string($analysis['explanation'])) {
                $explanation_text = $analysis['explanation'];
            } elseif (is_array($analysis['explanation']) && isset($analysis['explanation']['english'])) {
                $explanation_text = (string) $analysis['explanation']['english'];
            }
        }
        $explanation_text = sanitize_text_field($explanation_text);
        $explanation = array(
            'english' => $explanation_text,
            'roman_urdu' => $explanation_text
        );

        $action_type = strtoupper(trim((string) (isset($analysis['action_type']) ? $analysis['action_type'] : (isset($analysis['proposed_action']) ? $analysis['proposed_action'] : ''))));
        $action_type = str_replace(array(' ', '-'), '_', $action_type);
        $action_aliases = array(
            'META' => 'META_UPDATE',
            'META_TAG_UPDATE' => 'META_UPDATE',
            'META_TAG' => 'META_UPDATE',
            'CONTENT' => 'CONTENT_EXPANSION',
            'CONTENT_UPDATE' => 'CONTENT_EXPANSION',
            'CONTENT_ADD' => 'CONTENT_EXPANSION',
            'CANONICAL' => 'CANONICAL_FIX',
            'CANONICAL_OVERRIDE' => 'CANONICAL_FIX',
            'CANONICAL_UPDATE' => 'CANONICAL_FIX',
            'REDIRECT_301' => 'REDIRECT',
            '301_REDIRECT' => 'REDIRECT',
            'REDIRECTS' => 'REDIRECT',
            'NOACTION' => 'NO_ACTION',
            'NONE' => 'NO_ACTION'
        );
        if (isset($action_aliases[$action_type])) {
            $action_type = $action_aliases[$action_type];
        }
        $target_post_id = isset($analysis['target_post_id']) ? (int) $analysis['target_post_id'] : 0;
        $fix_data = isset($analysis['fix_data']) && is_array($analysis['fix_data']) ? $analysis['fix_data'] : (isset($analysis['fix_details']) && is_array($analysis['fix_details']) ? $analysis['fix_details'] : array());
        $redirect_url = isset($fix_data['redirect_url']) ? trim((string) $fix_data['redirect_url']) : (isset($fix_data['target_url']) ? trim((string) $fix_data['target_url']) : '');
        $canonical_url = isset($fix_data['canonical_url']) ? trim((string) $fix_data['canonical_url']) : (isset($fix_data['new_canonical']) ? trim((string) $fix_data['new_canonical']) : '');
        if ($redirect_url === '' && $canonical_url !== '') {
            $redirect_url = $canonical_url;
        }
        $meta_title = isset($fix_data['new_title']) ? (string) $fix_data['new_title'] : (isset($fix_data['meta_title']) ? (string) $fix_data['meta_title'] : '');
        $meta_desc = isset($fix_data['new_meta_desc']) ? (string) $fix_data['new_meta_desc'] : (isset($fix_data['meta_desc']) ? (string) $fix_data['meta_desc'] : '');
        $content_addition = isset($fix_data['content_addition']) ? (string) $fix_data['content_addition'] : '';
        $focus_keyword = isset($fix_data['yoast_focus_keyword']) ? (string) $fix_data['yoast_focus_keyword'] : '';
        $evidence = isset($issue['evidence_json']) ? $this->decode_evidence($issue['evidence_json']) : array();
        $surface_post_id = $target_post_id > 0 ? $target_post_id : $this->resolve_issue_post_id($issue, is_array($evidence) ? $evidence : array());
        $surface = AISEO_Utils::page_surface($surface_post_id, $issue_url);
        if (AISEO_Utils::is_commerce_surface($surface)) {
            if (AISEO_Utils::is_blog_copy($meta_title . ' ' . $meta_desc)) {
                $meta_title = '';
                $meta_desc = '';
            }
            if (AISEO_Utils::is_blog_copy($content_addition)) {
                $content_addition = '';
            }
            if ($action_type === 'CONTENT_EXPANSION' && $content_addition === '' && ($meta_title !== '' || $meta_desc !== '')) {
                $action_type = 'META_UPDATE';
            }
        }

        $notes_parts = array();
        if ($content_addition !== '') {
            $notes_parts[] = sprintf(/* translators: %s: text */ __('Content addition suggested: %s', 'ai-seo-autofix'), $this->truncate_text(wp_strip_all_tags($content_addition), 300));
        }
        if ($focus_keyword !== '') {
            $notes_parts[] = sprintf(/* translators: %s: text */ __('Suggested focus keyword: %s', 'ai-seo-autofix'), $this->truncate_text($focus_keyword, 80));
        }

        $issue_type_key = strtoupper((string) (isset($issue['issue_type']) ? $issue['issue_type'] : ''));
        $is_noindex_issue = $issue_type_key !== '' && strpos($issue_type_key, 'NOINDEX') !== false;

        $fix_type = 'NO_ACTION';
        $apply_mode = 'NO_ACTION';
        $action = array();

        if (!in_array($action_type, array('REDIRECT', 'CANONICAL_FIX', 'META_UPDATE', 'CONTENT_EXPANSION', 'NO_ACTION'), true)) {
            $action_type = '';
        }
        if ($action_type === '') {
            if ($canonical_url !== '') {
                $action_type = 'CANONICAL_FIX';
            } elseif ($redirect_url !== '') {
                $action_type = 'REDIRECT';
            } elseif ($content_addition !== '') {
                $action_type = 'CONTENT_EXPANSION';
            } elseif ($meta_title !== '' || $meta_desc !== '' || $focus_keyword !== '') {
                $action_type = 'META_UPDATE';
            }
        }

        if ($issue_type_key === 'ORPHAN_PAGE') {
            $fix_type = 'NO_ACTION';
            $apply_mode = 'NO_ACTION';
            $action = array();
            if ($explanation['english'] === '' && $explanation['roman_urdu'] === '') {
                $explanation['english'] = __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix');
                $explanation['roman_urdu'] = __('No internal links were detected for this page. Add internal links from relevant pages to improve crawl and rankings.', 'ai-seo-autofix');
            }
        } elseif ($action_type === 'REDIRECT') {
            $fix_type = 'REDIRECT_301';
            $apply_mode = 'REQUIRES_APPROVAL';
            $action = array(
                'target_url' => $issue_url,
                'redirect_target' => $redirect_url
            );
        } elseif ($action_type === 'CANONICAL_FIX') {
            $fix_type = 'CANONICAL_OVERRIDE';
            $apply_mode = 'REQUIRES_APPROVAL';
            $action = array(
                'target_url' => $issue_url,
                'new_canonical' => $redirect_url
            );
        } elseif ($action_type === 'META_UPDATE') {
            if ($is_noindex_issue) {
                $fix_type = 'NOINDEX_TO_INDEX';
                $apply_mode = 'REQUIRES_APPROVAL';
                $action = array(
                    'target_url' => $issue_url
                );
                if ($meta_title !== '' || $meta_desc !== '') {
                    $notes_parts[] = __('Meta suggestions provided alongside noindex fix.', 'ai-seo-autofix');
                }
            } else {
                $fix_type = 'META_TAG_UPDATE';
                $apply_mode = 'REQUIRES_APPROVAL';
                $action = array(
                    'target_url' => $issue_url,
                    'seo_title' => $meta_title,
                    'meta_description' => $meta_desc
                );
                if ($focus_keyword !== '') {
                    $action['yoast_focus_keyword'] = $focus_keyword;
                }
            }
        } elseif ($action_type === 'CONTENT_EXPANSION') {
            if ($content_addition !== '') {
                $fix_type = 'CONTENT_EXPANSION';
                $apply_mode = 'REQUIRES_APPROVAL';
                $action = array(
                    'target_url' => $issue_url,
                    'seo_title' => $meta_title,
                    'meta_description' => $meta_desc,
                    'content_addition' => $content_addition
                );
                if ($focus_keyword !== '') {
                    $action['yoast_focus_keyword'] = $focus_keyword;
                }
            } else {
                $fix_type = 'NO_ACTION';
                $apply_mode = 'NO_ACTION';
            }
        }

        if ($target_post_id > 0) {
            $action['post_id'] = $target_post_id;
        }
        if (!empty($notes_parts)) {
            $action['notes_for_fix_engine'] = trim(implode(' ', $notes_parts));
        }

        if ($issue_type_key !== 'ORPHAN_PAGE') {
            $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);
        }
        if ($fix_type !== 'NO_ACTION' && empty($action)) {
            $fix_type = 'NO_ACTION';
            $apply_mode = 'NO_ACTION';
        }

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
        $aliases = array(
            'META_UPDATE' => 'META_TAG_UPDATE',
            'META_TAG' => 'META_TAG_UPDATE',
            'CONTENT' => 'CONTENT_EXPANSION',
            'CONTENT_UPDATE' => 'CONTENT_EXPANSION',
            'CONTENT_ADD' => 'CONTENT_EXPANSION',
            'CANONICAL_FIX' => 'CANONICAL_OVERRIDE',
            'CANONICAL' => 'CANONICAL_OVERRIDE',
            'REDIRECT' => 'REDIRECT_301',
            'REDIRECTS' => 'REDIRECT_301',
            'REDIRECT_301' => 'REDIRECT_301',
            '301_REDIRECT' => 'REDIRECT_301'
        );
        if (isset($aliases[$fix_type])) {
            $fix_type = $aliases[$fix_type];
        }
        $allowed = array(
            'REDIRECT_301',
            'CANONICAL_OVERRIDE',
            'NOINDEX_TO_INDEX',
            'INDEX_TO_NOINDEX',
            'META_TAG_UPDATE',
            'INTRO_UPDATE',
            'SHORT_DESC_UPDATE',
            'CONTENT_EXPANSION',
            'SCHEMA_JSONLD',
            'SCHEMA_PRODUCT',
            'SCHEMA_LOCALBIZ',
            'IMAGE_ALT_UPDATE',
            'NO_ACTION'
        );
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
            'seo_title' => '',
            'meta_description' => '',
            'content_addition' => '',
            'yoast_focus_keyword' => '',
            'intro_new' => '',
            'intro_old' => '',
            'short_desc_new' => '',
            'short_desc_old' => '',
            'faq_question' => '',
            'faq_answer' => '',
            'schema_jsonld' => array(),
            'attachment_id' => 0,
            'image_alt' => '',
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
        if (isset($action['attachment_id'])) {
            $clean['attachment_id'] = max(0, (int) $action['attachment_id']);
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
            if (AISEO_Utils::should_stay_noindex($clean['post_id'], $clean['target_url'])) {
                return array();
            }
            $clean['robots_change'] = array('add' => array('index'), 'remove' => array('noindex'));
            return $clean;
        }

        if ($fix_type === 'INDEX_TO_NOINDEX') {
            $clean['robots_change'] = array('add' => array('noindex'), 'remove' => array('index'));
            return $clean;
        }

        if ($fix_type === 'META_TAG_UPDATE') {
            if (isset($action['seo_title'])) {
                $clean['seo_title'] = sanitize_text_field((string) $action['seo_title']);
            }
            if (isset($action['meta_description'])) {
                $clean['meta_description'] = sanitize_textarea_field((string) $action['meta_description']);
            }
            if (isset($action['yoast_focus_keyword'])) {
                $clean['yoast_focus_keyword'] = sanitize_text_field((string) $action['yoast_focus_keyword']);
            }
            if ($clean['seo_title'] === '' && $clean['meta_description'] === '' && $clean['yoast_focus_keyword'] === '') {
                return array();
            }
            if ($clean['post_id'] <= 0 && $clean['target_url'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'INTRO_UPDATE') {
            if (isset($action['intro_new'])) {
                $clean['content_addition'] = '';
                $clean['intro_new'] = sanitize_textarea_field((string) $action['intro_new']);
            }
            if (isset($action['intro_old'])) {
                $clean['intro_old'] = sanitize_textarea_field((string) $action['intro_old']);
            }
            if (empty($clean['intro_new'])) {
                return array();
            }
            if ($clean['post_id'] <= 0 && $clean['target_url'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'SHORT_DESC_UPDATE') {
            if (isset($action['short_desc_new'])) {
                $clean['short_desc_new'] = wp_kses_post((string) $action['short_desc_new']);
            }
            if (isset($action['short_desc_old'])) {
                $clean['short_desc_old'] = wp_kses_post((string) $action['short_desc_old']);
            }
            if (empty($clean['short_desc_new'])) {
                return array();
            }
            if ($clean['post_id'] <= 0 && $clean['target_url'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'CONTENT_EXPANSION') {
            if (isset($action['seo_title'])) {
                $clean['seo_title'] = sanitize_text_field((string) $action['seo_title']);
            }
            if (isset($action['meta_description'])) {
                $clean['meta_description'] = sanitize_textarea_field((string) $action['meta_description']);
            }
            if (isset($action['content_addition'])) {
                $clean['content_addition'] = sanitize_textarea_field((string) $action['content_addition']);
            }
            if (isset($action['yoast_focus_keyword'])) {
                $clean['yoast_focus_keyword'] = sanitize_text_field((string) $action['yoast_focus_keyword']);
            }
            if (isset($action['faq_question'])) {
                $clean['faq_question'] = sanitize_text_field((string) $action['faq_question']);
            }
            if (isset($action['faq_answer'])) {
                $clean['faq_answer'] = sanitize_textarea_field((string) $action['faq_answer']);
            }
            if ($clean['content_addition'] === '') {
                return array();
            }
            if ($clean['post_id'] <= 0 && $clean['target_url'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'SCHEMA_JSONLD') {
            if (isset($action['schema_jsonld']) && (is_array($action['schema_jsonld']) || is_object($action['schema_jsonld']))) {
                $decoded = json_decode(wp_json_encode($action['schema_jsonld'], JSON_UNESCAPED_SLASHES), true);
                $clean['schema_jsonld'] = is_array($decoded) ? $decoded : array();
            } elseif (isset($action['schema_jsonld']) && is_string($action['schema_jsonld'])) {
                $decoded = AISEO_Utils::json_decode($action['schema_jsonld']);
                $clean['schema_jsonld'] = is_array($decoded) ? $decoded : array();
            }
            if (empty($clean['schema_jsonld'])) {
                return array();
            }
            if ($clean['post_id'] <= 0 && $clean['target_url'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'SCHEMA_PRODUCT' || $fix_type === 'SCHEMA_LOCALBIZ') {
            if (isset($action['schema_jsonld']) && (is_array($action['schema_jsonld']) || is_object($action['schema_jsonld']))) {
                $decoded = json_decode(wp_json_encode($action['schema_jsonld'], JSON_UNESCAPED_SLASHES), true);
                $clean['schema_jsonld'] = is_array($decoded) ? $decoded : array();
            } elseif (isset($action['schema_jsonld']) && is_string($action['schema_jsonld'])) {
                $decoded = AISEO_Utils::json_decode($action['schema_jsonld']);
                $clean['schema_jsonld'] = is_array($decoded) ? $decoded : array();
            }
            if (empty($clean['schema_jsonld'])) {
                return array();
            }
            if ($clean['post_id'] <= 0 && $clean['target_url'] === '') {
                return array();
            }
            return $clean;
        }

        if ($fix_type === 'IMAGE_ALT_UPDATE') {
            if (isset($action['image_alt'])) {
                $clean['image_alt'] = sanitize_text_field((string) $action['image_alt']);
            }
            if ($clean['attachment_id'] <= 0) {
                return array();
            }
            if ($clean['image_alt'] === '') {
                return array();
            }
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

    private function auto_redirect_canonical_enabled() {
        $settings = $this->get_settings();
        if (!is_array($settings)) {
            return false;
        }
        $value = isset($settings['auto_redirect_canonical']) ? $settings['auto_redirect_canonical'] : '';
        if (is_bool($value)) {
            return $value;
        }
        $value = strtolower(trim((string) $value));
        return in_array($value, array('1', 'true', 'yes', 'on'), true);
    }

    private function llm_is_configured($settings) {
        if (!is_array($settings)) {
            return false;
        }
        foreach (array('openai_api_key', 'gemini_api_key', 'claude_api_key', 'deepseek_api_key', 'grok_api_key') as $field) {
            if (AISEO_Utils::secret_is_set(isset($settings[$field]) ? $settings[$field] : '')) {
                return true;
            }
        }
        return false;
    }
}
