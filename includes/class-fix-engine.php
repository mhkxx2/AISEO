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

    public function apply_fix_record($fix) {
        $fix_type = $this->get_field($fix, 'fix_type');
        $action = $this->parse_json($this->get_field($fix, 'action_json'));

        if (!$fix_type) {
            return array('ok' => false, 'error' => 'Missing fix_type');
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
                return array('ok' => false, 'error' => 'Unsupported fix_type: ' . $fix_type);
        }
    }

    public function rollback_fix_record($fix) {
        $fix_type = $this->get_field($fix, 'fix_type');
        $rollback = $this->parse_json($this->get_field($fix, 'rollback_json'));

        if (!$fix_type) {
            return array('ok' => false, 'error' => 'Missing fix_type');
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
                return array('ok' => false, 'error' => 'Unsupported rollback for fix_type: ' . $fix_type);
        }
    }

    public function apply_fix($fix) {
        return $this->apply_fix_record($fix);
    }

    public function rollback_fix($fix) {
        return $this->rollback_fix_record($fix);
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
            return array('ok' => false, 'error' => 'Missing redirect_target');
        }
        if (!preg_match('~^https?://~i', $target)) {
            return array('ok' => false, 'error' => 'Redirect target must be absolute URL');
        }
        if ($source) {
            $src_path = wp_parse_url($source, PHP_URL_PATH);
            $tgt_path = wp_parse_url($target, PHP_URL_PATH);
            if ($src_path && $tgt_path && rtrim($src_path, '/') === rtrim($tgt_path, '/')) {
                return array('ok' => false, 'error' => 'Potential redirect loop detected');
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
            return array('ok' => false, 'error' => 'Missing new_canonical');
        }
        if (!preg_match('~^https?://~i', $canonical)) {
            return array('ok' => false, 'error' => 'Canonical must be absolute URL');
        }
        return array('ok' => true, 'rollback' => array());
    }

    private function apply_robots_change($action, $mode) {
        if (!AISEO_Utils::is_yoast_active()) {
            return array('ok' => false, 'error' => 'Yoast SEO not active');
        }
        $post_id = isset($action['post_id']) ? (int) $action['post_id'] : 0;
        $url = isset($action['target_url']) ? $action['target_url'] : (isset($action['source_url']) ? $action['source_url'] : '');
        if (!$post_id && $url) {
            $post_id = url_to_postid($url);
        }
        if (!$post_id) {
            return array('ok' => false, 'error' => 'Missing post_id and could not resolve URL');
        }

        $prev = get_post_meta($post_id, '_yoast_wpseo_meta-robots-noindex', true);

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
            return array('ok' => false, 'error' => 'Missing post_id for rollback');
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

    private function apply_meta_tag_update($action) {
        $post_id = $this->resolve_post_id_from_action($action);
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => 'Missing post_id and could not resolve URL');
        }

        $seo_title = isset($action['seo_title']) ? sanitize_text_field((string) $action['seo_title']) : '';
        $meta_desc = isset($action['meta_description']) ? sanitize_textarea_field((string) $action['meta_description']) : '';
        $focus_keyword = isset($action['yoast_focus_keyword']) ? sanitize_text_field((string) $action['yoast_focus_keyword']) : '';
        if ($seo_title === '' && $meta_desc === '' && $focus_keyword === '') {
            return array('ok' => false, 'error' => 'META_TAG_UPDATE requires seo_title, meta_description, or yoast_focus_keyword');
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
            return array('ok' => false, 'error' => 'Existing Yoast meta is present; override is disabled');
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
            return array('ok' => false, 'error' => 'Missing post_id for rollback');
        }

        $this->restore_post_meta($post_id, '_aiseo_override_title', !empty($rollback['had_custom_title']), isset($rollback['prev_custom_title']) ? $rollback['prev_custom_title'] : '');
        $this->restore_post_meta($post_id, '_aiseo_override_metadesc', !empty($rollback['had_custom_desc']), isset($rollback['prev_custom_desc']) ? $rollback['prev_custom_desc'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_title', !empty($rollback['had_yoast_title']), isset($rollback['prev_yoast_title']) ? $rollback['prev_yoast_title'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_metadesc', !empty($rollback['had_yoast_desc']), isset($rollback['prev_yoast_desc']) ? $rollback['prev_yoast_desc'] : '');
        $this->restore_post_meta($post_id, '_yoast_wpseo_focuskw', !empty($rollback['had_yoast_focuskw']), isset($rollback['prev_yoast_focuskw']) ? $rollback['prev_yoast_focuskw'] : '');

        return array('ok' => true);
    }

    private function apply_content_expansion($action) {
        $post_id = $this->resolve_post_id_from_action($action);
        if ($post_id <= 0) {
            return array('ok' => false, 'error' => 'Missing post_id and could not resolve URL');
        }

        $content_addition = isset($action['content_addition']) ? sanitize_textarea_field((string) $action['content_addition']) : '';
        if ($content_addition === '') {
            return array('ok' => false, 'error' => 'CONTENT_EXPANSION requires content_addition');
        }

        $seo_title = isset($action['seo_title']) ? sanitize_text_field((string) $action['seo_title']) : '';
        $meta_desc = isset($action['meta_description']) ? sanitize_textarea_field((string) $action['meta_description']) : '';
        $focus_keyword = isset($action['yoast_focus_keyword']) ? sanitize_text_field((string) $action['yoast_focus_keyword']) : '';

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

        if (strpos($current_content, $content_addition) === false) {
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
            return array('ok' => false, 'error' => 'Missing post_id for rollback');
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
            return array('ok' => false, 'error' => 'Missing post_id and could not resolve URL');
        }
        $schema = isset($action['schema_jsonld']) ? $action['schema_jsonld'] : array();
        if (is_string($schema)) {
            $schema = AISEO_Utils::json_decode($schema);
        }
        if (!is_array($schema) || empty($schema)) {
            return array('ok' => false, 'error' => 'schema_jsonld must be a non-empty object/array');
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
            return array('ok' => false, 'error' => 'Missing post_id for rollback');
        }
        $this->restore_post_meta($post_id, '_aiseo_schema_jsonld', !empty($rollback['had_schema']), isset($rollback['prev_schema']) ? $rollback['prev_schema'] : '');
        return array('ok' => true);
    }

    private function apply_image_alt_update($action) {
        $attachment_id = isset($action['attachment_id']) ? (int) $action['attachment_id'] : 0;
        $image_alt = isset($action['image_alt']) ? sanitize_text_field((string) $action['image_alt']) : '';
        if ($attachment_id <= 0) {
            return array('ok' => false, 'error' => 'Missing attachment_id');
        }
        if ($image_alt === '') {
            return array('ok' => false, 'error' => 'Missing image_alt');
        }
        $mime = (string) get_post_mime_type($attachment_id);
        if ($mime === '' || strpos($mime, 'image/') !== 0) {
            return array('ok' => false, 'error' => 'attachment_id is not an image');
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
            return array('ok' => false, 'error' => 'Missing attachment_id for rollback');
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
            $post_id = (int) url_to_postid($url);
        }
        return $post_id;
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
}
