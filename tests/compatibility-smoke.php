<?php

/**
 * Run from CLI against a local WordPress installation:
 * php tests/compatibility-smoke.php
 */

require dirname(__DIR__, 4) . '/wp-load.php';

global $wpdb;
$failures = array();

$expected_capabilities = array(
    'olama_access_supervision',
    'olama_manage_supervision_plan',
    'olama_view_supervision_reports',
    'olama_view_supervision_analytics',
    'olama_manage_lesson_planner',
);
$registered = array_keys(Olama_Users_Registry::module_capabilities('olama_supervision'));
foreach ($expected_capabilities as $capability) {
    if (!in_array($capability, $registered, true)) {
        $failures[] = 'Missing Olama Users capability: ' . $capability;
    }
}

$schema = array(
    $wpdb->prefix . 'olama_lesson_plans' => 'teacher_employee_id',
    $wpdb->prefix . 'olama_supervisor_visits' => 'supervisor_employee_id',
    $wpdb->prefix . 'olama_supervisor_assignments' => 'supervisor_employee_id',
);
foreach ($schema as $table => $column) {
    if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$table}` LIKE %s", $column))) {
        $failures[] = "Missing stable employee column: {$table}.{$column}";
    }
}

$user_id = (int) $wpdb->get_var(
    "SELECT wp_user_id FROM {$wpdb->prefix}olama_user_identities
     WHERE identity_type = 'employee' AND account_status = 'active'
     ORDER BY id LIMIT 1"
);
if (!$user_id) {
    $failures[] = 'No active Olama employee identity is available for resolver verification.';
} else {
    $resolved = Olama_Supervision_Employee_Identity::get_for_user($user_id, true);
    if (is_wp_error($resolved)) {
        $failures[] = 'Employee resolver failed: ' . $resolved->get_error_message();
    } elseif (empty($resolved['employee_id'])) {
        $failures[] = 'Employee resolver returned an empty employee ID.';
    }
}

$administrator_id = (int) $wpdb->get_var(
    "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '{$wpdb->prefix}capabilities' AND meta_value LIKE '%administrator%' ORDER BY user_id LIMIT 1"
);
if ($administrator_id) {
    wp_set_current_user($administrator_id);
    $admin = new Olama_Supervision_Admin();
    foreach (array('plan_visit', 'complete_plan', 'assignments', 'reports', 'analytics', 'lesson_planner') as $tab) {
        $_GET = array('page' => 'olama-supervision', 'tab' => $tab);
        $wpdb->last_error = '';
        ob_start();
        $admin->render_page();
        ob_end_clean();
        if ($wpdb->last_error) {
            $failures[] = "The {$tab} view produced a database error: {$wpdb->last_error}";
        }
    }
} else {
    $failures[] = 'No administrator was available for admin-view verification.';
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo "Olama Supervision compatibility smoke test passed.\n";
