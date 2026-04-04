<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Scheduler {
    private $issue_engine;

    public function __construct($issue_engine) {
        $this->issue_engine = $issue_engine;
        add_filter('cron_schedules', array($this, 'register_schedules'));
        add_action('init', array($this, 'schedule_events'));
        add_action('aiseo_daily_fetch', array($this, 'run_daily'));
        add_action('aiseo_weekly_deep_audit', array($this, 'run_weekly'));
    }

    public function register_schedules($schedules) {
        if (!isset($schedules['aiseo_weekly'])) {
            $schedules['aiseo_weekly'] = array(
                'interval' => 7 * DAY_IN_SECONDS,
                'display' => __('AISEO Weekly', 'ai-seo-autofix')
            );
        }
        return $schedules;
    }

    public static function register_schedules_static($schedules) {
        if (!isset($schedules['aiseo_weekly'])) {
            $schedules['aiseo_weekly'] = array(
                'interval' => 7 * DAY_IN_SECONDS,
                'display' => __('AISEO Weekly', 'ai-seo-autofix')
            );
        }
        return $schedules;
    }

    public static function activate() {
        add_filter('cron_schedules', array('AISEO_Scheduler', 'register_schedules_static'));
        if (!wp_next_scheduled('aiseo_daily_fetch')) {
            wp_schedule_event(self::next_time_at_hour(3), 'daily', 'aiseo_daily_fetch');
        }
        if (!wp_next_scheduled('aiseo_weekly_deep_audit')) {
            wp_schedule_event(self::next_time_at_hour(3), 'aiseo_weekly', 'aiseo_weekly_deep_audit');
        }
    }

    public static function deactivate() {
        $timestamp = wp_next_scheduled('aiseo_daily_fetch');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'aiseo_daily_fetch');
        }
        $timestamp = wp_next_scheduled('aiseo_weekly_deep_audit');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'aiseo_weekly_deep_audit');
        }
    }

    public function schedule_events() {
        if (!wp_next_scheduled('aiseo_daily_fetch')) {
            wp_schedule_event(self::next_time_at_hour(3), 'daily', 'aiseo_daily_fetch');
        }
        if (!wp_next_scheduled('aiseo_weekly_deep_audit')) {
            wp_schedule_event(self::next_time_at_hour(3), 'aiseo_weekly', 'aiseo_weekly_deep_audit');
        }
        $timestamp = wp_next_scheduled('aiseo_serp_daily');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'aiseo_serp_daily');
        }
        $timestamp = wp_next_scheduled('aiseo_serp_weekly');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'aiseo_serp_weekly');
        }
        $timestamp = wp_next_scheduled('aiseo_serp_quota_sync');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'aiseo_serp_quota_sync');
        }
    }

    private static function next_time_at_hour($hour) {
        $now = current_time('timestamp');
        $today = strtotime('today ' . (int) $hour . ':00:00', $now);
        if ($today <= $now) {
            $today = strtotime('tomorrow ' . (int) $hour . ':00:00', $now);
        }
        return $today;
    }

    public function run_daily() {
        if ($this->issue_engine) {
            $this->issue_engine->run_daily_pipeline();
        }
    }

    public function run_weekly() {
        if ($this->issue_engine) {
            $this->issue_engine->run_weekly_pipeline();
        }
    }
}
