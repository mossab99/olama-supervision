<?php

if (!defined('ABSPATH')) {
    exit;
}

trait Olama_Supervision_Lesson_Planner_Ajax_Methods
{
    function lp_get_units()
        {
            while (ob_get_level()) {
                ob_end_clean();
            }
            check_ajax_referer('olama_admin_nonce', 'nonce');

            $subject_id = intval($_REQUEST['subject_id']);
            $grade_id = intval($_REQUEST['grade_id']);
            $semester_id = intval($_REQUEST['semester_id']);

            if (!$subject_id || !$grade_id || !$semester_id) {
                wp_send_json_error(__('Missing parameters.', 'olama-school'));
            }

            $units = Olama_School_Unit::get_units($subject_id, $grade_id, $semester_id);
            wp_send_json_success($units);
        }

    function lp_get_timeline_lessons()
        {
            while (ob_get_level()) {
                ob_end_clean();
            }
            check_ajax_referer('olama_admin_nonce', 'nonce');

            $unit_id = intval($_REQUEST['unit_id']);
            if (!$unit_id) {
                wp_send_json_error(__('Missing unit ID.', 'olama-school'));
            }

            $lessons = Olama_School_Lesson::get_lessons($unit_id);
            $result = array();
            foreach ($lessons as $lesson) {
                $result[] = array(
                    'id' => $lesson->id,
                    'lesson_number' => $lesson->lesson_number,
                    'lesson_title' => $lesson->lesson_title,
                    'periods' => intval($lesson->periods),
                    'start_date' => $lesson->start_date,
                    'end_date' => $lesson->end_date,
                );
            }
            wp_send_json_success($result);
        }

    function lp_get_teacher_subjects()
        {
            while (ob_get_level()) {
                ob_end_clean();
            }
            check_ajax_referer('olama_admin_nonce', 'nonce');

            $grade_id = intval($_REQUEST['grade_id']);
            $section_id = intval($_REQUEST['section_id']);

            if (!$grade_id || !$section_id) {
                wp_send_json_error(__('Missing parameters.', 'olama-school'));
            }

            global $wpdb;
            $current_user_id = get_current_user_id();
            $subjects = $wpdb->get_results($wpdb->prepare(
                "SELECT DISTINCT s.* FROM {$wpdb->prefix}olama_subjects s 
                 INNER JOIN {$wpdb->prefix}olama_teacher_assignments ta ON s.id = ta.subject_id 
                 INNER JOIN {$wpdb->prefix}olama_sections sec ON ta.section_id = sec.id AND ta.academic_year_id = sec.academic_year_id
                 WHERE ta.teacher_id = %d AND ta.grade_id = %d AND ta.section_id = %d 
                 ORDER BY s.subject_name",
                $current_user_id,
                $grade_id,
                $section_id
            ));
            wp_send_json_success($subjects);
        }
}
