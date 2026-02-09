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
        // TODO: deeper audits.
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
            return array('ok' => false, 'error' => 'Missing GSC property');
        }

        $gsc_pages = $this->get_top_gsc_pages($property, 8);
        $urls = array_keys($gsc_pages);
        foreach ($this->get_recent_post_urls(8) as $url) {
            $urls[] = $url;
        }
        $urls[] = home_url('/');
        $urls = array_values(array_unique(array_filter($urls)));
        if (empty($urls)) {
            return array('ok' => true, 'checked' => 0, 'upserts' => 0);
        }

        $checked = 0;
        $upserts = 0;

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

            if (!$this->coverage_indicates_problem($coverage, $indexing_state, $page_fetch_state, $robots_state)) {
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
            if (!is_array($analysis) || !isset($analysis['issue_type']) || $analysis['issue_type'] === 'OTHER') {
                continue;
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
                $last_status = isset($sitemap['lastSubmitted']) ? (string) $sitemap['lastSubmitted'] : '';
                $is_pending = strpos(strtolower($last_status), 'pending') !== false;
                if ($is_pending) {
                    $this->db->upsert_open_issue(array(
                        'snapshot_id' => 0,
                        'issue_type' => 'SITEMAP_ERROR',
                        'severity' => 4,
                        'url' => $path,
                        'evidence' => array(
                            'source' => 'gsc_sitemaps',
                            'sitemap' => $sitemap,
                            'impact_score' => 70,
                            'human_explanation' => 'Google sitemap processing pending hai. Sitemap URL aur access check karein.'
                        ),
                        'recommended_fix_type' => 'RESUBMIT_SITEMAP',
                        'status' => 'new'
                    ));
                }
            }
        }

        return array('ok' => true, 'checked' => $checked, 'upserts' => $upserts);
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
                'notes_for_fix_engine' => 'Suggested by 404 matcher based on slug/title/category similarity.'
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
                        'human_explanation' => 'Product schema missing hai. Rich results ke liye Product + Offer fields add karna zaroori hai.'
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
                            'notes_for_fix_engine' => 'Generated Product schema suggestion (WooCommerce aware).'
                        )
                    );
                }
                continue;
            }

            if ($this->post_has_schema_type($post_id, array('article', 'blogposting', 'faqpage'))) {
                continue;
            }

            $faq_items = $this->extract_faq_items($post->post_content);
            $schema_type = count($faq_items) >= 2 ? 'FAQPage' : 'BlogPosting';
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
                        ? 'FAQ content mila hai. FAQ schema add karne se SERP mein rich result chance barhta hai.'
                        : 'Article schema missing hai. Structured data add karne se CTR improve ho sakti hai.'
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
                        'notes_for_fix_engine' => 'Generated schema suggestion. Approval recommended.'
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
                            'human_explanation' => 'LocalBusiness schema ke liye business settings incomplete hain. Missing fields save karein.'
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
                        'human_explanation' => 'LocalBusiness schema missing hai. Is se local SEO signals improve hotay hain.'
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
                            'notes_for_fix_engine' => 'Generated LocalBusiness schema from plugin settings.'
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
                    'human_explanation' => 'Meta title/description weak ya missing hai. Behtar snippet se CTR improve hoti hai.'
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
                    'notes_for_fix_engine' => 'Generated meta tag suggestion. Approval recommended.'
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

        return array('ok' => true, 'checked' => $checked, 'issues' => $issues);
    }

    public function run_performance_issue_detection($days = 28) {
        $days = max(7, (int) $days);
        if (!$this->gsc || !method_exists($this->gsc, 'get_performance_data')) {
            return array('ok' => false, 'error' => 'Missing GSC performance client');
        }
        $property = $this->get_primary_gsc_property();
        if ($property === '') {
            return array('ok' => false, 'error' => 'Missing GSC property');
        }

        $recent = $this->gsc->get_performance_data($days);
        if (empty($recent['ok'])) {
            return array('ok' => false, 'error' => isset($recent['error']) ? $recent['error'] : 'GSC performance fetch failed');
        }
        if (empty($recent['rows']) || !is_array($recent['rows'])) {
            return array('ok' => true, 'checked' => 0, 'issues' => 0);
        }

        $prev_start = gmdate('Y-m-d', strtotime('-' . ($days * 2) . ' days'));
        $prev_end = gmdate('Y-m-d', strtotime('-' . ($days + 1) . ' days'));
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

        $striking = array();
        $decay = array();
        $min_impressions = 100;
        $min_position = 10.0;
        $max_position = 20.0;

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
            $post_id = (int) url_to_postid($url);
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

            if ($position > $min_position && $position <= $max_position && $impressions >= $min_impressions) {
                $candidate = array(
                    'query' => $query,
                    'post_id' => $post_id,
                    'clicks' => $clicks,
                    'impressions' => $impressions,
                    'ctr' => $ctr,
                    'position' => $position
                );
                if (!isset($striking[$url])) {
                    $striking[$url] = $candidate;
                } else {
                    $current = $striking[$url];
                    if ($candidate['impressions'] > $current['impressions'] || ($candidate['impressions'] === $current['impressions'] && $candidate['position'] < $current['position'])) {
                        $striking[$url] = $candidate;
                    }
                }
            }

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
        foreach ($striking as $url => $candidate) {
            $severity = $candidate['impressions'] >= 1000 ? 4 : 3;
            $impact_score = $this->estimate_impact_score($severity, 'STRIKING_DISTANCE', $url, $candidate['clicks'], $candidate['impressions']);
            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'STRIKING_DISTANCE',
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
                    'window_start' => gmdate('Y-m-d', strtotime('-' . $days . ' days')),
                    'window_end' => gmdate('Y-m-d'),
                    'impact_score' => $impact_score,
                    'human_explanation' => 'Query is in striking distance (positions 11-20) with strong impressions. Optimize title/meta and add a short expert tip or FAQ.'
                ),
                'recommended_fix_type' => 'CONTENT_EXPANSION',
                'status' => 'new'
            ));
            if ($issue_id > 0) {
                $issues += 1;
            }
        }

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
                    'window_start' => gmdate('Y-m-d', strtotime('-' . $days . ' days')),
                    'window_end' => gmdate('Y-m-d'),
                    'prev_window_start' => $prev_start,
                    'prev_window_end' => $prev_end,
                    'impact_score' => $impact_score,
                    'human_explanation' => 'Traffic and rankings dropped versus previous period. Refresh content and add new sections to recover.'
                ),
                'recommended_fix_type' => 'CONTENT_EXPANSION',
                'status' => 'new'
            ));
            if ($issue_id > 0) {
                $issues += 1;
            }
        }

        return array('ok' => true, 'checked' => count($recent['rows']), 'issues' => $issues);
    }

    public function detect_striking_distance_keywords($days = 30, $min_impressions = 100, $force = false) {
        $days = max(7, (int) $days);
        $min_impressions = max(1, (int) $min_impressions);

        if (!$this->gsc || !method_exists($this->gsc, 'get_performance_data')) {
            return array('ok' => false, 'error' => 'Missing GSC performance client');
        }

        $cache_key = 'aiseo_gsc_perf_cache_' . $days;
        $cached = (!$force) ? get_transient($cache_key) : false;
        $items = array();

        if (is_array($cached) && !empty($cached['items'])) {
            $items = $cached['items'];
        } else {
            $result = $this->gsc->get_performance_data($days);
            if (empty($result['ok'])) {
                return array(
                    'ok' => false,
                    'error' => isset($result['error']) ? $result['error'] : 'GSC performance fetch failed',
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
        $candidates = array();

        foreach ($items as $item) {
            $query = isset($item['query']) ? (string) $item['query'] : '';
            $url = isset($item['page']) ? AISEO_Utils::normalize_url((string) $item['page']) : '';
            if ($query === '' || $url === '') {
                continue;
            }

            $post_id = (int) url_to_postid($url);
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

            if ($position > 10.0 && $position <= 20.0 && $impressions >= $min_impressions) {
                if (!isset($candidates[$url])) {
                    $candidates[$url] = $row;
                } else {
                    $existing = $candidates[$url];
                    if ($impressions > $existing['impressions'] || ($impressions === $existing['impressions'] && $position < $existing['position'])) {
                        $candidates[$url] = $row;
                    }
                }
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
        foreach ($candidates as $url => $row) {
            $severity = $row['impressions'] >= 1000 ? 4 : 3;
            $impact_score = $this->estimate_impact_score($severity, 'STRIKING_DISTANCE_OPTIMIZATION', $url, $row['clicks'], $row['impressions']);

            $issue_id = (int) $this->db->upsert_open_issue(array(
                'snapshot_id' => 0,
                'issue_type' => 'STRIKING_DISTANCE_OPTIMIZATION',
                'severity' => $severity,
                'url' => $url,
                'evidence' => array(
                    'source' => 'gsc_search_analytics',
                    'query' => $row['query'],
                    'post_id' => $row['post_id'],
                    'clicks_28d' => $row['clicks'],
                    'impressions_28d' => $row['impressions'],
                    'ctr' => $row['ctr'],
                    'avg_position' => $row['position'],
                    'impact_score' => $impact_score,
                    'human_explanation' => 'Query is ranking on page 2 with strong impressions. Update title and add the keyword in the first H2 to push to page 1.'
                ),
                'recommended_fix_type' => 'CONTENT_EXPANSION',
                'status' => 'new'
            ));
            if ($issue_id > 0) {
                $issues += 1;
            }
        }

        return array('ok' => true, 'checked' => count($items), 'issues' => $issues);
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
                    'human_explanation' => 'Is page ke internal links detect nahi huay. Internal linking se crawl aur ranking dono improve hotay hain.'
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
            return array('ok' => false, 'error' => 'Missing GSC client');
        }

        $property = $this->get_primary_gsc_property();
        if ($property === '') {
            return array('ok' => false, 'error' => 'Missing GSC property');
        }

        $cache_key = 'aiseo_ctr_change_' . $days;
        $cached = (!$force) ? get_transient($cache_key) : false;
        if (is_array($cached) && isset($cached['ok'])) {
            return $cached;
        }

        $current = $this->gsc->fetch_search_analytics($property, array(
            'startDate' => gmdate('Y-m-d', strtotime('-' . $days . ' days')),
            'endDate' => gmdate('Y-m-d'),
            'dimensions' => array('page'),
            'rowLimit' => 1000,
            'searchType' => 'web'
        ));
        $previous = $this->gsc->fetch_search_analytics($property, array(
            'startDate' => gmdate('Y-m-d', strtotime('-' . ($days * 2) . ' days')),
            'endDate' => gmdate('Y-m-d', strtotime('-' . ($days + 1) . ' days')),
            'dimensions' => array('page'),
            'rowLimit' => 1000,
            'searchType' => 'web'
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
            'previous' => $sum_previous
        );
        set_transient($cache_key, $payload, 6 * HOUR_IN_SECONDS);
        return $payload;
    }

    public function get_pagespeed_score_snapshot($url = '', $force = false) {
        $settings = $this->get_settings();
        $api_key = isset($settings['pagespeed_api_key']) ? trim((string) $settings['pagespeed_api_key']) : '';
        if ($api_key === '') {
            return array('ok' => false, 'error' => 'Missing PageSpeed API key');
        }

        $url = $url !== '' ? (string) $url : home_url('/');
        $cache_key = 'aiseo_pagespeed_score_' . md5($url);
        $cached = (!$force) ? get_transient($cache_key) : false;
        if (is_array($cached) && isset($cached['ok'])) {
            return $cached;
        }

        $psi = $this->fetch_pagespeed_metrics($url, $api_key);
        if (empty($psi['ok'])) {
            return array('ok' => false, 'error' => isset($psi['error']) ? $psi['error'] : 'PageSpeed API error');
        }

        $score = null;
        $raw = isset($psi['raw']) ? $psi['raw'] : array();
        if (isset($raw['lighthouseResult']['categories']['performance']['score'])) {
            $score = (float) $raw['lighthouseResult']['categories']['performance']['score'];
        }
        if ($score === null) {
            return array('ok' => false, 'error' => 'Missing PSI score');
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

    public function run_cwv_detection() {
        $settings = $this->get_settings();
        $api_key = isset($settings['pagespeed_api_key']) ? trim((string) $settings['pagespeed_api_key']) : '';
        if ($api_key === '') {
            return array('ok' => false, 'error' => 'Missing PageSpeed API key');
        }

        $urls = array(home_url('/'));
        foreach ($this->get_recent_post_urls(3) as $url) {
            $urls[] = $url;
        }
        $urls = array_values(array_unique(array_filter($urls)));
        $urls = array_slice($urls, 0, 4);

        $issues = 0;
        $checked = 0;
        foreach ($urls as $idx => $url) {
            if ($idx > 0) {
                // Basic quota safety for free PSI keys.
                usleep(450000);
            }
            $psi = $this->fetch_pagespeed_metrics($url, $api_key);
            if (empty($psi['ok'])) {
                $psi_error = isset($psi['error']) ? strtolower((string) $psi['error']) : '';
                if ($psi_error !== '' && (strpos($psi_error, 'quota') !== false || strpos($psi_error, 'rate') !== false)) {
                    break;
                }
                continue;
            }
            $checked += 1;

            $lcp_ms = isset($psi['lcp_ms']) ? (int) $psi['lcp_ms'] : 0;
            $cls = isset($psi['cls']) ? (float) $psi['cls'] : 0.0;

            if ($lcp_ms > 2500) {
                $severity = $lcp_ms > 4000 ? 4 : 3;
                $impact_score = $this->estimate_impact_score($severity, 'CWV_LCP_HIGH', $url, 0, 0);
                $issue_id = (int) $this->db->upsert_open_issue(array(
                    'snapshot_id' => 0,
                    'issue_type' => 'CWV_LCP_HIGH',
                    'severity' => $severity,
                    'url' => $url,
                    'evidence' => array(
                        'source' => 'pagespeed_insights',
                        'lcp_ms' => $lcp_ms,
                        'cls' => $cls,
                        'impact_score' => $impact_score,
                        'human_explanation' => 'LCP slow hai. Hero image, render-blocking CSS/JS, aur server TTFB optimize karein.',
                        'suggested_fixes' => array(
                            'Hero image ko compress/WebP mein convert karein',
                            'Critical CSS inline karein, baqi defer karein',
                            'Third-party scripts ko delay karein'
                        )
                    ),
                    'recommended_fix_type' => 'NO_ACTION',
                    'status' => 'new'
                ));
                if ($issue_id > 0) {
                    $issues += 1;
                }
            } else {
                $this->resolve_issue_if_open('CWV_LCP_HIGH', $url);
            }

            if ($cls > 0.10) {
                $severity = $cls > 0.25 ? 4 : 3;
                $impact_score = $this->estimate_impact_score($severity, 'CWV_CLS_HIGH', $url, 0, 0);
                $issue_id = (int) $this->db->upsert_open_issue(array(
                    'snapshot_id' => 0,
                    'issue_type' => 'CWV_CLS_HIGH',
                    'severity' => $severity,
                    'url' => $url,
                    'evidence' => array(
                        'source' => 'pagespeed_insights',
                        'lcp_ms' => $lcp_ms,
                        'cls' => $cls,
                        'impact_score' => $impact_score,
                        'human_explanation' => 'CLS high hai. Layout shift rokne ke liye media dimensions aur stable containers use karein.',
                        'suggested_fixes' => array(
                            'Images aur iframes ke width/height attributes set karein',
                            'Ads/embeds ke liye reserved space rakhein',
                            'Above-the-fold dynamic inserts avoid karein'
                        )
                    ),
                    'recommended_fix_type' => 'NO_ACTION',
                    'status' => 'new'
                ));
                if ($issue_id > 0) {
                    $issues += 1;
                }
            } else {
                $this->resolve_issue_if_open('CWV_CLS_HIGH', $url);
            }
        }

        return array('ok' => true, 'checked' => $checked, 'issues' => $issues);
    }

    public function run_sitemap_submit($force = false) {
        $property = $this->get_primary_gsc_property();
        if ($property === '' || !$this->gsc) {
            return array('ok' => false, 'error' => 'Missing GSC property');
        }

        $sitemap_url = $this->detect_sitemap_url();
        if ($sitemap_url === '') {
            return array('ok' => false, 'error' => 'Could not detect sitemap URL');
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
                    'error' => $error_text !== '' ? $error_text : 'Unknown error',
                    'impact_score' => 75,
                    'human_explanation' => 'Sitemap submit fail hua. GSC permissions/property mapping verify karein.'
                ),
                'recommended_fix_type' => 'NO_ACTION',
                'status' => 'new'
            ));
            return array('ok' => false, 'error' => isset($result['error']) ? $result['error'] : 'Sitemap submit failed');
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
            return array('created' => false, 'applied' => false, 'skipped' => 'Fix already exists');
        }

        $apply_mode = isset($analysis['recommended']['apply_mode']) ? strtoupper((string) $analysis['recommended']['apply_mode']) : 'REQUIRES_APPROVAL';
        $can_auto_apply = !empty($auto_apply) && $apply_mode === 'AUTO_APPLY_SAFE';

        if ($can_auto_apply) {
            $applied = $this->apply_llm_fix_to_issue($issue, $analysis);
            if (!empty($applied['ok'])) {
                return array('created' => true, 'applied' => true);
            }
            return array('created' => false, 'applied' => false, 'error' => isset($applied['error']) ? $applied['error'] : 'Apply failed');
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

        $result = $this->gsc->fetch_search_analytics($property, array(
            'startDate' => gmdate('Y-m-d', strtotime('-28 days')),
            'endDate' => gmdate('Y-m-d'),
            'dimensions' => array('page'),
            'rowLimit' => $limit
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
                'english' => 'Google ne page crawl kiya, lekin index nahi kiya. Content uniqueness aur internal links improve karna zaroori hai.',
                'roman_urdu' => 'Google ne page crawl kiya hai lekin index nahi kiya. Content quality aur internal links better karein.'
            );
            return $analysis;
        }

        if (strpos($coverage_l, 'blocked') !== false || strpos($fetch_l, 'blocked') !== false || strpos($indexing_l, 'blocked') !== false) {
            $analysis['issue_type'] = 'ROBOTS_BLOCKED';
            $analysis['severity'] = 4;
            $analysis['recommended']['primary_fix_type'] = 'NO_ACTION';
            $analysis['recommended']['apply_mode'] = 'REQUIRES_APPROVAL';
            $analysis['explanation'] = array(
                'english' => 'Page robots policy ki wajah se block ho rahi hai.',
                'roman_urdu' => 'Page robots policy ki wajah se block hai.'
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
                'english' => 'Page Google index mein nahi aa rahi. Technical signals aur content quality review karein.',
                'roman_urdu' => 'Page index nahi ho rahi. Technical checks aur content quality improve karein.'
            );
            return $analysis;
        }

        return $analysis;
    }

    private function build_wp_context($url) {
        $url = AISEO_Utils::normalize_url((string) $url);
        $post_id = url_to_postid($url);
        $exists = $post_id > 0;
        $context = array(
            'url' => $url,
            'http_status' => $exists ? 200 : AISEO_Utils::remote_status($url),
            'exists_in_wp' => $exists,
            'canonical_current' => $exists ? get_permalink($post_id) : $url,
            'robots_meta_current' => array(),
            'is_indexable_intent' => 'unknown',
            'possible_replacements' => array()
        );

        if ($exists) {
            $post = get_post($post_id);
            if ($post && $post->post_status === 'publish') {
                $context['is_indexable_intent'] = in_array($post->post_type, array('post', 'page'), true) ? 'index' : 'noindex';
            }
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
                        'human_explanation' => 'Image ALT missing hai. Accessible aur SEO-friendly alt text add karein.'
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
                        'notes_for_fix_engine' => 'Generated image ALT suggestion.'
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

        if (in_array($issue_type, array('GSC_EXCLUDED_CRAWLED_NOT_INDEXED', 'ACCIDENTAL_NOINDEX', 'GSC_404', 'SITEMAP_SUBMIT_ERROR'), true)) {
            $score += 22;
        } elseif (in_array($issue_type, array('CWV_LCP_HIGH', 'CWV_CLS_HIGH', 'CANONICAL_MISMATCH'), true)) {
            $score += 14;
        } elseif (in_array($issue_type, array('SCHEMA_MISSING_ARTICLE', 'SCHEMA_MISSING_FAQ', 'SCHEMA_PRODUCT_MISSING', 'SCHEMA_LOCALBIZ_MISSING', 'META_MISSING_OR_WEAK', 'IMAGE_ALT_MISSING'), true)) {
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
            $parts[] = 'Coverage: ' . $coverage;
        }
        if ($indexing_state !== '') {
            $parts[] = 'Indexing: ' . $indexing_state;
        }
        if ($page_fetch_state !== '') {
            $parts[] = 'Fetch: ' . $page_fetch_state;
        }
        if (empty($parts)) {
            return 'Google indexing signal mila hai. Details verify karke fix apply karein.';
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
            $excerpt = 'Read this page for practical SEO guidance and updates.';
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
        $sql = $wpdb->prepare(
            "SELECT COUNT(*) FROM $posts_table
             WHERE post_status = 'publish'
             AND post_type IN ('post','page')
             AND ID <> %d
             AND post_content LIKE %s",
            $post_id,
            $like
        );
        return (int) $wpdb->get_var($sql);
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
                'anchor_text' => !empty($keywords[0]) ? $keywords[0] : 'related guide',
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
        $endpoint = add_query_arg(array(
            'url' => $url,
            'strategy' => 'mobile',
            'category' => 'performance',
            'key' => $api_key
        ), 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed');

        $response = wp_remote_get($endpoint, array('timeout' => 30));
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
            $message = isset($data['error']['message']) ? (string) $data['error']['message'] : ('HTTP ' . $code);
            return array('ok' => false, 'error' => $message);
        }

        $metrics = array();
        if (!empty($data['loadingExperience']['metrics']) && is_array($data['loadingExperience']['metrics'])) {
            $metrics = $data['loadingExperience']['metrics'];
        } elseif (!empty($data['originLoadingExperience']['metrics']) && is_array($data['originLoadingExperience']['metrics'])) {
            $metrics = $data['originLoadingExperience']['metrics'];
        }

        $lcp_ms = 0;
        $cls = 0.0;
        if (!empty($metrics['LARGEST_CONTENTFUL_PAINT_MS']['percentile'])) {
            $lcp_ms = (int) $metrics['LARGEST_CONTENTFUL_PAINT_MS']['percentile'];
        }
        if (isset($metrics['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'])) {
            $cls = (float) $metrics['CUMULATIVE_LAYOUT_SHIFT_SCORE']['percentile'];
            if ($cls > 1) {
                $cls = $cls / 100;
            }
        }

        return array(
            'ok' => true,
            'lcp_ms' => $lcp_ms,
            'cls' => $cls,
            'raw' => $data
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
            $post_id = (int) url_to_postid($url);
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
            'yoast_settings' => $this->get_yoast_settings_snapshot()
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
            if (AISEO_Utils::is_yoast_active()) {
                $noindex = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);
                $extra_context['robots_meta_current'] = ((string) $noindex === '1') ? array('noindex') : array('index');
            }
            $extra_context['canonical_current'] = get_permalink($post_id);
        }
        if ($issue_data['url'] !== '') {
            $best = $this->find_best_redirect_candidate($issue_data['url']);
            if (!empty($best['url'])) {
                $extra_context['best_redirect_candidate'] = $best;
            }
        }

        $evidence_json = $this->truncate_text($evidence_json, 4000);
        $extra_json = $this->truncate_text(wp_json_encode($extra_context, JSON_UNESCAPED_SLASHES), 4000);

        $prompt = "You are an expert Technical SEO Specialist and Content Strategist. Your goal is to resolve GSC errors and optimize WordPress content (Yoast SEO).\n";
        $prompt .= "Use the provided data inputs: GSC Error Data, GSC Performance Data, Current Content Context, Site Context (sitemap URLs + Yoast settings).\n";
        $prompt .= "Tasks:\n";
        $prompt .= "1) Technical Error Resolution:\n";
        $prompt .= "- 404 / Soft 404: Pick the most relevant live URL from extra_context.sitemap_urls or extra_context.top_urls and propose a 301 redirect.\n";
        $prompt .= "- Noindex: If page is high-value, recommend removing noindex.\n";
        $prompt .= "- Crawled - currently not indexed: Propose a more unique, high-quality Title and Meta Description.\n";
        $prompt .= "2) Performance & Growth Optimization:\n";
        $prompt .= "- Low CTR: Rewrite Title/Meta Description to be more click-worthy.\n";
        $prompt .= "- Content decay: Suggest a new paragraph or FAQ addition to regain authority.\n";
        $prompt .= "- Keyword gaps: Suggest missing high-impression keywords and natural placements.\n";
        $prompt .= "- If issue_type is STRIKING_DISTANCE: start new_title with the high-impression query and add an Expert Tip or FAQ in content_addition.\n";
        $prompt .= "- If issue_type is STRIKING_DISTANCE_OPTIMIZATION: include the query at the start of new_title and add it to the first H2 via content_addition.\n";
        $prompt .= "- If issue_type is CONTENT_DECAY: prioritize content_addition and refresh snippet copy.\n";
        $prompt .= "Operational Constraints:\n";
        $prompt .= "- Yoast compatibility: suggest values for _yoast_wpseo_title and _yoast_wpseo_metadesc.\n";
        $prompt .= "- Safety: Never redirect to an irrelevant page. If no match found, suggest parent category.\n";
        $prompt .= "Return ONLY valid JSON in this exact structure (no extra text):\n";
        $prompt .= "{\n";
        $prompt .= "  \"action_type\": \"REDIRECT | META_UPDATE | CONTENT_EXPANSION | CANONICAL_FIX\",\n";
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
        $target_post_id = isset($analysis['target_post_id']) ? (int) $analysis['target_post_id'] : 0;
        $fix_data = isset($analysis['fix_data']) && is_array($analysis['fix_data']) ? $analysis['fix_data'] : (isset($analysis['fix_details']) && is_array($analysis['fix_details']) ? $analysis['fix_details'] : array());
        $redirect_url = isset($fix_data['redirect_url']) ? trim((string) $fix_data['redirect_url']) : (isset($fix_data['target_url']) ? trim((string) $fix_data['target_url']) : '');
        $meta_title = isset($fix_data['new_title']) ? (string) $fix_data['new_title'] : (isset($fix_data['meta_title']) ? (string) $fix_data['meta_title'] : '');
        $meta_desc = isset($fix_data['new_meta_desc']) ? (string) $fix_data['new_meta_desc'] : (isset($fix_data['meta_desc']) ? (string) $fix_data['meta_desc'] : '');
        $content_addition = isset($fix_data['content_addition']) ? (string) $fix_data['content_addition'] : '';
        $focus_keyword = isset($fix_data['yoast_focus_keyword']) ? (string) $fix_data['yoast_focus_keyword'] : '';

        $notes_parts = array();
        if ($content_addition !== '') {
            $notes_parts[] = 'Content addition suggested: ' . $this->truncate_text(wp_strip_all_tags($content_addition), 300);
        }
        if ($focus_keyword !== '') {
            $notes_parts[] = 'Suggested focus keyword: ' . $this->truncate_text($focus_keyword, 80);
        }

        $issue_type_key = strtoupper((string) (isset($issue['issue_type']) ? $issue['issue_type'] : ''));
        $is_noindex_issue = $issue_type_key !== '' && strpos($issue_type_key, 'NOINDEX') !== false;

        $fix_type = 'NO_ACTION';
        $apply_mode = 'NO_ACTION';
        $action = array();

        if ($action_type === 'REDIRECT') {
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
                    $notes_parts[] = 'Meta suggestions provided alongside noindex fix.';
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

        $action = $this->sanitize_fix_action($fix_type, $action, $issue_url);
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
        $allowed = array(
            'REDIRECT_301',
            'CANONICAL_OVERRIDE',
            'NOINDEX_TO_INDEX',
            'INDEX_TO_NOINDEX',
            'META_TAG_UPDATE',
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

    private function llm_is_configured($settings) {
        if (!is_array($settings)) {
            return false;
        }
        $openai_key = isset($settings['openai_api_key']) ? trim((string) $settings['openai_api_key']) : '';
        $gemini_key = isset($settings['gemini_api_key']) ? trim((string) $settings['gemini_api_key']) : '';
        return ($openai_key !== '' || $gemini_key !== '');
    }
}
