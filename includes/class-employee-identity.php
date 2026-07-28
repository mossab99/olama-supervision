<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Connects supervision records to the stable employee identity owned by
 * Olama Core while retaining WordPress user IDs for authentication.
 */
final class Olama_Supervision_Employee_Identity {
    const SYNC_OPTION = 'olama_supervision_employee_link_sync';

    public static function get_for_user($user_id, $require_active = true) {
        $user_id = absint($user_id);
        $user = $user_id ? get_userdata($user_id) : false;
        if (!$user || !function_exists('olama_users_get_identity') || !function_exists('olama_core')) {
            return new WP_Error('olama_supervision_employee_missing', __('The selected account is not connected to an Olama Core employee.', 'olama-supervision'));
        }

        global $wpdb;
        $identity = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}olama_user_identities WHERE wp_user_id = %d AND identity_type = 'employee' LIMIT 1",
            $user_id
        ), ARRAY_A);
        if (!$identity || 'employee' !== ($identity['identity_type'] ?? '') || empty($identity['oracle_identifier'])) {
            return new WP_Error('olama_supervision_employee_identity_missing', __('The selected account does not have an Olama employee identity.', 'olama-supervision'));
        }
        if ($require_active && 'active' !== ($identity['account_status'] ?? '')) {
            return new WP_Error('olama_supervision_employee_suspended', __('The selected employee account is suspended.', 'olama-supervision'));
        }

        $employee_id = sanitize_text_field((string) $identity['oracle_identifier']);
        $employee = olama_core()->employees()->get_by_employee_id($employee_id);
        if (!$employee) {
            return new WP_Error('olama_supervision_core_employee_missing', __('The selected account is not present in the Olama Core employee directory.', 'olama-supervision'));
        }
        if ($require_active && !self::is_active_core_employee($employee)) {
            return new WP_Error('olama_supervision_core_employee_inactive', __('The selected Olama Core employee is not active.', 'olama-supervision'));
        }

        return array(
            'wp_user_id' => $user_id,
            'employee_id' => $employee_id,
            'display_name' => $user->display_name ?: ($employee['full_name'] ?? $user->user_login),
            'identity' => $identity,
            'employee' => $employee,
        );
    }

    public static function get_eligible_users($capabilities) {
        $eligible = array();
        $capabilities = array_values(array_filter(array_map('sanitize_key', (array) $capabilities)));
        foreach (get_users(array('fields' => 'all')) as $user) {
            $has_capabilities = true;
            foreach ($capabilities as $capability) {
                if (!user_can($user, $capability)) {
                    $has_capabilities = false;
                    break;
                }
            }
            if (!$has_capabilities) {
                continue;
            }
            $employee = self::get_for_user($user->ID, true);
            if (!is_wp_error($employee)) {
                $user->olama_employee_id = $employee['employee_id'];
                $eligible[] = $user;
            }
        }
        usort($eligible, function ($left, $right) {
            return strcasecmp($left->display_name, $right->display_name);
        });
        return $eligible;
    }

    public static function validate_visit_supervisor($visit, $user_id = 0) {
        $user_id = $user_id ? absint($user_id) : get_current_user_id();
        $employee = self::get_for_user($user_id, true);
        if (is_wp_error($employee)) {
            return $employee;
        }
        $assigned_employee_id = sanitize_text_field((string) ($visit->supervisor_employee_id ?? ''));
        if ($assigned_employee_id !== '') {
            if ($assigned_employee_id !== $employee['employee_id']) {
                return new WP_Error('olama_supervision_wrong_supervisor', __('This visit is assigned to another supervisor.', 'olama-supervision'));
            }
        } elseif (absint($visit->supervisor_id ?? 0) !== $user_id) {
            return new WP_Error('olama_supervision_wrong_supervisor', __('This visit is assigned to another supervisor.', 'olama-supervision'));
        }
        return $employee;
    }

    public static function is_active_core_employee(array $employee) {
        $status = trim((string) ($employee['employee_status'] ?? ''));
        $statuses = apply_filters('olama_supervision_active_employee_statuses', array('مستمر', 'active'));
        foreach ((array) $statuses as $active_status) {
            if (0 === strcasecmp($status, trim((string) $active_status))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Backfill stable IDs when possible and reconnect records after account
     * reprovisioning. Unresolvable historical rows are deliberately preserved.
     */
    public static function synchronize_links($force = false) {
        global $wpdb;

        $last_sync = (int) get_option(self::SYNC_OPTION, 0);
        if (!$force && $last_sync > time() - 300) {
            return;
        }
        if (!self::required_tables_exist()) {
            return;
        }

        $identities = $wpdb->prefix . 'olama_user_identities';
        $staff = olama_core()->read_models()->table('staff_profiles');
        $teachers = $wpdb->prefix . 'olama_teachers';
        $specs = array(
            array($wpdb->prefix . 'olama_lesson_plans', 'teacher_id', 'teacher_employee_id'),
            array($wpdb->prefix . 'olama_supervisor_visits', 'supervisor_id', 'supervisor_employee_id'),
            array($wpdb->prefix . 'olama_supervisor_assignments', 'supervisor_id', 'supervisor_employee_id'),
        );

        foreach ($specs as $spec) {
            list($table, $user_column, $employee_column) = $spec;
            if (!self::column_exists($table, $employee_column)) {
                continue;
            }

            $wpdb->query(
                "UPDATE `{$table}` target
                 LEFT JOIN `{$identities}` identity_row
                    ON identity_row.wp_user_id = target.`{$user_column}` AND identity_row.identity_type = 'employee'
                 LEFT JOIN `{$staff}` staff_row ON staff_row.user_id = target.`{$user_column}`
                 LEFT JOIN `{$teachers}` teacher_row ON teacher_row.id = target.`{$user_column}`
                 SET target.`{$employee_column}` = COALESCE(NULLIF(identity_row.oracle_identifier, ''), NULLIF(staff_row.employee_id, ''), NULLIF(teacher_row.employee_id, ''))
                 WHERE target.`{$employee_column}` IS NULL OR target.`{$employee_column}` = ''"
            );

            $wpdb->query(
                "UPDATE `{$table}` target
                 JOIN `{$identities}` identity_row
                    ON identity_row.identity_type = 'employee'
                   AND identity_row.oracle_identifier = target.`{$employee_column}`
                   AND identity_row.account_status = 'active'
                 SET target.`{$user_column}` = identity_row.wp_user_id
                 WHERE target.`{$employee_column}` IS NOT NULL
                   AND target.`{$employee_column}` <> ''
                   AND target.`{$user_column}` <> identity_row.wp_user_id"
            );
        }

        update_option(self::SYNC_OPTION, time(), false);
    }

    public static function unresolved_counts() {
        global $wpdb;
        $counts = array();
        $specs = array(
            'lesson plans' => array($wpdb->prefix . 'olama_lesson_plans', 'teacher_employee_id'),
            'supervisor visits' => array($wpdb->prefix . 'olama_supervisor_visits', 'supervisor_employee_id'),
            'supervisor assignments' => array($wpdb->prefix . 'olama_supervisor_assignments', 'supervisor_employee_id'),
        );
        foreach ($specs as $label => $spec) {
            list($table, $column) = $spec;
            if (!self::column_exists($table, $column)) {
                continue;
            }
            $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` IS NULL OR `{$column}` = ''");
            if ($count) {
                $counts[$label] = $count;
            }
        }
        return $counts;
    }

    private static function required_tables_exist() {
        global $wpdb;
        foreach (array(
            $wpdb->prefix . 'olama_user_identities',
            olama_core()->read_models()->table('staff_profiles'),
            $wpdb->prefix . 'olama_teachers',
        ) as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
                return false;
            }
        }
        return true;
    }

    private static function column_exists($table, $column) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$table}` LIKE %s", $column));
    }
}
