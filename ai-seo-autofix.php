<?php
/**
 * Plugin Name: AI SEO AutoFix (GSC + Yoast Compatible)
 * Description: GSC-aware issue classifier and safe fix engine with Yoast integration.
 * Version: 0.1.9
 * Author: Mudassar Hussain
 * Author URI: https://waflowz.com
 * Text Domain: ai-seo-autofix
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AISEO_AUTOFIX_VERSION', '0.1.9');
define('AISEO_AUTOFIX_PATH', plugin_dir_path(__FILE__));
define('AISEO_AUTOFIX_URL', plugin_dir_url(__FILE__));

// Optional code-level GitHub updater defaults (used when settings are empty).
if (!defined('AISEO_GITHUB_REPO')) {
    define('AISEO_GITHUB_REPO', 'mhkxx2/AISEO');
}
if (!defined('AISEO_GITHUB_TOKEN')) {
    define('AISEO_GITHUB_TOKEN', '');
}

$autoload = AISEO_AUTOFIX_PATH . 'vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

require_once AISEO_AUTOFIX_PATH . 'includes/class-utils.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-db.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-auth.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-robots-checker.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-llm-client.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-updater.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-gsc-client.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-issue-engine.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-fix-engine.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-yoast-integration.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-scheduler.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-admin-ui.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-plugin.php';

add_action('plugins_loaded', array('AISEO_Plugin', 'instance'));

register_activation_hook(__FILE__, array('AISEO_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('AISEO_Plugin', 'deactivate'));
