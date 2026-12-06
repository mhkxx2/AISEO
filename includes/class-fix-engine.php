<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Fix_Engine {
    private $db;

    public function __construct($db) {
        $this->db = $db;
        add_action('template_redirect', array($this, 'maybe_redirect'), 1);
        add_filter('pre_get_document_title', array($this, 'filter_document_title'), 20);
        add_filter('wpseo_title', array($this, 'filter_wpseo_title'), 20);
        add_filter('wpseo_metadesc', array($this, 'filter_wpseo_metadesc'), 20);
        add_action('wp_head', array($this, 'render_head_meta'), 1);
        add_action('wp_head', array($this, 'render_schema_jsonld'), 40);
    }

    public function get_fix_for_url($url, $fix_type) {
        return $this->db->get_fix_for_url($url, $fix_type);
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

    private function is_safe_canonical_redirect_variant($url) {
        $variant = $this->classify_url_variant($url);
        if (empty($variant['is_variant'])) {
            return false;
        }
        $signals = isset($variant['signals']) && is_array($variant['signals']) ? $variant['signals'] : array();
        if (empty($signals)) {
            return false;
        }
        if (!empty(array_intersect($signals, array('pagination', 'filters')))) {
            return false;
        }
        return !empty(array_intersect($signals, array('tracking', 'amp', 'mobile')));
    }

    private function resolve_canonical_target($issue, $evidence = array()) {
        $canonical = '';
        if (is_array($evidence) && isset($evidence['canonical_current']) && is_string($evidence['canonical_current'])) {
            $canonical = trim((string) $evidence['canonical_current']);
        }

        if ($canonical === '' && is_array($issue) && !empty($issue['url'])) {
            $post_id = AISEO_Utils::url_to_post_id((string) $issue['url']);
            if ($post_id > 0) {
                if (class_exists('AISEO_Yoast_Integration')) {
                    $override = AISEO_Yoast_Integration::get_yoast_meta_value($post_id, 'canonical');
                    if (is_string($override) && trim($override) !== '') {
                        $canonical = trim((string) $override);
                    }
                }
                if ($canonical === '') {
                    $canonical = get_permalink($post_id);
                }
            }
        }

        $canonical = AISEO_Utils::normalize_url($canonical);
        if ($canonical === '' || !preg_match('~^https?://~i', $canonical)) {
            return '';
        }
        if (is_array($issue) && !empty($issue['url'])) {
            $issue_url = AISEO_Utils::normalize_url((string) $issue['url']);
            if ($issue_url !== '' && $canonical === $issue_url) {
                return '';
            }
        }
        $host = AISEO_Utils::get_domain($canonical);
        if ($host === '' || !AISEO_Utils::host_matches_domain($host, AISEO_Utils::site_domain())) {
            return '';
        }
        return $canonical;
    }

    public function apply_fix_record($fix) {
        $fix_type = $this->get_field($fix, 'fix_type');
        $action = $this->parse_json($this->get_field($fix, 'action_json'));

        if (!$fix_type) {
            return array('ok' => false, 'error' => __('Missing fix_type', 'ai-seo-autofix'));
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
            case 'META_TAG_UPDATE':
                return $this->apply_meta_tag_update($action);
            case 'INTRO_UPDATE':
                return $this->apply_intro_update($action);
            case 'SHORT_DESC_UPDATE':
                return $this->apply_short_desc_update($action);
            case 'CONTENT_EXPANSION':
                return $this->apply_content_expansion($action);
            case 'SCHEMA_JSONLD':
                return $this->apply_schema_jsonld($action);
            case 'SCHEMA_PRODUCT':
            case 'SCHEMA_LOCALBIZ':
                return $this->apply_schema_jsonld($action);
            case 'IMAGE_ALT_UPDATE':
                return $this->apply_image_alt_update($action);
            default:
                return array('ok' => false, 'error' => sprintf(/* translators: %s: text */ __('Unsupported fix_type: %s', 'ai-seo-autofix'), $fix_type));
        }
    }

    public function rollback_fix_record($fix) {
        $fix_type = $this->get_field($fix, 'fix_type');
        $rollback = $this->parse_json($this->get_field($fix, 'rollback_json'));

        if (!$fix_type) {
            return array('ok' => false, 'error' => __('Missing fix_type', 'ai-seo-autofix'));
        }

        switch ($fix_type) {
            case 'REDIRECT_301':
                return $this->rollback_redirect($rollback);
            case 'CANONICAL_OVERRIDE':
                return array('ok' => true);
            case 'NOINDEX_TO_INDEX':
            case 'INDEX_TO_NOINDEX':
                return $this->rollback_robots_change($rollback);
            case 'META_TAG_UPDATE':
                return $this->rollback_meta_tag_update($rollback);
            case 'INTRO_UPDATE':
                return $this->rollback_intro_update($rollback);
            case 'SHORT_DESC_UPDATE':
                return $this->rollback_short_desc_update($rollback);
            case 'CONTENT_EXPANSION':
                return $this->rollback_content_expansion($rollback);
            case 'SCHEMA_JSONLD':
                return $this->rollback_schema_jsonld($rollback);
            case 'SCHEMA_PRODUCT':
            case 'SCHEMA_LOCALBIZ':
                return $this->rollback_schema_jsonld($rollback);
            case 'IMAGE_ALT_UPDATE':
                return $this->rollback_image_alt_update($rollback);
            default:
                return array('ok' => false, 'error' => sprintf(/* translators: %s: text */ __('Unsupported rollback for fix_type: %s', 'ai-seo-autofix'), $fix_type));
        }
    }

    public function apply_fix($fix) {
        return $this->apply_fix_record($fix);
    }

    public function rollback_fix($fix) {
        return $this->rollback_fix_record($fix);
    }

    public function is_safe_type($issue_type, $issue = null, $allow_live_check = false) {
        $issue_type = strtoupper((string) $issue_type);
        $allowed = array('ACCIDENTAL_NOINDEX', 'GSC_404', 'CANONICAL_MISMATCH', 'GSC_PAGE_WITH_REDIRECT', 'GSC_ALTERNATE_CANONICAL');
        if (!in_array($issue_type, $allowed, true)) {
            return false;
        }
        if ($issue_type === 'GSC_404' && is_array($issue)) {
            return $this->has_high_confidence_redirect($issue);
        }
        if ($issue_type === 'GSC_ALTERNATE_CANONICAL') {
            if (!$this->auto_redirect_canonical_enabled()) {
                return false;
            }
            if (!is_array($issue)) {
                return false;
            }
            $url = isset($issue['url']) ? (string) $issue['url'] : '';
            if ($url === '' || !$this->is_safe_canonical_redirect_variant($url)) {
                return false;
            }
            $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
            $target = $this->resolve_canonical_target($issue, $evidence);
            return $target !== '';
        }
        if ($issue_type === 'GSC_PAGE_WITH_REDIRECT') {
            if (!is_array($issue)) {
                return false;
            }
            $info = $this->get_redirect_info_from_issue($issue, $allow_live_check);
            if (empty($info)) {
                return false;
            }
            if ((int) $info['code'] !== 301 || empty($info['internal']) || empty($info['target'])) {
                return false;
            }
            if (!empty($info['target_status']) && (int) $info['target_status'] !== 200) {
                return false;
            }
            return true;
        }
        return true;
    }

    public function apply_bulk_fixes($issues = array()) {
        $results = array(
            'fixed' => 0,
            'skipped' => 0,
            'errors' => 0,
            'redirects_created' => 0,
            'redirect_updates' => 0,
            'links_updated' => 0
        );

        if (empty($issues)) {
            if (!method_exists($this->db, 'get_open_issues')) {
                return $results;
            }
            $issues = $this->db->get_open_issues(800);
        }

        foreach ((array) $issues as $issue) {
            $issue_data = $this->normalize_issue($issue);
            if (empty($issue_data['id']) || empty($issue_data['issue_type'])) {
                $results['skipped'] += 1;
                continue;
            }

            $status = isset($issue_data['status']) ? (string) $issue_data['status'] : '';
            if ($status !== '' && !in_array($status, array('new', 'open', 'pending'), true)) {
                $results['skipped'] += 1;
                continue;
            }

            if (strtoupper((string) $issue_data['issue_type']) === 'GSC_PAGE_WITH_REDIRECT') {
                $info = $this->get_redirect_info_from_issue($issue_data, true);
                if (!$this->is_safe_type('GSC_PAGE_WITH_REDIRECT', $issue_data, true)) {
                    $results['skipped'] += 1;
                    continue;
                }

                $updated_posts = $this->update_internal_links_smartly($issue_data['url'], $info['target']);
                if ($updated_posts <= 0) {
                    $results['skipped'] += 1;
                    continue;
                }

                $action = array(
                    'target_url' => $issue_data['url'],
                    'redirect_target' => $info['target'],
                    'updated_posts' => (int) $updated_posts,
                    'notes_for_fix_engine' => sprintf(/* translators: %d: number */ __('Fixed: Updated %d internal links pointing to this redirect.', 'ai-seo-autofix'), (int) $updated_posts)
                );
                $fix_id = $this->db->insert_fix((int) $issue_data['id'], 'INTERNAL_LINK_UPDATE', $action, 'applied');
                if ($fix_id) {
                    $this->db->update_fix($fix_id, array(
                        'status' => 'applied',
                        'applied_at' => current_time('mysql'),
                        'applied_by' => (string) get_current_user_id(),
                        'rollback_json' => AISEO_Utils::json_encode(array()),
                        'last_error' => null
                    ));
                }

                $this->mark_issue_resolved((int) $issue_data['id'], $action['notes_for_fix_engine']);
                $results['fixed'] += 1;
                $results['redirect_updates'] += 1;
                $results['links_updated'] += (int) $updated_posts;
                continue;
            }

            if (!$this->is_safe_type($issue_data['issue_type'], $issue_data)) {
                $results['skipped'] += 1;
                continue;
            }

            $fix_payload = $this->build_safe_fix_payload($issue_data);
            if (empty($fix_payload) || empty($fix_payload['fix_type']) || empty($fix_payload['action'])) {
                $results['skipped'] += 1;
                continue;
            }

            $fix_type = (string) $fix_payload['fix_type'];
            if ($this->has_active_fix_record((int) $issue_data['id'], $fix_type)) {
                $results['skipped'] += 1;
                continue;
            }

            $fix_id = $this->db->insert_fix((int) $issue_data['id'], $fix_type, $fix_payload['action'], 'approved');
            if (!$fix_id) {
                $results['errors'] += 1;
                continue;
            }

            $fix_record = $this->db->get_fix($fix_id);
            if (!$fix_record) {
                $this->db->update_fix($fix_id, array('status' => 'failed', 'last_error' => __('Fix record not found', 'ai-seo-autofix')));
                $results['errors'] += 1;
                continue;
            }

            $applied = $this->apply_fix_record($fix_record);
            if (empty($applied['ok'])) {
                $error = isset($applied['error']) ? (string) $applied['error'] : __('Apply failed', 'ai-seo-autofix');
                $this->db->update_fix($fix_id, array(
                    'status' => 'failed',
                    'last_error' => $error
                ));
                $results['errors'] += 1;
                continue;
            }

            $this->db->update_fix($fix_id, array(
                'status' => 'applied',
                'applied_at' => current_time('mysql'),
                'applied_by' => (string) get_current_user_id(),
                'rollback_json' => AISEO_Utils::json_encode(isset($applied['rollback']) ? $applied['rollback'] : array()),
                'last_error' => null
            ));
            $this->mark_issue_resolved((int) $issue_data['id'], __('Fix applied.', 'ai-seo-autofix'));
            if ($fix_type === 'REDIRECT_301' && !empty($fix_payload['action']['redirect_target'])) {
                $this->update_internal_links_for_redirect($issue_data['url'], $fix_payload['action']['redirect_target']);
                $results['redirects_created'] += 1;
            }
            $results['fixed'] += 1;
        }

        return $results;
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

    public function filter_document_title($title) {
        if (is_admin() || !is_singular()) {
            return $title;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return $title;
        }
        $override = get_post_meta($post_id, '_aiseo_override_title', true);
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }
        return $title;
    }

    public function filter_wpseo_title($title) {
        if (is_admin() || !is_singular()) {
            return $title;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return $title;
        }
        $override = get_post_meta($post_id, '_aiseo_override_title', true);
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }
        return $title;
    }

    public function filter_wpseo_metadesc($description) {
        if (is_admin() || !is_singular()) {
            return $description;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return $description;
        }
        $override = get_post_meta($post_id, '_aiseo_override_metadesc', true);
        if (is_string($override) && trim($override) !== '') {
            return trim($override);
        }
        return $description;
    }

    public function render_head_meta() {
        if (is_admin() || !is_singular()) {
            return;
        }
        if (AISEO_Utils::is_yoast_active()) {
            return;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return;
        }
        $description = get_post_meta($post_id, '_aiseo_override_metadesc', true);
        if (!is_string($description) || trim($description) === '') {
            return;
        }
        echo '<meta name="description" content="' . esc_attr(trim($description)) . "\" />\n";
    }

    public function render_schema_jsonld() {
        if (is_admin() || !is_singular()) {
            return;
        }
        if (AISEO_Utils::is_yoast_active()) {
            return;
        }
        $post_id = (int) get_queried_object_id();
        if ($post_id <= 0) {
            return;
        }
        $raw = get_post_meta($post_id, '_aiseo_schema_jsonld', true);
        if (!is_string($raw) || trim($raw) === '') {
            return;
        }
        $data = AISEO_Utils::json_decode($raw);
        if (empty($data) || !is_array($data)) {
            return;
        }
        echo '<script type="application/ld+json">' . wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "</script>\n";
    }

    private function validate_redirect($action) {
        $source = isset($action['source_url']) ? $action['source_url'] : (isset($action['target_url']) ? $action['target_url'] : '');
        $target = isset($action['redirect_target']) ? $action['redirect_target'] : '';
        if (!$target) {
            return array('ok' => false, 'error' => __('Missing redirect_target', 'ai-seo-autofix'));
        }
        if (!preg_match('~^https?://~i', $target)) {
            return array('ok' => false, 'error' => __('Redirect target must be absolute URL', 'ai-seo-autofix'));
        }
        if ($source) {
            $src_parts = wp_parse_url($source);
            $tgt_parts = wp_parse_url($target);
            $src_scheme = isset($src_parts['scheme']) ? strtolower((string) $src_parts['scheme']) : '';
            $tgt_scheme = isset($tgt_parts['scheme']) ? strtolower((string) $tgt_parts['scheme']) : '';
            $src_host = isset($src_parts['host']) ? strtolower((string) $src_parts['host']) : '';
            $tgt_host = isset($tgt_parts['host']) ? strtolower((string) $tgt_parts['host']) : '';
            $src_path = isset($src_parts['path']) ? (string) $src_parts['path'] : '';
            $tgt_path = isset($tgt_parts['path']) ? (string) $tgt_parts['path'] : '';
            $src_query = isset($src_parts['query']) ? (string) $src_parts['query'] : '';
            $tgt_query = isset($tgt_parts['query']) ? (string) $tgt_parts['query'] : '';

            if ($src_scheme !== '' && $tgt_scheme !== '' && $src_host !== '' && $tgt_host !== '') {
                $src_identity = $src_scheme . '://' . $src_host . $src_path . ($src_query !== '' ? '?' . $src_query : '');
                $tgt_identity = $tgt_scheme . '://' . $tgt_host . $tgt_path . ($tgt_query !== '' ? '?' . $tgt_query : '');
                if ($src_identity !== '' && $src_identity === $tgt_identity) {
                    return array('ok' => false, 'error' => __('Potential redirect loop detected', 'ai-seo-autofix'));
                }
            } elseif ($src_path !== '' && $tgt_path !== '' && $src_path === $tgt_path && $src_query === $tgt_query) {
                return array('ok' => false, 'error' => __('Potential redirect loop detected', 'ai-seo-autofix'));
            }
        }
        $rollback = array();
        if (class_exists('AISEO_Yoast_Integration')) {
            $yoast_result = AISEO_Yoast_Integration::upsert_yoast_redirect($source, $target, '301');
            if (!empty($yoast_result['ok'])) {
                $rollback['yoast_redirect_source'] = isset($yoast_result['source_path']) ? $yoast_result['source_path'] : $source;
            }
        }
        return array('ok' => true, 'rollback' => $rollback);
    }

    private function validate_canonical($action) {
        $canonical = isset($action['new_canonical']) ? $action['new_canonical'] : '';
        if (!$canonical) {
            return array('ok' => false, 'error' => __('Missing new_canonical', 'ai-seo-autofix'));
        }
        if (!preg_match('~^https?://~i', $canonical)) {
            return array('ok' => false, 'error' => __('Canonical must be absolute URL', 'ai-seo-autofix'));
        }
        return array('ok' => true, 'rollback' => array());
    }

    private function apply_robots_change($action, $mode) {
        if (!AISEO_Utils::is_yoast_active()) {
            return array('ok' => false, 'error' => __('Yoast SEO not active', 'ai-seo-autofix'));
        }
        $post_id = isset($action['post_id']) ? (int) $action['post_id'] : 0;
        $url = isset($action['target_url']) ? $action['target_url'] : (isset($action['source_url']) ? $action['source_url'] : '');
        if (!$post_id && $url) {
            $post_id = AISEO_Utils::url_to_post_id($url);
        }
        if (!$post_id) {
            return array('ok' => false, 'error' => __('Missing post_id and could not resolve URL', 'ai-seo-autofix'));
        }

        $prev = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);

        if ($mode === 'index' && AISEO_Utils::should_stay_noindex($post_id, $url)) {
            return array('ok' => false, 'error' => __('Cart, checkout, account, and wishlist pages stay noindex.', 'ai-seo-autofix'));
        }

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
            return array('ok' => false, 'error' => __('Missing post_id for rollback', 'ai-seo-autofix'));
        }
        $prev = isset($rollback['prev_noindex']) ? $rollback['prev_noindex'] : null;
        if ($prev === '' || $prev === null) {
            delete_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex');
        } else {
            update_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', $prev);
        }
        return array('ok' => true);
    }

    private function rollback_redirect($rollback) {
        if (!is_array($rollback) || empty($rollback['yoast_redirect_source'])) {
            return array('ok' => true);
        }
        if (!class_exists('AISEO_Yoast_Integration')) {
            return array('ok' => true);
        }
        AISEO_Yoast_Integration::remove_yoast_redirect((string) $rollback['yoast_redirect_source']);
        return array('ok' => true);
    }

    private function commerce_blog_error($post_id, $action, $text) {
        $url = '';
        if (is_array($action) && !empty($action['target_url'])) {
            $url = (string) $action['target_url'];
        }
        $surface = AISEO_Utils::page_surface((int) $post_id, $url);
        if (!AISEO_Utils::is_commerce_surface($surface) || !AISEO_Utils::is_blog_copy($text)) {
            return '';
        }
        return __('This copy is written like a blog post. WooCommerce pages need product or collection copy. Run AI Analyze again.', 'ai-seo-autofix');
    }

    private function apply_meta_tag_update($action) {
        $post_id = $this->resolve_post_id_from_action($action);
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id and could not resolve URL', 'ai-seo-autofix'));
        }

        $seo_title = isset($action['seo_title']) ? sanitize_text_field((string) $action['seo_title']) : '';
        $meta_desc = isset($action['meta_description']) ? sanitize_textarea_field((string) $action['meta_description']) : '';
        $focus_keyword = isset($action['yoast_focus_keyword']) ? sanitize_text_field((string) $action['yoast_focus_keyword']) : '';
        if ($seo_title === '' && $meta_desc === '' && $focus_keyword === '') {
            return array('ok' => false, 'error' => __('META_TAG_UPDATE requires seo_title, meta_description, or yoast_focus_keyword', 'ai-seo-autofix'));
        }
        $blog_error = $this->commerce_blog_error($post_id, $action, $seo_title . ' ' . $meta_desc);
        if ($blog_error !== '') {
            $seo_title = '';
            $meta_desc = '';
            if ($focus_keyword === '') {
                return array('ok' => false, 'error' => $blog_error);
            }
        }

        $allow_override = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::allow_existing_yoast_override() : false;
        $existing_yoast_title = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::get_yoast_meta_value($post_id, 'title') : '';
        $existing_yoast_desc = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::get_yoast_meta_value($post_id, 'metadesc') : '';
        $existing_focus = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::get_yoast_focus_keyword($post_id) : (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true);

        if (!$allow_override && $existing_yoast_title !== '') {
            $seo_title = '';
        }
        if (!$allow_override && $existing_yoast_desc !== '') {
            $meta_desc = '';
        }
        if (!$allow_override && $existing_focus !== '') {
            $focus_keyword = '';
        }
        if ($seo_title === '' && $meta_desc === '' && $focus_keyword === '') {
            return array('ok' => false, 'error' => __('Existing Yoast meta is present; override is disabled', 'ai-seo-autofix'));
        }

        $rollback = array(
            'post_id' => $post_id,
            'had_custom_title' => metadata_exists('post', $post_id, '_aiseo_override_title'),
            'prev_custom_title' => get_post_meta($post_id, '_aiseo_override_title', true),
            'had_custom_desc' => metadata_exists('post', $post_id, '_aiseo_override_metadesc'),
            'prev_custom_desc' => get_post_meta($post_id, '_aiseo_override_metadesc', true),
            'had_yoast_title' => metadata_exists('post', $post_id, '_yoast_wpseo_title'),
            'prev_yoast_title' => get_post_meta($post_id, '_yoast_wpseo_title', true),
            'had_yoast_desc' => metadata_exists('post', $post_id, '_yoast_wpseo_metadesc'),
            'prev_yoast_desc' => get_post_meta($post_id, '_yoast_wpseo_metadesc', true),
            'had_yoast_focuskw' => metadata_exists('post', $post_id, '_yoast_wpseo_focuskw'),
            'prev_yoast_focuskw' => get_post_meta($post_id, '_yoast_wpseo_focuskw', true)
        );

        if ($seo_title !== '') {
            update_post_meta($post_id, '_aiseo_override_title', $seo_title);
            if (class_exists('AISEO_Yoast_Integration')) {
                AISEO_Yoast_Integration::update_yoast_meta($post_id, 'title', $seo_title);
            } else {
                update_post_meta($post_id, '_yoast_wpseo_title', $seo_title);
            }
        }
        if ($meta_desc !== '') {
            update_post_meta($post_id, '_aiseo_override_metadesc', $meta_desc);
            if (class_exists('AISEO_Yoast_Integration')) {
                AISEO_Yoast_Integration::update_yoast_meta($post_id, 'metadesc', $meta_desc);
            } else {
                update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_desc);
            }
        }
        if ($focus_keyword !== '') {
            if (class_exists('AISEO_Yoast_Integration')) {
                AISEO_Yoast_Integration::update_yoast_meta($post_id, 'focuskw', $focus_keyword);
            } else {
                update_post_meta($post_id, '_yoast_wpseo_focuskw', $focus_keyword);
            }
        }

        return array('ok' => true, 'rollback' => $rollback);
    }

    private function rollback_meta_tag_update($rollback) {
        $post_id = isset($rollback['post_id']) ? (int) $rollback['post_id'] : 0;
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id for rollback', 'ai-seo-autofix'));
        }

        $this->restore_post_meta($post_id, '_aiseo_override_title', !empty($rollback['had_custom_title']), isset($rollback['prev_custom_title']) ? $rollback['prev_custom_title'] : '');
        $this->restore_post_meta($post_id, '_aiseo_override_metadesc', !empty($rollback['had_custom_desc']), isset($rollback['prev_custom_desc']) ? $rollback['prev_custom_desc'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_title', !empty($rollback['had_yoast_title']), isset($rollback['prev_yoast_title']) ? $rollback['prev_yoast_title'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_metadesc', !empty($rollback['had_yoast_desc']), isset($rollback['prev_yoast_desc']) ? $rollback['prev_yoast_desc'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_focuskw', !empty($rollback['had_yoast_focuskw']), isset($rollback['prev_yoast_focuskw']) ? $rollback['prev_yoast_focuskw'] : '');

        return array('ok' => true);
    }

    private function apply_intro_update($action) {
        $post_id = $this->resolve_post_id_from_action($action);
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id and could not resolve URL', 'ai-seo-autofix'));
        }

        $intro_new = isset($action['intro_new']) ? sanitize_textarea_field((string) $action['intro_new']) : '';
        $intro_old = isset($action['intro_old']) ? sanitize_textarea_field((string) $action['intro_old']) : '';
        if ($intro_new === '') {
            return array('ok' => false, 'error' => __('INTRO_UPDATE requires intro_new', 'ai-seo-autofix'));
        }
        $blog_error = $this->commerce_blog_error($post_id, $action, $intro_new);
        if ($blog_error !== '') {
            return array('ok' => false, 'error' => $blog_error);
        }

        $current_content = (string) get_post_field('post_content', $post_id);
        $rollback = array(
            'post_id' => $post_id,
            'prev_content' => $current_content
        );

        $updated_content = '';
        if ($intro_old !== '' && strpos($current_content, $intro_old) !== false) {
            $updated_content = $this->replace_first_occurrence($current_content, $intro_old, $intro_new);
        } else {
            $updated_content = $this->replace_first_paragraph($current_content, $intro_new);
        }

        if ($updated_content === '') {
            $updated_content = $intro_new . "\n\n" . $current_content;
        }

        $updated = wp_update_post(array(
            'ID' => $post_id,
            'post_content' => $updated_content
        ), true);

        if (is_wp_error($updated)) {
            return array('ok' => false, 'error' => $updated->get_error_message());
        }

        return array('ok' => true, 'rollback' => $rollback);
    }

    private function rollback_intro_update($rollback) {
        $post_id = isset($rollback['post_id']) ? (int) $rollback['post_id'] : 0;
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id for rollback', 'ai-seo-autofix'));
        }
        $prev_content = isset($rollback['prev_content']) ? (string) $rollback['prev_content'] : '';
        $updated = wp_update_post(array(
            'ID' => $post_id,
            'post_content' => $prev_content
        ), true);
        if (is_wp_error($updated)) {
            return array('ok' => false, 'error' => $updated->get_error_message());
        }
        return array('ok' => true);
    }

    private function apply_short_desc_update($action) {
        $post_id = $this->resolve_post_id_from_action($action);
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id and could not resolve URL', 'ai-seo-autofix'));
        }

        $short_desc_new = isset($action['short_desc_new']) ? wp_kses_post((string) $action['short_desc_new']) : '';
        if ($short_desc_new === '') {
            return array('ok' => false, 'error' => __('SHORT_DESC_UPDATE requires short_desc_new', 'ai-seo-autofix'));
        }
        $blog_error = $this->commerce_blog_error($post_id, $action, $short_desc_new);
        if ($blog_error !== '') {
            return array('ok' => false, 'error' => $blog_error);
        }

        $prev_excerpt = (string) get_post_field('post_excerpt', $post_id);
        $rollback = array(
            'post_id' => $post_id,
            'prev_excerpt' => $prev_excerpt
        );

        $updated = wp_update_post(array(
            'ID' => $post_id,
            'post_excerpt' => $short_desc_new
        ), true);
        if (is_wp_error($updated)) {
            return array('ok' => false, 'error' => $updated->get_error_message());
        }

        return array('ok' => true, 'rollback' => $rollback);
    }

    private function rollback_short_desc_update($rollback) {
        $post_id = isset($rollback['post_id']) ? (int) $rollback['post_id'] : 0;
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id for rollback', 'ai-seo-autofix'));
        }
        $prev_excerpt = isset($rollback['prev_excerpt']) ? (string) $rollback['prev_excerpt'] : '';
        $updated = wp_update_post(array(
            'ID' => $post_id,
            'post_excerpt' => $prev_excerpt
        ), true);
        if (is_wp_error($updated)) {
            return array('ok' => false, 'error' => $updated->get_error_message());
        }
        return array('ok' => true);
    }

    private function apply_content_expansion($action) {
        $post_id = $this->resolve_post_id_from_action($action);
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id and could not resolve URL', 'ai-seo-autofix'));
        }

        $content_addition = isset($action['content_addition']) ? sanitize_textarea_field((string) $action['content_addition']) : '';
        $seo_title = isset($action['seo_title']) ? sanitize_text_field((string) $action['seo_title']) : '';
        $meta_desc = isset($action['meta_description']) ? sanitize_textarea_field((string) $action['meta_description']) : '';
        $focus_keyword = isset($action['yoast_focus_keyword']) ? sanitize_text_field((string) $action['yoast_focus_keyword']) : '';
        if ($content_addition === '') {
            return array('ok' => false, 'error' => __('CONTENT_EXPANSION requires content_addition', 'ai-seo-autofix'));
        }
        $blog_error = $this->commerce_blog_error($post_id, $action, $content_addition . ' ' . $seo_title . ' ' . $meta_desc);
        if ($blog_error !== '') {
            if (AISEO_Utils::is_blog_copy($content_addition)) {
                $content_addition = '';
            }
            if (AISEO_Utils::is_blog_copy($seo_title . ' ' . $meta_desc)) {
                $seo_title = '';
                $meta_desc = '';
            }
            if ($content_addition === '' && $seo_title === '' && $meta_desc === '' && $focus_keyword === '') {
                return array('ok' => false, 'error' => $blog_error);
            }
        }

        $allow_override = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::allow_existing_yoast_override() : false;
        $existing_yoast_title = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::get_yoast_meta_value($post_id, 'title') : '';
        $existing_yoast_desc = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::get_yoast_meta_value($post_id, 'metadesc') : '';
        $existing_focus = class_exists('AISEO_Yoast_Integration') ? AISEO_Yoast_Integration::get_yoast_focus_keyword($post_id) : (string) get_post_meta($post_id, '_yoast_wpseo_focuskw', true);

        if (!$allow_override && $existing_yoast_title !== '') {
            $seo_title = '';
        }
        if (!$allow_override && $existing_yoast_desc !== '') {
            $meta_desc = '';
        }
        if (!$allow_override && $existing_focus !== '') {
            $focus_keyword = '';
        }

        $current_content = (string) get_post_field('post_content', $post_id);
        $rollback = array(
            'post_id' => $post_id,
            'prev_content' => $current_content,
            'had_custom_title' => metadata_exists('post', $post_id, '_aiseo_override_title'),
            'prev_custom_title' => get_post_meta($post_id, '_aiseo_override_title', true),
            'had_custom_desc' => metadata_exists('post', $post_id, '_aiseo_override_metadesc'),
            'prev_custom_desc' => get_post_meta($post_id, '_aiseo_override_metadesc', true),
            'had_yoast_title' => metadata_exists('post', $post_id, '_yoast_wpseo_title'),
            'prev_yoast_title' => get_post_meta($post_id, '_yoast_wpseo_title', true),
            'had_yoast_desc' => metadata_exists('post', $post_id, '_yoast_wpseo_metadesc'),
            'prev_yoast_desc' => get_post_meta($post_id, '_yoast_wpseo_metadesc', true),
            'had_yoast_focuskw' => metadata_exists('post', $post_id, '_yoast_wpseo_focuskw'),
            'prev_yoast_focuskw' => get_post_meta($post_id, '_yoast_wpseo_focuskw', true)
        );

        if ($content_addition !== '' && strpos($current_content, $content_addition) === false) {
            $separator = $current_content !== '' ? "\n\n" : '';
            $new_content = $current_content . $separator . $content_addition;
            $updated = wp_update_post(array(
                'ID' => $post_id,
                'post_content' => $new_content
            ), true);
            if (is_wp_error($updated)) {
                return array('ok' => false, 'error' => $updated->get_error_message());
            }
        }

        if ($seo_title !== '') {
            update_post_meta($post_id, '_aiseo_override_title', $seo_title);
            if (class_exists('AISEO_Yoast_Integration')) {
                AISEO_Yoast_Integration::update_yoast_meta($post_id, 'title', $seo_title);
            } else {
                update_post_meta($post_id, '_yoast_wpseo_title', $seo_title);
            }
        }
        if ($meta_desc !== '') {
            update_post_meta($post_id, '_aiseo_override_metadesc', $meta_desc);
            if (class_exists('AISEO_Yoast_Integration')) {
                AISEO_Yoast_Integration::update_yoast_meta($post_id, 'metadesc', $meta_desc);
            } else {
                update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_desc);
            }
        }
        if ($focus_keyword !== '') {
            if (class_exists('AISEO_Yoast_Integration')) {
                AISEO_Yoast_Integration::update_yoast_meta($post_id, 'focuskw', $focus_keyword);
            } else {
                update_post_meta($post_id, '_yoast_wpseo_focuskw', $focus_keyword);
            }
        }

        return array('ok' => true, 'rollback' => $rollback);
    }

    private function rollback_content_expansion($rollback) {
        $post_id = isset($rollback['post_id']) ? (int) $rollback['post_id'] : 0;
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id for rollback', 'ai-seo-autofix'));
        }
        $prev_content = isset($rollback['prev_content']) ? (string) $rollback['prev_content'] : '';
        $updated = wp_update_post(array(
            'ID' => $post_id,
            'post_content' => $prev_content
        ), true);
        if (is_wp_error($updated)) {
            return array('ok' => false, 'error' => $updated->get_error_message());
        }

        $this->restore_post_meta($post_id, '_aiseo_override_title', !empty($rollback['had_custom_title']), isset($rollback['prev_custom_title']) ? $rollback['prev_custom_title'] : '');
        $this->restore_post_meta($post_id, '_aiseo_override_metadesc', !empty($rollback['had_custom_desc']), isset($rollback['prev_custom_desc']) ? $rollback['prev_custom_desc'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_title', !empty($rollback['had_yoast_title']), isset($rollback['prev_yoast_title']) ? $rollback['prev_yoast_title'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_metadesc', !empty($rollback['had_yoast_desc']), isset($rollback['prev_yoast_desc']) ? $rollback['prev_yoast_desc'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_focuskw', !empty($rollback['had_yoast_focuskw']), isset($rollback['prev_yoast_focuskw']) ? $rollback['prev_yoast_focuskw'] : '');

        return array('ok' => true);
    }

    private function apply_schema_jsonld($action) {
        $post_id = $this->resolve_post_id_from_action($action);
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id and could not resolve URL', 'ai-seo-autofix'));
        }
        $schema = isset($action['schema_jsonld']) ? $action['schema_jsonld'] : array();
        if (is_string($schema)) {
            $schema = AISEO_Utils::json_decode($schema);
        }
        if (!is_array($schema) || empty($schema)) {
            return array('ok' => false, 'error' => __('schema_jsonld must be a non-empty object/array', 'ai-seo-autofix'));
        }

        $rollback = array(
            'post_id' => $post_id,
            'had_schema' => metadata_exists('post', $post_id, '_aiseo_schema_jsonld'),
            'prev_schema' => get_post_meta($post_id, '_aiseo_schema_jsonld', true)
        );

        update_post_meta($post_id, '_aiseo_schema_jsonld', wp_json_encode($schema, JSON_UNESCAPED_SLASHES));
        return array('ok' => true, 'rollback' => $rollback);
    }

    private function rollback_schema_jsonld($rollback) {
        $post_id = isset($rollback['post_id']) ? (int) $rollback['post_id'] : 0;
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => __('Missing post_id for rollback', 'ai-seo-autofix'));
        }
        $this->restore_post_meta($post_id, '_aiseo_schema_jsonld', !empty($rollback['had_schema']), isset($rollback['prev_schema']) ? $rollback['prev_schema'] : '');
        return array('ok' => true);
    }

    private function apply_image_alt_update($action) {
        $attachment_id = isset($action['attachment_id']) ? (int) $action['attachment_id'] : 0;
        $image_alt = isset($action['image_alt']) ? sanitize_text_field((string) $action['image_alt']) : '';
        if ($attachment_id <= 0) {
            return array('ok' => false, 'error' => __('Missing attachment_id', 'ai-seo-autofix'));
        }
        if ($image_alt === '') {
            return array('ok' => false, 'error' => __('Missing image_alt', 'ai-seo-autofix'));
        }
        $mime = (string) get_post_mime_type($attachment_id);
        if ($mime === '' || strpos($mime, 'image/') !== 0) {
            return array('ok' => false, 'error' => __('attachment_id is not an image', 'ai-seo-autofix'));
        }

        $rollback = array(
            'attachment_id' => $attachment_id,
            'had_alt' => metadata_exists('post', $attachment_id, '_wp_attachment_image_alt'),
            'prev_alt' => get_post_meta($attachment_id, '_wp_attachment_image_alt', true)
        );
        update_post_meta($attachment_id, '_wp_attachment_image_alt', $image_alt);
        return array('ok' => true, 'rollback' => $rollback);
    }

    private function rollback_image_alt_update($rollback) {
        $attachment_id = isset($rollback['attachment_id']) ? (int) $rollback['attachment_id'] : 0;
        if ($attachment_id <= 0) {
            return array('ok' => false, 'error' => __('Missing attachment_id for rollback', 'ai-seo-autofix'));
        }
        $had_alt = !empty($rollback['had_alt']);
        $prev_alt = isset($rollback['prev_alt']) ? (string) $rollback['prev_alt'] : '';
        if ($had_alt) {
            update_post_meta($attachment_id, '_wp_attachment_image_alt', $prev_alt);
        } else {
            delete_post_meta($attachment_id, '_wp_attachment_image_alt');
        }
        return array('ok' => true);
    }

    private function resolve_post_id_from_action($action) {
        $post_id = isset($action['post_id']) ? (int) $action['post_id'] : 0;
        if ($post_id > 0) {
            return $post_id;
        }
        $url = isset($action['target_url']) ? (string) $action['target_url'] : (isset($action['source_url']) ? (string) $action['source_url'] : '');
        if ($url !== '') {
            $post_id = (int) AISEO_Utils::url_to_post_id($url);
        }
        return $post_id;
    }

    private function normalize_issue($issue) {
        if (is_array($issue)) {
            return $issue;
        }
        if (is_object($issue)) {
            return array(
                'id' => isset($issue->id) ? (int) $issue->id : 0,
                'issue_type' => isset($issue->issue_type) ? (string) $issue->issue_type : '',
                'url' => isset($issue->url) ? (string) $issue->url : '',
                'status' => isset($issue->status) ? (string) $issue->status : '',
                'recommended_fix_type' => isset($issue->recommended_fix_type) ? (string) $issue->recommended_fix_type : '',
                'evidence_json' => isset($issue->evidence_json) ? (string) $issue->evidence_json : ''
            );
        }
        return array();
    }

    private function has_active_fix_record($issue_id, $fix_type) {
        $issue_id = (int) $issue_id;
        $fix_type = sanitize_text_field($fix_type);
        if ($issue_id <= 0 || $fix_type === '') {
            return false;
        }
        foreach (array('pending', 'approved', 'applied') as $status) {
            $existing = $this->db->get_fix_for_issue_type($issue_id, $fix_type, $status);
            if (!empty($existing)) {
                return true;
            }
        }
        return false;
    }

    private function build_safe_fix_payload($issue) {
        $issue_type = strtoupper(isset($issue['issue_type']) ? (string) $issue['issue_type'] : '');
        $url = isset($issue['url']) ? AISEO_Utils::normalize_url((string) $issue['url']) : '';
        if ($issue_type === '' || $url === '') {
            return array();
        }

        if ($issue_type === 'ACCIDENTAL_NOINDEX') {
            if (AISEO_Utils::should_stay_noindex(0, $url)) {
                return array();
            }
            return array(
                'fix_type' => 'NOINDEX_TO_INDEX',
                'action' => array(
                    'target_url' => $url,
                    'post_id' => (int) AISEO_Utils::url_to_post_id($url)
                )
            );
        }

        if ($issue_type === 'CANONICAL_MISMATCH') {
            return array(
                'fix_type' => 'CANONICAL_OVERRIDE',
                'action' => array(
                    'target_url' => $url,
                    'new_canonical' => $url
                )
            );
        }

        if ($issue_type === 'GSC_ALTERNATE_CANONICAL') {
            if (!$this->auto_redirect_canonical_enabled() || !$this->is_safe_canonical_redirect_variant($url)) {
                return array();
            }
            $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
            $target = $this->resolve_canonical_target($issue, $evidence);
            if ($target === '') {
                return array();
            }
            return array(
                'fix_type' => 'REDIRECT_301',
                'action' => array(
                    'target_url' => $url,
                    'redirect_target' => $target
                )
            );
        }

        if ($issue_type === 'GSC_404') {
            if (!$this->has_high_confidence_redirect($issue)) {
                return array();
            }
            $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
            $target = '';
            if (is_array($evidence) && !empty($evidence['redirect_suggestion']['target_url'])) {
                $target = (string) $evidence['redirect_suggestion']['target_url'];
            }
            if ($target === '') {
                return array();
            }
            return array(
                'fix_type' => 'REDIRECT_301',
                'action' => array(
                    'target_url' => $url,
                    'redirect_target' => $target
                )
            );
        }

        return array();
    }

    private function has_high_confidence_redirect($issue) {
        $evidence = array();
        if (is_array($issue) && !empty($issue['evidence_json'])) {
            $evidence = AISEO_Utils::json_decode($issue['evidence_json']);
        }
        if (!is_array($evidence)) {
            return false;
        }
        $suggestion = isset($evidence['redirect_suggestion']) && is_array($evidence['redirect_suggestion'])
            ? $evidence['redirect_suggestion']
            : array();
        $target = isset($suggestion['target_url']) ? (string) $suggestion['target_url'] : '';
        $similarity = isset($suggestion['similarity']) ? (float) $suggestion['similarity'] : 0.0;
        if ($target === '' || $similarity < 0.92) {
            return false;
        }
        $host = AISEO_Utils::get_domain($target);
        return $host !== '' && AISEO_Utils::host_matches_domain($host, AISEO_Utils::site_domain());
    }

    private function get_redirect_info_from_issue($issue, $allow_live_check = false) {
        $info = array();
        if (is_array($issue) && !empty($issue['evidence_json'])) {
            $evidence = AISEO_Utils::json_decode($issue['evidence_json']);
            if (is_array($evidence) && !empty($evidence['redirect_info']) && is_array($evidence['redirect_info'])) {
                $info = $evidence['redirect_info'];
            }
        }

        if (empty($info) && $allow_live_check && is_array($issue) && !empty($issue['url']) && AISEO_Utils::external_requests_allowed()) {
            $info = $this->resolve_redirect_target((string) $issue['url']);
            $info = array(
                'code' => isset($info['code']) ? (int) $info['code'] : 0,
                'target' => isset($info['target']) ? (string) $info['target'] : '',
                'internal' => false,
                'target_status' => 0
            );
            if ($info['target'] !== '') {
                $host = AISEO_Utils::get_domain($info['target']);
                $info['internal'] = $host !== '' && AISEO_Utils::host_matches_domain($host, AISEO_Utils::site_domain());
                if ($info['internal']) {
                    $info['target_status'] = (int) AISEO_Utils::remote_status($info['target']);
                }
            }
        }

        if (!is_array($info)) {
            return array();
        }
        $info['code'] = isset($info['code']) ? (int) $info['code'] : 0;
        $info['target'] = isset($info['target']) ? (string) $info['target'] : '';
        $info['internal'] = !empty($info['internal']);
        $info['target_status'] = isset($info['target_status']) ? (int) $info['target_status'] : 0;

        return $info;
    }

    private function resolve_redirect_target($url) {
        $url = AISEO_Utils::normalize_url((string) $url);
        if ($url === '' || !AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'code' => 0, 'target' => '');
        }
        $response = wp_remote_head($url, array(
            'timeout' => 8,
            'redirection' => 0,
            'user-agent' => 'AISEO-AutoFix/0.1'
        ));
        if (is_wp_error($response)) {
            return array('ok' => false, 'code' => 0, 'target' => '');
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
        return array('ok' => $ok, 'code' => $code, 'target' => $location);
    }

    private function update_internal_links_smartly($old_url, $new_url) {
        $old_url = AISEO_Utils::normalize_url((string) $old_url);
        $new_url = AISEO_Utils::normalize_url((string) $new_url);
        if ($old_url === '' || $new_url === '' || $old_url === $new_url) {
            return 0;
        }

        $old_host = AISEO_Utils::get_domain($old_url);
        $new_host = AISEO_Utils::get_domain($new_url);
        if ($old_host === '' || $new_host === '' || !AISEO_Utils::host_matches_domain($new_host, AISEO_Utils::site_domain())) {
            return 0;
        }

        $old_path = wp_parse_url($old_url, PHP_URL_PATH);
        $old_query = wp_parse_url($old_url, PHP_URL_QUERY);
        $new_path = wp_parse_url($new_url, PHP_URL_PATH);
        $new_query = wp_parse_url($new_url, PHP_URL_QUERY);

        $old_path = is_string($old_path) ? $old_path : '';
        $new_path = is_string($new_path) ? $new_path : '';

        if ($old_query) {
            $old_path .= '?' . $old_query;
        }
        if ($new_query) {
            $new_path .= '?' . $new_query;
        }

        $pairs = array();
        if ($old_path !== '' && $new_path !== '') {
            $pairs[] = array($old_path, $new_path);
            $old_trim = rtrim($old_path, '/');
            $new_trim = rtrim($new_path, '/');
            if ($old_trim !== $old_path && $new_trim !== $new_path) {
                $pairs[] = array($old_trim, $new_trim);
            }
        }

        $pairs[] = array($old_url, $new_url);
        $old_url_trim = rtrim($old_url, '/');
        $new_url_trim = rtrim($new_url, '/');
        if ($old_url_trim !== $old_url && $new_url_trim !== $new_url) {
            $pairs[] = array($old_url_trim, $new_url_trim);
        }

        $pairs = array_values(array_unique($pairs, SORT_REGULAR));

        global $wpdb;
        $table = $wpdb->posts;
        $updated = 0;

        foreach ($pairs as $pair) {
            $old = $pair[0];
            $new = $pair[1];
            if ($old === '' || $new === '' || $old === $new) {
                continue;
            }

            $updated += $this->run_href_replace($table, $old, $new, '"');
            $updated += $this->run_href_replace($table, $old, $new, "'");
        }

        return $updated;
    }

    private function run_href_replace($table, $old, $new, $quote) {
        global $wpdb;
        $old_fragment = 'href=' . $quote . $old . $quote;
        $new_fragment = 'href=' . $quote . $new . $quote;
        $like = '%' . $wpdb->esc_like($old_fragment) . '%';
        $affected = (int) $wpdb->query($wpdb->prepare(
            "UPDATE %i SET post_content = REPLACE(post_content, %s, %s) WHERE post_status = 'publish' AND post_content LIKE %s",
            $table,
            $old_fragment,
            $new_fragment,
            $like
        ));
        return $affected > 0 ? $affected : 0;
    }

    public function mark_issue_resolved($issue_id, $note = '') {
        $issue_id = (int) $issue_id;
        if ($issue_id <= 0) {
            return false;
        }
        $issue = $this->db->get_issue($issue_id);
        if (empty($issue) || !is_array($issue)) {
            return false;
        }
        $evidence = !empty($issue['evidence_json']) ? AISEO_Utils::json_decode($issue['evidence_json']) : array();
        if (!is_array($evidence)) {
            $evidence = array();
        }
        if ($note !== '') {
            $evidence['bulk_fix_note'] = $note;
        }
        $this->db->update_issue($issue_id, array(
            'status' => 'resolved',
            'recommended_fix_type' => 'NO_ACTION',
            'evidence' => $evidence
        ));
        return true;
    }

    public function reopen_issue($issue_id) {
        $issue_id = (int) $issue_id;
        if ($issue_id <= 0) {
            return false;
        }
        $issue = $this->db->get_issue($issue_id);
        if (empty($issue) || !is_array($issue)) {
            return false;
        }
        if ((string) $issue['status'] !== 'resolved') {
            return false;
        }
        $this->db->update_issue($issue_id, array('status' => 'open'));
        return true;
    }

    private function update_internal_links_for_redirect($old_url, $new_url) {
        return $this->update_internal_links_smartly($old_url, $new_url);
    }

    private function restore_post_meta($post_id, $key, $had_meta, $value) {
        if ($had_meta) {
            update_post_meta((int) $post_id, (string) $key, $value);
            return;
        }
        delete_post_meta((int) $post_id, (string) $key);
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

    private function replace_first_occurrence($haystack, $needle, $replace) {
        $pos = strpos($haystack, $needle);
        if ($pos === false) {
            return $haystack;
        }
        return substr($haystack, 0, $pos) . $replace . substr($haystack, $pos + strlen($needle));
    }

    private function replace_first_paragraph($content, $intro_new) {
        $content = (string) $content;
        $intro_new = trim((string) $intro_new);
        if ($intro_new === '') {
            return $content;
        }

        if (preg_match('/<p\\b[^>]*>.*?<\\/p>/is', $content, $match)) {
            $replacement = wp_kses_post('<p>' . $intro_new . '</p>');
            return preg_replace('/<p\\b[^>]*>.*?<\\/p>/is', $replacement, $content, 1);
        }

        $parts = preg_split('/\\n\\s*\\n/', $content, 2);
        if (is_array($parts) && !empty($parts[0])) {
            $parts[0] = $intro_new;
            return implode("\n\n", $parts);
        }

        return $intro_new . "\n\n" . $content;
    }
}
