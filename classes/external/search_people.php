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
 * Finds people of an open or closed round by full name, for the type-to-search boxes of the pair form
 * (owner's decision D22). Needs mod/contribution:managerounds; a teacher limited to their own groups
 * finds only the people of those groups.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search_people extends external_api {
    /**
     * The parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'roundid' => new external_value(PARAM_INT, 'The round'),
            'query' => new external_value(PARAM_TEXT, 'Part of a full name', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Searches.
     *
     * @param int $cmid The course module id.
     * @param int $roundid The round.
     * @param string $query Part of a full name.
     * @return array {matches: [{id, name, team, label}], more}
     */
    public static function execute(int $cmid, int $roundid, string $query = ''): array {
        global $DB, $USER;
        ['cmid' => $cmid, 'roundid' => $roundid, 'query' => $query] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'roundid' => $roundid, 'query' => $query]
        );
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'contribution');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
        $round = round_manager::get_round((int)$contribution->id, $roundid);
        // The pair form (managerounds) and the excusals page's grant form (M5) search the round's people.
        if (!has_capability('mod/contribution:managerounds', $context)) {
            if (!has_capability('mod/contribution:manageexcusals', $context)) {
                require_capability('mod/contribution:managerounds', $context);
            }
            $userid = (int)$USER->id;
            \mod_contribution\local\features::require_feature('excusal_grant', $contribution, $cm, $context, $userid, $round);
        }
        $result = search::people($round, $query, group_access::allowed_groups($cm, (int)$USER->id));
        foreach ($result['matches'] as &$match) {
            $match['label'] = get_string('searchlabel_person', 'mod_contribution', (object)['name' => s($match['name']),
                'team' => s($match['team'])]);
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
                'id' => new external_value(PARAM_INT, 'The user id'),
                'name' => new external_value(PARAM_RAW, 'The full name, as plain text (not escaped)'),
                'team' => new external_value(PARAM_RAW, 'The team in the round, as shown'),
                'label' => new external_value(PARAM_RAW, 'What the box shows: name and team, HTML-escaped'),
            ])),
            'more' => new external_value(PARAM_BOOL, 'Whether more people match than are returned'),
        ]);
    }
}
