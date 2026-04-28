<?php
declare(strict_types=1);

namespace local_course_explorer_service\task;

defined('MOODLE_INTERNAL') || die();

use core\task\adhoc_task;
use local_course_explorer_service\service\learningpath_service;

/**
 * Ad-hoc task that processes one course category and stores extracted images as config per course.
 *
 * Expects custom data:
 * - categoryid (int) Required category id to process.
 * - key        (string) Optional config key base, defaults to 'learningpath'.
 *
 * @package   local_course_explorer_service
 */
class category_learningpath_sync extends adhoc_task {

    /**
     * Execute task.
     *
     * @return void
     */
    public function execute() {
        global $CFG;
        require_once($CFG->dirroot . '/lib/coursecatlib.php');
        require_once($CFG->dirroot . '/local/course_explorer_service/learningpath_exporter.php');

        $data = (array)$this->get_custom_data();
        $categoryid = isset($data['categoryid']) ? (int)$data['categoryid'] : 0;
        $key = isset($data['key']) && is_string($data['key']) ? $data['key'] : 'learningpath';

        if ($categoryid <= 0) {
            mtrace('category_learningpath_sync: missing or invalid categoryid');
            return;
        }

        $category = \core_course_category::get($categoryid, IGNORE_MISSING, true);
        if (!$category) {
            mtrace('category_learningpath_sync: category not found: ' . $categoryid);
            return;
        }

        $service = new learningpath_service();

        $courses = $category->get_courses(['recursive' => false]);
        foreach ($courses as $course) {
            try {
                $export = \learningpath_exporter::get_lernpfad_data((int)$course->id);
            } catch (\Throwable $e) {
                mtrace('category_learningpath_sync: exporter failed for course ' . $course->id . ': ' . $e->getMessage());
                continue;
            }

            if (!is_array($export) || empty($export['entries']) || !is_array($export['entries'])) {
                mtrace('category_learningpath_sync: no entries for course ' . $course->id);
                continue;
            }

            $images = $service->extract_images($export);
            if (empty($images)) {
                mtrace('category_learningpath_sync: no images extracted for course ' . $course->id);
                continue;
            }

            $service->save_course_preference((int)$course->id, $key, $export);
            mtrace('category_learningpath_sync: saved ' . count($images) . ' images for course ' . $course->id);
        }
    }
}
