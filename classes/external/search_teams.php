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

namespace mod_contribution\external;

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_contribution\local\group_access;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\search;

/**
 * Finds teams by name, for the type-to-search boxes (owner's decision D22): the teams of a round (the
 * one-team matrix, the pair form's new team; mod/contribution:viewreports or managerounds), the
 * activity's teams (the Team leads page's "Find a team", M4.1; manageleads), or every group of the course
 * (the rules editor's group pickers; managerounds). A teacher limited to their own groups finds only
 * those groups.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_teams extends external_api {
    /**
     * The parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'roundid' => new external_value(PARAM_INT, 'The round (0 with the course scope)', VALUE_DEFAULT, 0),
            'query' => new external_value(PARAM_TEXT, 'Part of a team name', VALUE_DEFAULT, ''),
            'scope' => new external_value(
                PARAM_ALPHA,
                'round: the round\'s teams; leads: the activity\'s teams; course: every group of the course',
                VALUE_DEFAULT,
                search::SCOPE_ROUND
            ),
        ]);
    }

    /**
     * Searches.
     *
     * @param int $cmid The course module id.
     * @param int $roundid The round.
     * @param string $query Part of a team name.
     * @param string $scope round, leads or course.
     * @return array {matches: [{id, name, label}], more}
     */
    public static function execute(int $cmid, int $roundid = 0, string $query = '', string $scope = search::SCOPE_ROUND): array {
        global $DB, $USER;
        ['cmid' => $cmid, 'roundid' => $roundid, 'query' => $query, 'scope' => $scope] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'roundid' => $roundid, 'query' => $query, 'scope' => $scope]
        );
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'contribution');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
        if ($scope === search::SCOPE_LEADS) {
            require_capability('mod/contribution:manageleads', $context);
            $round = null;
        } else if ($scope === search::SCOPE_COURSE) {
            require_capability('mod/contribution:managerounds', $context);
            $round = null;
        } else {
            if (!has_capability('mod/contribution:viewreports', $context)) {
                require_capability('mod/contribution:managerounds', $context);
            }
            $round = round_manager::get_round((int)$contribution->id, $roundid);
            $scope = search::SCOPE_ROUND;
        }
        $result = search::teams(
            $contribution,
            $round,
            $context,
            $query,
            $scope,
            group_access::allowed_groups($cm, (int)$USER->id)
        );
        foreach ($result['matches'] as &$match) {
            // The name has been through format_string(), which makes it safe to show as HTML.
            $match['label'] = $match['name'];
        }
        return $result;
    }

    /**
     * The result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'matches' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'The group id'),
                'name' => new external_value(PARAM_RAW, 'The name, as shown (formatted)'),
                'label' => new external_value(PARAM_RAW, 'What the box shows, safe HTML'),
            ])),
            'more' => new external_value(PARAM_BOOL, 'Whether more teams match than are returned'),
        ]);
    }
}
