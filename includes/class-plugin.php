<?php

if (!defined('ABSPATH')) {
    exit;
}

final class Olama_Supervision_Plugin {
    private static $instance = null;
    private $available = false;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function activate() {
        if (
            !function_exists('olama_core')
            || !function_exists('olama_users_get_identity')
            || !class_exists('Olama_School_Admin')
            || !class_exists('Olama_School_EV_Record')
        ) {
            deactivate_plugins(plugin_basename(OLAMA_SUPERVISION_FILE));
            wp_die(
                esc_html__('Olama Supervision requires Olama Core, Olama Users, Olama School, and Olama Student Evaluation to be active.', 'olama-supervision'),
                esc_html__('Plugin dependency missing', 'olama-supervision'),
                array('back_link' => true)
            );
        }

        Olama_Supervision_DB::install();
        update_option('olama_supervision_db_version', OLAMA_SUPERVISION_VERSION);
    }

    private function __construct() {
        load_plugin_textdomain('olama-supervision', false, dirname(plugin_basename(OLAMA_SUPERVISION_FILE)) . '/languages');
        add_action('admin_notices', array($this, 'dependency_notice'));
        add_action('admin_notices', array($this, 'compatibility_notice'));
        add_filter('olama_core_capability_groups', array($this, 'register_capability_group'), 35);
        add_action('olama_users_register_modules', array($this, 'register_users_module'));
        add_filter('olama_dashboard_cards', array($this, 'register_hub_card'), 20);

        $this->available = $this->dependencies_available();
        if (!$this->available) {
            return;
        }

        require_once OLAMA_SUPERVISION_PATH . 'includes/class-admin.php';
        if (is_admin()) {
            new Olama_Supervision_Admin();
            new Olama_Supervision_Lesson_Planner_Ajax();
            new Olama_School_Supervision_Ajax_Handlers();
            add_action('admin_init', array($this, 'maybe_update_schema'), 5);
            add_action('admin_init', array($this, 'synchronize_compatibility_data'), 6);
        }
    }

    private function dependencies_available() {
        return defined('OLAMA_SCHOOL_FILE')
            && defined('OLAMA_STUDENT_EVALUATION_FILE')
            && function_exists('olama_core')
            && function_exists('olama_users_get_identity')
            && class_exists('Olama_School_Admin')
            && class_exists('Olama_School_Ajax_Handlers')
            && class_exists('Olama_School_Supervision_Ajax_Handlers')
            && class_exists('Olama_School_Lesson_Planner')
            && class_exists('Olama_School_EV_Record');
    }

    public function maybe_update_schema() {
        if (get_option('olama_supervision_db_version') === OLAMA_SUPERVISION_VERSION) {
            return;
        }
        Olama_Supervision_DB::install();
        update_option('olama_supervision_db_version', OLAMA_SUPERVISION_VERSION);
    }

    public function synchronize_compatibility_data() {
        if (class_exists('Olama_School_Academic_Bridge')) {
            Olama_School_Academic_Bridge::sync();
        }
        Olama_Supervision_Employee_Identity::synchronize_links();
    }

    public function register_capability_group($groups) {
        $groups['supervision'] = array(
            'label' => __('Olama Supervision', 'olama-supervision'),
            'caps' => array(
                'olama_access_supervision' => __('Access Academic Supervision', 'olama-supervision'),
                'olama_manage_supervision_plan' => __('Manage Visits and Assignments', 'olama-supervision'),
                'olama_view_supervision_reports' => __('View Supervision Reports', 'olama-supervision'),
                'olama_view_supervision_analytics' => __('View Supervision Analytics', 'olama-supervision'),
                'olama_manage_lesson_planner' => __('Manage Lesson Planner', 'olama-supervision'),
            ),
        );
        return $groups;
    }

    /**
     * Declare the complete capability tree to Olama Users. Admin-menu discovery
     * cannot discover tabs or AJAX actions, so an explicit registration is
     * required for non-administrator roles.
     */
    public function register_users_module() {
        if (!function_exists('olama_users_register_module')) {
            return;
        }

        olama_users_register_module(array(
            'id' => 'olama_supervision',
            'plugin' => 'olama-supervision',
            'label' => __('Olama Supervision', 'olama-supervision'),
            'capability' => 'olama_access_supervision',
            'items' => array(
                array(
                    'id' => 'olama_supervision.visits',
                    'type' => 'submenu',
                    'label' => __('Plan Visit', 'olama-supervision'),
                    'capability' => 'olama_manage_supervision_plan',
                ),
                array('id' => 'olama_supervision.complete', 'type' => 'tab', 'label' => __('Complete Plan', 'olama-supervision'), 'capability' => 'olama_complete_supervision_plan'),
                array('id' => 'olama_supervision.assignments', 'type' => 'tab', 'label' => __('Assign Supervisor', 'olama-supervision'), 'capability' => 'olama_assign_supervisor'),
                array(
                    'id' => 'olama_supervision.reports',
                    'type' => 'submenu',
                    'label' => __('Reports', 'olama-supervision'),
                    'capability' => 'olama_view_supervision_reports',
                ),
                array(
                    'id' => 'olama_supervision.analytics',
                    'type' => 'submenu',
                    'label' => __('Analytics', 'olama-supervision'),
                    'capability' => 'olama_view_supervision_analytics',
                ),
                array(
                    'id' => 'olama_supervision.lesson_planner',
                    'type' => 'submenu',
                    'label' => __('Lesson Planner', 'olama-supervision'),
                    'capability' => 'olama_manage_lesson_planner',
                ),
            ),
        ));
    }

    public function register_hub_card($cards) {
        if (!$this->available) {
            return $cards;
        }
        foreach ($cards as &$card) {
            if (($card['id'] ?? '') === 'olama-school' && !empty($card['submenus'])) {
                $card['submenus'] = array_values(array_filter($card['submenus'], function ($submenu) {
                    return ($submenu['id'] ?? '') !== 'school.supervision';
                }));
            }
        }
        unset($card);

        $cards[] = array(
            'id' => 'olama-supervision',
            'label' => __('Olama Supervision', 'olama-supervision'),
            'description' => __('Academic visits, supervisor assignments, reports, analytics, and lesson planning.', 'olama-supervision'),
            'icon' => 'dashicons-visibility',
            'accent' => '#4f46e5',
            'accent_rgb' => '79,70,229',
            'active' => true,
            'capability' => 'olama_access_supervision',
            'primary_url' => admin_url('admin.php?page=olama-supervision'),
            'submenus' => array(
                array('id' => 'supervision.plan', 'label' => __('Plan Visit', 'olama-supervision'), 'icon' => 'dashicons-calendar-alt', 'url' => admin_url('admin.php?page=olama-supervision&tab=plan_visit'), 'capability' => 'olama_manage_supervision_plan', 'color' => '#4f46e5'),
                array('id' => 'supervision.complete', 'label' => __('Complete Plan', 'olama-supervision'), 'icon' => 'dashicons-yes-alt', 'url' => admin_url('admin.php?page=olama-supervision&tab=complete_plan'), 'capability' => 'olama_complete_supervision_plan', 'color' => '#4f46e5'),
                array('id' => 'supervision.assignments', 'label' => __('Assign Supervisor', 'olama-supervision'), 'icon' => 'dashicons-groups', 'url' => admin_url('admin.php?page=olama-supervision&tab=assignments'), 'capability' => 'olama_assign_supervisor', 'color' => '#4f46e5'),
                array('id' => 'supervision.reports', 'label' => __('Reports', 'olama-supervision'), 'icon' => 'dashicons-chart-bar', 'url' => admin_url('admin.php?page=olama-supervision&tab=reports'), 'capability' => 'olama_view_supervision_reports', 'color' => '#4f46e5'),
                array('id' => 'supervision.analytics', 'label' => __('Analytics', 'olama-supervision'), 'icon' => 'dashicons-chart-area', 'url' => admin_url('admin.php?page=olama-supervision&tab=analytics'), 'capability' => 'olama_view_supervision_analytics', 'color' => '#4f46e5'),
                array('id' => 'supervision.lesson-planner', 'label' => __('Lesson Planner', 'olama-supervision'), 'icon' => 'dashicons-welcome-write-blog', 'url' => admin_url('admin.php?page=olama-supervision&tab=lesson_planner'), 'capability' => 'olama_manage_lesson_planner', 'color' => '#4f46e5'),
            ),
        );
        return $cards;
    }

    public function dependency_notice() {
        if ($this->available || !current_user_can('activate_plugins')) {
            return;
        }
        echo '<div class="notice notice-error"><p>'
            . esc_html__('Olama Supervision is inactive because Olama Core, Olama Users, Olama School, or Olama Student Evaluation is unavailable.', 'olama-supervision')
            . '</p></div>';
    }

    public function compatibility_notice() {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ('olama-supervision' !== $page || !current_user_can('manage_options') || !$this->available) {
            return;
        }
        if (!class_exists('Olama_School_Academic_Bridge') || !Olama_School_Academic_Bridge::is_available()) {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('The Olama Core academic bridge is unavailable. Supervision academic lookups cannot be trusted until Core academic data is installed.', 'olama-supervision')
                . '</p></div>';
        }
        $unresolved = Olama_Supervision_Employee_Identity::unresolved_counts();
        if ($unresolved) {
            $parts = array();
            foreach ($unresolved as $label => $count) {
                $parts[] = sprintf('%s %s', number_format_i18n($count), $label);
            }
            echo '<div class="notice notice-warning"><p>'
                . esc_html(sprintf(
                    __('Historical records without a recoverable Core employee identity were preserved: %s. New records will use stable employee IDs.', 'olama-supervision'),
                    implode(', ', $parts)
                ))
                . '</p></div>';
        }
    }
}
