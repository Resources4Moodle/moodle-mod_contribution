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

/**
 * Event observers of mod_contribution: groups that are deleted or lose a member.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\group_deleted',
        'callback' => '\mod_contribution\local\group_observer::group_deleted',
    ],
    [
        'eventname' => '\core\event\group_member_removed',
        'callback' => '\mod_contribution\local\group_observer::group_member_removed',
    ],
    // A grade in an activity that supplies team grades changed: the results are worked out again (Section 14).
    [
        'eventname' => '\core\event\user_graded',
        'callback' => '\mod_contribution\local\grade_observer::user_graded',
    ],
    // A course was deleted: its templates go with it (QA-16); the site's templates stay.
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\mod_contribution\local\templates\course_observer::course_deleted',
    ],
];
