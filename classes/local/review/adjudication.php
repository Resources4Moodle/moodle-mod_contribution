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

namespace mod_contribution\local\review;

use grade_grade;
use mod_contribution\event\result_adjudicated;
use mod_contribution\event\result_reopened;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\result_store;
use mod_contribution\local\gradebook;
use mod_contribution\local\refused;
use mod_contribution\local\round\activity_lock;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Adjudication, the last step in the life of a mark (owner's decisions D31 and D39): calculated, reviewed,
 * released, adjudicated, with an optional window after the release (the activity's "Days before results
 * can be adjudicated", for questions from students; appeals themselves come in M6).
 *
 * Adjudicating freezes a person's results in the activity (the activity's result and the round and
 * criterion results behind it): a calculation no longer changes them and keeps what it would give apart,
 * to be shown as a notice; overrides are refused; and the person's grade is locked in the gradebook. Only
 * a holder of mod/contribution:reopenadjudicated reopens an adjudicated result, with a reason; the record
 * keeps it, the grade is unlocked (when adjudicating locked it), the results are worked out again and the
 * student is told.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class adjudication {
    /**
     * Why the activity's results cannot be adjudicated yet, or null: every enabled round must be finished
     * and released, so the activity's result is complete.
     *
     * @param stdClass $contribution The activity.
     * @return string|null An error string identifier.
     */
    public static function activity_refusal(stdClass $contribution): ?string {
        $released = 0;
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (empty($round->enabled)) {
                continue;
            }
            if ($round->status !== lifecycle::RELEASED) {
                return 'err_adjudicate_notreleased';
            }
            $released++;
        }
        return $released ? null : 'err_adjudicate_notreleased';
    }

    /**
     * When a released result can be adjudicated, and when its days for appeals end (Section 13.4): the person's latest
     * release plus the activity's days. Released round by round, the activity's result keeps the time of its first
     * release while each later round's release changes it, so the latest release of any of the person's results
     * counts: a round released later opens its own days for appeals (M6, the appeals review's finding 3).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $final The final result.
     * @param int|null $latest The person's latest release when the caller read it for many people at once, or null.
     * @return int A time.
     */
    public static function window_ends(stdClass $contribution, stdClass $final, ?int $latest = null): int {
        global $DB;
        if ($latest === null) {
            $latest = (int)$DB->get_field_sql(
                'SELECT MAX(timereleased) FROM {contribution_result} WHERE contributionid = :c AND userid = :u AND criterionid = 0',
                ['c' => $contribution->id, 'u' => $final->userid]
            );
        }
        return max((int)$final->timereleased, $latest) + max(0, (int)($contribution->appealdays ?? 0)) * DAYSECS;
    }

    /**
     * The people whose result waits for a decision and so is not adjudicated (Sections 13.3 and 13.4, the review's
     * finding 4): an appeal waiting for its answer, or a change proposed and not yet approved, rejected or withdrawn
     * (also the change an upheld appeal proposed under the four-eyes rule). Two queries for the whole activity, or for
     * one person.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid One person, or 0 for everyone.
     * @return string[] userid => the refusal (appeals_err_adjudicate or err_adjudicate_proposal).
     */
    public static function held(stdClass $contribution, int $userid = 0): array {
        global $DB;
        $out = [];
        $person = $userid ? ' AND userid = :u' : '';
        $params = ['c' => $contribution->id, 'proposed' => overrides::PROPOSED] + ($userid ? ['u' => $userid] : []);
        $proposed = $DB->get_fieldset_select(
            'contribution_override',
            'DISTINCT userid',
            "contributionid = :c AND status = :proposed$person",
            $params
        );
        foreach ($proposed as $id) {
            $out[(int)$id] = 'err_adjudicate_proposal';
        }
        [$in, $sparams] = $DB->get_in_or_equal(\mod_contribution\local\appeals\appeals::WAITING, SQL_PARAMS_NAMED, 'st');
        $params = ['c' => $contribution->id] + $sparams + ($userid ? ['u' => $userid] : []);
        $appealing = $DB->get_fieldset_select(
            'contribution_appeal',
            'DISTINCT userid',
            "contributionid = :c AND status $in$person",
            $params
        );
        foreach ($appealing as $id) {
            // The appeal is named first: its decision may bring the change.
            $out[(int)$id] = 'appeals_err_adjudicate';
        }
        return $out;
    }

    /**
     * Why a person's result cannot be adjudicated now, or null.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass|null $final The person's final result.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param int|null $now The time.
     * @param stdClass|null $known What eligible() read once for everyone: {latest: userid => time, held: held()}; null
     *     to read it for this person.
     * @return string|null An error string identifier.
     */
    public static function refusal(
        stdClass $contribution,
        ?stdClass $final,
        ?array $allowed = null,
        ?int $now = null,
        ?stdClass $known = null
    ): ?string {
        if (!$final) {
            return 'err_review_noresult';
        }
        if ($final->state === result_store::ADJUDICATED) {
            return 'err_review_adjudicated';
        }
        if ($final->state !== result_store::RELEASED || $final->grade === null) {
            return 'err_adjudicate_notreleased';
        }
        // The rounds are read once by eligible() (the review's finding 9).
        if (!$known && ($error = self::activity_refusal($contribution))) {
            return $error;
        }
        $userid = (int)$final->userid;
        $latest = $known ? (int)($known->latest[$userid] ?? 0) : null;
        if (self::window_ends($contribution, $final, $latest) > ($now ?? time())) {
            return 'err_adjudicate_window';
        }
        // An appeal waiting for its answer, or a change proposed, keeps the result open (Sections 13.3 and 13.4).
        $held = $known ? $known->held : self::held($contribution, $userid);
        if (isset($held[$userid])) {
            return $held[$userid];
        }
        if ($allowed !== null && !in_array((int)$final->groupid, array_map('intval', $allowed), true)) {
            return 'err_groupslimited';
        }
        return null;
    }

    /**
     * What eligible() and held_count() read once for every person of the activity: their latest release and who waits
     * for a decision. One query each, whatever the number of people (SPEC 18.6).
     *
     * @param stdClass $contribution The activity.
     * @return stdClass {latest: userid => time, held: userid => refusal}
     */
    protected static function known(stdClass $contribution): stdClass {
        global $DB;
        $latest = $DB->get_records_sql_menu(
            'SELECT userid, MAX(timereleased) AS latest
               FROM {contribution_result}
              WHERE contributionid = :c AND criterionid = 0
           GROUP BY userid',
            ['c' => $contribution->id]
        );
        return (object)['latest' => array_map('intval', $latest), 'held' => self::held($contribution)];
    }

    /**
     * The results that could be adjudicated now.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass[] userid => final result
     */
    public static function eligible(stdClass $contribution, ?array $allowed = null, ?int $now = null): array {
        global $DB;
        if (self::activity_refusal($contribution)) {
            return [];
        }
        $known = self::known($contribution);
        $out = [];
        $finals = $DB->get_records('contribution_result', ['contributionid' => $contribution->id, 'roundid' => 0,
            'criterionid' => 0, 'state' => result_store::RELEASED], 'userid');
        foreach ($finals as $final) {
            if (!self::refusal($contribution, $final, $allowed, $now, $known)) {
                $out[(int)$final->userid] = $final;
            }
        }
        return $out;
    }

    /**
     * How many released results among a teacher's groups wait for an appeal or a proposed change to be decided, and so
     * are left out of the bulk adjudication (its confirmation says so).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int
     */
    public static function held_count(stdClass $contribution, ?array $allowed = null): int {
        global $DB;
        $held = self::held($contribution);
        if (!$held) {
            return 0;
        }
        $mine = $allowed === null ? null : array_flip(array_map('intval', $allowed));
        $count = 0;
        $finals = $DB->get_records('contribution_result', ['contributionid' => $contribution->id, 'roundid' => 0,
            'criterionid' => 0, 'state' => result_store::RELEASED], '', 'id, userid, groupid');
        foreach ($finals as $final) {
            if (isset($held[(int)$final->userid]) && ($mine === null || isset($mine[(int)$final->groupid]))) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Adjudicates one person's result, or every result that can be adjudicated now.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person, or 0 for everyone eligible.
     * @param string $note An optional note for the record.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return int How many results were adjudicated.
     * @throws refused When the one person's result cannot be adjudicated.
     */
    public static function adjudicate(
        stdClass $contribution,
        int $userid,
        string $note,
        int $actorid,
        ?array $allowed = null
    ): int {
        return activity_lock::run($contribution, function () use ($contribution, $userid, $note, $actorid, $allowed): int {
            global $DB;
            $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
            if ($userid) {
                $final = overrides::final_result($contribution, $userid);
                if ($error = self::refusal($contribution, $final, $allowed)) {
                    throw new refused($error);
                }
                $finals = [$userid => $final];
            } else {
                $finals = self::eligible($contribution, $allowed);
            }
            if (!$finals) {
                return 0;
            }
            // The gradebook holds the released grade before it is locked.
            gradebook::push($contribution, array_keys($finals));
            $item = gradebook::item($contribution);
            $grades = $item ? grade_grade::fetch_users_grades($item, array_keys($finals), false) : [];
            $context = round_manager::get_context($contribution);
            $now = time();
            $note = trim($note);
            foreach ($finals as $personid => $final) {
                $locked = 0;
                $grade = $grades[$personid] ?? null;
                if ($item && !$item->is_locked() && $grade && !$grade->is_locked() && $grade->set_locked(1, false, false)) {
                    $locked = 1;
                }
                $DB->set_field_select(
                    'contribution_result',
                    'state',
                    result_store::ADJUDICATED,
                    "contributionid = :c AND userid = :u AND state = :released",
                    ['c' => $contribution->id, 'u' => $personid, 'released' => result_store::RELEASED]
                );
                $row = (object)['contributionid' => $contribution->id, 'roundid' => 0, 'userid' => $personid,
                    'target' => overrides::ADJUDICATE, 'targetref' => null, 'oldvalue' => result_store::RELEASED,
                    'newvalue' => json_encode(['grade' => (float)$final->grade, 'factor' => $final->factor === null ? null
                        : (float)$final->factor, 'locked' => $locked]),
                    'reason' => $note === '' ? null : $note, 'proposedby' => $actorid, 'status' => overrides::APPLIED,
                    'decidedby' => $actorid, 'decisionnote' => null, 'timecreated' => $now, 'timedecided' => $now];
                $row->id = $DB->insert_record('contribution_override', $row);
                result_adjudicated::create_from_row($row, $context)->trigger();
            }
            return count($finals);
        }, engine::LOCKWAIT);
    }

    /**
     * Reopens an adjudicated result (mod/contribution:reopenadjudicated): back to released, the grade
     * unlocked when adjudicating locked it, the results worked out again, the record kept and the student
     * told.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string $reason Why (required).
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return stdClass The row written.
     * @throws refused When the result is not adjudicated or the reason is too short.
     */
    public static function reopen(
        stdClass $contribution,
        int $userid,
        string $reason,
        int $actorid,
        ?array $allowed = null
    ): stdClass {
        $reason = overrides::check_reason($reason);
        return activity_lock::run($contribution, function () use ($contribution, $userid, $reason, $actorid, $allowed): stdClass {
            global $DB;
            $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
            $final = overrides::final_result($contribution, $userid);
            if (!$final || $final->state !== result_store::ADJUDICATED) {
                throw new refused('err_reopen_notadjudicated');
            }
            if ($allowed !== null && !in_array((int)$final->groupid, array_map('intval', $allowed), true)) {
                throw new refused('err_groupslimited');
            }
            // Unlock the grade only when adjudicating locked it: a teacher's own lock stays.
            $last = $DB->get_records('contribution_override', ['contributionid' => $contribution->id, 'userid' => $userid,
                'target' => overrides::ADJUDICATE], 'id DESC', '*', 0, 1);
            $last = $last ? reset($last) : null;
            $details = $last ? (json_decode((string)$last->newvalue, true) ?: []) : [];
            $item = gradebook::item($contribution);
            if ($item && !empty($details['locked'])) {
                $grade = grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid]);
                if ($grade && $grade->is_locked()) {
                    $grade->set_locked(0, false, false);
                }
            }
            $DB->set_field_select(
                'contribution_result',
                'state',
                result_store::RELEASED,
                'contributionid = :c AND userid = :u AND state = :adjudicated',
                ['c' => $contribution->id, 'u' => $userid, 'adjudicated' => result_store::ADJUDICATED]
            );
            $now = time();
            $row = (object)['contributionid' => $contribution->id, 'roundid' => 0, 'userid' => $userid,
                'target' => overrides::REOPEN, 'targetref' => null, 'oldvalue' => result_store::ADJUDICATED,
                'newvalue' => result_store::RELEASED, 'reason' => $reason, 'proposedby' => $actorid,
                'status' => overrides::APPLIED, 'decidedby' => $actorid, 'decisionnote' => null, 'timecreated' => $now,
                'timedecided' => $now];
            $row->id = $DB->insert_record('contribution_override', $row);
            // What a calculation gave while the result was frozen now takes effect.
            engine::calculate($contribution, true, $actorid, [(int)$final->groupid]);
            gradebook::push($contribution, [$userid]);
            result_reopened::create_from_row($row, round_manager::get_context($contribution))->trigger();
            notices::result_changed($contribution, $userid, notices::REOPENED);
            return $row;
        }, engine::LOCKWAIT);
    }

    /**
     * Whether results of a round are adjudicated (the round then cannot be deleted: D31).
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function round_has_adjudicated(stdClass $round): bool {
        global $DB;
        return $DB->record_exists('contribution_result', ['contributionid' => $round->contributionid,
            'roundid' => $round->id, 'state' => result_store::ADJUDICATED]);
    }

    /**
     * When a person's result was adjudicated, or 0.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return int
     */
    public static function time_adjudicated(stdClass $contribution, int $userid): int {
        global $DB;
        return (int)$DB->get_field_sql(
            'SELECT MAX(timecreated) FROM {contribution_override} WHERE contributionid = ? AND userid = ? AND target = ?',
            [$contribution->id, $userid, overrides::ADJUDICATE]
        );
    }
}
