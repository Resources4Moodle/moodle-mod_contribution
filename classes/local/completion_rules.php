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

namespace mod_contribution\local;

use completion_info;
use mod_contribution\local\rating\statement;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * What the activity's completion rules ask (Section 15.1, D28; DECISIONS M4-24), and keeping Moodle's
 * stored completion state in step with it.
 *
 * - Submit every round: every enabled round has opened (none is still waiting to open), at least one has,
 *   and in each opened round where the person has pairs they must rate (active in its snapshot), their
 *   ratings are submitted, late or not, or they are excused (their effective status, M5: a low-quality
 *   submission counts when the round only takes off a partial penalty; a dependency's block is not required).
 *   Someone with nothing to rate in any opened round meets it once no round is waiting.
 * - On time: the same, with no submission late.
 * - Contribution statement: the person wrote one; when the activity has no cross-team round, so no
 *   statement to write, the rule is met.
 * - Acknowledge the results (M7): the person acknowledged their released results on the results page (Section 12.4
 *   item 5); offered only while the activity asks for acknowledgements.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class completion_rules {
    /** @var string[] The activity's own rules, in the order they are shown. */
    const RULES = activity_settings::COMPLETION_RULES;

    /** @var string[] Round states in which a round has opened. */
    const OPENED = [lifecycle::OPEN, lifecycle::CLOSED, lifecycle::REVIEW, lifecycle::RELEASED];

    /**
     * Whether a person meets one rule.
     *
     * @param stdClass $contribution The activity.
     * @param string $rule One of RULES.
     * @param int $userid The person.
     * @return bool
     */
    public static function state(stdClass $contribution, string $rule, int $userid): bool {
        if ($rule === 'completionstatement') {
            return !statement::in_use($contribution) || statement::get($contribution, $userid) !== null;
        }
        if ($rule === 'completionack') {
            // Acknowledged after the release (Section 15.1): the acknowledgement exists only once the person's results
            // were released and shown (results\acknowledgement).
            return results\acknowledgement::get($contribution, $userid) !== null;
        }
        return self::submitted_all($contribution, $userid, $rule === 'completionontime');
    }

    /**
     * Whether a person submitted every round they must rate in (Section 15.1), on time if asked.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param bool $ontime True to refuse late submissions.
     * @return bool
     */
    public static function submitted_all(stdClass $contribution, int $userid, bool $ontime = false): bool {
        global $DB;
        $opened = [];
        $rounds = round_manager::get_rounds((int)$contribution->id);
        foreach ($rounds as $round) {
            if (empty($round->enabled) || $round->status === lifecycle::DRAFT) {
                continue;
            }
            if (!in_array($round->status, self::OPENED, true)) {
                // A round still waiting to open: there is more to do.
                return false;
            }
            $opened[] = (int)$round->id;
        }
        if (!$opened) {
            return false;
        }
        [$insql, $params] = $DB->get_in_or_equal($opened, SQL_PARAMS_NAMED);
        $params += ['userid' => $userid, 'active' => round\snapshot::ACTIVE];
        $required = $DB->get_fieldset_sql(
            "SELECT DISTINCT a.roundid
               FROM {contribution_allocation} a
               JOIN {contribution_snapshot} s ON s.roundid = a.roundid AND s.userid = a.raterid
              WHERE a.raterid = :userid AND a.optional = 0 AND a.roundid $insql
                    AND s.israter = 1 AND s.state = :active",
            $params
        );
        if (!$required) {
            return true;
        }
        // The person's effective status in each round (Section 9.1, M5): submitted, late, excused or not required
        // (a dependency blocks them) count; a low-quality submission counts when the round only takes off a partial
        // penalty; "on time" refuses late ones.
        foreach ($required as $roundid) {
            $round = $rounds[(int)$roundid];
            $info = participation\status::for_user($round, $userid);
            $status = $info ? $info->status : participation\status::NOTREQUIRED;
            if ($status === participation\status::NOTREQUIRED) {
                continue;
            }
            if (!participation\status::is_done($status, $round) || ($ontime && $status === participation\status::LATE)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether Moodle tracks the activity's completion automatically with one of its own rules on.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @return bool
     */
    public static function in_use(stdClass $contribution, $cm): bool {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        if ((int)$cm->completion !== COMPLETION_TRACKING_AUTOMATIC) {
            return false;
        }
        foreach (self::RULES as $rule) {
            if (!empty($contribution->$rule)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Brings one person's stored completion state in step (after they submit or write their statement).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return void
     */
    public static function update_user(stdClass $contribution, int $userid): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        if (!property_exists($contribution, 'completionsubmitall')) {
            $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
        }
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course);
        if (!$cm || !self::in_use($contribution, $cm)) {
            return;
        }
        $course = get_course((int)$contribution->course);
        (new completion_info($course))->update_state($cm, COMPLETION_UNKNOWN, $userid);
    }

    /**
     * Queues the update of everyone's stored completion state (after a round opens, is deleted, enabled
     * or disabled, or the rules change), once per activity.
     *
     * @param stdClass $contribution The activity.
     * @return void
     */
    public static function queue(stdClass $contribution): void {
        global $DB;
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course);
        $record = $cm ? $DB->get_record('contribution', ['id' => $contribution->id]) : null;
        if (!$record || !self::in_use($record, $cm)) {
            return;
        }
        \mod_contribution\task\update_completion::queue((int)$contribution->id);
    }

    /**
     * Updates the stored completion state of everyone who may rate in the activity.
     *
     * @param stdClass $contribution The activity.
     * @return int How many people were looked at.
     */
    public static function update_all(stdClass $contribution): int {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course);
        if (!$cm || !self::in_use($contribution, $cm)) {
            return 0;
        }
        $context = \context_module::instance($cm->id);
        $completion = new completion_info(get_course((int)$contribution->course));
        $users = get_enrolled_users($context, 'mod/contribution:rate', 0, 'u.id', null, 0, 0, true);
        foreach ($users as $user) {
            $completion->update_state($cm, COMPLETION_UNKNOWN, (int)$user->id);
        }
        return count($users);
    }
}
