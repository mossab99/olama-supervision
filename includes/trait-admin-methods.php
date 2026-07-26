<?php

if (!defined('ABSPATH')) {
    exit;
}

trait Olama_Supervision_Admin_Methods
{
    function handle_lesson_planner_actions()
        {
            if (!is_admin() || !Olama_School_Permissions::can('olama_manage_lesson_planner')) {
                return;
            }

            global $wpdb;
            $table_name = $wpdb->prefix . 'olama_lesson_plans';

            // 1. Schema Check (Self-healing)
            $column_exists = $wpdb->get_results($wpdb->prepare("SHOW COLUMNS FROM $table_name LIKE %s", 'period_duration'));
            if (empty($column_exists)) {
                $wpdb->query("ALTER TABLE $table_name ADD COLUMN period_duration tinyint(4) DEFAULT 45 NOT NULL AFTER number_of_classes");
            }

            // 2. Handle POST save
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['olama_lesson_plan_save'])) {
                check_admin_referer('olama_lesson_plan_nonce', 'olama_lesson_plan_nonce');

                $plan_id = isset($_POST['plan_id']) ? intval($_POST['plan_id']) : 0;
                $employee = null;

                // Security check: Only allow owners or admins/supervisors to edit
                if ($plan_id > 0) {
                    $is_admin_priv = Olama_School_Permissions::can('olama_manage_evaluation_mgmt') || Olama_School_Permissions::can('olama_approve_plans');
                    $existing = Olama_School_Lesson_Planner::get_plan($plan_id, $is_admin_priv ? 0 : get_current_user_id());
                    if (!$existing) {
                        wp_die(__('You do not have permission to edit this lesson plan.', 'olama-school'));
                    }
                } else {
                    $employee = Olama_Supervision_Employee_Identity::get_for_user(get_current_user_id(), true);
                    if (is_wp_error($employee)) {
                        wp_die(esc_html($employee->get_error_message()), '', array('response' => 403));
                    }
                }

                $stage_keys = array_keys(Olama_Lesson_Planner_Config::get_stages());
                $stages_data = array();
                $ts_used = array();
                $as_used = array();
                $at_used = array();

                foreach ($stage_keys as $key) {
                    if (isset($_POST['stage'][$key])) {
                        $stages_data[$key] = array(
                            'teacher_action' => sanitize_textarea_field($_POST['stage'][$key]['teacher_action'] ?? ''),
                            'learner_action' => sanitize_textarea_field($_POST['stage'][$key]['learner_action'] ?? ''),
                            'teaching_strategy' => sanitize_text_field($_POST['stage'][$key]['teaching_strategy'] ?? ''),
                            'assessment_strategy' => sanitize_text_field($_POST['stage'][$key]['assessment_strategy'] ?? ''),
                            'assessment_tool' => sanitize_text_field($_POST['stage'][$key]['assessment_tool'] ?? ''),
                            'time_minutes' => intval($_POST['stage'][$key]['time_minutes'] ?? 0),
                        );

                        if (!empty($stages_data[$key]['teaching_strategy']))
                            $ts_used[] = $stages_data[$key]['teaching_strategy'];
                        if (!empty($stages_data[$key]['assessment_strategy']))
                            $as_used[] = $stages_data[$key]['assessment_strategy'];
                        if (!empty($stages_data[$key]['assessment_tool']))
                            $at_used[] = $stages_data[$key]['assessment_tool'];
                    }
                }

                $plan_data = array(
                    'id' => isset($_POST['plan_id']) ? intval($_POST['plan_id']) : 0,
                    'academic_year_id' => intval($_POST['academic_year_id']),
                    'semester_id' => intval($_POST['semester_id']),
                    'teacher_id' => ($plan_id > 0 && isset($existing)) ? $existing->teacher_id : get_current_user_id(),
                    'teacher_employee_id' => ($plan_id > 0 && isset($existing)) ? $existing->teacher_employee_id : $employee['employee_id'],
                    'subject_id' => intval($_POST['subject_id']),
                    'grade_id' => intval($_POST['grade_id']),
                    'section_id' => intval($_POST['section_id']),
                    'unit_id' => intval($_POST['unit_id'] ?? 0),
                    'lesson_id' => intval($_POST['lesson_id'] ?? 0),
                    'lesson_title' => sanitize_text_field($_POST['lesson_title']),
                    'start_date' => sanitize_text_field($_POST['start_date']),
                    'end_date' => sanitize_text_field($_POST['end_date']),
                    'number_of_classes' => intval($_POST['number_of_classes'] ?? 1),
                    'period_duration' => intval($_POST['period_duration'] ?? 45),
                    'prior_learning' => sanitize_textarea_field($_POST['prior_learning']),
                    'learning_outcomes' => array(),
                    'stages' => $stages_data,
                    'teaching_strategies_used' => array_values(array_unique($ts_used)),
                    'assessment_strategies_used' => array_values(array_unique($as_used)),
                    'assessment_tools_used' => array_values(array_unique($at_used)),
                    'resources' => sanitize_textarea_field($_POST['resources']),
                    'self_reflection' => sanitize_textarea_field($_POST['self_reflection']),
                    'homework' => sanitize_textarea_field($_POST['homework']),
                    'status' => sanitize_text_field($_POST['plan_status'] ?? 'draft'),
                );

                if (!empty($_POST['outcome_content'])) {
                    foreach ($_POST['outcome_content'] as $idx => $content) {
                        if (!empty($content)) {
                            $plan_data['learning_outcomes'][] = array(
                                'verb' => sanitize_text_field($_POST['outcome_verb'][$idx] ?? ''),
                                'content' => sanitize_textarea_field($content),
                                'level' => sanitize_text_field($_POST['outcome_level'][$idx] ?? ''),
                            );
                        }
                    }
                }

                $result = Olama_School_Lesson_Planner::save_plan($plan_data);
                if ($result['result'] !== false) {
                    wp_redirect(admin_url('admin.php?page=' . olama_school_supervision_admin_page() . '&tab=lesson_planner&message=lp_saved'));
                    exit;
                } else {
                    set_transient('lp_error_' . get_current_user_id(), $result['error'], 60);
                    wp_redirect(admin_url('admin.php?page=' . olama_school_supervision_admin_page() . '&tab=lesson_planner&lp_action=' . ($_POST['plan_id'] ? 'edit&plan_id=' . $_POST['plan_id'] : 'create') . '&lp_err=1'));
                    exit;
                }
            }

            // 3. Handle GET delete
            if (isset($_GET['lp_action']) && $_GET['lp_action'] === 'delete' && isset($_GET['plan_id'])) {
                $plan_id = intval($_GET['plan_id']);
                check_admin_referer('olama_lp_delete_' . $plan_id);

                $is_admin_priv = Olama_School_Permissions::can('olama_manage_evaluation_mgmt') || Olama_School_Permissions::can('olama_approve_plans');
                $success = Olama_School_Lesson_Planner::delete_plan($plan_id, $is_admin_priv ? 0 : get_current_user_id());

                if ($success) {
                    wp_redirect(admin_url('admin.php?page=' . olama_school_supervision_admin_page() . '&tab=lesson_planner&message=lp_deleted'));
                } else {
                    wp_redirect(admin_url('admin.php?page=' . olama_school_supervision_admin_page() . '&tab=lesson_planner&message=' . urlencode(__('Error deleting lesson plan or permission denied.', 'olama-school'))));
                }
                exit;
            }
        }
}
