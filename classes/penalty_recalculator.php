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

namespace mod_contribution;

use context;

/**
 * Recalculates core grade penalties for Contribution 360 when a teacher asks for it in the gradebook
 * (Moodle 5.0 and later: core's penalty manager looks for \mod_<name>\penalty_recalculator). The released
 * results of the activities in the context are written to the gradebook again, and core applies its late
 * penalty to each (local\participation\core_penalty).
 *
 * Only core 5.0 and later load this class; Moodle 4.5 has no parent class for it and never asks for it.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class penalty_recalculator extends \core_grades\penalty_recalculator {
    /**
     * Writes the released grades of the activity (module context) or of every Contribution 360 activity of the
     * course (course context) again, with core's penalties.
     *
     * @param context $context A module or course context.
     * @param int $usermodified Who asked.
     * @return void
     */
    public static function recalculate_penalty(context $context, int $usermodified): void {
        global $DB;
        $contributions = [];
        if ($context->contextlevel == CONTEXT_MODULE) {
            $cm = get_coursemodule_from_id('contribution', $context->instanceid);
            if ($cm) {
                $contributions[] = $DB->get_record('contribution', ['id' => $cm->instance]);
            }
        } else if ($context->contextlevel == CONTEXT_COURSE) {
            $contributions = $DB->get_records('contribution', ['course' => $context->instanceid]);
        }
        foreach (array_filter($contributions) as $contribution) {
            \mod_contribution\local\gradebook::push($contribution);
        }
    }
}
