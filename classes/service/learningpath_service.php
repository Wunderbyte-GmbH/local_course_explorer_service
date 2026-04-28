<?php
declare(strict_types=1);

namespace local_course_explorer_service\service;

defined('MOODLE_INTERNAL') || die();

/**
 * Service for extracting image URLs from learning path export and storing them as plugin config.
 *
 * @package   local_course_explorer_service
 */
class learningpath_service {

    /**
     * Extract data per entry. Prefer the 'image' field; fallback to the first 'courseimage' in 'coursemeta'.
     * Also removes "webservice/" from found URLs.
     *
     * @param array $prefcheck The learning path data array containing 'entries'.
     * @return array Array indexed by title with ['image' => ?, 'modul' => ?].
     */
    public function extract_images(array $prefcheck): array {
        $result = [];
        $entries = $prefcheck['entries'] ?? null;
        if (!is_array($entries)) {
            return $result;
        }

        foreach ($entries as $entry) {
            $title = null;
            $imageurl = null;
            $modul = null;
            $imageauthor = null;

            if (is_array($entry)) {
                foreach ($entry as $field) {
                    if (!is_array($field)) {
                        continue;
                    }

                    $name = $field['name'] ?? null;
                    $values = $field['values'] ?? [];

                    if ($name === 'title' && !empty($values[0])) {
                        $title = (string)$values[0];
                    } else if ($name === 'image') {
                        $candidate = isset($values[0]) ? $this->normalize_url((string)$values[0]) : null;
                        if ($candidate) {
                            $imageurl = $this->strip_webservice($candidate);
                        }
                    } else if ($name === 'modul' && !empty($values[0])) {
                        $modul = (string)$values[0];
                    } else if ($name === 'imageauthor' && !empty($values[0])) {
                        $imageauthor = (string)$values[0];
                    }
                }

                if (!$title || !$imageurl) {
                    foreach ($entry as $field) {
                        if (!is_array($field)) {
                            continue;
                        }
                        if (($field['name'] ?? null) !== 'coursemeta') {
                            continue;
                        }

                        $values = $field['values'] ?? [];
                        $metajson = isset($values[0]) ? (string)$values[0] : '';
                        if ($metajson === '') {
                            continue;
                        }

                        $metas = $this->safe_json_decode($metajson);
                        if (!is_array($metas)) {
                            continue;
                        }

                        foreach ($metas as $meta) {
                            if (!is_array($meta)) {
                                continue;
                            }

                            if (!$title && !empty($meta['coursetitle'])) {
                                $title = (string)$meta['coursetitle'];
                            }
                            if (!$imageurl && !empty($meta['courseimage'])) {
                                $candidate = $this->normalize_url((string)$meta['courseimage']);
                                if ($candidate) {
                                    $imageurl = $this->strip_webservice($candidate);
                                }
                            }
                            if (!$imageauthor && !empty($meta['imageauthor'])) {
                                $imageauthor = (string)$meta['imageauthor'];
                            }
                            if ($title && $imageurl) {
                                break 2;
                            }
                        }
                    }
                }
            }

            if ($title !== null) {
                $result[$title] = [
                    'image' => $imageurl,
                    'modul' => $modul,
                    'imageauthor' => $imageauthor,
                ];
            }
        }

        return $result;
    }


    /**
     * Save a course preference. If the provided value is an array/object, only extracted images are stored as JSON.
     *
     * @param int $courseid Course id.
     * @param string $key Preference key.
     * @param mixed $value Value to store or source data to extract from.
     * @return string
     */
    public function save_course_preference(int $courseid, string $key, $value): string {
        if (is_array($value) || is_object($value)) {
            $newvalue = $this->extract_images((array)$value);
            $value = json_encode($newvalue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $name = $this->build_configname($courseid, $key);
        set_config($name, (string)$value, 'local_course_explorer_service');
        return $value;
    }

    /**
     * Get a course preference. JSON values are decoded to arrays.
     *
     * @param int $courseid Course id.
     * @param string $key Preference key.
     * @param mixed $default Default if not found.
     * @return mixed
     */
    public function get_course_preference(int $courseid, string $key, $default = null) {
        $name = $this->build_configname($courseid, $key);
        $val = get_config('local_course_explorer_service', $name);
        if ($val === false || $val === null) {
            return $default;
        }
        $decoded = json_decode((string)$val, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }
        return $val;
    }

    /**
     * Build the config name used for storage.
     *
     * @param int $courseid Course id.
     * @param string $key Preference key.
     * @return string
     */
    public function build_configname(int $courseid, string $key): string {
        return $key . '_course_' . $courseid;
    }

    /**
     * Remove the "webservice/" segment from an URL if present.
     *
     * @param string $url URL string.
     * @return string
     */
    protected function strip_webservice(string $url): string {
        return str_replace('webservice/', '', $url);
    }

    /**
     * Normalize a URL-like string to either a trimmed string or null.
     *
     * @param string|null $url URL string or null.
     * @return string|null
     */
    protected function normalize_url(?string $url): ?string {
        if (!is_string($url)) {
            return null;
        }
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        return $url;
    }

    /**
     * Safe JSON decode to array or null.
     *
     * @param string $json JSON string.
     * @return array|null
     */
    protected function safe_json_decode(string $json): ?array {
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        return $decoded;
    }
}
