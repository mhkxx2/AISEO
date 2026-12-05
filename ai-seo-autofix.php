<?php
/**
 * Plugin Name: AI SEO AutoFix
 * Plugin URI: https://github.com/mhkxx2/AISEO
 * Description: Find and fix Google Search Console SEO issues in WordPress. Yoast compatible, with AI content and an MCP connector for Cursor, Claude, Codex, Grok, and Antigravity.
 * Version: 0.1.32
 * Author: Mudassar Hussain
 * Author URI: https://mudassar.net/
 * Update URI: https://github.com/mhkxx2/AISEO
 * Text Domain: ai-seo-autofix
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AISEO_AUTOFIX_VERSION', '0.1.32');
if (!defined('AISEO_GITHUB_REPO')) {
    define('AISEO_GITHUB_REPO', 'mhkxx2/AISEO');
}
define('AISEO_AUTOFIX_PATH', plugin_dir_path(__FILE__));
define('AISEO_AUTOFIX_URL', plugin_dir_url(__FILE__));

$autoload = AISEO_AUTOFIX_PATH . 'vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}

require_once AISEO_AUTOFIX_PATH . 'includes/class-utils.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-db.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-auth.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-robots-checker.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-llm-client.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-gsc-client.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-issue-engine.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-fix-engine.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-yoast-integration.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-scheduler.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-admin-ui.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-mcp.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-plugin.php';
require_once AISEO_AUTOFIX_PATH . 'includes/class-updater.php';

new AISEO_GitHub_Updater(__FILE__);

add_action('plugins_loaded', array('AISEO_Plugin', 'instance'));

register_activation_hook(__FILE__, array('AISEO_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('AISEO_Plugin', 'deactivate'));
