<?php
defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname'   => '\mod_data\event\record_updated',
        'callback'    => '\local_course_explorer_service\observer\data_observer::record_updated',
        'includefile' => '/local/course_explorer_service/classes/observer/data_observer.php',
        'internal'    => false,
        'priority'    => 9999,
    ],
    [
        'eventname'   => '\mod_data\event\record_created',
        'callback'    => '\local_course_explorer_service\observer\data_observer::record_created',
        'includefile' => '/local/course_explorer_service/classes/observer/data_observer.php',
        'internal'    => false,
        'priority'    => 9999,
    ],
];
