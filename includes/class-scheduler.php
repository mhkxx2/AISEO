<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Scheduler {
    private $issue_engine;
    private $serp_tracker;

    public function __construct($issue_engine, $serp_tracker = null) {
        $this->issue_engine = $issue_engine;
        $this->serp_tracker = $serp_tracker;
        add_filter('cron_schedules', array($this, 'register_schedules'));
        add_action('init', array($this, 'schedule_events'));
        add_action('aiseo_daily_fetch', array($this, 'run_daily'));
        add_action('aiseo_weekly_deep_audit', array($this, 'run_weekly'));
        add_action('aiseo_serp_daily', array($this, 'run_serp_daily'));
        add_action('aiseo_serp_weekly', array($this, 'run_serp_weekly'));
        add_action('aiseo_serp_quota_sync', array($this, 'run_serp_quota_sync'));
    }

    public function register_schedules($schedules) {
        if (!isset($schedules['aiseo_weekly'])) {
            $schedules['aiseo_weekly'] = array(
                'interval' => 7 * DAY_IN_SECONDS,
                'display' => 'AISEO Weekly'
            );
        }
        return $schedules;
    }

    public static function register_schedules_static($schedules) {
        if (!isset($schedules['aiseo_weekly'])) {
            $schedules['aiseo_weekly'] = array(
                'interval' => 7 * DAY_IN_SECONDS,
                'display' => 'AISEO Weekly'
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
        if (!wp_next_scheduled('aiseo_serp_daily')) {
            wp_schedule_event(self::next_time_at_hour(4), 'daily', 'aiseo_serp_daily');
        }
        if (!wp_next_scheduled('aiseo_serp_weekly')) {
            wp_schedule_event(self::next_time_at_hour(4), 'aiseo_weekly', 'aiseo_serp_weekly');
        }
        if (!wp_next_scheduled('aiseo_serp_quota_sync')) {
            wp_schedule_event(self::next_time_at_hour(2), 'daily', 'aiseo_serp_quota_sync');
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

    public function schedule_events() {
        if (!wp_next_scheduled('aiseo_daily_fetch')) {
            wp_schedule_event(self::next_time_at_hour(3), 'daily', 'aiseo_daily_fetch');
        }
        if (!wp_next_scheduled('aiseo_weekly_deep_audit')) {
            wp_schedule_event(self::next_time_at_hour(3), 'aiseo_weekly', 'aiseo_weekly_deep_audit');
        }
        if (!wp_next_scheduled('aiseo_serp_daily')) {
            wp_schedule_event(self::next_time_at_hour(4), 'daily', 'aiseo_serp_daily');
        }
        if (!wp_next_scheduled('aiseo_serp_weekly')) {
            wp_schedule_event(self::next_time_at_hour(4), 'aiseo_weekly', 'aiseo_serp_weekly');
        }
        if (!wp_next_scheduled('aiseo_serp_quota_sync')) {
            wp_schedule_event(self::next_time_at_hour(2), 'daily', 'aiseo_serp_quota_sync');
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

    public function run_serp_daily() {
        if ($this->serp_tracker) {
            $this->serp_tracker->run_daily();
        }
    }

    public function run_serp_weekly() {
        if ($this->serp_tracker) {
            $this->serp_tracker->run_weekly();
        }
    }

    public function run_serp_quota_sync() {
        if ($this->serp_tracker) {
            $this->serp_tracker->run_quota_sync();
        }
    }
}
