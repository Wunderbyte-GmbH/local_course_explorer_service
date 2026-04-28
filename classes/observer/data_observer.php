<?php
namespace local_course_explorer_service\observer;

defined('MOODLE_INTERNAL') || die();

use mod_data\event\record_updated;
use mod_data\event\record_created;

use local_course_explorer_service\service\learningpath_service;

use core_text;

class data_observer {

    public static function record_updated(record_updated $event): void {
        global $DB, $CFG;

        $cmid = $event->contextinstanceid ?? null;
        if (empty($cmid)) {
            return;
        }

        $cm = get_coursemodule_from_id('data', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }

        $datainstance = $DB->get_record('data', ['id' => $cm->instance], 'id,course,name', IGNORE_MISSING);
        if (!$datainstance) {
            return;
        }

        if (core_text::strtolower(trim($datainstance->name)) !== 'lernpfad') {
            return;
        }

        $courseid = (int)($datainstance->course ?? $event->courseid);

        require_once($CFG->dirroot . '/local/course_explorer_service//learningpath_exporter.php');

        $service = new learningpath_service();
        $configname = $service->build_configname((int)$courseid, 'learningpath');

        try {
            $datalp = \learningpath_exporter::get_lernpfad_data((int)$courseid);

            if (is_array($datalp) && !empty($datalp['entries'])) {
                $service->save_course_preference((int)$courseid, 'learningpath', $datalp);
            }
        } catch (\Throwable $e) {
            debugging('learningpath_service: failed to export for course ' . $courseid . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    public static function record_crated(record_created $event): void {
        global $DB, $CFG;

        $cmid = $event->contextinstanceid ?? null;
        if (empty($cmid)) {
            return;
        }

        $cm = get_coursemodule_from_id('data', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }

        $datainstance = $DB->get_record('data', ['id' => $cm->instance], 'id,course,name', IGNORE_MISSING);
        if (!$datainstance) {
            return;
        }

        if (core_text::strtolower(trim($datainstance->name)) !== 'lernpfad') {
            return;
        }

        $courseid = (int)($datainstance->course ?? $event->courseid);

        require_once($CFG->dirroot . '/local/course_explorer_service//learningpath_exporter.php');

        $service = new learningpath_service();
        $configname = $service->build_configname((int)$courseid, 'learningpath');

        try {
            $datalp = \learningpath_exporter::get_lernpfad_data((int)$courseid);

            if (is_array($datalp) && !empty($datalp['entries'])) {
                $service->save_course_preference((int)$courseid, 'learningpath', $datalp);
            }
        } catch (\Throwable $e) {
            debugging('learningpath_service: failed to export for course ' . $courseid . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
