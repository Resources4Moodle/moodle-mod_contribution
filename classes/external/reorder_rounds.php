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
use mod_contribution\local\round\round_manager;

/**
 * Puts the rounds of an activity in a new order (dragging rows on the rounds page, Section 5.2).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reorder_rounds extends external_api {
    /**
     * The parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'roundids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'A round id'),
                'Every round of the activity, in the new order'
            ),
        ]);
    }

    /**
     * Saves the order.
     *
     * @param int $cmid The course module id.
     * @param int[] $roundids The rounds in order.
     * @return array {removeddependencies}
     */
    public static function execute(int $cmid, array $roundids): array {
        global $DB, $USER;
        ['cmid' => $cmid, 'roundids' => $roundids] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'roundids' => $roundids]
        );
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'contribution');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/contribution:managerounds', $context);
        $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
        // The same condition as the rounds menu's "Move up" and "Move down" (local\features, audit item #33).
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $first = $rounds[(int)reset($roundids)] ?? reset($rounds);
        if ($first) {
            \mod_contribution\local\features::require_feature('round_move', $contribution, $cm, $context, (int)$USER->id, $first);
        }
        $allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id);
        return ['removeddependencies' => round_manager::reorder($contribution, $roundids, $allowed)];
    }

    /**
     * The result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'removeddependencies' => new external_value(
                PARAM_INT,
                'Dependencies removed because they would point at a later round'
            ),
        ]);
    }
}
