<?php
declare(strict_types=1);

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/learningpath_exporter.php');

require_login();
$sysctx = context_system::instance();
require_capability('moodle/site:config', $sysctx);

$title = "Test";
$PAGE->set_context($sysctx);
$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->set_url('/local/course_explorer_service/test.php');

function normalize_url(?string $url): ?string {
    if (!is_string($url)) return null;
    $url = trim($url);
    if ($url === '') return null;
    return $url;
}

function safe_json_decode(string $json) {
    $decoded = json_decode($json, true);
    if (json_last_error() !== JSON_ERROR_NONE) return null;
    return $decoded;
}

function extract_images($prefCheck): array {
    $images = [];
    if (!is_array($prefCheck)) return $images;
    $entries = $prefCheck['entries'] ?? null;
    if (!is_array($entries)) return $images;

    foreach ($entries as $entry) {
        $imageUrl = null;
        if (is_array($entry)) {
            foreach ($entry as $field) {
                if (is_array($field) && ($field['name'] ?? null) === 'image') {
                    $values = $field['values'] ?? [];
                    $candidate = isset($values[0]) ? normalize_url((string)$values[0]) : null;
                    if ($candidate) {
                        $imageUrl = $candidate;
                        break;
                    }
                }
            }
            if (!$imageUrl) {
                foreach ($entry as $field) {
                    if (is_array($field) && ($field['name'] ?? null) === 'coursemeta') {
                        $values = $field['values'] ?? [];
                        $metaJson = isset($values[0]) ? (string)$values[0] : '';
                        if ($metaJson !== '') {
                            $metas = safe_json_decode($metaJson);
                            if (is_array($metas)) {
                                foreach ($metas as $meta) {
                                    if (is_array($meta) && !empty($meta['courseimage'])) {
                                        $candidate = normalize_url((string)$meta['courseimage']);
                                        if ($candidate) {
                                            $imageUrl = $candidate;
                                            break 2;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
        $imageUrl = str_replace('webservice/', '', $imageUrl);
        $images[] = $imageUrl ?? null;
    }
    return $images;
}

function save_course_preference(int $courseid, string $key, $value): void {
    if (is_array($value) || is_object($value)) {
        $newvalue = extract_images((array)$value);
        $value = json_encode($newvalue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $name = $key . '_course_' . $courseid;
    set_config($name, (string)$value, 'local_course_explorer_service');
}

function get_course_preference(int $courseid, string $key, $default = null) {
    $name = $key . '_course_' . $courseid;
    $val = get_config('local_course_explorer_service', $name);
    if ($val === false || $val === null) return $default;
    $decoded = json_decode((string)$val, true);
    if (json_last_error() === JSON_ERROR_NONE) return $decoded;
    return $val;
}

$courseid = 434;
$data = learningpath_exporter::get_lernpfad_data($courseid);

save_course_preference($courseid, 'learningpath', $data);
$stored = get_course_preference($courseid, 'learningpath');

echo $OUTPUT->header();
echo "<h3>Exporter result</h3>";
echo "<pre>" . htmlspecialchars(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</pre>";
echo "<h3>Stored course preference</h3>";
echo "<pre>" . htmlspecialchars(json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</pre>";
echo $OUTPUT->footer();
