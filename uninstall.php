<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$settings = get_option('aiseo_settings', array());
if (!is_array($settings) || empty($settings['delete_data_on_uninstall']) || $settings['delete_data_on_uninstall'] !== '1') {
    return;
}

require_once plugin_dir_path(__FILE__) . 'includes/class-utils.php';
require_once plugin_dir_path(__FILE__) . 'includes/class-db.php';

$db = new AISEO_DB();
$db->drop_tables();

delete_option('aiseo_settings');
delete_option('aiseo_gsc_write_scope_missing');
delete_option('aiseo_allow_external');

wp_clear_scheduled_hook('aiseo_daily_fetch');
wp_clear_scheduled_hook('aiseo_weekly_deep_audit');

global $wpdb;
if ($wpdb) {
    $transient_like = $wpdb->esc_like('_transient_aiseo_') . '%';
    $timeout_like = $wpdb->esc_like('_transient_timeout_aiseo_') . '%';
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $transient_like));
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $timeout_like));

    $meta_like = $wpdb->esc_like('_aiseo_') . '%';
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, $meta_like));
}
