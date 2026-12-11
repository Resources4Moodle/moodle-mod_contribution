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

namespace mod_contribution\local\participation;

use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\snapshot;
use stdClass;

/**
 * A rater's status in a round (Section 9.1).
 *
 * | status | when |
 * |---|---|
 * | notrequired | no required pairs, not taking part in the round's snapshot, or blocked by a dependency |
 * | notstarted | pairs to rate, nothing saved yet |
 * | draft | saved, not submitted |
 * | submitted | submitted on or before the person's own due date |
 * | late | submitted after the due date and before the cut-off |
 * | lowquality | submitted, the quality check failed and the round does more than flag it |
 * | missed | not submitted by the person's own cut-off |
 * | excused | an approved excusal: overrides every other status |
 *
 * The status a rater's submission row holds says what happened with their ratings (contribution_submission.
 * status): it is set when they save or submit, and by the scheduled task close_rounds once their cut-off
 * has passed. An excused rater who submitted keeps "submitted" (or "late") there, so their ratings count,
 * while their effective status is "excused" (no penalty, every gate open). A submission made before a
 * dependency block applies stays a submission (DECISIONS M5-04).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status {
    /** @var string Nothing to rate, not taking part, or blocked by a dependency. */
    const NOTREQUIRED = 'notrequired';
    /** @var string Pairs to rate, nothing saved yet. */
    const NOTSTARTED = 'notstarted';
    /** @var string Saved, not submitted. */
    const DRAFT = 'draft';
    /** @var string Submitted on or before the person's due date. */
    const SUBMITTED = 'submitted';
    /** @var string Submitted after the due date, before the cut-off. */
    const LATE = 'late';
    /** @var string Submitted, but the quality check failed and the round does more than flag it. */
    const LOWQUALITY = 'lowquality';
    /** @var string Not submitted by the person's cut-off. */
    const MISSED = 'missed';
    /** @var string An approved excusal. */
    const EXCUSED = 'excused';

    /** @var string[] Every status, in the order of Section 9.1. */
    const ALL = [self::NOTREQUIRED, self::NOTSTARTED, self::DRAFT, self::SUBMITTED, self::LATE, self::LOWQUALITY,
        self::MISSED, self::EXCUSED];

    /** @var string[] The statuses that open the gates (Section 9.3). */
    const GATES_OPEN = [self::SUBMITTED, self::LATE, self::EXCUSED, self::NOTREQUIRED];

    /** @var string[] The statuses of a submission that was made. */
    const SUBMITTEDLIKE = [self::SUBMITTED, self::LATE, self::LOWQUALITY];

    /** @var string[] The statuses of someone who has not submitted yet and may still. */
    const PENDING = [self::NOTSTARTED, self::DRAFT];

    /**
     * Whether a status means the rater did their part: submitted, late, excused, or low quality when the
     * round only takes off a partial penalty (with "treat as missed" it counts as missed). The
     * completion rules, the formula's done_X and the missing raters follow it.
     *
     * @param string $status The effective status.
     * @param stdClass $round The round (its quality mode).
     * @return bool
     */
    public static function is_done(string $status, stdClass $round): bool {
        if ($status === self::LOWQUALITY) {
            return ($round->qualitymode ?? 'flag') === 'partial';
        }
        return in_array($status, [self::SUBMITTED, self::LATE, self::EXCUSED], true);
    }

    /**
     * Whether the ratings of a submission with this stored status count in the calculation: submitted,
     * late, or low quality when the round only takes off a partial penalty.
     *
     * @param string $stored The status the submission row holds.
     * @param stdClass $round The round.
     * @return bool
     */
    public static function ratings_count(string $stored, stdClass $round): bool {
        if ($stored === self::LOWQUALITY) {
            return ($round->qualitymode ?? 'flag') === 'partial';
        }
        return in_array($stored, [self::SUBMITTED, self::LATE], true);
    }

    /**
     * Whether a status counts as missed for penalties and dependencies: missed, or low quality treated as missed.
     *
     * @param string $status The effective status.
     * @param stdClass $round The round.
     * @return bool
     */
    public static function counts_as_missed(string $status, stdClass $round): bool {
        return $status === self::MISSED || ($status === self::LOWQUALITY && ($round->qualitymode ?? '') === 'asmissed');
    }

    /**
     * The effective status of one rater, from what is known of them.
     *
     * @param bool $required Whether they must rate in the round (active in its snapshot, with required pairs).
     * @param string|null $stored The status their submission row holds, or null without one.
     * @param stdClass $dates Their dates (dates::for_user()).
     * @param bool $blocked Whether a dependency blocks them from the round.
     * @param int $now The time.
     * @param bool $finished Whether the round has finished (closed, in review or released): then only a person whose
     *     own extended cut-off is still to come may yet submit.
     * @return string
     */
    public static function compute(
        bool $required,
        ?string $stored,
        stdClass $dates,
        bool $blocked,
        int $now,
        bool $finished = false
    ): string {
        if (!$required) {
            return self::NOTREQUIRED;
        }
        if ($dates->excused) {
            return self::EXCUSED;
        }
        if (in_array($stored, self::SUBMITTEDLIKE, true)) {
            return $stored;
        }
        if ($blocked) {
            return self::NOTREQUIRED;
        }
        if ($finished && $stored === self::NOTREQUIRED && empty($dates->extended)) {
            // Blocked while the round ran: when the block lifts after it finished (the earlier round disabled, say),
            // the person stays not required, never missed (audit item #18).
            return self::NOTREQUIRED;
        }
        // In a finished round only a person whose own cut-off is later than the round's (an override, an extension) and
        // still to come may yet submit. A finished round's dates cannot move any more (SPEC 22.5, F-2), so the round's
        // own cut-off has passed and nobody with a cut-off still to come is missed.
        $stillopen = !$finished || (!empty($dates->extended) && $now <= (int)$dates->cutoff);
        if ($now > (int)$dates->cutoff || !$stillopen) {
            return self::MISSED;
        }
        return $stored === self::DRAFT ? self::DRAFT : self::NOTSTARTED;
    }

    /**
     * What a round needs to know of its raters: who must rate, their team and lead flag, their submission,
     * dates, blocks and statuses. One set of queries for the whole round (or the people given).
     *
     * @param stdClass $round The round.
     * @param int[]|null $userids Only these raters, or null for everyone with pairs.
     * @param int|null $now The time.
     * @return stdClass[] userid => {userid, groupid, islead, required (int: required pairs), status, stored,
     *     submissionid, lateminutes, timesubmitted, qualityflags (string[]), dates, blocked (int: the earlier round
     *     or 0), hidesresults (int: the earlier round or 0), deppenalties (dependencies::for_raters()), rated (int:
     *     pairs and criteria given in a draft or submission), items (int: pairs and criteria required)}
     */
    public static function for_round(stdClass $round, ?array $userids = null, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        if (!lifecycle::is_locked($round)) {
            return [];
        }
        $params = ['roundid' => $round->id];
        $where = '';
        if ($userids !== null) {
            if (!$userids) {
                return [];
            }
            [$insql, $inparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED);
            $where = " AND a.raterid $insql";
            $params += $inparams;
        }
        $pairs = $DB->get_records_sql(
            "SELECT a.raterid, SUM(CASE WHEN a.optional = 0 THEN 1 ELSE 0 END) AS required, COUNT(1) AS pairs
               FROM {contribution_allocation} a
              WHERE a.roundid = :roundid $where
           GROUP BY a.raterid",
            $params
        );
        if (!$pairs) {
            return [];
        }
        $raterids = array_map('intval', array_keys($pairs));
        [$insql, $inparams] = $DB->get_in_or_equal($raterids, SQL_PARAMS_NAMED);
        $snap = [];
        $rs = $DB->get_recordset_select(
            'contribution_snapshot',
            "roundid = :roundid AND userid $insql",
            ['roundid' => $round->id] + $inparams,
            'id',
            'id, userid, groupid, islead, israter, state'
        );
        foreach ($rs as $row) {
            $userid = (int)$row->userid;
            // A person in a team takes the row of their team; a rater from outside the teams has group 0.
            if (!isset($snap[$userid]) || (int)$row->groupid) {
                $snap[$userid] = $row;
            }
        }
        $rs->close();
        $subs = $DB->get_records_select(
            'contribution_submission',
            "roundid = :roundid AND raterid $insql",
            ['roundid' => $round->id] + $inparams,
            '',
            'raterid, id, status, lateminutes, timesubmitted, qualityflags'
        );
        $criteria = max(1, (int)$DB->count_records('contribution_criteria', ['roundid' => $round->id]));
        $method = \mod_contribution\rank\registry::exists((string)$round->rankmethod)
            ? \mod_contribution\rank\registry::get_method((string)$round->rankmethod) : null;
        $percriterion = $method && $method->uses_criteria() ? $criteria : 1;
        // How much of the list a draft or submission holds (the proportional missed penalty): a value per criterion,
        // and a "couldn't observe" mark, stored once for the person, for every criterion (audit item #7).
        $given = [];
        $rs = $DB->get_recordset_sql(
            "SELECT s.raterid,
                    SUM(CASE WHEN rt.notobserved = 1 THEN 0 WHEN rt.value IS NOT NULL THEN 1 ELSE 0 END) AS valued,
                    SUM(CASE WHEN rt.notobserved = 1 THEN 1 ELSE 0 END) AS marked
               FROM {contribution_submission} s
               JOIN {contribution_rating} rt ON rt.submissionid = s.id
               JOIN {contribution_allocation} a ON a.id = rt.allocationid AND a.optional = 0
              WHERE s.roundid = :roundid AND s.raterid $insql
           GROUP BY s.raterid",
            ['roundid' => $round->id] + $inparams
        );
        foreach ($rs as $row) {
            $given[(int)$row->raterid] = (int)$row->valued + (int)$row->marked * $percriterion;
        }
        $rs->close();
        $groupof = [];
        foreach ($snap as $userid => $row) {
            $groupof[$userid] = (int)$row->groupid;
        }
        $dates = dates::for_round($round, $groupof);
        $deps = dependencies::for_raters($round, $raterids, $now);
        $finished = \mod_contribution\local\calculation\engine::finished($round);

        $out = [];
        foreach ($pairs as $raterid => $count) {
            $userid = (int)$raterid;
            $row = $snap[$userid] ?? null;
            $active = $row && $row->state === snapshot::ACTIVE && !empty($row->israter);
            $required = $active ? (int)$count->required : 0;
            $sub = $subs[$userid] ?? null;
            $mine = dates::pick($dates, $userid);
            $blocked = (int)($deps[$userid]->blocked ?? 0);
            $stored = $sub ? (string)$sub->status : null;
            $out[$userid] = (object)[
                'userid' => $userid,
                'groupid' => $row ? (int)$row->groupid : 0,
                'islead' => $row && !empty($row->islead),
                'required' => $required,
                'status' => self::compute($required > 0, $stored, $mine, (bool)$blocked, $now, $finished),
                'stored' => $stored,
                'submissionid' => $sub ? (int)$sub->id : 0,
                'lateminutes' => $sub ? (int)$sub->lateminutes : 0,
                'timesubmitted' => $sub ? (int)$sub->timesubmitted : 0,
                'qualityflags' => $sub ? quality::decode($sub->qualityflags ?? null) : [],
                'dates' => $mine,
                'blocked' => $blocked,
                'hidesresults' => (int)($deps[$userid]->hidesresults ?? 0),
                'deppenalties' => $deps[$userid]->penalties ?? [],
                'rated' => (int)($given[$userid] ?? 0),
                'items' => $required * $percriterion,
            ];
        }
        return $out;
    }

    /**
     * One rater's information in a round, as for_round() gives it, or null when they have no pairs.
     *
     * @param stdClass $round The round.
     * @param int $userid The rater.
     * @param int|null $now The time.
     * @return stdClass|null
     */
    public static function for_user(stdClass $round, int $userid, ?int $now = null): ?stdClass {
        return self::for_round($round, [$userid], $now)[$userid] ?? null;
    }

    /**
     * Brings the stored statuses of a round in step with the effective ones: missed once a person's own
     * cut-off has passed, excused when an approved excusal excuses them, not required when a dependency
     * blocks them, and back to not started (or draft, when they saved ratings) when none of these holds any
     * more (an excusal revoked, an extension granted). Submissions are never changed.
     *
     * @param stdClass $round The round.
     * @param int[]|null $userids Only these raters, or null for everyone.
     * @param int|null $now The time.
     * @return string[] userid => the status written, for the raters whose stored status changed.
     */
    public static function refresh(stdClass $round, ?array $userids = null, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();
        $changed = [];
        foreach (self::for_round($round, $userids, $now) as $userid => $info) {
            if (in_array($info->stored, self::SUBMITTEDLIKE, true)) {
                // A submission is never changed here.
                continue;
            }
            $written = in_array($info->status, [self::MISSED, self::EXCUSED], true)
                || ($info->status === self::NOTREQUIRED && ($info->blocked || $info->stored === self::NOTREQUIRED));
            if ($written) {
                $want = $info->status;
            } else if ($info->stored === null) {
                // Pending, or with nothing to rate: a rater who never opened the page keeps having no row.
                continue;
            } else {
                $want = $info->rated ? self::DRAFT : self::NOTSTARTED;
            }
            if ($want === $info->stored) {
                continue;
            }
            if ($info->submissionid) {
                $DB->update_record('contribution_submission', (object)['id' => $info->submissionid, 'status' => $want,
                    'timemodified' => $now]);
            } else {
                $DB->insert_record('contribution_submission', (object)['roundid' => $round->id, 'raterid' => $userid,
                    'status' => $want, 'timefirstview' => 0, 'timemodified' => $now]);
            }
            $changed[$userid] = $want;
        }
        return $changed;
    }
}
