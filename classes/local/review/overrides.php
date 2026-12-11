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

use context_module;
use mod_contribution\event\result_overridden;
use mod_contribution\event\result_reviewed;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\result_store;
use mod_contribution\local\calculation\review_mark;
use mod_contribution\local\gradebook;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;
use mod_contribution\local\round\activity_lock;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * A teacher's review of the results (Section 13, owner's decisions D31 and D39): overrides and the
 * record of every change to a result.
 *
 * Three overrides change a person's result, each with a required reason: an adjusted factor (the
 * combined factor F of the activity's result, within the factor limits), one rating left out (a rater's
 * rating of the person in one round; the person's factor in that round is worked out without it), and a
 * set grade (the activity's grade, for example 0 for someone absent at a review). Each is a row of
 * contribution_override: the target, the round (0 for the activity's result), the rater (for a rating
 * left out), the value before and after, the reason, who and when. The override in effect for a target is
 * the row "applied"; an earlier one becomes "superseded", and taking an override away writes a row
 * "removed". The same table records the other steps in the life of a mark: marked as reviewed,
 * adjudicated and reopened (class adjudication). Overrides work until a result is adjudicated (D31); the
 * team's results are worked out again at once, under the activity's lock.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overrides {
    /** @var string The combined factor of the activity's result, adjusted. */
    const FACTOR = 'factor';
    /** @var string The activity's grade, set (the peer part when the activity grades it alone). */
    const GRADE = 'grade';
    /** @var string One rater's rating of the person in one round, left out. */
    const EXCLUDE = 'excluderating';
    /** @var string The result was marked as reviewed (a record, no change of values). */
    const REVIEW = 'review';
    /** @var string The result was adjudicated (class adjudication). */
    const ADJUDICATE = 'adjudicate';
    /** @var string The adjudicated result was reopened (class adjudication). */
    const REOPEN = 'reopen';
    /**
     * @var string An entry made on a student's behalf, voided after the student's dispute (SPEC 21.10): roundid is the
     *     entry's round (0 for a statement); the row of contribution_onbehalf names this override in its overrideid
     *     (targetref stays empty: the backup maps it as a user). Its effect is the row's state (local\onbehalf\entries),
     *     not a value of the result, so it is not among TARGETS.
     */
    const VOID = 'voidentry';
    /**
     * @var string One rater's rating of the person in one round given less weight (SPEC 23.8, 23.9): targetref the rater,
     *     the value the weight (0.1 to 0.9).
     */
    const WEIGHT = 'raterweight';
    /**
     * @var string The person's factor taken from the other teams' reviews (SPEC 23.9): the review weighting at 100 per
     *     cent for them; the value 1.
     */
    const REVIEWFACTOR = 'reviewfactor';

    /** @var string[] The targets that change a result. */
    const TARGETS = [self::FACTOR, self::GRADE, self::EXCLUDE, self::WEIGHT, self::REVIEWFACTOR];

    /** @var float The least weight a rating may be given. */
    const WEIGHT_MIN = 0.1;
    /** @var float The most weight a rating may be given (less than its full weight). */
    const WEIGHT_MAX = 0.9;

    /** @var int The decision (contribution_decision) the rows written now belong to; 0 outside one (SPEC 23.8). */
    public static $decisionid = 0;
    /**
     * @var array|null While a decision writes many rows: the teams to work out again and the people to tell once at the
     *     end (flush()), instead of after each row; null otherwise.
     */
    protected static $deferred = null;

    /** @var string The override in effect, or a recorded step. */
    const APPLIED = 'applied';
    /** @var string An override replaced by a later one for the same target. */
    const SUPERSEDED = 'superseded';
    /** @var string The row that took an override away. */
    const REMOVED = 'removed';
    /** @var string A change proposed, waiting for someone who approves (Section 13.3, M6). */
    const PROPOSED = 'proposed';
    /** @var string A proposal rejected, with a note. */
    const REJECTED = 'rejected';
    /** @var string A proposal its proposer withdrew. */
    const WITHDRAWN = 'withdrawn';

    /** @var int The shortest reason accepted, in characters (Section 13.3). */
    const MINREASON = 20;

    /** @var string The final result has an override in effect. */
    const FLAG_OVERRIDDEN = 'overridden';

    /**
     * The overrides in effect for some people of an activity.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $userids Only these people, or null for everyone.
     * @return stdClass[] userid => {factor: float|null, grade: float|null, excluded: [roundid => [raterid => true]],
     *     count: int}
     */
    public static function effective(stdClass $contribution, ?array $userids = null): array {
        global $DB;
        [$intargets, $params] = $DB->get_in_or_equal(self::TARGETS, SQL_PARAMS_NAMED, 't');
        $params += ['c' => $contribution->id, 'applied' => self::APPLIED];
        $where = "contributionid = :c AND status = :applied AND target $intargets";
        if ($userids !== null) {
            if (!$userids) {
                return [];
            }
            [$inusers, $uparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'u');
            $where .= " AND userid $inusers";
            $params += $uparams;
        }
        $out = [];
        foreach ($DB->get_records_select('contribution_override', $where, $params, 'id') as $row) {
            $userid = (int)$row->userid;
            $out[$userid] = $out[$userid] ?? (object)['factor' => null, 'grade' => null, 'excluded' => [], 'count' => 0,
                'weights' => [], 'reviewfactor' => false];
            $out[$userid]->count++;
            if ($row->target === self::EXCLUDE) {
                $out[$userid]->excluded[(int)$row->roundid][(int)$row->targetref] = true;
            } else if ($row->target === self::WEIGHT) {
                $out[$userid]->weights[(int)$row->roundid][(int)$row->targetref] = (float)$row->newvalue;
            } else if ($row->target === self::REVIEWFACTOR) {
                $out[$userid]->reviewfactor = true;
            } else {
                $out[$userid]->{$row->target} = (float)$row->newvalue;
            }
        }
        return $out;
    }

    /**
     * The ratings given less weight, for the scores of a round: rateeid => [raterid => weight] (SPEC 23.8).
     *
     * @param stdClass[] $effective From effective().
     * @param int $roundid The round.
     * @return array
     */
    public static function weights_in(array $effective, int $roundid): array {
        $out = [];
        foreach ($effective as $userid => $person) {
            if (!empty($person->weights[$roundid])) {
                $out[$userid] = $person->weights[$roundid];
            }
        }
        return $out;
    }

    /**
     * Gives one rater's rating of a person in one round less weight, or its full weight again (SPEC 23.8, 23.9).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person rated.
     * @param int $roundid The round (finished).
     * @param int $raterid The rater, who submitted a rating of the person in the round.
     * @param float|null $weight From WEIGHT_MIN to WEIGHT_MAX, or null for the full weight again.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to propose the change rather than make it.
     * @return stdClass The row written.
     * @throws refused When the weight is out of range, there is no such rating, or the result cannot change.
     */
    public static function set_rater_weight(
        stdClass $contribution,
        int $userid,
        int $roundid,
        int $raterid,
        ?float $weight,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        bool $propose = false
    ): stdClass {
        if ($weight !== null) {
            self::check_value($contribution, self::WEIGHT, $weight);
        }
        self::require_rating($contribution, $userid, $roundid, $raterid);
        return self::write($contribution, $userid, self::WEIGHT, $roundid, $raterid, $weight === null ? null : round(
            $weight,
            2
        ), $reason, $actorid, $allowed, $propose);
    }

    /**
     * Takes a person's factor from the other teams' reviews, or from the rounds again (SPEC 23.9).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param bool $on True to use the reviews.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to propose the change rather than make it.
     * @return stdClass The row written.
     */
    public static function set_review_factor(
        stdClass $contribution,
        int $userid,
        bool $on,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        bool $propose = false
    ): stdClass {
        return self::write(
            $contribution,
            $userid,
            self::REVIEWFACTOR,
            0,
            0,
            $on ? 1.0 : null,
            $reason,
            $actorid,
            $allowed,
            $propose
        );
    }

    /**
     * Refuses unless the rater submitted a rating of the person in a finished round of the activity.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person rated.
     * @param int $roundid The round.
     * @param int $raterid The rater.
     * @return void
     * @throws refused err_review_norating
     */
    protected static function require_rating(stdClass $contribution, int $userid, int $roundid, int $raterid): void {
        global $DB;
        $round = $DB->get_record('contribution_round', ['id' => $roundid, 'contributionid' => $contribution->id]);
        $rated = $round && engine::finished($round) && $DB->record_exists_sql(
            "SELECT 1
               FROM {contribution_allocation} a
               JOIN {contribution_submission} s ON s.roundid = a.roundid AND s.raterid = a.raterid
              WHERE a.roundid = :roundid AND a.raterid = :raterid AND a.rateeid = :rateeid
                    AND s.status IN ('submitted', 'late')",
            ['roundid' => $roundid, 'raterid' => $raterid, 'rateeid' => $userid]
        );
        if (!$rated || $raterid === $userid) {
            throw new refused('err_review_norating');
        }
    }

    /**
     * Starts writing many rows at once (a decision, SPEC 23.8): the teams are worked out again and the people told once,
     * at flush().
     *
     * @return void
     */
    public static function defer(): void {
        self::$deferred = ['teams' => [], 'people' => []];
    }

    /**
     * Ends defer(): works the teams out again, marks the results reviewed, sends the grades of released results and tells
     * their people, once each. The caller holds the activity's lock.
     *
     * @param stdClass $contribution The activity.
     * @param int $actorid Who.
     * @return int[] The people whose results were written.
     */
    public static function flush(stdClass $contribution, int $actorid): array {
        global $DB;
        $deferred = self::$deferred ?? ['teams' => [], 'people' => []];
        self::$deferred = null;
        if (!$deferred['teams']) {
            return [];
        }
        $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
        $done = engine::calculate($contribution, true, $actorid, empty($deferred['all']) ? array_values($deferred['teams'])
            : null);
        $told = [];
        foreach (array_keys($deferred['people']) as $userid) {
            $after = self::final_result($contribution, (int)$userid);
            if ($after && $after->state === result_store::CALCULATED) {
                $DB->set_field('contribution_result', 'state', result_store::REVIEWED, ['id' => $after->id]);
            } else if ($after && in_array($after->state, [result_store::RELEASED, result_store::ADJUDICATED], true)) {
                $told[] = (int)$userid;
            }
        }
        if ($told) {
            gradebook::push($contribution, $told);
            foreach ($told as $userid) {
                notices::result_changed($contribution, $userid, notices::CHANGED);
            }
        }
        self::tell_others($contribution, $done->changed, array_keys($deferred['people']));
        return array_map('intval', array_keys($deferred['people']));
    }

    /**
     * The ratings left out, for the scores of a round: rateeid => [raterid => true].
     *
     * @param stdClass[] $effective From effective().
     * @param int $roundid The round.
     * @return array
     */
    public static function excluded_in(array $effective, int $roundid): array {
        $out = [];
        foreach ($effective as $userid => $person) {
            if (!empty($person->excluded[$roundid])) {
                $out[$userid] = $person->excluded[$roundid];
            }
        }
        return $out;
    }

    /**
     * Why someone's result cannot be overridden now, or null: the person needs an activity result that is
     * not adjudicated (D31), in a team the caller may see.
     *
     * @param stdClass|null $final The person's final result, or null when there is none.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return string|null An error string identifier.
     */
    public static function refusal(?stdClass $final, ?array $allowed = null): ?string {
        if (!$final) {
            return 'err_review_noresult';
        }
        if ($final->state === result_store::ADJUDICATED) {
            return 'err_review_adjudicated';
        }
        if ($allowed !== null && !in_array((int)$final->groupid, array_map('intval', $allowed), true)) {
            return 'err_groupslimited';
        }
        return null;
    }

    /**
     * The final result of a person, or null.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass|null
     */
    public static function final_result(stdClass $contribution, int $userid): ?stdClass {
        global $DB;
        return $DB->get_record('contribution_result', ['contributionid' => $contribution->id, 'roundid' => 0,
            'criterionid' => 0, 'userid' => $userid]) ?: null;
    }

    /**
     * Checks a reason: at least MINREASON characters once trimmed.
     *
     * @param string $reason The reason.
     * @return string The reason, trimmed.
     * @throws refused err_review_reason
     */
    public static function check_reason(string $reason): string {
        $reason = trim($reason);
        if (\core_text::strlen($reason) < self::MINREASON) {
            throw new refused('err_review_reason', self::MINREASON);
        }
        return $reason;
    }

    /**
     * Adjusts a person's combined factor, within the activity's factor limits.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param float $factor The factor.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to propose the change rather than make it (must_propose()).
     * @param string|null $expected The person's factor the caller saw (value_text(), '' for none), or null not to check:
     *     inside the activity's lock the change is refused when the result no longer has it (err_review_changed).
     * @return stdClass The row written.
     * @throws refused When the factor is outside the limits, the reason too short, or the result cannot change.
     */
    public static function set_factor(
        stdClass $contribution,
        int $userid,
        float $factor,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        bool $propose = false,
        ?string $expected = null
    ): stdClass {
        self::check_value($contribution, self::FACTOR, $factor);
        return self::write(
            $contribution,
            $userid,
            self::FACTOR,
            0,
            0,
            round($factor, 5),
            $reason,
            $actorid,
            $allowed,
            $propose,
            $expected
        );
    }

    /**
     * Checks a factor against the activity's factor limits, or a grade against 0 and the maximum.
     *
     * @param stdClass $contribution The activity.
     * @param string $target FACTOR or GRADE.
     * @param float $value The value.
     * @return void
     * @throws refused When the value is out of range.
     */
    protected static function check_value(stdClass $contribution, string $target, float $value): void {
        if ($target === self::FACTOR) {
            $min = (float)$contribution->factorcapmin;
            $max = (float)$contribution->factorcapmax;
            if (!is_finite($value) || $value < $min - 0.000005 || $value > $max + 0.000005) {
                throw new refused('err_review_factor', (object)['min' => format_float($min, 2),
                    'max' => format_float($max, 2)]);
            }
        } else if ($target === self::GRADE) {
            $max = gradebook::internal_max($contribution);
            if (!is_finite($value) || $value < 0 || $value > $max + 0.000005) {
                throw new refused('err_review_grade', format_float($max, 2));
            }
        } else if ($target === self::WEIGHT) {
            if (!is_finite($value) || $value < self::WEIGHT_MIN - 0.000005 || $value > self::WEIGHT_MAX + 0.000005) {
                throw new refused('err_review_weight', (object)['min' => format_float(self::WEIGHT_MIN, 1),
                    'max' => format_float(self::WEIGHT_MAX, 1)]);
            }
        }
    }

    /**
     * Sets a person's grade (the activity's grade before penalties and after), from 0 to the maximum.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param float $grade The grade, out of the activity's maximum (of 100 for a scale or no grade).
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to propose the change rather than make it (must_propose()).
     * @param string|null $expected The person's grade the caller saw (value_text(), '' for none), or null not to check:
     *     inside the activity's lock the change is refused when the result no longer has it (err_review_changed).
     * @return stdClass The row written.
     * @throws refused When the grade is out of range, the reason too short, or the result cannot change.
     */
    public static function set_grade(
        stdClass $contribution,
        int $userid,
        float $grade,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        bool $propose = false,
        ?string $expected = null
    ): stdClass {
        self::check_value($contribution, self::GRADE, $grade);
        return self::write(
            $contribution,
            $userid,
            self::GRADE,
            0,
            0,
            round($grade, 5),
            $reason,
            $actorid,
            $allowed,
            $propose,
            $expected
        );
    }

    /**
     * Leaves one rater's rating of a person out of a round, or counts it again.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person rated.
     * @param int $roundid The round (finished).
     * @param int $raterid The rater, who submitted a rating of the person in the round.
     * @param bool $exclude True to leave it out, false to count it again.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to propose the change rather than make it (must_propose()).
     * @return stdClass The row written.
     * @throws refused When there is no such rating, the reason is too short, or the result cannot change.
     */
    public static function exclude_rating(
        stdClass $contribution,
        int $userid,
        int $roundid,
        int $raterid,
        bool $exclude,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        bool $propose = false
    ): stdClass {
        self::require_rating($contribution, $userid, $roundid, $raterid);
        return self::write(
            $contribution,
            $userid,
            self::EXCLUDE,
            $roundid,
            $raterid,
            $exclude ? 1.0 : null,
            $reason,
            $actorid,
            $allowed,
            $propose
        );
    }

    /**
     * Takes away the factor or grade override in effect.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string $target FACTOR or GRADE.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to propose the change rather than make it (must_propose()).
     * @return stdClass The row written.
     * @throws refused When nothing is in effect, the reason is too short, or the result cannot change.
     */
    public static function remove(
        stdClass $contribution,
        int $userid,
        string $target,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        bool $propose = false
    ): stdClass {
        if (!in_array($target, [self::FACTOR, self::GRADE], true)) {
            throw new \coding_exception('Only a factor or a grade is removed this way');
        }
        return self::write($contribution, $userid, $target, 0, 0, null, $reason, $actorid, $allowed, $propose);
    }

    /**
     * Voids an entry made on a student's behalf after the student's dispute (SPEC 21.10), as a change of results: with a
     * reason of at least MINREASON characters, recorded as a row with the target VOID, under the activity's lock. As a
     * proposal (the four-eyes rule, or a teacher who may only propose) it waits for another teacher's approval;
     * otherwise it takes effect at once (local\onbehalf\entries::apply_void()).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $entry The row of contribution_onbehalf, disputed.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param bool $propose True to propose the change rather than make it (must_propose()).
     * @return stdClass The row written.
     * @throws refused When the reason is too short or the entry is not disputed.
     */
    public static function void_entry(
        stdClass $contribution,
        stdClass $entry,
        string $reason,
        int $actorid,
        bool $propose
    ): stdClass {
        $reason = self::check_reason($reason);
        $row = activity_lock::run($contribution, function () use ($contribution, $entry, $reason, $actorid, $propose): stdClass {
            global $DB;
            $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
            $state = $DB->get_field('contribution_onbehalf', 'disputestate', ['id' => $entry->id,
                'contributionid' => $contribution->id]);
            if ($state !== \mod_contribution\local\onbehalf\entries::DISPUTED) {
                throw new refused('err_onbehalf_notdisputed');
            }
            $now = time();
            $row = (object)['contributionid' => $contribution->id, 'roundid' => (int)$entry->roundid,
                'userid' => (int)$entry->userid, 'target' => self::VOID, 'targetref' => null,
                'oldvalue' => \mod_contribution\local\onbehalf\entries::DISPUTED,
                'newvalue' => \mod_contribution\local\onbehalf\entries::VOIDED, 'reason' => $reason, 'proposedby' => $actorid,
                'status' => $propose ? self::PROPOSED : self::APPLIED, 'decidedby' => $propose ? 0 : $actorid,
                'decisionnote' => null, 'timecreated' => $now, 'timedecided' => $propose ? 0 : $now];
            $transaction = $DB->start_delegated_transaction();
            $row->id = $DB->insert_record('contribution_override', $row);
            $DB->set_field('contribution_onbehalf', 'overrideid', (int)$row->id, ['id' => $entry->id]);
            if (!$propose) {
                \mod_contribution\local\onbehalf\entries::apply_void($contribution, $row, $actorid);
            }
            $transaction->allow_commit();
            return $row;
        }, engine::LOCKWAIT);
        $context = round_manager::get_context($contribution);
        if ($row->status === self::PROPOSED) {
            \mod_contribution\local\onbehalf\notices::void_proposed($contribution, $row);
            \mod_contribution\event\override_proposed::create_from_row($row, $context)->trigger();
        } else {
            result_overridden::create_from_row($row, $context)->trigger();
        }
        return $row;
    }

    /**
     * Whether a void proposed is still what it was made against: its entry is still disputed and waits for it.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $proposal The proposal (target VOID).
     * @return bool
     */
    protected static function void_current(stdClass $contribution, stdClass $proposal): bool {
        global $DB;
        return $DB->record_exists('contribution_onbehalf', ['contributionid' => $contribution->id,
            'disputestate' => \mod_contribution\local\onbehalf\entries::DISPUTED, 'overrideid' => (int)$proposal->id]);
    }

    /**
     * The row of contribution_onbehalf a void names, or null.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $override The void (target VOID).
     * @return stdClass|null
     */
    public static function void_entry_of(stdClass $contribution, stdClass $override): ?stdClass {
        global $DB;
        return $DB->get_record('contribution_onbehalf', ['contributionid' => $contribution->id,
            'overrideid' => (int)$override->id]) ?: null;
    }

    /**
     * The voids proposed and waiting among the students a teacher sees, oldest first, in the shape of
     * waiting_proposals(): groupid (the student's team), and the student's result now when they have one.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass[] By override id.
     */
    protected static function waiting_voids(stdClass $contribution, ?array $allowed): array {
        global $DB;
        $rows = $DB->get_records(
            'contribution_override',
            ['contributionid' => $contribution->id, 'status' => self::PROPOSED, 'target' => self::VOID],
            'timecreated, id'
        );
        $out = [];
        foreach ($rows as $row) {
            $entry = self::void_entry_of($contribution, $row);
            if (!$entry || !\mod_contribution\local\onbehalf\entries::in_groups($contribution, $entry, $allowed)) {
                continue;
            }
            $final = self::final_result($contribution, (int)$row->userid);
            $row->groupid = \mod_contribution\local\onbehalf\entries::team_of($contribution, (int)$row->userid);
            $row->nowfactor = $final->factor ?? null;
            $row->nowgrade = $final->grade ?? null;
            $row->nowstate = $final->state ?? null;
            $out[(int)$row->id] = $row;
        }
        return $out;
    }

    /**
     * Whether the four-eyes rule is on (Section 13.3): a change needs someone other than its proposer to approve it,
     * so a teacher who may approve changes proposes their own too. Off by default, as changes worked from M4.1.
     *
     * @return bool
     */
    public static function four_eyes(): bool {
        return !empty(get_config('mod_contribution', 'foureyes'));
    }

    /**
     * Whether a person's changes are proposals: they may only propose, or the four-eyes rule is on.
     *
     * @param context_module $context The activity's context.
     * @param int $actorid The person.
     * @return bool
     */
    public static function must_propose(context_module $context, int $actorid): bool {
        return !has_capability('mod/contribution:approveoverride', $context, $actorid) || self::four_eyes();
    }

    /**
     * The proposals waiting for a person's result, oldest first.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass[] By id.
     */
    public static function proposals(stdClass $contribution, int $userid): array {
        global $DB;
        return $DB->get_records(
            'contribution_override',
            ['contributionid' => $contribution->id, 'userid' => $userid, 'status' => self::PROPOSED],
            'timecreated, id'
        );
    }

    /**
     * The proposals waiting in an activity, among the people whose results a teacher sees (the review list's entry and
     * its list, Section 13.5): each with the person's activity result, oldest first. A proposal for someone without an
     * activity result now (they left the teams) is not listed: it changes nothing and cannot be approved.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int $limit At most this many (0 for all).
     * @return stdClass[] By override id: the proposal, with groupid, factor and grade of the person's result now.
     */
    public static function waiting_proposals(stdClass $contribution, ?array $allowed, int $limit = 0): array {
        global $DB;
        if ($allowed !== null && !$allowed) {
            return [];
        }
        [$where, $params] = self::waiting_where($contribution, $allowed);
        $rows = $DB->get_records_sql(
            "SELECT o.*, r.groupid, r.factor AS nowfactor, r.grade AS nowgrade, r.state AS nowstate
               FROM {contribution_override} o
               JOIN {contribution_result} r ON r.contributionid = o.contributionid AND r.userid = o.userid
                    AND r.roundid = 0 AND r.criterionid = 0
              WHERE $where
           ORDER BY o.timecreated, o.id",
            $params,
            0,
            $limit
        );
        // A void of an entry made on a student's behalf waits too, whether or not the student has a result (SPEC 21.10).
        $voids = self::waiting_voids($contribution, $allowed);
        if (!$voids) {
            return $rows;
        }
        $rows += $voids;
        uasort($rows, fn($a, $b) => [(int)$a->timecreated, (int)$a->id] <=> [(int)$b->timecreated, (int)$b->id]);
        return $limit ? array_slice($rows, 0, $limit, true) : $rows;
    }

    /**
     * How many proposals wait among the people whose results a teacher sees: the count of the review list's entry.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int
     */
    public static function waiting_count(stdClass $contribution, ?array $allowed): int {
        global $DB;
        if ($allowed !== null && !$allowed) {
            return 0;
        }
        [$where, $params] = self::waiting_where($contribution, $allowed);
        return $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {contribution_override} o
               JOIN {contribution_result} r ON r.contributionid = o.contributionid AND r.userid = o.userid
                    AND r.roundid = 0 AND r.criterionid = 0
              WHERE $where",
            $params
        ) + count(self::waiting_voids($contribution, $allowed));
    }

    /**
     * The condition of the proposals waiting among some groups' people (a teacher's groups are few: the IN list stays
     * short).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The groups, or null for everyone.
     * @return array [sql, params]
     */
    protected static function waiting_where(stdClass $contribution, ?array $allowed): array {
        global $DB;
        // Voids are listed by waiting_voids(), with the student's team.
        $where = 'o.contributionid = :c AND o.status = :proposed AND o.target <> :void';
        $params = ['c' => $contribution->id, 'proposed' => self::PROPOSED, 'void' => self::VOID];
        if ($allowed !== null) {
            $groupids = array_values(array_unique(array_map('intval', $allowed)));
            [$in, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
            $where .= " AND r.groupid $in";
            $params += $gparams;
        }
        return [$where, $params];
    }

    /**
     * Whether a waiting proposal still finds the result it was made against: the value it replaces is the "before" it
     * recorded. Otherwise it cannot be approved as it stands (Section 13.3: the approver sees the before and after).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $proposal The proposal.
     * @return bool
     */
    public static function proposal_current(stdClass $contribution, stdClass $proposal): bool {
        if ($proposal->target === self::VOID) {
            return self::void_current($contribution, $proposal);
        }
        $final = self::final_result($contribution, (int)$proposal->userid);
        if (!$final) {
            return false;
        }
        $current = self::current(
            $contribution,
            (int)$proposal->userid,
            (string)$proposal->target,
            (int)$proposal->roundid,
            (int)$proposal->targetref
        );
        $before = $current ? $current->newvalue : self::calculated_value($final, (string)$proposal->target);
        return self::same_value($before, $proposal->oldvalue);
    }

    /**
     * Whether two values of the record are the same: both empty, or numbers equal to the record's five decimals.
     *
     * @param string|float|null $a A value.
     * @param string|float|null $b Another.
     * @return bool
     */
    public static function same_value($a, $b): bool {
        $empty = fn($v) => $v === null || $v === '';
        if ($empty($a) || $empty($b)) {
            return $empty($a) && $empty($b);
        }
        return is_numeric($a) && is_numeric($b) && abs((float)$a - (float)$b) < 0.000005;
    }

    /**
     * A proposal waiting, of the activity.
     *
     * @param stdClass $contribution The activity.
     * @param int $overrideid The proposal.
     * @return stdClass
     * @throws refused When there is no such proposal waiting.
     */
    protected static function waiting(stdClass $contribution, int $overrideid): stdClass {
        global $DB;
        $proposal = $DB->get_record('contribution_override', ['id' => $overrideid, 'contributionid' => $contribution->id,
            'status' => self::PROPOSED]);
        if (!$proposal) {
            throw new refused('err_proposal_notwaiting');
        }
        return $proposal;
    }

    /**
     * Approves a proposal: the change takes effect as if made now, recorded with its proposer and its approver; under
     * the four-eyes rule the proposer cannot approve it. The proposal is read again inside the activity's lock, so two
     * decisions at once never both apply (the review's finding 5), and it is refused when the result no longer has the
     * value the proposal replaces (finding 6): the approver then looks again, and the proposal is rejected or withdrawn.
     *
     * @param stdClass $contribution The activity.
     * @param int $overrideid The proposal.
     * @param int $actorid Who approves.
     * @param int[]|null $allowed The approver's groups when limited to them, or null.
     * @param string $note An optional note of the approver.
     * @return stdClass The row, applied.
     * @throws refused When the proposal is not waiting, is the approver's own under the four-eyes rule, no longer finds
     *     the result it was made against (err_proposal_stale), or cannot apply.
     */
    public static function approve(
        stdClass $contribution,
        int $overrideid,
        int $actorid,
        ?array $allowed,
        string $note = ''
    ): stdClass {
        $row = activity_lock::run($contribution, function () use ($contribution, $overrideid, $actorid, $allowed, $note): stdClass {
            $proposal = self::waiting($contribution, $overrideid);
            if (self::four_eyes() && (int)$proposal->proposedby === $actorid) {
                throw new refused('err_proposal_foureyes');
            }
            if ($proposal->target === self::VOID) {
                return self::approve_void($contribution, $proposal, $actorid, $allowed, trim($note));
            }
            $value = $proposal->newvalue === null ? null : (float)$proposal->newvalue;
            if ($value !== null) {
                self::check_value($contribution, (string)$proposal->target, $value);
            }
            return self::write_locked(
                $contribution,
                (int)$proposal->userid,
                (string)$proposal->target,
                (int)$proposal->roundid,
                (int)$proposal->targetref,
                $value,
                self::check_reason((string)$proposal->reason),
                $actorid,
                $allowed,
                false,
                $proposal,
                null,
                trim($note)
            );
        }, engine::LOCKWAIT);
        if ($row->target === self::VOID) {
            \mod_contribution\local\onbehalf\notices::void_proposal_decided($contribution, $row);
        } else {
            notices::proposal_decided($contribution, $row);
        }
        \mod_contribution\event\override_decided::create_from_row($row, round_manager::get_context($contribution))->trigger();
        return $row;
    }

    /**
     * The body of approve() for a void (inside the activity's lock): the proposal must still find its entry disputed and
     * waiting for it, and the student in the approver's groups; it becomes the row in effect and the void takes effect.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $proposal The proposal, read inside the lock.
     * @param int $actorid Who approves.
     * @param int[]|null $allowed The approver's groups when limited to them, or null.
     * @param string $note The approver's note ('' for none).
     * @return stdClass The row, applied.
     * @throws refused err_proposal_stale, err_groupslimited
     */
    protected static function approve_void(
        stdClass $contribution,
        stdClass $proposal,
        int $actorid,
        ?array $allowed,
        string $note
    ): stdClass {
        global $DB;
        if (!self::void_current($contribution, $proposal)) {
            throw new refused('err_proposal_stale');
        }
        $entry = self::void_entry_of($contribution, $proposal);
        if (!$entry || !\mod_contribution\local\onbehalf\entries::in_groups($contribution, $entry, $allowed)) {
            throw new refused('err_groupslimited');
        }
        $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
        $transaction = $DB->start_delegated_transaction();
        $DB->update_record('contribution_override', (object)['id' => (int)$proposal->id, 'status' => self::APPLIED,
            'decidedby' => $actorid, 'decisionnote' => $note === '' ? null : $note, 'timedecided' => time()]);
        $row = $DB->get_record('contribution_override', ['id' => $proposal->id], '*', MUST_EXIST);
        \mod_contribution\local\onbehalf\entries::apply_void($contribution, $row, $actorid);
        $transaction->allow_commit();
        result_overridden::create_from_row($row, round_manager::get_context($contribution))->trigger();
        return $row;
    }

    /**
     * Rejects a proposal, with a note (required).
     *
     * @param stdClass $contribution The activity.
     * @param int $overrideid The proposal.
     * @param string $note Why.
     * @param int $actorid Who rejects.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass The row.
     * @throws refused When the proposal is not waiting, the note is empty, or the person is outside the groups.
     */
    public static function reject(stdClass $contribution, int $overrideid, string $note, int $actorid, ?array $allowed): stdClass {
        return self::close_proposal($contribution, $overrideid, self::REJECTED, $note, $actorid, $allowed);
    }

    /**
     * Withdraws one's own proposal.
     *
     * @param stdClass $contribution The activity.
     * @param int $overrideid The proposal.
     * @param int $actorid The proposer.
     * @param int[]|null $allowed The proposer's groups when limited to them, or null.
     * @return stdClass The row.
     * @throws refused When the proposal is not waiting or not the person's own.
     */
    public static function withdraw(stdClass $contribution, int $overrideid, int $actorid, ?array $allowed): stdClass {
        return self::close_proposal($contribution, $overrideid, self::WITHDRAWN, '', $actorid, $allowed);
    }

    /**
     * Withdraws a proposal a decision made, when the decision is undone (SPEC 23.8, R1-2): recorded under whoever undoes
     * the decision, with their note, whoever proposed it.
     *
     * @param stdClass $contribution The activity.
     * @param int $overrideid The proposal, one of the decision's.
     * @param int $actorid Who undoes the decision.
     * @param string $note Why.
     * @param int[]|null $allowed Their groups when limited to them, or null.
     * @return stdClass The row.
     * @throws refused When the proposal is not waiting or the person is outside the groups.
     */
    public static function withdraw_for_decision(
        stdClass $contribution,
        int $overrideid,
        int $actorid,
        string $note,
        ?array $allowed
    ): stdClass {
        return self::close_proposal($contribution, $overrideid, self::WITHDRAWN, $note, $actorid, $allowed, true);
    }

    /**
     * Rejects or withdraws a proposal, inside the activity's lock with the proposal read again (the review's finding 5):
     * a proposal approved meanwhile is not rejected afterwards. Closing a proposal changes no result, so it works on an
     * adjudicated result too and never leaves a proposal stranded (finding 4); the teacher's groups still apply.
     *
     * @param stdClass $contribution The activity.
     * @param int $overrideid The proposal.
     * @param string $status REJECTED or WITHDRAWN.
     * @param string $note The note (required to reject).
     * @param int $actorid Who.
     * @param int[]|null $allowed The person's groups when limited to them, or null.
     * @param bool $fordecision True when a decision's undoing withdraws its proposal (withdraw_for_decision()).
     * @return stdClass The row.
     */
    protected static function close_proposal(
        stdClass $contribution,
        int $overrideid,
        string $status,
        string $note,
        int $actorid,
        ?array $allowed,
        bool $fordecision = false
    ): stdClass {
        $note = trim($note);
        if ($status === self::REJECTED && $note === '') {
            throw new refused('err_proposal_note');
        }
        $proposal = activity_lock::run($contribution, function () use (
            $contribution,
            $overrideid,
            $status,
            $note,
            $actorid,
            $allowed,
            $fordecision
        ): stdClass {
            global $DB;
            $proposal = self::waiting($contribution, $overrideid);
            if ($status === self::WITHDRAWN && !$fordecision && (int)$proposal->proposedby !== $actorid) {
                throw new refused('err_proposal_notyours');
            }
            if ($proposal->target === self::VOID) {
                // A void's student is checked by their teams: they may have no result (SPEC 21.10).
                $entry = self::void_entry_of($contribution, $proposal);
                $inside = $entry && \mod_contribution\local\onbehalf\entries::in_groups($contribution, $entry, $allowed);
                if ($allowed !== null && !$inside) {
                    throw new refused('err_groupslimited');
                }
            } else {
                $final = self::final_result($contribution, (int)$proposal->userid);
                if ($allowed !== null && (!$final || !in_array((int)$final->groupid, array_map('intval', $allowed), true))) {
                    throw new refused('err_groupslimited');
                }
            }
            $DB->update_record('contribution_override', (object)['id' => (int)$proposal->id, 'status' => $status,
                'decidedby' => $actorid, 'decisionnote' => $note === '' ? null : $note, 'timedecided' => time()]);
            return $DB->get_record('contribution_override', ['id' => $proposal->id], '*', MUST_EXIST);
        }, engine::LOCKWAIT);
        if ($proposal->target === self::VOID) {
            // The proposer is told while the entry still names the proposal; then the entry stays disputed, without the
            // proposal, for a new decision.
            if ($status === self::REJECTED) {
                \mod_contribution\local\onbehalf\notices::void_proposal_decided($contribution, $proposal);
            }
            \mod_contribution\local\onbehalf\entries::void_not_made($contribution, $proposal);
        } else if ($status === self::REJECTED) {
            notices::proposal_decided($contribution, $proposal);
        }
        // A change an upheld appeal proposed and that is not made: the student is told (the review's finding 2).
        \mod_contribution\local\appeals\notices::change_not_made($contribution, $proposal);
        \mod_contribution\event\override_decided::create_from_row($proposal, round_manager::get_context($contribution))
            ->trigger();
        return $proposal;
    }

    /**
     * Writes an override (or takes one away: value null), supersedes the earlier one, works the team's
     * results out again, marks the result reviewed when it is not released, logs the event and, when the
     * result was already released, tells the person in plain words.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string $target One of TARGETS.
     * @param int $roundid The round (rating left out), or 0.
     * @param int $raterid The rater (rating left out), or 0.
     * @param float|null $value The new value, or null to take the override away.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to record a proposal only (Section 13.3): nothing changes until it is approved.
     * @param string|null $expected The person's factor or grade the caller saw (value_text(), '' for none), or null not
     *     to check (FACTOR and GRADE only).
     * @return stdClass The row written.
     */
    protected static function write(
        stdClass $contribution,
        int $userid,
        string $target,
        int $roundid,
        int $raterid,
        ?float $value,
        string $reason,
        int $actorid,
        ?array $allowed,
        bool $propose = false,
        ?string $expected = null
    ): stdClass {
        $reason = self::check_reason($reason);
        // A proposal is written under the activity's lock too, so an adjudication that waits for proposals never
        // overtakes one being made (the review's finding 4).
        $row = activity_lock::run($contribution, fn(): stdClass => self::write_locked(
            $contribution,
            $userid,
            $target,
            $roundid,
            $raterid,
            $value,
            $reason,
            $actorid,
            $allowed,
            $propose,
            null,
            $expected,
            ''
        ), engine::LOCKWAIT);
        if ($row->status === self::PROPOSED) {
            notices::proposal_made($contribution, $row);
            \mod_contribution\event\override_proposed::create_from_row($row, round_manager::get_context($contribution))
                ->trigger();
        }
        return $row;
    }

    /**
     * The body of write() and approve(), run inside the activity's lock: the result read again, the checks, then a
     * proposal recorded, or the change made (the earlier override superseded, the team's results worked out again,
     * the result marked reviewed when it is not released, the gradebook and the person told after a release, the event).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string $target One of TARGETS.
     * @param int $roundid The round (rating left out), or 0.
     * @param int $raterid The rater (rating left out), or 0.
     * @param float|null $value The new value, or null to take the override away.
     * @param string $reason Why, checked.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $propose True to record a proposal only.
     * @param stdClass|null $proposal The proposal being approved (read inside the lock), which becomes the row in effect.
     * @param string|null $expected The factor or grade the caller saw, or null not to check.
     * @param string $note The approver's note ('' for none).
     * @return stdClass The row written.
     * @throws refused When the result cannot change, no longer has the value the caller saw (err_review_changed) or the
     *     value the proposal replaces (err_proposal_stale), or there is nothing to take away.
     */
    protected static function write_locked(
        stdClass $contribution,
        int $userid,
        string $target,
        int $roundid,
        int $raterid,
        ?float $value,
        string $reason,
        int $actorid,
        ?array $allowed,
        bool $propose,
        ?stdClass $proposal,
        ?string $expected,
        string $note
    ): stdClass {
        global $DB;
        $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
        $final = self::final_result($contribution, $userid);
        if ($error = self::refusal($final, $allowed)) {
            throw new refused($error);
        }
        // The result as the caller saw it (an appeal's decision form, the review's findings 1): a change made meanwhile is
        // never undone silently.
        if (
            $expected !== null && in_array($target, [self::FACTOR, self::GRADE], true)
                && !self::same_value(self::calculated_value($final, $target), $expected)
        ) {
            throw new refused('err_review_changed');
        }
        $current = self::current($contribution, $userid, $target, $roundid, $raterid);
        if ($value === null && !$current) {
            throw new refused('err_review_nooverride');
        }
        $before = $current ? $current->newvalue : self::calculated_value($final, $target);
        // A proposal replaces the value it recorded as "before"; a result changed since is looked at again (finding 6).
        if ($proposal && !self::same_value($before, $proposal->oldvalue)) {
            throw new refused('err_proposal_stale');
        }
        $now = time();
        $withrater = in_array($target, [self::EXCLUDE, self::WEIGHT], true);
        if ($propose) {
            $row = (object)['contributionid' => $contribution->id, 'roundid' => $roundid, 'userid' => $userid,
                'target' => $target, 'targetref' => $withrater ? $raterid : null, 'oldvalue' => $before,
                'newvalue' => $value === null ? null : self::value_text($value), 'reason' => $reason,
                'proposedby' => $actorid, 'status' => self::PROPOSED, 'decidedby' => 0, 'decisionnote' => null,
                'timecreated' => $now, 'timedecided' => 0, 'decisionid' => self::$decisionid];
            $row->id = $DB->insert_record('contribution_override', $row);
            return $row;
        }
        $transaction = $DB->start_delegated_transaction();
        if ($current) {
            $DB->set_field('contribution_override', 'status', self::SUPERSEDED, ['id' => $current->id]);
        }
        $row = (object)['contributionid' => $contribution->id, 'roundid' => $roundid, 'userid' => $userid,
            'target' => $target, 'targetref' => $withrater ? $raterid : null,
            'oldvalue' => $before, 'newvalue' => $value === null ? null : self::value_text($value),
            'reason' => $reason, 'proposedby' => $proposal ? (int)$proposal->proposedby : $actorid,
            'status' => $value === null ? self::REMOVED : self::APPLIED,
            'decidedby' => $actorid, 'decisionnote' => $note === '' ? null : $note,
            'timecreated' => $proposal ? (int)$proposal->timecreated : $now, 'timedecided' => $now,
            'decisionid' => $proposal ? (int)($proposal->decisionid ?? 0) : self::$decisionid];
        if ($proposal) {
            // The proposal becomes the row in effect: one row tells who proposed, who approved and when.
            $row->id = (int)$proposal->id;
            $DB->update_record('contribution_override', $row);
        } else {
            $row->id = $DB->insert_record('contribution_override', $row);
        }
        // A rating of a cross-team round compared across the class moves other teams' review marks too (G2-11).
        $everyone = $roundid && in_array($target, [self::EXCLUDE, self::WEIGHT], true)
            && review_mark::reaches_other_teams($contribution, round_manager::get_round((int)$contribution->id, $roundid));
        if (self::$deferred !== null) {
            // A decision of many rows: the teams are worked out again, and the people told, once at flush().
            self::$deferred['teams'][(int)$final->groupid] = (int)$final->groupid;
            self::$deferred['people'][$userid] = true;
            self::$deferred['all'] = !empty(self::$deferred['all']) || $everyone;
            $transaction->allow_commit();
            result_overridden::create_from_row($row, round_manager::get_context($contribution))->trigger();
            return $row;
        }
        // The team's results (every team's, when the change reaches them) are worked out again now, so the page shows the
        // change at once.
        $done = engine::calculate($contribution, true, $actorid, $everyone ? null : [(int)$final->groupid]);
        $after = self::final_result($contribution, $userid);
        if ($after && $after->state === result_store::CALCULATED) {
            $DB->set_field('contribution_result', 'state', result_store::REVIEWED, ['id' => $after->id]);
        }
        $transaction->allow_commit();
        if ($after && in_array($after->state, [result_store::RELEASED, result_store::ADJUDICATED], true)) {
            gradebook::push($contribution, [$userid]);
            notices::result_changed($contribution, $userid, notices::CHANGED);
        }
        self::tell_others($contribution, $done->changed, [$userid]);
        result_overridden::create_from_row($row, round_manager::get_context($contribution))->trigger();
        return $row;
    }

    /**
     * The people of other teams whose released result a change worked out again (a class pool of review marks, G2-11):
     * their grades sent to the gradebook and each told that the result was worked out again.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $changed The people whose released result changed.
     * @param int[] $done The people already told of the change itself.
     * @return void
     */
    protected static function tell_others(stdClass $contribution, array $changed, array $done): void {
        $others = array_values(array_diff(array_map('intval', $changed), array_map('intval', $done)));
        if ($others) {
            gradebook::push($contribution, $others);
            engine::notify_changed($contribution, $others);
        }
    }

    /**
     * The override in effect for a target of a person's result, or null.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string $target The target.
     * @param int $roundid The round (rating left out), or 0.
     * @param int $raterid The rater (rating left out), or 0.
     * @return stdClass|null
     */
    protected static function current(stdClass $contribution, int $userid, string $target, int $roundid, int $raterid): ?stdClass {
        global $DB;
        $key = ['contributionid' => $contribution->id, 'userid' => $userid, 'target' => $target, 'roundid' => $roundid,
            'status' => self::APPLIED];
        $current = null;
        foreach ($DB->get_records('contribution_override', $key, 'id') as $row) {
            if (!in_array($target, [self::EXCLUDE, self::WEIGHT], true) || (int)$row->targetref === $raterid) {
                $current = $row;
            }
        }
        return $current;
    }

    /**
     * The value a target had from the calculation, as text for the record: the factor or grade of the
     * final result, or "0" for a rating that was counted.
     *
     * @param stdClass $final The final result.
     * @param string $target The target.
     * @return string|null
     */
    protected static function calculated_value(stdClass $final, string $target): ?string {
        if ($target === self::FACTOR) {
            return $final->factor === null ? null : self::value_text((float)$final->factor);
        }
        if ($target === self::GRADE) {
            return $final->grade === null ? null : self::value_text((float)$final->grade);
        }
        // A rating at its full weight; a factor from the rounds; a rating counted.
        return $target === self::WEIGHT ? '1' : '0';
    }

    /**
     * A value as stored in the record: up to five decimals, no trailing zeros.
     *
     * @param float $value The value.
     * @return string
     */
    public static function value_text(float $value): string {
        $text = rtrim(rtrim(sprintf('%.5F', $value), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    /**
     * Marks results as reviewed: one person's, or every calculated result the caller may see (a teacher
     * looked at the result and its flags and accepts it as it is). Only results not yet released.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person, or 0 for every calculated result.
     * @param string $note An optional note.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return int How many results were marked.
     * @throws refused When the one person's result is not calculated or not in the caller's groups.
     */
    public static function mark_reviewed(
        stdClass $contribution,
        int $userid,
        string $note,
        int $actorid,
        ?array $allowed = null
    ): int {
        global $DB;
        $params = ['contributionid' => $contribution->id, 'roundid' => 0, 'criterionid' => 0,
            'state' => result_store::CALCULATED];
        if ($userid) {
            $params['userid'] = $userid;
        }
        $finals = $DB->get_records('contribution_result', $params, 'userid');
        if ($allowed !== null) {
            $mine = array_flip(array_map('intval', $allowed));
            $finals = array_filter($finals, fn($r) => isset($mine[(int)$r->groupid]));
        }
        if ($userid && !$finals) {
            $final = self::final_result($contribution, $userid);
            throw new refused($final && $final->state !== result_store::CALCULATED ? 'err_review_notcalculated'
                : ($final ? 'err_groupslimited' : 'err_review_noresult'));
        }
        $context = round_manager::get_context($contribution);
        $now = time();
        $note = trim($note);
        foreach ($finals as $final) {
            $DB->set_field('contribution_result', 'state', result_store::REVIEWED, ['id' => $final->id]);
            $row = (object)['contributionid' => $contribution->id, 'roundid' => 0, 'userid' => (int)$final->userid,
                'target' => self::REVIEW, 'targetref' => null, 'oldvalue' => result_store::CALCULATED,
                'newvalue' => result_store::REVIEWED, 'reason' => $note === '' ? null : $note, 'proposedby' => $actorid,
                'status' => self::APPLIED, 'decidedby' => $actorid, 'decisionnote' => null, 'timecreated' => $now,
                'timedecided' => $now];
            $row->id = $DB->insert_record('contribution_override', $row);
            result_reviewed::create_from_row($row, $context)->trigger();
        }
        return count($finals);
    }

    /**
     * The record of a person's result, newest first by the time each row took effect (when it was decided, or made
     * while it waits): every override, its removal, the proposals and what became of them, and the steps of the mark's
     * life (reviewed, adjudicated, reopened). An approved proposal sits where it took effect, not where it was proposed
     * (the review's finding 7).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass[] The rows.
     */
    public static function history(stdClass $contribution, int $userid): array {
        global $DB;
        return array_values($DB->get_records_select(
            'contribution_override',
            'contributionid = :c AND userid = :u',
            ['c' => $contribution->id, 'u' => $userid],
            'CASE WHEN timedecided > 0 THEN timedecided ELSE timecreated END DESC, id DESC'
        ));
    }

    /**
     * When a row of the record took effect: its decision, or when it was made while it waits.
     *
     * @param stdClass $row The row.
     * @return int
     */
    public static function time_of(stdClass $row): int {
        return (int)$row->timedecided > 0 ? (int)$row->timedecided : (int)$row->timecreated;
    }

    /**
     * Deletes an activity's record of overrides for some people, or for everyone (course reset, privacy).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $userids The people, or null for everyone.
     * @return void
     */
    public static function delete(stdClass $contribution, ?array $userids = null): void {
        global $DB;
        if ($userids === null) {
            $DB->delete_records('contribution_override', ['contributionid' => $contribution->id]);
            return;
        }
        if ($userids) {
            [$in, $params] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED);
            $params['c'] = $contribution->id;
            $DB->delete_records_select('contribution_override', "contributionid = :c AND userid $in", $params);
        }
    }

    /**
     * The words of a record row for people: what changed, on which round, before and after.
     *
     * @param stdClass $row The row.
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param bool $withrater True to say which rating was left out (staff): the rater's name, or in a round
     *     anonymous to everyone their number ("Rater 2"), whatever the caller asks (audit item #11); never for the
     *     person rated.
     * @return string
     */
    public static function describe(stdClass $row, stdClass $contribution, context_module $context, bool $withrater): string {
        global $DB;
        $number = fn($value) => $value === null || $value === '' ? '-' : format_float((float)$value, 2);
        switch ($row->target) {
            case self::FACTOR:
            case self::GRADE:
                $removal = $row->status === self::REMOVED || ($row->newvalue === null
                    && in_array($row->status, [self::PROPOSED, self::REJECTED, self::WITHDRAWN], true));
                $key = 'review_did_' . $row->target . ($removal ? '_removed' : '');
                return get_string($key, 'mod_contribution', (object)['before' => $number($row->oldvalue),
                    'after' => $number($row->newvalue)]);
            case self::EXCLUDE:
                $round = $DB->get_record('contribution_round', ['id' => $row->roundid]);
                $a = (object)['round' => $round ? format_string((string)$round->name, true, ['context' => $context]) : '-',
                    'rater' => ''];
                if ($withrater) {
                    $a->rater = $round ? details::rater_label($round, (int)$row->userid, (int)$row->targetref) : '-';
                }
                $key = 'review_did_exclude' . ($row->newvalue === null ? '_include' : '') . ($withrater ? '_staff' : '');
                return get_string($key, 'mod_contribution', $a);
            case self::WEIGHT:
                // Less weight for one rating (SPEC 23.8): said as the exclusion is, with the weight.
                $round = $DB->get_record('contribution_round', ['id' => $row->roundid]);
                $a = (object)['round' => $round ? format_string((string)$round->name, true, ['context' => $context]) : '-',
                    'rater' => '', 'weight' => $number($row->newvalue)];
                if ($withrater) {
                    $a->rater = $round ? details::rater_label($round, (int)$row->userid, (int)$row->targetref) : '-';
                }
                $key = 'review_did_raterweight' . ($row->newvalue === null ? '_full' : '') . ($withrater ? '_staff' : '');
                return get_string($key, 'mod_contribution', $a);
            case self::REVIEWFACTOR:
                return get_string('review_did_reviewfactor' . ($row->newvalue === null ? '_removed' : ''), 'mod_contribution');
            case self::VOID:
                // The entry made on the student's behalf (SPEC 21.10): the ratings of a round, or the statement (round 0).
                $what = \mod_contribution\local\onbehalf\entries::what_text((object)['roundid' => (int)$row->roundid,
                    'kind' => (int)$row->roundid ? \mod_contribution\local\onbehalf\entries::RATING
                        : \mod_contribution\local\onbehalf\entries::STATEMENT], $context);
                return get_string('review_did_voidentry', 'mod_contribution', $what);
            default:
                return get_string('review_did_' . $row->target, 'mod_contribution');
        }
    }
}
