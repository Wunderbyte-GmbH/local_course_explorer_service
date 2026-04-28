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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/externallib.php');
require_once(__DIR__ . '/classes/course_repository.php');

/**
 * Class learningpath_exporter
 * @package local_course_explorer_service
 * @author Thomas Winkler
 */
class learningpath_exporter extends external_api {

    /**
     * Describes the parameters for get_lernpfad_data.
     *
     * @return external_function_parameters
     */
    public static function get_lernpfad_data_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID', VALUE_DEFAULT, 0),
            'name'     => new external_value(PARAM_TEXT, 'Data activity name', VALUE_DEFAULT, 'Lernpfad'),
        ]);
    }

    /**
     * Retrieves the data from a data activity used as learning path.
     *
     * @param int $courseid The course id
     * @param string $name The name of the data activity
     * @return array
     * @throws dml_exception
     */
    public static function get_lernpfad_data($courseid = 0, $name = 'Lernpfad') {
        global $DB, $CFG;

        $p = self::validate_parameters(self::get_lernpfad_data_parameters(), [
            'courseid' => $courseid,
            'name'     => $name,
        ]);

        if (empty($p['courseid'])) {
            return [
                'entries' => [],
            ];
        }

        $sql = "SELECT d.*, cm.id AS cmid
                  FROM {data} d
                  JOIN {course_modules} cm ON cm.instance = d.id
                  JOIN {modules} m ON m.id = cm.module
                 WHERE m.name = :modname
                   AND cm.course = :courseid
                   AND d.name = :dataname
                   AND COALESCE(cm.deletioninprogress, 0) = 0
              ORDER BY d.id ASC";

        $data = $DB->get_record_sql($sql, [
            'modname'  => 'data',
            'courseid' => $p['courseid'],
            'dataname' => $p['name'],
        ]);

        if (!$data) {
            return [
                'entries' => [],
            ];
        }

        $context = \context_module::instance((int)$data->cmid);

        $contentsql = "
            SELECT
                c.id AS rowid,
                r.id AS recordid,
                r.userid,
                r.groupid,
                r.approved,
                r.timecreated,
                r.timemodified,
                f.id   AS fieldid,
                f.name AS fieldname,
                f.type AS fieldtype,
                c.id   AS contentid,
                c.content,
                c.content1,
                c.content2,
                c.content3,
                c.content4
              FROM {data_records} r
              JOIN {data_content} c ON c.recordid = r.id
              JOIN {data_fields}  f ON f.id = c.fieldid
             WHERE r.dataid = :dataid
          ORDER BY r.id ASC, f.id ASC
        ";

        $byrecord = [];
        $rs = $DB->get_recordset_sql($contentsql, ['dataid' => $data->id]);
        foreach ($rs as $row) {
            $rid = (int)$row->recordid;
            if (!isset($byrecord[$rid])) {
                $byrecord[$rid] = [];
            }
            $key = strtolower(trim((string)$row->fieldname));
            if (!isset($byrecord[$rid][$key])) {
                $byrecord[$rid][$key] = [];
            }
            if ((string)$row->fieldtype === 'picture') {
                $filename  = (string)$row->content;
                $contentid = (int)$row->contentid;

                if ($filename !== '' && $contentid > 0) {
                    $relative = '/' . $context->id . '/mod_data/content/' . $contentid . '/' . rawurlencode($filename);
                    $url = $CFG->wwwroot . '/webservice/pluginfile.php?file=' . $relative;

                    // 🔥 NEW: read file metadata
                    $fs = get_file_storage();
                    $file = $fs->get_file(
                        $context->id,
                        'mod_data',
                        'content',
                        $contentid,
                        '/',
                        $filename
                    );

                    $imageauthor = $file ? (string)$file->get_author() : null;

                    // keep image URL
                    $byrecord[$rid][$key][] = $url;

                    // add image author as separate field
                    if ($imageauthor !== null && $imageauthor !== '') {
                        $byrecord[$rid]['imageauthor'][] = $imageauthor;
                    }
                }
            } else {
                $byrecord[$rid][$key][] = (string)$row->content;
            }
        }
        $rs->close();
        
        $courseidfield = 'kursid';
        $coursemetaByRecord = [];

        $aliasmap = [
            'title' => 'fullname',
            'dauer' => 'duration',
        ];

        function split_mixed_list(string $s): array {
            $out = [];
            $buf = '';
            $depth = 0;
            $inquote = false;
            $qlast = '';
            $len = strlen($s);
            for ($i = 0; $i < $len; $i++) {
                $ch = $s[$i];
                if ($inquote) {
                    if ($ch === $qlast && ($i === 0 || $s[$i-1] !== '\\')) { $inquote = false; }
                    $buf .= $ch;
                    continue;
                }
                if ($ch === '"' || $ch === "'") { $inquote = true; $qlast = $ch; $buf .= $ch; continue; }
                if ($ch === '{') { $depth++; $buf .= $ch; continue; }
                if ($ch === '}') { if ($depth > 0) { $depth--; } $buf .= $ch; continue; }
                if ($ch === ',' && $depth === 0) { $out[] = trim($buf); $buf = ''; continue; }
                $buf .= $ch;
            }
            if (trim($buf) !== '') { $out[] = trim($buf); }
            return $out;
        }

        foreach ($byrecord as $rid => $contentmap) {
            if (empty($contentmap[$courseidfield])) { continue; }
            $rawentries = $contentmap[$courseidfield];

            $expanded = [];
            foreach ((array)$rawentries as $v) {
                if ($v === '' || $v === null) { continue; }
                $s = str_replace("\xC2\xA0", ' ', (string)$v);
                $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                foreach (split_mixed_list($s) as $tok) {
                    $tok = trim($tok);
                    if ($tok !== '') { $expanded[] = $tok; }
                }
            }
            $rawentries = $expanded;


            $idset = [];
            $fixed = [];
            $order = [];

            foreach ($rawentries as $raw) {
                if ($raw === '' || $raw === null) { continue; }
                if (is_array($raw)) { $obj = $raw; }
                else {
                    $s = str_replace("\xC2\xA0", ' ', (string)$raw);
                    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $s = trim($s);
                    if ($s !== '' && $s[0] === '{' && substr($s, -1) === '}') {
                        $obj = json_decode($s, true);
                        if (!is_array($obj)) { $obj = self::normalize_pseudo_json($s); }
                    } else { $obj = null; }
                }

                if ($obj !== null) {
                    foreach ($aliasmap as $from => $to) {
                        if (array_key_exists($from, $obj) && !array_key_exists($to, $obj)) { $obj[$to] = $obj[$from]; }
                    }
                    $fixed[] = $obj;
                    $order[] = ['type' => 'fixed', 'idx' => count($fixed)-1];
                    continue;
                }

                if (preg_match_all('/\d+/', (string)$raw, $m)) {
                    foreach ($m[0] as $digits) {
                        $id = (int)$digits;
                        if ($id > 0) { $idset[$id] = true; $order[] = ['type' => 'id', 'id' => $id]; }
                    }
                }
            }

            if (!$idset && !$fixed) { continue; }

            $ids = array_values(array_filter(array_keys($idset), static fn($x) => $x > 0));
            $courses = [];
            if ($ids) {
                $fields  = 'id,shortname,fullname,category';
                $courses = $DB->get_records_list('course', 'id', $ids, '', $fields) ?: [];
            }

            $coursecache = \cache::make('core', 'course_image');
            $courserepository = new course_repository();
            try {
                $durationfield = $courserepository->get_field_controller('mc_moodle_kursdauer', 'select');
                $typefield     = $courserepository->get_field_controller('mc_moodle_format', 'select');
            } catch (Exception $e) {
                continue;
            }

            $meta = [];
            $seen = [];

            foreach ($order as $entry) {
                if ($entry['type'] === 'id') {
                    $id = $entry['id'];
                    if (isset($seen['id-'.$id])) { continue; }
                    $seen['id-'.$id] = true;
                    if (!isset($courses[$id])) { continue; }
                    $c = $courses[$id];
                    $metadata = $courserepository->get_course_metadata($id);
                    $typeopt = $typefield->get_options();
                    $duropt  = $durationfield->get_options();
                    $courseimage = $coursecache->get($c->id);

                    $imageauthor = null;
                    if ($courseimage) {
                        $imageauthor = self::get_course_image_author((int)$c->id);
                    }

                    $meta[] = [
                        'id'          => (int)$c->id,
                        'shortname'   => (string)$c->shortname,
                        'fullname'    => (string)$c->fullname,
                        'type'        => $metadata['mc_moodle_format'] !== null && isset($typeopt[$metadata['mc_moodle_format']])
                                            ? $typeopt[$metadata['mc_moodle_format']]
                                            : null,
                        'duration'    => $metadata['mc_moodle_kursdauer'] !== null && isset($duropt[$metadata['mc_moodle_kursdauer']])
                                            ? $duropt[$metadata['mc_moodle_kursdauer']]
                                            : null,
                        'author'      => $metadata['mc_moodle_partner_name'] ?? null,
                        'courseimage' => $courseimage,
                        'imageauthor' => $imageauthor,
                    ];

                } else {
                    $obj = $fixed[$entry['idx']];
                    $meta[] = [
                        'id'         => isset($obj['id']) ? (int)$obj['id'] : null,
                        'shortname'  => $obj['shortname']  ?? null,
                        'fullname'   => $obj['fullname']   ?? null,
                        'type'       => $obj['type']       ?? null,
                        'duration'   => $obj['duration']   ?? null,
                        'author'     => $obj['author']     ?? null,
                        'courseimage'=> $obj['courseimage']?? null,
                    ];
                }
            }

            if ($meta) { $coursemetaByRecord[$rid] = $meta; }
        } 

        // Helper: immer Array aus Strings zurückgeben.
        $ensure_array_of_strings = static function($v): array {
            if (is_array($v)) {
                return array_map(static fn($x) => (string)$x, $v);
            }
            if ($v === '' || $v === null) {
                return [];
            }
            return [(string)$v];
        };

        // Optional: Feldnamen für PARAM_ALPHANUMEXT säubern (keine Spaces/Sonderzeichen).
        $sanitize_name = static function(string $s): string {
            $s = trim($s);
            // Entfernt alles außer a-z, A-Z, 0-9, _ und -
            $s = preg_replace('/[^a-zA-Z0-9_-]/', '', $s);
            return $s === '' ? 'field' : $s;
        };

        $resultentries = [];
        foreach ($byrecord as $rid => $contentmap) {
        $pairs = [];

        foreach ($contentmap as $fname => $vals) {
            $pairs[] = [
                    'name'   => $sanitize_name((string)$fname),   // oder (string)$fname, wenn deine PARAM_* das zulässt
                    'values' => $ensure_array_of_strings($vals),  // <<< WICHTIG: nie String direkt
                ];
            }

            // Falls du zuvor coursemeta gesammelt hast:
            if (!empty($coursemetaByRecord[$rid])) {
                $pairs[] = [
                    'name'   => 'coursemeta',
                    'values' => [json_encode($coursemetaByRecord[$rid])],
                ];
            }

            $resultentries[] = $pairs; // <<< Array bleibt Array, auch wenn leer
        }

        return [
            'data' => [
                'id'           => (int)$data->id,
                'cmid'         => (int)$data->cmid,
                'course'       => (int)$data->course,
                'name'         => (string)$data->name,
                'timecreated'  => (int)$data->timecreated,
                'timemodified' => (int)$data->timemodified,
            ],
            'entries' => $resultentries,
        ];
    }

    public static function normalize_pseudo_json(string $s): ?array {
        $s = trim($s);
        if ($s === '' || $s[0] !== '{' || substr($s, -1) !== '}') { return null; }
        $src = substr($s, 1, -1);

        $pairs = [];
        $depth = 0;
        $buf = '';
        $inquote = false;
        $qlast = '';
        $out = [];
        for ($i = 0, $len = strlen($src); $i < $len; $i++) {
            $ch = $src[$i];
            if ($inquote) {
                if ($ch === $qlast && ($i === 0 || $src[$i-1] !== '\\')) { $inquote = false; }
                $buf .= $ch;
                continue;
            }
            if ($ch === '"' || $ch === "'") { $inquote = true; $qlast = $ch; $buf .= $ch; continue; }
            if ($ch === ',' && $depth === 0) { $pairs[] = $buf; $buf = ''; continue; }
            if ($ch === '{') { $depth++; }
            if ($ch === '}') { if ($depth > 0) { $depth--; } }
            $buf .= $ch;
        }
        if (trim($buf) !== '') { $pairs[] = $buf; }

        foreach ($pairs as $p) {
            $parts = explode(':', $p, 2);
            if (count($parts) !== 2) { continue; }
            $k = trim($parts[0]);
            $v = trim($parts[1]);

            if ($k !== '' && $k[0] !== '"' && $k[0] !== "'") { $k = '"'.trim($k, '"\' ').'"'; }
            $isjsonish = ($v !== '' && ($v[0] === '{' || $v[0] === '[' || $v[0] === '"' || $v[0] === "'"));
            $isnumber  = preg_match('/^-?\d+(\.\d+)?$/', $v);
            if (!$isjsonish && !$isnumber) { $v = '"'.trim($v, '"\' ').'"'; }
            $out[] = $k.':'.$v;
        }

        $json = '{'.implode(',', $out).'}';
        $arr = json_decode($json, true);
        return is_array($arr) ? $arr : null;
    }

    /**
     * Get the courseimageauthor from the courseid
     *
     * @param int $courseid The course id
     * @return ?string  
     */
    private static function get_course_image_author(int $courseid): ?string {
        $context = \context_course::instance($courseid);
        $fs = get_file_storage();

        $files = $fs->get_area_files(
            $context->id,
            'course',
            'overviewfiles',
            0,
            'itemid, filepath, filename',
            false
        );

        foreach ($files as $file) {
            if ($file->is_valid_image()) {
                $author = trim((string)$file->get_author());
                return $author !== '' ? $author : null;
            }
        }

        return null;
    }


    /**
     * Describes the return value of get_lernpfad_data.
     *
     * @return external_description
     */
    public static function get_lernpfad_data_returns(): external_single_structure {
        return new external_single_structure([
            'data' => new external_single_structure([
                'id'           => new external_value(PARAM_INT, 'Data id'),
                'cmid'         => new external_value(PARAM_INT, 'Course module id'),
                'course'       => new external_value(PARAM_INT, 'Course id'),
                'name'         => new external_value(PARAM_TEXT, 'Name'),
                'timecreated'  => new external_value(PARAM_INT, 'Created'),
                'timemodified' => new external_value(PARAM_INT, 'Modified'),
            ], 'Data meta', VALUE_OPTIONAL),
            'entries' => new external_multiple_structure(
                new external_multiple_structure(
                    new external_single_structure([
                        'name'   => new external_value(PARAM_ALPHANUMEXT, 'Field name'),
                        'values' => new external_multiple_structure(
                            new external_value(PARAM_RAW, 'Value')
                        ),
                    ])
                ),
                'Entries',
                VALUE_DEFAULT,
                [],
            ),
        ]);
    }
}
