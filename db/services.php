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
 * Web service functions of mod_contribution. M2 adds the one the rounds page uses; M3 the two of the
 * rating page (Section 18.3); M3.1 the two searches of the type-to-search boxes (owner's decision D22);
 * the others of Section 18.3 arrive with their milestones, and the Moodle App service with M8.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_contribution_reorder_rounds' => [
        'classname' => \mod_contribution\external\reorder_rounds::class,
        'description' => 'Puts the rounds of a Contribution 360 activity in a new order.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/contribution:managerounds',
    ],
    'mod_contribution_get_rating_task' => [
        'classname' => \mod_contribution\external\get_rating_task::class,
        'description' => 'What the current user rates in a round of a Contribution 360 activity, with what they saved.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/contribution:rate',
    ],
    'mod_contribution_save_ratings' => [
        'classname' => \mod_contribution\external\save_ratings::class,
        'description' => 'Saves the current user\'s ratings in a round as a draft, or submits them.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/contribution:rate',
    ],
    'mod_contribution_search_people' => [
        'classname' => \mod_contribution\external\search_people::class,
        'description' => 'People of an open or closed round whose full name matches, for the type-to-search boxes.',
        'type' => 'read',
        'ajax' => true,
        // The allocation forms, and the grant form of extensions and excusals (M5; audit item #41).
        'capabilities' => 'mod/contribution:managerounds, mod/contribution:manageexcusals',
    ],
    'mod_contribution_search_teams' => [
        'classname' => \mod_contribution\external\search_teams::class,
        'description' => 'Teams of a round, or groups of the course, whose name matches, for the type-to-search boxes.',
        'type' => 'read',
        'ajax' => true,
        // The allocation page, the rule rows (scope "course"), the Team leads page (scope "leads") and the grant form.
        'capabilities' => 'mod/contribution:viewreports, mod/contribution:managerounds, mod/contribution:manageleads, '
            . 'mod/contribution:manageexcusals',
    ],
];
