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

namespace mod_contribution\local\results;

use mod_contribution\local\calculation\result_store;
use mod_contribution\local\participation\gates;
use mod_contribution\local\refused;
use mod_contribution\local\review\overrides;
use stdClass;

/**
 * Acknowledging one's results (Section 12.4 item 5, M7): a button and an optional action plan on the student's results
 * page. Saving writes contribution_ack (one row per person and activity, round 0), which the completion rule "Acknowledge
 * the results" (Section 15.1, completionack) reads.
 *
 * The section shows, like every section of the results page, only when its gate is open and the teacher turned it on:
 * the activity's setting "Ask students to acknowledge their results" (askack, off by default), the person's result for
 * the activity released (or adjudicated) and its results gate open. A person may save again: the action plan changes and
 * the time is the latest. The action plan is plain text, at most ACTIONPLAN_MAX characters.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class acknowledgement {
    /** @var int The longest action plan, in characters. */
    const ACTIONPLAN_MAX = 2000;

    /**
     * Why a person cannot acknowledge their results now, or null when they can.
     *
     * @param stdClass $contribution The activity (askack).
     * @param int $userid The person.
     * @return string|null An error string identifier of mod_contribution.
     */
    public static function refusal(stdClass $contribution, int $userid): ?string {
        if (empty($contribution->askack)) {
            return 'err_feature_state';
        }
        $final = overrides::final_result($contribution, $userid);
        if (!$final || !in_array($final->state, result_store::VISIBLE, true)) {
            return 'err_ack_notreleased';
        }
        $closed = gates::closed_for($contribution, $userid);
        return empty($closed->activity[gates::RESULTS]) ? null : 'err_ack_gate';
    }

    /**
     * A person's acknowledgement, or null.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass|null
     */
    public static function get(stdClass $contribution, int $userid): ?stdClass {
        global $DB;
        return $DB->get_record('contribution_ack', ['contributionid' => $contribution->id, 'roundid' => 0,
            'userid' => $userid]) ?: null;
    }

    /**
     * Saves a person's acknowledgement with their action plan, and brings their completion state in step.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string $actionplan The action plan, plain text ('' for none).
     * @param int|null $now The time.
     * @return stdClass The row.
     * @throws refused When the person cannot acknowledge now (refusal()), or the plan is too long (err_ack_toolong).
     */
    public static function acknowledge(stdClass $contribution, int $userid, string $actionplan, ?int $now = null): stdClass {
        global $DB;
        if ($error = self::refusal($contribution, $userid)) {
            throw new refused($error);
        }
        $actionplan = trim(clean_param($actionplan, PARAM_TEXT));
        if (\core_text::strlen($actionplan) > self::ACTIONPLAN_MAX) {
            throw new refused('err_ack_toolong', self::ACTIONPLAN_MAX);
        }
        $now = $now ?? time();
        $row = self::get($contribution, $userid);
        $values = ['timeack' => $now, 'actionplan' => $actionplan === '' ? null : $actionplan,
            'actionplanformat' => FORMAT_PLAIN];
        if ($row) {
            $DB->update_record('contribution_ack', (object)(['id' => $row->id] + $values));
        } else {
            $DB->insert_record('contribution_ack', (object)(['contributionid' => $contribution->id, 'roundid' => 0,
                'userid' => $userid] + $values));
        }
        \mod_contribution\local\completion_rules::update_user($contribution, $userid);
        return self::get($contribution, $userid);
    }
}
