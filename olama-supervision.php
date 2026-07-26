<?php
/**
 * Plugin Name: Olama Supervision
 * Description: Standalone academic supervision, visit planning, reporting, analytics, and lesson planning for Olama School.
 * Version: 1.1.0
 * Author: Olama
 * Text Domain: olama-supervision
 * Requires Plugins: olama-core, olama-users, olama-school, olama-student-evaluation
 */

if (!defined('ABSPATH')) {
    exit;
}

define('OLAMA_SUPERVISION_VERSION', '1.1.0');
define('OLAMA_SUPERVISION_FILE', __FILE__);
define('OLAMA_SUPERVISION_PATH', plugin_dir_path(__FILE__));
define('OLAMA_SUPERVISION_URL', plugin_dir_url(__FILE__));

if (!function_exists('olama_school_supervision_admin_page')) {
    function olama_school_supervision_admin_page() {
        return 'olama-supervision';
    }
}

require_once OLAMA_SUPERVISION_PATH . 'includes/class-db.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/class-employee-identity.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/SupervisorVisitService.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/lesson-planner-config.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/class-lesson-planner.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/class-supervision-ajax-handlers.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/trait-admin-methods.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/trait-lesson-planner-ajax-methods.php';
require_once OLAMA_SUPERVISION_PATH . 'includes/class-plugin.php';

register_activation_hook(__FILE__, array('Olama_Supervision_Plugin', 'activate'));
add_action('plugins_loaded', array('Olama_Supervision_Plugin', 'instance'), 25);
