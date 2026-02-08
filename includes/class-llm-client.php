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
            return array('ok' => false, 'error' => 'Prompt is empty');
        }

        $preferred_provider = $this->normalize_provider(isset($options['provider']) ? $options['provider'] : $this->get_setting('llm_provider', 'openai'));
        $provider = $this->resolve_provider_with_available_key($preferred_provider);
        if ($provider === '') {
            return array(
                'ok' => false,
                'error' => 'Missing LLM API key. Add OpenAI or Gemini API key in AI SEO AutoFix settings.',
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
        return $this->call_openai($prompt, $call_options);
    }

    private function call_openai($prompt, $options) {
        $api_key = trim((string) $this->get_setting('openai_api_key', ''));
        if ($api_key === '') {
            return array('ok' => false, 'error' => 'Missing OpenAI API key', 'provider' => 'openai');
        }

        $model = self::OPENAI_DEFAULT_MODEL;
        if (isset($options['model']) && $options['model'] !== '') {
            $model = (string) $options['model'];
        }
        $model = trim($model);
        if ($model === '') {
            return array('ok' => false, 'error' => 'Missing OpenAI model', 'provider' => 'openai');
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
            return array('ok' => false, 'error' => 'OpenAI response did not contain text output', 'provider' => 'openai', 'model' => $model, 'http_code' => $result['code'], 'raw' => $result['data']);
        }

        return array('ok' => true, 'provider' => 'openai', 'model' => $model, 'text' => $text, 'raw' => $result['data']);
    }

    private function call_gemini($prompt, $options) {
        $api_key = trim((string) $this->get_setting('gemini_api_key', ''));
        if ($api_key === '') {
            return array('ok' => false, 'error' => 'Missing Gemini API key', 'provider' => 'gemini');
        }

        $model = self::GEMINI_DEFAULT_MODEL;
        if (isset($options['model']) && $options['model'] !== '') {
            $model = (string) $options['model'];
        }
        $model = trim(preg_replace('~^models/~i', '', $model));
        if ($model === '') {
            return array('ok' => false, 'error' => 'Missing Gemini model', 'provider' => 'gemini');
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
            return array('ok' => false, 'error' => 'Gemini blocked the prompt: ' . $blocked, 'provider' => 'gemini', 'model' => $model, 'raw' => $result['data']);
        }

        $text = $this->extract_gemini_text($result['data']);
        if ($text === '') {
            return array('ok' => false, 'error' => 'Gemini response did not contain text output', 'provider' => 'gemini', 'model' => $model, 'http_code' => $result['code'], 'raw' => $result['data']);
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
            return 'HTTP ' . $result['code'] . ': ' . trim($result['raw_body']);
        }
        return 'HTTP ' . (int) $result['code'] . ' error';
    }

    private function normalize_provider($provider) {
        $provider = strtolower(trim((string) $provider));
        if ($provider !== 'gemini') {
            $provider = 'openai';
        }
        return $provider;
    }

    private function resolve_provider_with_available_key($provider) {
        $provider = $this->normalize_provider($provider);
        if ($this->provider_has_api_key($provider)) {
            return $provider;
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
        return trim((string) $this->get_setting('openai_api_key', '')) !== '';
    }

    private function get_setting($key, $default = '') {
        if ($this->settings === null || !is_array($this->settings)) {
            $this->settings = get_option('aiseo_settings', array());
            if (!is_array($this->settings)) {
                $this->settings = array();
            }
        }
        return isset($this->settings[$key]) ? $this->settings[$key] : $default;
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
