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

namespace mod_contribution\completion;

use core_completion\activity_custom_completion;
use mod_contribution\local\completion_rules;

/**
 * The activity's own completion rules (Section 15.1, owner's decision D28): submit every round one rates
 * in, on time if asked, and write a contribution statement. Viewing, receiving a grade and receiving a
 * passing grade are core's. What each rule asks is worked out in local\completion_rules.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class custom_completion extends activity_custom_completion {
    /**
     * The state of one rule for the user.
     *
     * @param string $rule The rule.
     * @return int COMPLETION_COMPLETE or COMPLETION_INCOMPLETE.
     */
    public function get_state(string $rule): int {
        global $DB;
        $this->validate_rule($rule);
        $contribution = $DB->get_record('contribution', ['id' => $this->cm->instance], '*', MUST_EXIST);
        return completion_rules::state($contribution, $rule, $this->userid) ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE;
    }

    /**
     * The rules this activity defines.
     *
     * @return string[]
     */
    public static function get_defined_custom_rules(): array {
        return completion_rules::RULES;
    }

    /**
     * What each rule asks, as the course page and the activity's header show it.
     *
     * @return string[] rule => description
     */
    public function get_custom_rule_descriptions(): array {
        $out = [];
        foreach (completion_rules::RULES as $rule) {
            $out[$rule] = get_string('completiondetail:' . $rule, 'mod_contribution');
        }
        return $out;
    }

    /**
     * The order in which the rules are listed: viewing, the activity's own, then the grade.
     *
     * @return string[]
     */
    public function get_sort_order(): array {
        return array_merge(['completionview'], completion_rules::RULES, ['completionusegrade', 'completionpassgrade']);
    }
}
