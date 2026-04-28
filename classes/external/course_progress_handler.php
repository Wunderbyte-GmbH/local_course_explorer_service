<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_course_explorer_service\external;

defined('MOODLE_INTERNAL') || die();

use external_api;
use external_function_parameters;
use external_single_structure;
use external_multiple_structure;
use external_value;
use context_course;
use completion_info;
use core_completion\progress;

require_once($CFG->libdir . '/externallib.php');

class course_progress_handler extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID', VALUE_REQUIRED),
            'email' => new external_value(PARAM_EMAIL, 'E-Mail-Adresse', VALUE_REQUIRED),
        ]);
    }

    public static function execute($courseid, $email) {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid, 'email' => $email]);

        $course = $DB->get_record('course', ['id' => $params['courseid']], '*', MUST_EXIST);
        $context = context_course::instance($course->id);
        self::validate_context($context);

        $user = $DB->get_record('user', ['email' => $email], '*', IGNORE_MISSING);

        // if (!is_enrolled($context, $user, '', true)) {
        //     throw new \required_capability_exception($context, 'moodle/course:view', 'nopermissions', '');
        // }

        $modinfo  = get_fast_modinfo($course, $user->id);
        $sections = $modinfo->get_sections();
        $sectioninfos = $modinfo->get_section_info_all();

        $completion = new completion_info($course);

        $resultsections = [];

        foreach ($sections as $sectionnum => $cmids) {
            $items = [];
            foreach ($cmids as $cmid) {
                $cm = $modinfo->get_cm($cmid);
                if (!$cm->uservisible) {
                    continue;
                }

                $iscompletionenabled = $completion->is_enabled($cm) != COMPLETION_TRACKING_NONE;

                if ($cm->modname === 'subcourse') {
                    $sub = $DB->get_record('subcourse', ['id' => $cm->instance], 'id, refcourse, name', IGNORE_MISSING);
                    if (!$sub) { continue; }
                    $refcourse = $DB->get_record('course', ['id' => $sub->refcourse], '*', IGNORE_MISSING);
                    if (!$refcourse) { continue; }
                    $p = progress::get_course_progress_percentage($refcourse, $user->id);
                    if ($p === null) { continue; }
                    $items[] = [
                        'cmid' => (int)$cm->id,
                        'type' => 'subcourse',
                        'name' => (string)$cm->name,
                        'refcourseid' => (int)$sub->refcourse,
                        'progress' => (float)$p,
                    ];
                    continue;
                }

                if (!$iscompletionenabled) {
                    continue;
                }

                $data = $completion->get_data($cm, true, $user->id);
                $iscomplete = in_array((int)$data->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);

                $items[] = [
                    'cmid' => (int)$cm->id,
                    'type' => (string)$cm->modname,
                    'name' => (string)$cm->name,
                    'progress' => $iscomplete ? 100.0 : 0.0,
                ];
            }

            if (empty($items)) {
                $sectionpercent = null;
            } else {
                $sum = 0.0; $cnt = 0;
                foreach ($items as $it) {
                    if ($it['progress'] === null) { continue; }
                    $sum += (float)$it['progress']; $cnt++;
                }
                $sectionpercent = $cnt ? ($sum / $cnt) : null;
            }

            $si = $sectioninfos[$sectionnum] ?? null;
            $resultsections[] = [
                'sectionnum'  => (int)$sectionnum,
                'sectionname' => $si ? (string)format_string($si->name, true, ['context' => $context]) : '',
                'progress'    => $sectionpercent,
                'items'       => array_values($items),
            ];
        }

        $sectionTotals = array_filter(array_column($resultsections, 'progress'), fn($v) => $v !== null);
        $coursepercent = $sectionTotals ? array_sum($sectionTotals) / count($sectionTotals) : null;

        return [
            'courseid'   => (int)$course->id,
            'coursename' => (string)$course->fullname,
            'progress'   => $coursepercent,
            'sections'   => array_values($resultsections),
        ];
    }

    public static function execute_returns() {
        return new external_single_structure([
            'courseid'   => new external_value(PARAM_INT, 'Course ID'),
            'coursename' => new external_value(PARAM_TEXT, 'Course fullname'),
            'progress'   => new external_value(PARAM_FLOAT, 'Course progress (0..100 or null)', VALUE_OPTIONAL),
            'sections'   => new external_multiple_structure(
                new external_single_structure([
                    'sectionnum'  => new external_value(PARAM_INT, 'Section number'),
                    'sectionname' => new external_value(PARAM_TEXT, 'Section name'),
                    'progress'    => new external_value(PARAM_FLOAT, 'Section progress (0..100 or null)', VALUE_OPTIONAL),
                    'items'       => new external_multiple_structure(
                        new external_single_structure([
                            'cmid'     => new external_value(PARAM_INT, 'Course module id'),
                            'type'     => new external_value(PARAM_ALPHANUMEXT, 'Module type'),
                            'name'     => new external_value(PARAM_TEXT, 'Item name'),
                            'refcourseid' => new external_value(PARAM_INT, 'Referenced course id for subcourse', VALUE_OPTIONAL),
                            'progress' => new external_value(PARAM_FLOAT, 'Item progress 0..100 or null', VALUE_OPTIONAL),
                        ])
                    ),
                ])
            ),
        ]);
    }
}
