<?php
if (!defined('ABSPATH')) {
    exit;
}

class AISEO_Plugin {
    private static $instance;

    public $db;
    public $auth;
    public $gsc;
    public $issue_engine;
    public $fix_engine;
    public $yoast;
    public $scheduler;
    public $admin;
    public $serp_tracker;
    public $llm;
    public $updater;

    public static function instance() {
        if (!self::$instance) {
            self::$instance = new self();
            self::$instance->init();
        }
        return self::$instance;
    }

    public function init() {
        $this->db = new AISEO_DB();
        $this->auth = new AISEO_Auth();
        $this->gsc = new AISEO_GSC_Client($this->auth);
        $this->fix_engine = new AISEO_Fix_Engine($this->db);
        $this->llm = new AISEO_LLM_Client();
        $this->issue_engine = new AISEO_Issue_Engine($this->gsc, $this->db, $this->llm, $this->fix_engine);
        $this->updater = new AISEO_GitHub_Updater(AISEO_AUTOFIX_PATH . 'ai-seo-autofix.php');
        $this->yoast = new AISEO_Yoast_Integration($this->fix_engine);
        $this->serp_tracker = new AISEO_Serp_Tracker($this->db);
        $this->scheduler = new AISEO_Scheduler($this->issue_engine, $this->serp_tracker);
        $this->admin = new AISEO_Admin_UI($this->issue_engine, $this->fix_engine, $this->db, $this->serp_tracker, $this->llm);
    }

    public static function activate() {
        $db = new AISEO_DB();
        $db->create_tables();
        AISEO_Scheduler::activate();
    }

    public static function deactivate() {
        AISEO_Scheduler::deactivate();
    }
}
