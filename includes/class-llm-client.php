<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_LLM_Client {
    const OPENAI_DEFAULT_ENDPOINT = 'https://api.openai.com/v1/responses';
    const OPENAI_DEFAULT_MODEL = 'gpt-4o-mini';
    const GEMINI_DEFAULT_ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';
    const GEMINI_DEFAULT_MODEL = 'gemini-1.5-flash';

    private $settings;

    public function __construct($settings = null) {
        $this->settings = is_array($settings) ? $settings : null;
    }

    public function set_settings($settings) {
        $this->settings = is_array($settings) ? $settings : null;
    }

    public function generate($prompt, $options = array()) {
        $prompt = trim((string) $prompt);
        if ($prompt === '') {
            return array('ok' => false, 'error' => __('Prompt is empty', 'ai-seo-autofix'));
        }
        if (!AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'));
        }

        $preferred_provider = $this->normalize_provider(isset($options['provider']) ? $options['provider'] : $this->get_setting('llm_provider', 'openai'));
        $provider = $this->resolve_provider_with_available_key($preferred_provider);
        if ($provider === '') {
            return array(
                'ok' => false,
                'error' => __('Missing AI API key. Add an OpenAI, Gemini, Claude, DeepSeek, or Grok API key in AI SEO AutoFix settings.', 'ai-seo-autofix'),
                'provider' => $preferred_provider
            );
        }

        $call_options = is_array($options) ? $options : array();
        if ($provider !== $preferred_provider && isset($call_options['model'])) {
            unset($call_options['model']);
        }

        if ($provider === 'gemini') {
            return $this->call_gemini($prompt, $call_options);
        }
        if ($provider === 'claude') {
            return $this->call_claude($prompt, $call_options);
        }
        if ($provider === 'deepseek') {
            return $this->call_deepseek($prompt, $call_options);
        }
        if ($provider === 'grok') {
            return $this->call_grok($prompt, $call_options);
        }
        return $this->call_openai($prompt, $call_options);
    }

    public function generate_gap_fill_content($keyword, $post_context = array(), $options = array()) {
        $keyword = trim((string) $keyword);
        if ($keyword === '') {
            return array('ok' => false, 'error' => __('Missing keyword for gap fill generation', 'ai-seo-autofix'));
        }

        $prompt = $this->build_gap_fill_prompt($keyword, $post_context);
        $call_options = is_array($options) ? $options : array();
        if (!isset($call_options['temperature'])) {
            $call_options['temperature'] = 0.3;
        }
        if (!isset($call_options['max_output_tokens'])) {
            $call_options['max_output_tokens'] = 320;
        }

        $result = $this->generate($prompt, $call_options);
        if (empty($result['ok'])) {
            return $result;
        }

        $parsed = $this->parse_json_from_text(isset($result['text']) ? $result['text'] : '');
        if (empty($parsed) || !is_array($parsed)) {
            return array('ok' => false, 'error' => __('AI response did not include valid JSON for gap fill content.', 'ai-seo-autofix'), 'raw' => $result);
        }

        $heading = isset($parsed['heading']) ? sanitize_text_field((string) $parsed['heading']) : '';
        $content = isset($parsed['content']) ? sanitize_textarea_field((string) $parsed['content']) : '';
        $insertion = isset($parsed['insertion_point']) ? sanitize_text_field((string) $parsed['insertion_point']) : '';

        if ($heading === '' || $content === '') {
            return array('ok' => false, 'error' => __('AI response missing heading or content.', 'ai-seo-autofix'), 'raw' => $result);
        }

        return array(
            'ok' => true,
            'data' => array(
                'heading' => $heading,
                'content' => $content,
                'insertion_point' => $insertion
            ),
            'raw' => $result
        );
    }

    public function build_content_opportunity_prompt($context = array()) {
        $context = is_array($context) ? $context : array();
        $issue = isset($context['issue']) && is_array($context['issue']) ? $context['issue'] : array();
        $evidence = isset($context['evidence']) && is_array($context['evidence']) ? $context['evidence'] : array();
        $extra_context = isset($context['extra_context']) && is_array($context['extra_context']) ? $context['extra_context'] : array();
        $site_context = isset($context['site_context']) && is_array($context['site_context']) ? $context['site_context'] : array();

        $url = isset($issue['url']) ? (string) $issue['url'] : '';
        $issue_type = isset($issue['issue_type']) ? strtoupper((string) $issue['issue_type']) : '';
        $query = isset($evidence['query']) ? (string) $evidence['query'] : '';
        $position = isset($evidence['avg_position']) ? (string) $evidence['avg_position'] : '';
        $surface = $this->surface_from_extra($extra_context);
        $commerce = class_exists('AISEO_Utils') && AISEO_Utils::is_commerce_surface($surface);

        $prompt = "Context: The page " . $url . " is ranking on position " . $position . " for the query '" . $query . "'. Goal: Move this page to Page 1.\n";
        $prompt .= "Page kind: " . $surface . ".\n";
        $prompt .= "Task:\n";
        $prompt .= "- Provide a new SEO-optimized Page Title.\n";
        if ($commerce) {
            $prompt .= "- This is a WooCommerce " . $surface . " page. Do not write a blog paragraph, an article intro, or an H2 section.\n";
            $prompt .= "- Prefer META_UPDATE. Use CONTENT_EXPANSION only when the query is missing from the page. content_addition must be a short product or collection description.\n";
            if ($issue_type === 'OPPORTUNITY_LOW_CTR' || $issue_type === 'STRIKING_DISTANCE_OPTIMIZATION') {
                $prompt .= "- Low clicks or a near-page-1 ranking: rewrite the title and meta as a shopping offer. Leave content_addition empty unless the query is absent from the page.\n";
            }
        } else {
            $prompt .= "- Write a short Paragraph (50-80 words) that naturally includes the keyword '" . $query . "'.\n";
            $prompt .= "- Suggest where to insert this paragraph (e.g., 'After the first H2'). Include the placement suggestion in the explanation.\n";
            if ($issue_type === 'OPPORTUNITY_LOW_CTR') {
                $prompt .= "- Because CTR is low, prioritize click-worthy Title/Meta updates. If you choose META_UPDATE, include the paragraph and placement in explanation and leave content_addition empty.\n";
            } elseif ($issue_type === 'OPPORTUNITY_CONTENT_GAP') {
                $prompt .= "- This is a content gap. Prefer CONTENT_EXPANSION and cover the topic directly.\n";
            } elseif ($issue_type === 'OPPORTUNITY_STRIKING_DISTANCE' || $issue_type === 'STRIKING_DISTANCE_OPTIMIZATION') {
                $prompt .= "- This is a quick win. Add the query to the start of the title and place it in the first H2 or first 100 words.\n";
            }
        }
        $prompt .= $this->writing_rules($surface);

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
        $prompt .= "- For META_UPDATE include new_title and new_meta_desc.\n";
        $prompt .= "- For CONTENT_EXPANSION include new_title/new_meta_desc AND content_addition.\n";
        $prompt .= "- content_addition should be plain text (no HTML).\n";
        $prompt .= "- If target_post_id is unknown, return 0.\n";
        $prompt .= "- If a field does not apply, return empty string.\n";

        $prompt .= "Site context: " . wp_json_encode($site_context, JSON_UNESCAPED_SLASHES) . "\n";
        $prompt .= "Issue: " . wp_json_encode($issue, JSON_UNESCAPED_SLASHES) . "\n";
        $prompt .= "Evidence: " . wp_json_encode($evidence, JSON_UNESCAPED_SLASHES) . "\n";
        $prompt .= "Extra context: " . wp_json_encode($extra_context, JSON_UNESCAPED_SLASHES) . "\n";

        return $prompt;
    }

    public function build_striking_distance_prompt($context = array()) {
        $context = is_array($context) ? $context : array();
        $issue = isset($context['issue']) && is_array($context['issue']) ? $context['issue'] : array();
        $evidence = isset($context['evidence']) && is_array($context['evidence']) ? $context['evidence'] : array();
        $extra_context = isset($context['extra_context']) && is_array($context['extra_context']) ? $context['extra_context'] : array();

        $issue_type = isset($issue['issue_type']) ? strtoupper((string) $issue['issue_type']) : '';
        $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '';
        $position = isset($evidence['avg_position']) ? (string) $evidence['avg_position'] : '';
        $current_title = isset($extra_context['current_title']) ? (string) $extra_context['current_title'] : '';
        $intro_text = isset($extra_context['intro_text']) ? (string) $extra_context['intro_text'] : '';
        $short_desc = isset($extra_context['short_description']) ? (string) $extra_context['short_description'] : '';
        $post_type = isset($extra_context['post_type']) ? (string) $extra_context['post_type'] : '';

        $title_issue = in_array($issue_type, array('STRIKING_DISTANCE_TITLE_FIX', 'SD_MISSING_IN_TITLE'), true);
        $intro_issue = in_array($issue_type, array('STRIKING_DISTANCE_INTRO_FIX', 'SD_MISSING_IN_INTRO'), true);
        $depth_issue = in_array($issue_type, array('STRIKING_DISTANCE_DEPTH_BOOST', 'SD_CONTENT_DEPTH'), true);
        $surface = $this->surface_from_extra($extra_context);
        if ($surface === 'article' && $post_type === 'product') {
            $surface = 'product';
        }
        $commerce = class_exists('AISEO_Utils') && AISEO_Utils::is_commerce_surface($surface);

        if ($title_issue) {
            $prompt = "Context: This " . $surface . " page is ranking #" . $position . " for '" . $keyword . "'.\n";
            if ($current_title !== '') {
                $prompt .= "Current Title: '" . $current_title . "'.\n";
            }
            $prompt .= "Task: Rewrite the SEO Title to include '" . $keyword . "' near the start.\n";
            $prompt .= "Constraints: Keep it under 60 characters.\n";
            $prompt .= $this->writing_rules($surface);
            $prompt .= "Output JSON only: { \"suggested_title\": \"...\" }\n";
            return $prompt;
        }

        if ($intro_issue) {
            if ($surface === 'product' || $post_type === 'product') {
                $prompt = "Context: This product page is ranking #" . $position . " for '" . $keyword . "'.\n";
                if ($short_desc !== '') {
                    $prompt .= "Current Short Description: \"" . $short_desc . "\"\n";
                }
                $prompt .= "Task: Rewrite the short description to naturally include '" . $keyword . "' in the first sentence.\n";
                $prompt .= "Write product facts a shopper can quote: what it is, one offer, and delivery or warranty. Preserve existing HTML tags such as <ul>, <li>, <strong> if present.\n";
                $prompt .= $this->writing_rules('product');
                $prompt .= "Output JSON only: { \"suggested_intro\": \"...\" }\n";
                return $prompt;
            }

            if ($commerce) {
                $prompt = "Context: This shop or category page is ranking #" . $position . " for '" . $keyword . "'.\n";
                if ($intro_text !== '') {
                    $prompt .= "Current collection description: \"" . $intro_text . "\"\n";
                }
                $prompt .= "Task: Rewrite the first paragraph of the collection description so '" . $keyword . "' is in the first sentence.\n";
                $prompt .= "Name the products on the page, who they are for, and delivery or warranty. Do not write an article introduction.\n";
                $prompt .= $this->writing_rules($surface);
                $prompt .= "Output JSON only: { \"suggested_intro\": \"...\" }\n";
                return $prompt;
            }

            $prompt = "Context: My page is ranking #" . $position . " for '" . $keyword . "'.\n";
            if ($intro_text !== '') {
                $prompt .= "Current Intro: \"" . $intro_text . "\"\n";
            }
            $prompt .= "Task: Rewrite the intro paragraph to naturally include '" . $keyword . "' in the first sentence.\n";
            $prompt .= "Keep the tone professional. Answer the query in the first sentence so a search snippet or AI answer can quote it.\n";
            $prompt .= "Output JSON only: { \"suggested_intro\": \"...\" }\n";
            return $prompt;
        }

        if ($depth_issue) {
            if ($commerce) {
                $prompt = "Context: This " . $surface . " page ranks #" . $position . " for '" . $keyword . "' and does not answer that query yet.\n";
                $prompt .= "Task: Write one shopper question and a direct answer (about 60 words) about '" . $keyword . "'.\n";
                $prompt .= "The question must be about the product, price, size, delivery, warranty, or compatibility. The answer must be a product or collection fact, not a blog explanation.\n";
                $prompt .= $this->writing_rules($surface);
                $prompt .= "Output JSON only: { \"faq_question\": \"...\", \"faq_answer\": \"...\" }\n";
                return $prompt;
            }
            $prompt = "Context: Ranking #" . $position . " for '" . $keyword . "' but content is thin.\n";
            $prompt .= "Task: Write a new FAQ Question & Answer pair (approx 80 words) focusing exactly on '" . $keyword . "'. Put the answer in the first sentence.\n";
            $prompt .= "Output JSON only: { \"faq_question\": \"...\", \"faq_answer\": \"...\" }\n";
            return $prompt;
        }

        $fallback = "Context: The page is ranking #" . $position . " for '" . $keyword . "'. Task: Provide one concise on-page improvement.\n";
        $fallback .= "Output JSON only: { \"suggested_title\": \"...\" }\n";
        return $fallback;
    }

    public function build_low_ctr_prompt($context = array()) {
        $context = is_array($context) ? $context : array();
        $issue = isset($context['issue']) && is_array($context['issue']) ? $context['issue'] : array();
        $evidence = isset($context['evidence']) && is_array($context['evidence']) ? $context['evidence'] : array();
        $extra_context = isset($context['extra_context']) && is_array($context['extra_context']) ? $context['extra_context'] : array();

        $keyword = isset($evidence['query']) ? (string) $evidence['query'] : '';
        $current_title = isset($extra_context['current_title']) ? (string) $extra_context['current_title'] : '';
        $current_meta = isset($extra_context['current_meta_desc']) ? (string) $extra_context['current_meta_desc'] : '';
        $focus_keyword = isset($extra_context['yoast_focus_keyword']) ? (string) $extra_context['yoast_focus_keyword'] : '';
        if ($focus_keyword === '' && isset($issue['yoast_focus_keyword'])) {
            $focus_keyword = (string) $issue['yoast_focus_keyword'];
        }
        $post_type = isset($extra_context['post_type']) ? (string) $extra_context['post_type'] : '';
        $surface = $this->surface_from_extra($extra_context);
        $commerce = class_exists('AISEO_Utils') && AISEO_Utils::is_commerce_surface($surface);

        $prompt = $commerce
            ? "System: You write product and category search snippets for a WooCommerce store.\n"
            : "System: You are a World-Class Copywriter specialized in High-CTR Headlines.\n";
        $prompt .= "Context:\n";
        $prompt .= "Keyword: " . $keyword . "\n";
        $prompt .= "Page kind: " . $surface . ".\n";
        if ($focus_keyword !== '') {
            $prompt .= "Focus Keyphrase (must include): " . $focus_keyword . "\n";
        }
        if ($post_type !== '') {
            $prompt .= "Post Type: " . $post_type . "\n";
        }
        if ($current_title !== '') {
            $prompt .= "Current Title: " . $current_title . "\n";
        }
        if ($current_meta !== '') {
            $prompt .= "Current Meta: " . $current_meta . "\n";
        }
        $prompt .= "Task:\n";
        if ($commerce) {
            $prompt .= "- Write a New SEO Title (Max 60 chars) that names the product or range and one offer.\n";
            $prompt .= "- Write a New Meta Description (Max 155 chars) that says what is sold and how to buy it.\n";
            $prompt .= "- Do not use curiosity hooks, power-word slogans, or brackets that make the result look like a blog post.\n";
        } else {
            $prompt .= "- Write a New SEO Title (Max 60 chars). Use power words or brackets () to increase attention.\n";
            $prompt .= "- Write a New Meta Description (Max 155 chars). It must act as a hook and include a Call to Action (CTA).\n";
        }
        if ($focus_keyword !== '') {
            $prompt .= "- The focus keyphrase must appear in BOTH title and meta description.\n";
        }
        $prompt .= $this->writing_rules($surface);
        if ($surface === 'product' || $post_type === 'product') {
            $prompt .= "- Keep offers already present in the current title or meta, such as Buy, Price, Free Delivery, Warranty, UAE, or Sale.\n";
            $prompt .= "- Keep the product model and brand intact.\n";
        }
        $prompt .= "Goal: The result should match the page. A shop result sells. An article result informs.\n";
        $prompt .= "Output JSON only: { \"suggested_title\": \"...\", \"suggested_meta\": \"...\" }\n";
        return $prompt;
    }

    private function surface_from_extra($extra) {
        $extra = is_array($extra) ? $extra : array();
        if (!empty($extra['page_surface'])) {
            return (string) $extra['page_surface'];
        }
        $post_type = isset($extra['post_type']) ? (string) $extra['post_type'] : '';
        if ($post_type === 'product') {
            return 'product';
        }
        if ($post_type === 'post') {
            return 'article';
        }
        return $post_type === 'page' ? 'page' : 'article';
    }

    private function writing_rules($surface) {
        if ($surface === 'product') {
            return "Writing rules for this WooCommerce product:\n"
                . "- Search intent is commercial. Write a product listing, not a blog post, guide, or roundup.\n"
                . "- The first sentence must be a quotable product fact: what it is, one offer, and where it ships.\n"
                . "- Never use: in this article, in this guide, in this post, ultimate guide, best alternatives, alternatives to, let's dive, everything you need to know, keep reading, buying guide.\n"
                . "- Never name a competing store or tell the shopper to leave this site.\n"
                . "- If the query is about alternatives or competitors, keep this product as the thing to buy.\n";
        }
        if ($surface === 'store' || $surface === 'collection') {
            return "Writing rules for this WooCommerce shop or category page:\n"
                . "- Search intent is a collection. Write what the shop sells, not a blog post, guide, or roundup.\n"
                . "- The first sentence must be a quotable store fact: the product range, one offer, and where it ships.\n"
                . "- Never use: in this article, in this guide, in this post, ultimate guide, best alternatives, alternatives to, let's dive, everything you need to know, keep reading, buying guide, introduction, conclusion.\n"
                . "- Never name a competing store or tell the shopper to leave this site.\n"
                . "- If the query is about alternatives or competitors, rewrite the snippet so this shop remains the place to buy.\n";
        }
        return "Writing rules for this article or information page:\n"
            . "- A short section with a heading and a direct answer is appropriate.\n"
            . "- Answer the query in the first sentence so a search snippet or AI answer can quote it.\n";
    }

    private function build_gap_fill_prompt($keyword, $post_context) {
        $post_context = is_array($post_context) ? $post_context : array();
        $title = isset($post_context['post_title']) ? (string) $post_context['post_title'] : '';
        $excerpt = isset($post_context['post_excerpt']) ? (string) $post_context['post_excerpt'] : '';
        $surface = $this->surface_from_extra($post_context);
        $commerce = class_exists('AISEO_Utils') && AISEO_Utils::is_commerce_surface($surface);

        $prompt = "You are an SEO Content Expert. Task: The page is ranking for the keyword \"" . $keyword . "\", but this keyword is missing from the page. Write copy that matches the page kind.\n";
        $prompt .= "Page kind: " . $surface . ".\n";
        if ($title !== '') {
            $prompt .= "Context: The page title is \"" . $title . "\".\n";
        }
        if ($excerpt !== '') {
            $prompt .= "Excerpt: " . $excerpt . "\n";
        }
        $prompt .= "Instructions:\n";
        if ($commerce) {
            $prompt .= "- heading is a short product or collection label, not an article H2.\n";
            $prompt .= "- content is 40-70 words naming the product or range, one offer, and delivery or warranty. Include the keyword once.\n";
            $prompt .= "- insertion_point is \"Product short description\" for a product, or \"Category description\" for a shop or category.\n";
        } else {
            $prompt .= "- Write a catchy H2 Heading containing the keyword.\n";
            $prompt .= "- Write a 60-80 word paragraph that answers the query in the first sentence and includes the keyword naturally.\n";
            $prompt .= "- Provide a suggestion on where to insert this (e.g., \"After the Introduction\" or \"Before the Conclusion\").\n";
        }
        $prompt .= $this->writing_rules($surface);
        $prompt .= "Output JSON only:\n";
        $prompt .= "{ \"heading\": \"...\", \"content\": \"...\", \"insertion_point\": \"...\" }\n";

        return $prompt;
    }

    private function call_openai($prompt, $options) {
        $api_key = trim((string) $this->get_setting('openai_api_key', ''));
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing OpenAI API key', 'ai-seo-autofix'), 'provider' => 'openai');
        }

        $model = self::OPENAI_DEFAULT_MODEL;
        if (isset($options['model']) && $options['model'] !== '') {
            $model = (string) $options['model'];
        }
        $model = trim($model);
        if ($model === '') {
            return array('ok' => false, 'error' => __('Missing OpenAI model', 'ai-seo-autofix'), 'provider' => 'openai');
        }

        $endpoint = self::OPENAI_DEFAULT_ENDPOINT;
        $temperature = $this->get_numeric_option($options, 'temperature', 0.2, 0, 2, 0.2);
        $max_output_tokens = (int) $this->get_numeric_option($options, 'max_output_tokens', 256, 1, 100000, 256);
        $timeout = (int) $this->get_numeric_option($options, 'timeout', 30, 5, 120, 30);

        $payload = array(
            'model' => $model,
            'input' => $prompt,
            'temperature' => $temperature,
            'max_output_tokens' => $max_output_tokens
        );

        $result = $this->post_json($endpoint, $payload, array(
            'Authorization' => 'Bearer ' . $api_key
        ), $timeout);

        if (!$result['ok']) {
            $message = $this->extract_error_message($result);
            return array('ok' => false, 'error' => $message, 'provider' => 'openai', 'model' => $model, 'http_code' => $result['code']);
        }

        $text = $this->extract_openai_text($result['data']);
        if ($text === '') {
            return array('ok' => false, 'error' => __('OpenAI response did not contain text output', 'ai-seo-autofix'), 'provider' => 'openai', 'model' => $model, 'http_code' => $result['code'], 'raw' => $result['data']);
        }

        return array('ok' => true, 'provider' => 'openai', 'model' => $model, 'text' => $text, 'raw' => $result['data']);
    }

    public function list_claude_models($api_key) {
        $api_key = trim((string) $api_key);
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing Claude API key', 'ai-seo-autofix'), 'models' => array());
        }

        $models = array();
        $after_id = '';
        for ($page = 0; $page < 5; $page++) {
            $url = 'https://api.anthropic.com/v1/models?limit=100';
            if ($after_id !== '') {
                $url .= '&after_id=' . rawurlencode($after_id);
            }
            $fetched = $this->fetch_model_rows($url, array(
                'x-api-key' => $api_key,
                'anthropic-version' => '2023-06-01'
            ), 'Claude');
            if (empty($fetched['ok'])) {
                return $fetched;
            }
            foreach ($fetched['rows'] as $row) {
                $id = $this->model_row_id($row);
                if ($id === '' || preg_match('/embed/i', $id)) {
                    continue;
                }
                $models[$id] = $id;
            }
            $after_id = isset($fetched['data']['last_id']) ? trim((string) $fetched['data']['last_id']) : '';
            $has_more = !empty($fetched['data']['has_more']);
            if (!$has_more || $after_id === '') {
                break;
            }
        }

        $models = array_values($models);
        usort($models, array($this, 'compare_claude_models'));
        if (empty($models)) {
            $models[] = 'claude-sonnet-4-5';
        }
        return array('ok' => true, 'models' => $models);
    }

    public function preferred_claude_model($models) {
        $models = is_array($models) ? $models : array();
        foreach ($models as $id) {
            if (strpos((string) $id, 'sonnet') !== false) {
                return (string) $id;
            }
        }
        return !empty($models[0]) ? (string) $models[0] : 'claude-sonnet-4-5';
    }

    public function list_deepseek_models($api_key) {
        $api_key = trim((string) $api_key);
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing DeepSeek API key', 'ai-seo-autofix'), 'models' => array());
        }
        $fetched = $this->fetch_model_rows('https://api.deepseek.com/models', array(
            'Authorization' => 'Bearer ' . $api_key
        ), 'DeepSeek');
        if (empty($fetched['ok'])) {
            return array('ok' => false, 'error' => $fetched['error'], 'models' => array());
        }
        $models = array();
        foreach ($fetched['rows'] as $row) {
            $id = $this->model_row_id($row);
            if ($id === '' || preg_match('/embed/i', $id)) {
                continue;
            }
            $models[$id] = $id;
        }
        $models = array_values($models);
        usort($models, array($this, 'compare_deepseek_models'));
        if (empty($models)) {
            $models[] = 'deepseek-chat';
        }
        return array('ok' => true, 'models' => $models);
    }

    public function preferred_deepseek_model($models) {
        $models = is_array($models) ? $models : array();
        foreach (array('deepseek-chat', 'deepseek-reasoner') as $preferred) {
            if (in_array($preferred, $models, true)) {
                return $preferred;
            }
        }
        return !empty($models[0]) ? (string) $models[0] : 'deepseek-chat';
    }

    private function call_claude($prompt, $options) {
        $api_key = trim((string) $this->get_setting('claude_api_key', ''));
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing Claude API key', 'ai-seo-autofix'), 'provider' => 'claude');
        }
        $model = $this->selected_model('claude_model', $options);
        if ($model === '') {
            $listed = $this->list_claude_models($api_key);
            $model = $this->preferred_claude_model(isset($listed['models']) ? $listed['models'] : array());
        }
        $temperature = $this->get_numeric_option($options, 'temperature', 0.2, 0, 1, 0.2);
        $max_output_tokens = (int) $this->get_numeric_option($options, 'max_output_tokens', 256, 1, 100000, 256);
        $timeout = (int) $this->get_numeric_option($options, 'timeout', 45, 5, 120, 45);
        $result = $this->post_json('https://api.anthropic.com/v1/messages', array(
            'model' => $model,
            'max_tokens' => $max_output_tokens,
            'temperature' => $temperature,
            'messages' => array(
                array(
                    'role' => 'user',
                    'content' => $prompt
                )
            )
        ), array(
            'x-api-key' => $api_key,
            'anthropic-version' => '2023-06-01'
        ), $timeout);
        if (!$result['ok']) {
            return array('ok' => false, 'error' => $this->extract_error_message($result), 'provider' => 'claude', 'model' => $model, 'http_code' => $result['code']);
        }
        $text = $this->extract_claude_text($result['data']);
        if ($text === '') {
            return array('ok' => false, 'error' => __('Claude response did not contain text output', 'ai-seo-autofix'), 'provider' => 'claude', 'model' => $model, 'http_code' => $result['code'], 'raw' => $result['data']);
        }
        return array('ok' => true, 'provider' => 'claude', 'model' => $model, 'text' => $text, 'raw' => $result['data']);
    }

    private function call_deepseek($prompt, $options) {
        $api_key = trim((string) $this->get_setting('deepseek_api_key', ''));
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing DeepSeek API key', 'ai-seo-autofix'), 'provider' => 'deepseek');
        }
        $model = $this->selected_model('deepseek_model', $options);
        if ($model === '') {
            $listed = $this->list_deepseek_models($api_key);
            $model = $this->preferred_deepseek_model(isset($listed['models']) ? $listed['models'] : array());
        }
        $max_output_tokens = (int) $this->get_numeric_option($options, 'max_output_tokens', 256, 1, 100000, 256);
        $timeout = (int) $this->get_numeric_option($options, 'timeout', 45, 5, 120, 45);
        $payload = array(
            'model' => $model,
            'messages' => array(
                array(
                    'role' => 'user',
                    'content' => $prompt
                )
            ),
            'max_tokens' => $max_output_tokens
        );
        if (strpos($model, 'reasoner') === false) {
            $payload['temperature'] = $this->get_numeric_option($options, 'temperature', 0.2, 0, 2, 0.2);
        }
        $result = $this->post_json('https://api.deepseek.com/chat/completions', $payload, array(
            'Authorization' => 'Bearer ' . $api_key
        ), $timeout);
        if (!$result['ok']) {
            return array('ok' => false, 'error' => $this->extract_error_message($result), 'provider' => 'deepseek', 'model' => $model, 'http_code' => $result['code']);
        }
        $text = $this->extract_openai_text($result['data']);
        if ($text === '') {
            return array('ok' => false, 'error' => __('DeepSeek response did not contain text output', 'ai-seo-autofix'), 'provider' => 'deepseek', 'model' => $model, 'http_code' => $result['code'], 'raw' => $result['data']);
        }
        return array('ok' => true, 'provider' => 'deepseek', 'model' => $model, 'text' => $text, 'raw' => $result['data']);
    }

    public function list_grok_models($api_key) {
        $api_key = trim((string) $api_key);
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing Grok API key', 'ai-seo-autofix'), 'models' => array());
        }
        if (!AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'), 'models' => array());
        }

        $response = wp_remote_get('https://api.x.ai/v1/models', array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Accept' => 'application/json',
                'User-Agent' => 'AISEO-AutoFix/' . (defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.1')
            )
        ));
        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message(), 'models' => array());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $message = is_array($data) && !empty($data['error']['message']) ? (string) $data['error']['message'] : sprintf(/* translators: %d: number */ __('HTTP %d from Grok', 'ai-seo-autofix'), $code);
            return array('ok' => false, 'error' => $message, 'models' => array());
        }

        $rows = array();
        if (isset($data['data']) && is_array($data['data'])) {
            $rows = $data['data'];
        } elseif (isset($data['models']) && is_array($data['models'])) {
            $rows = $data['models'];
        }

        $models = array();
        foreach ($rows as $row) {
            $id = '';
            if (is_array($row) && isset($row['id'])) {
                $id = trim((string) $row['id']);
            } elseif (is_string($row)) {
                $id = trim($row);
            }
            if ($id === '' || !$this->is_grok_text_model($id)) {
                continue;
            }
            $models[$id] = $id;
        }
        $models = array_values($models);
        usort($models, array($this, 'compare_grok_models'));
        if (empty($models)) {
            $models[] = 'grok-4.7';
        }
        return array('ok' => true, 'models' => $models);
    }

    public function preferred_grok_model($models) {
        $models = is_array($models) ? $models : array();
        foreach (array('grok-4.7', 'grok-4', 'grok-3') as $preferred) {
            if (in_array($preferred, $models, true)) {
                return $preferred;
            }
        }
        foreach ($models as $id) {
            if (strpos((string) $id, 'grok') === 0) {
                return (string) $id;
            }
        }
        return !empty($models[0]) ? (string) $models[0] : 'grok-4.7';
    }

    private function call_grok($prompt, $options) {
        $api_key = trim((string) $this->get_setting('grok_api_key', ''));
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing Grok API key', 'ai-seo-autofix'), 'provider' => 'grok');
        }

        $model = $this->selected_model('grok_model', $options);
        if ($model === '') {
            $listed = $this->list_grok_models($api_key);
            $model = $this->preferred_grok_model(isset($listed['models']) ? $listed['models'] : array());
        }

        $temperature = $this->get_numeric_option($options, 'temperature', 0.2, 0, 1, 0.2);
        $max_output_tokens = (int) $this->get_numeric_option($options, 'max_output_tokens', 256, 1, 100000, 256);
        $timeout = (int) $this->get_numeric_option($options, 'timeout', 45, 5, 120, 45);

        $result = $this->post_json('https://api.x.ai/v1/responses', array(
            'model' => $model,
            'input' => $prompt,
            'temperature' => $temperature,
            'max_output_tokens' => $max_output_tokens
        ), array(
            'Authorization' => 'Bearer ' . $api_key
        ), $timeout);

        if (!$result['ok']) {
            $message = $this->extract_error_message($result);
            return array('ok' => false, 'error' => $message, 'provider' => 'grok', 'model' => $model, 'http_code' => $result['code']);
        }

        $text = $this->extract_openai_text($result['data']);
        if ($text === '') {
            return array('ok' => false, 'error' => __('Grok response did not contain text output', 'ai-seo-autofix'), 'provider' => 'grok', 'model' => $model, 'http_code' => $result['code'], 'raw' => $result['data']);
        }

        return array('ok' => true, 'provider' => 'grok', 'model' => $model, 'text' => $text, 'raw' => $result['data']);
    }

    private function selected_model($setting_key, $options) {
        if (isset($options['model']) && trim((string) $options['model']) !== '') {
            return trim((string) $options['model']);
        }
        return trim((string) $this->get_setting($setting_key, ''));
    }

    private function fetch_model_rows($url, $headers, $label) {
        if (!AISEO_Utils::external_requests_allowed()) {
            return array('ok' => false, 'error' => __('External API requests are disabled in settings.', 'ai-seo-autofix'), 'models' => array(), 'rows' => array());
        }
        $headers['Accept'] = 'application/json';
        $headers['User-Agent'] = 'AISEO-AutoFix/' . (defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.1');
        $response = wp_remote_get($url, array(
            'timeout' => 20,
            'headers' => $headers
        ));
        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message(), 'models' => array(), 'rows' => array());
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300 || !is_array($data)) {
            $message = '';
            if (is_array($data) && !empty($data['error']['message'])) {
                $message = (string) $data['error']['message'];
            } elseif (is_array($data) && isset($data['error']) && is_string($data['error'])) {
                $message = $data['error'];
            }
            if ($message === '') {
                $message = sprintf(/* translators: %1$d: number, %2$s: text */ __('HTTP %1$d from %2$s', 'ai-seo-autofix'), $code, $label);
            }
            return array('ok' => false, 'error' => $message, 'models' => array(), 'rows' => array());
        }
        $rows = array();
        if (isset($data['data']) && is_array($data['data'])) {
            $rows = $data['data'];
        } elseif (isset($data['models']) && is_array($data['models'])) {
            $rows = $data['models'];
        }
        return array('ok' => true, 'rows' => $rows, 'data' => $data);
    }

    private function model_row_id($row) {
        if (is_array($row) && isset($row['id'])) {
            return trim((string) $row['id']);
        }
        if (is_string($row)) {
            return trim($row);
        }
        return '';
    }

    private function extract_claude_text($data) {
        if (!is_array($data) || empty($data['content']) || !is_array($data['content'])) {
            return '';
        }
        $parts = array();
        foreach ($data['content'] as $block) {
            if (is_array($block) && isset($block['type'], $block['text']) && $block['type'] === 'text') {
                $parts[] = (string) $block['text'];
            }
        }
        return trim(implode("\n", $parts));
    }

    private function compare_claude_models($left, $right) {
        $rank = function ($id) {
            if (strpos((string) $id, 'sonnet') !== false) {
                return 0;
            }
            if (strpos((string) $id, 'haiku') !== false) {
                return 1;
            }
            if (strpos((string) $id, 'opus') !== false) {
                return 2;
            }
            return 3;
        };
        $left_rank = $rank($left);
        $right_rank = $rank($right);
        if ($left_rank === $right_rank) {
            return strcmp((string) $right, (string) $left);
        }
        return $left_rank < $right_rank ? -1 : 1;
    }

    private function compare_deepseek_models($left, $right) {
        $rank = array('deepseek-chat' => 0, 'deepseek-reasoner' => 1);
        $left_rank = isset($rank[$left]) ? $rank[$left] : 10;
        $right_rank = isset($rank[$right]) ? $rank[$right] : 10;
        if ($left_rank === $right_rank) {
            return strcmp((string) $left, (string) $right);
        }
        return $left_rank < $right_rank ? -1 : 1;
    }

    private function is_grok_text_model($id) {
        return !preg_match('/imagine|image|video|tts|embed|whisper|flux|realtime|voice/i', (string) $id);
    }

    private function compare_grok_models($left, $right) {
        $rank = array('grok-4.7' => 0, 'grok-4' => 1, 'grok-3' => 2);
        $left_rank = isset($rank[$left]) ? $rank[$left] : (strpos((string) $left, 'grok') === 0 ? 10 : 20);
        $right_rank = isset($rank[$right]) ? $rank[$right] : (strpos((string) $right, 'grok') === 0 ? 10 : 20);
        if ($left_rank === $right_rank) {
            return strcmp((string) $left, (string) $right);
        }
        return $left_rank < $right_rank ? -1 : 1;
    }

    private function call_gemini($prompt, $options) {
        $api_key = trim((string) $this->get_setting('gemini_api_key', ''));
        if ($api_key === '') {
            return array('ok' => false, 'error' => __('Missing Gemini API key', 'ai-seo-autofix'), 'provider' => 'gemini');
        }

        $model = self::GEMINI_DEFAULT_MODEL;
        if (isset($options['model']) && $options['model'] !== '') {
            $model = (string) $options['model'];
        }
        $model = trim(preg_replace('~^models/~i', '', $model));
        if ($model === '') {
            return array('ok' => false, 'error' => __('Missing Gemini model', 'ai-seo-autofix'), 'provider' => 'gemini');
        }

        $endpoint = sprintf(self::GEMINI_DEFAULT_ENDPOINT, rawurlencode($model));
        $temperature = $this->get_numeric_option($options, 'temperature', 0.2, 0, 2, 0.2);
        $max_output_tokens = (int) $this->get_numeric_option($options, 'max_output_tokens', 256, 1, 100000, 256);
        $timeout = (int) $this->get_numeric_option($options, 'timeout', 30, 5, 120, 30);

        $payload = array(
            'contents' => array(
                array(
                    'role' => 'user',
                    'parts' => array(
                        array('text' => $prompt)
                    )
                )
            ),
            'generationConfig' => array(
                'temperature' => $temperature,
                'maxOutputTokens' => $max_output_tokens
            )
        );

        $result = $this->post_json($endpoint, $payload, array(
            'x-goog-api-key' => $api_key
        ), $timeout);

        if (!$result['ok']) {
            $message = $this->extract_error_message($result);
            return array('ok' => false, 'error' => $message, 'provider' => 'gemini', 'model' => $model, 'http_code' => $result['code']);
        }

        $blocked = '';
        if (isset($result['data']['promptFeedback']['blockReason'])) {
            $blocked = (string) $result['data']['promptFeedback']['blockReason'];
        }
        if ($blocked !== '') {
            return array('ok' => false, 'error' => sprintf(/* translators: %s: text */ __('Gemini blocked the prompt: %s', 'ai-seo-autofix'), $blocked), 'provider' => 'gemini', 'model' => $model, 'raw' => $result['data']);
        }

        $text = $this->extract_gemini_text($result['data']);
        if ($text === '') {
            return array('ok' => false, 'error' => __('Gemini response did not contain text output', 'ai-seo-autofix'), 'provider' => 'gemini', 'model' => $model, 'http_code' => $result['code'], 'raw' => $result['data']);
        }

        return array('ok' => true, 'provider' => 'gemini', 'model' => $model, 'text' => $text, 'raw' => $result['data']);
    }

    private function post_json($url, $payload, $headers, $timeout) {
        $headers = is_array($headers) ? $headers : array();
        $headers['Content-Type'] = 'application/json';
        if (!isset($headers['User-Agent'])) {
            $headers['User-Agent'] = 'AISEO-AutoFix/' . (defined('AISEO_AUTOFIX_VERSION') ? AISEO_AUTOFIX_VERSION : '0.1');
        }

        $response = wp_remote_post($url, array(
            'timeout' => $timeout,
            'headers' => $headers,
            'body' => wp_json_encode($payload, JSON_UNESCAPED_SLASHES)
        ));

        if (is_wp_error($response)) {
            return array(
                'ok' => false,
                'error' => $response->get_error_message(),
                'code' => 0,
                'data' => array()
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            $data = array();
        }

        return array(
            'ok' => ($code >= 200 && $code < 300),
            'code' => $code,
            'data' => $data,
            'raw_body' => $body
        );
    }

    private function extract_openai_text($data) {
        if (isset($data['output_text']) && is_string($data['output_text'])) {
            return trim($data['output_text']);
        }
        if (isset($data['output']) && is_array($data['output'])) {
            $chunks = array();
            foreach ($data['output'] as $item) {
                if (!isset($item['content']) || !is_array($item['content'])) {
                    continue;
                }
                foreach ($item['content'] as $content) {
                    if (isset($content['type']) && $content['type'] === 'output_text' && isset($content['text'])) {
                        $chunks[] = $content['text'];
                    } elseif (isset($content['text'])) {
                        $chunks[] = $content['text'];
                    }
                }
            }
            return trim(implode("\n", $chunks));
        }

        if (isset($data['choices'][0]['message']['content'])) {
            return trim((string) $data['choices'][0]['message']['content']);
        }
        if (isset($data['choices'][0]['text'])) {
            return trim((string) $data['choices'][0]['text']);
        }

        return '';
    }

    private function extract_gemini_text($data) {
        if (!isset($data['candidates']) || !is_array($data['candidates'])) {
            return '';
        }
        $chunks = array();
        foreach ($data['candidates'] as $candidate) {
            if (!isset($candidate['content']['parts']) || !is_array($candidate['content']['parts'])) {
                continue;
            }
            foreach ($candidate['content']['parts'] as $part) {
                if (isset($part['text'])) {
                    $chunks[] = $part['text'];
                }
            }
            if (!empty($chunks)) {
                break;
            }
        }
        return trim(implode("\n", $chunks));
    }

    private function extract_error_message($result) {
        if (!empty($result['error'])) {
            return (string) $result['error'];
        }
        if (!empty($result['data']['error']['message'])) {
            return (string) $result['data']['error']['message'];
        }
        if (!empty($result['data']['error']['status'])) {
            return (string) $result['data']['error']['status'];
        }
        if (!empty($result['raw_body'])) {
            return sprintf(/* translators: %1$d: number, %2$s: text */ __('HTTP %1$d: %2$s', 'ai-seo-autofix'), (int) $result['code'], trim($result['raw_body']));
        }
        return sprintf(/* translators: %d: number */ __('HTTP %d error', 'ai-seo-autofix'), (int) $result['code']);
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

    private function normalize_provider($provider) {
        $provider = strtolower(trim((string) $provider));
        if (!in_array($provider, array('openai', 'gemini', 'claude', 'deepseek', 'grok'), true)) {
            $provider = 'openai';
        }
        return $provider;
    }

    private function resolve_provider_with_available_key($provider) {
        $provider = $this->normalize_provider($provider);
        if ($this->provider_has_api_key($provider)) {
            return $provider;
        }
        if (in_array($provider, array('claude', 'deepseek', 'grok'), true)) {
            return '';
        }

        $fallback = ($provider === 'gemini') ? 'openai' : 'gemini';
        if ($this->provider_has_api_key($fallback)) {
            return $fallback;
        }

        return '';
    }

    private function provider_has_api_key($provider) {
        $provider = $this->normalize_provider($provider);
        if ($provider === 'gemini') {
            return trim((string) $this->get_setting('gemini_api_key', '')) !== '';
        }
        if ($provider === 'claude') {
            return trim((string) $this->get_setting('claude_api_key', '')) !== '';
        }
        if ($provider === 'deepseek') {
            return trim((string) $this->get_setting('deepseek_api_key', '')) !== '';
        }
        if ($provider === 'grok') {
            return trim((string) $this->get_setting('grok_api_key', '')) !== '';
        }
        return trim((string) $this->get_setting('openai_api_key', '')) !== '';
    }

    private function get_setting($key, $default = '') {
        if ($this->settings === null || !is_array($this->settings)) {
            $this->settings = AISEO_Utils::protect_settings(get_option('aiseo_settings', array()));
            if (!is_array($this->settings)) {
                $this->settings = array();
            }
        }
        $value = isset($this->settings[$key]) ? $this->settings[$key] : $default;
        if (in_array($key, AISEO_Utils::secret_fields(), true)) {
            return AISEO_Utils::open_secret($value);
        }
        return $value;
    }

    private function get_numeric_option($options, $key, $value, $min, $max, $fallback) {
        if (is_array($options) && array_key_exists($key, $options)) {
            $value = $options[$key];
        }
        if ($value === '' || $value === null) {
            $value = $fallback;
        }
        if (!is_numeric($value)) {
            $value = $fallback;
        }
        $value = (float) $value;
        if ($value < $min) {
            $value = $min;
        }
        if ($value > $max) {
            $value = $max;
        }
        return $value;
    }
}
