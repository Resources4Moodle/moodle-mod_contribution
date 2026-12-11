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

namespace mod_contribution\local\round;

use context_module;
use mod_contribution\event\allocation_generated;
use mod_contribution\event\round_status_changed;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;
use mod_contribution\local\rules\allocator;
use mod_contribution\local\rules\membership;
use mod_contribution\local\rules\validator;
use mod_contribution\local\rules\warning;
use mod_contribution\local\table_statistics;
use moodle_exception;
use stdClass;

/**
 * The life of a round (Section 6.2): draft, scheduled, open, closed, review, released.
 *
 * A round is scheduled when it is enabled with valid dates and at least one rule, and a draft otherwise;
 * "Open now" takes the membership snapshot, runs the allocator, gives aliases and freezes the allocation;
 * "Close now" and "Reopen" move between open and closed, and the scheduled task close_rounds closes a
 * round once its cut-off has passed (M5). The scheduled task open_rounds opens a scheduled round when its
 * trigger comes: its opening date, the closing of the round it follows, or the due date of its assignment
 * (brought forward from M7 by DECISIONS M5.1-06). No round opens after its cut-off.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lifecycle {
    /** @var string Being configured, not visible to students. */
    const DRAFT = 'draft';
    /** @var string Saved with valid dates and rules. */
    const SCHEDULED = 'scheduled';
    /** @var string Open for rating; allocation frozen. */
    const OPEN = 'open';
    /** @var string Past its cut-off. */
    const CLOSED = 'closed';
    /** @var string Results being reviewed. */
    const REVIEW = 'review';
    /** @var string Results released. */
    const RELEASED = 'released';

    /** @var string[] Every status, in order. */
    const STATUSES = [self::DRAFT, self::SCHEDULED, self::OPEN, self::CLOSED, self::REVIEW, self::RELEASED];

    /**
     * Whether a round has opened (and so its rules and opening are locked).
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function is_locked(stdClass $round): bool {
        return !in_array($round->status, [self::DRAFT, self::SCHEDULED], true);
    }

    /**
     * Whether a round is complete enough to be scheduled: enabled, with valid dates and a rule that adds pairs.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function is_ready(stdClass $round): bool {
        if (empty($round->enabled) || empty($round->timedue) || empty($round->timecutoff)) {
            return false;
        }
        if ((int)$round->timecutoff < (int)$round->timedue) {
            return false;
        }
        if ($round->opentrigger === 'date' && (empty($round->timeopen) || (int)$round->timedue <= (int)$round->timeopen)) {
            return false;
        }
        foreach (round_manager::get_rules((int)$round->id) as $rule) {
            if ($rule->adds_pairs()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sets a round that has not opened to scheduled or draft, as its settings allow.
     *
     * @param stdClass $round The round; its status is updated in place too.
     * @return string The status.
     */
    public static function refresh_planned_status(stdClass $round): string {
        global $DB;
        if (self::is_locked($round)) {
            return $round->status;
        }
        $status = self::is_ready($round) ? self::SCHEDULED : self::DRAFT;
        if ($status !== $round->status) {
            $DB->set_field('contribution_round', 'status', $status, ['id' => $round->id]);
            $round->status = $status;
        }
        return $status;
    }

    /**
     * Checks a round's allocation as it would be made now.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @return array [allocation, warning[], membership]
     */
    public static function preview(stdClass $contribution, stdClass $round, context_module $context): array {
        $type = round_manager::get_type($round->roundtype);
        $membership = membership::current($contribution, $round, $context);
        $rules = round_manager::get_rules((int)$round->id);
        $allocation = (new allocator($membership, $type))->allocate($rules);
        $warnings = validator::check($allocation, $type, $rules);
        return [$allocation, $warnings, $membership];
    }

    /**
     * Opens a round now: snapshot, allocation, aliases, frozen (Section 6.2, step 3).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (draft or scheduled).
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool $early Whether the scheduled task opens it before its own opening date, for an override's earlier
     *     opening (SPEC 22.3 (a)): its opening date then stays, so everyone else still opens at it (DECISIONS R103-06).
     * @return stdClass The round, open.
     * @throws moodle_exception When the round cannot open: wrong status, not ready or a blocking warning.
     */
    public static function open(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        ?array $allowed = null,
        bool $early = false
    ): stdClass {
        // A change to every team: a caller limited to some groups cannot make it (review pass 2, W1).
        group_access::require_whole($allowed);
        return activity_lock::run($contribution, function () use ($contribution, $round, $context, $early): stdClass {
            global $DB;
            // Another request may have changed the round while this one waited: decide on the stored round.
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if (self::is_locked($round)) {
                throw new refused('err_cannotopen_status');
            }
            if (!self::is_ready($round)) {
                throw new refused('err_cannotopen_notready');
            }
            if ((int)$round->timecutoff <= time()) {
                // Opened after its cut-off, everyone would be missed at once and the round closed within minutes
                // (audit item #54): the dates come first.
                throw new refused('err_cannotopen_cutoff');
            }
            [$allocation, $warnings, $membership] = self::preview($contribution, $round, $context);
            if (warning::any_blocking($warnings)) {
                throw new refused('err_cannotopen_blocking');
            }

            $now = time();
            $oldstatus = $round->status;
            $update = (object)[
                'id' => $round->id,
                'status' => self::OPEN,
                'allocationfrozen' => 1,
                'snapshottime' => $now,
                'snapshotack' => null,
                'timemodified' => $now,
            ];
            if (!($early && $round->opentrigger === 'date') && ($round->opentrigger !== 'date' || (int)$round->timeopen > $now)) {
                // Opened by hand: it opened now.
                $update->opentrigger = 'date';
                $update->opentriggerref = 0;
                $update->timeopen = $now;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                snapshot::take($round, $membership, $allocation, round_manager::get_type($round->roundtype));
                allocation_store::save($round, $allocation);
                // From now on the pages read the frozen pairs: the stored preview goes (D21).
                preview_store::delete($round);
                $DB->update_record('contribution_round', $update);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            // A large round's pairs and snapshot: the tables of the allocation page are planned on them next.
            table_statistics::refresh(['contribution_snapshot', 'contribution_allocation'], $allocation->count());

            $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
            // Blocking by a dependency is checked when the round opens (Section 6.4): blocked raters are not required.
            \mod_contribution\local\participation\status::refresh($round);
            round_status_changed::create_from_round($round, $context, ['from' => $oldstatus, 'to' => self::OPEN])->trigger();
            allocation_generated::create_from_round($round, $context, ['pairs' => $allocation->count()])->trigger();
            // Who must submit what has changed: the completion states follow (Section 15.1).
            \mod_contribution\local\completion_rules::queue($contribution);
            // Opened by hand, the round opened now: its calendar follows (Section 15.3).
            \mod_contribution\local\calendar::refresh($contribution);
            return $round;
        });
    }

    /**
     * Whether a scheduled round opens before its own opening date because an override's opening has come (SPEC 22.3 (a)):
     * a round that opens on a date opens as a whole at the earliest opening of the round and of its overrides.
     *
     * @param stdClass $round The round.
     * @param int $now The time.
     * @return bool
     */
    public static function opens_early(stdClass $round, int $now): bool {
        if ((string)$round->opentrigger !== 'date' || (int)$round->timeopen <= $now) {
            return false;
        }
        $earliest = \mod_contribution\local\participation\date_overrides::earliest_open($round);
        return $earliest > 0 && $earliest <= $now;
    }

    /**
     * Whether a scheduled round's trigger has come (DECISIONS M5.1-06): its opening date has passed (or an override's
     * earlier opening, SPEC 22.3 (a)), the round it follows has closed (or is in review or released), or the due date of
     * its assignment has passed. For the last two an override's opening can only delay a student.
     *
     * @param stdClass $round The round.
     * @param int $now The time.
     * @return bool
     */
    public static function trigger_due(stdClass $round, int $now): bool {
        global $DB;
        switch ((string)$round->opentrigger) {
            case 'afterround':
                $earlier = $DB->get_record('contribution_round', ['id' => (int)$round->opentriggerref,
                    'contributionid' => $round->contributionid]);
                return $earlier && in_array($earlier->status, [self::CLOSED, self::REVIEW, self::RELEASED], true);
            case 'aftercmdue':
                $cm = get_coursemodule_from_id('assign', (int)$round->opentriggerref);
                if (!$cm) {
                    return false;
                }
                $due = (int)$DB->get_field('assign', 'duedate', ['id' => $cm->instance]);
                return $due > 0 && $due <= $now;
            default:
                return ((int)$round->timeopen > 0 && (int)$round->timeopen <= $now) || self::opens_early($round, $now);
        }
    }

    /**
     * Opens every scheduled round whose trigger has come (the scheduled task open_rounds, DECISIONS M5.1-06), as
     * "Open now" does. A round that cannot open (not ready, a blocking check, its cut-off passed) stays scheduled;
     * its teachers' next step says what to do. Each round is handled on its own (QA-07): any other failure is written
     * to the task's output and counted, and the run goes on. A round of an activity hidden from students stays
     * scheduled until the activity is shown (QA-12), counted as hidden; "Open now" by a teacher still opens it.
     *
     * @param int|null $now The time.
     * @return stdClass {opened, refused, failed, hidden}
     */
    public static function open_due(?int $now = null): stdClass {
        global $DB;
        $now = $now ?? time();
        $out = (object)['opened' => 0, 'refused' => 0, 'failed' => 0, 'hidden' => 0];
        $outer = \mod_contribution\local\task_failure::outer();
        $rounds = $DB->get_records(
            'contribution_round',
            ['status' => self::SCHEDULED, 'enabled' => 1],
            'contributionid, sortorder, id'
        );
        foreach ($rounds as $round) {
            try {
                if (!self::trigger_due($round, $now)) {
                    continue;
                }
                $contribution = $DB->get_record('contribution', ['id' => $round->contributionid]);
                if (!$contribution) {
                    continue;
                }
                if (self::hidden_from_students($contribution)) {
                    // Nobody could rate, nobody would be reminded, everyone would be missed: it waits (QA-12).
                    $out->hidden++;
                    continue;
                }
                self::open($contribution, $round, round_manager::get_context($contribution), null, self::opens_early($round, $now));
                $out->opened++;
            } catch (refused $e) {
                $out->refused++;
            } catch (\Throwable $e) {
                \mod_contribution\local\task_failure::report($e, (int)$round->contributionid, (int)$round->id, $outer);
                $out->failed++;
            }
        }
        return $out;
    }

    /**
     * Whether an activity is hidden from students (QA-12): its course module is hidden, or its section is hidden and
     * the activity is not made available there. An activity available but not shown on the course page (stealth) is
     * not hidden: students reach it by its link.
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    public static function hidden_from_students(stdClass $contribution): bool {
        $cm = get_fast_modinfo((int)$contribution->course)->get_instances_of('contribution')[(int)$contribution->id] ?? null;
        if (!$cm) {
            return false;
        }
        if (!$cm->visible) {
            return true;
        }
        $section = $cm->get_section_info();
        return $section && !$section->visible && !$cm->is_stealth();
    }

    /**
     * How many people keep a cut-off of their own later than a time (an override's or an extension's): what "Close now"
     * leaves open for them, as quiz leaves a user override's later closing (G-2, R103-B-18).
     *
     * @param stdClass $round The round.
     * @param int $now The time.
     * @return int
     */
    public static function own_later_cutoffs(stdClass $round, int $now): int {
        $count = 0;
        $all = \mod_contribution\local\participation\dates::for_round($round);
        foreach ($all as $userid => $dates) {
            // A cut-off of their own (not the round's), still to come.
            if ($userid && !$dates->excused && (int)$dates->cutoff > $now && (int)$dates->cutoff !== (int)$all[0]->cutoff) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Closes an open round now: its due date and cut-off move to now if they were later. A person's own later cut-off
     * (an override's or an extension's) still holds, as quiz's user overrides do (G-2, R103-B-18).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (open).
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return stdClass The round, closed.
     * @throws moodle_exception When the round is not open.
     */
    public static function close(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        ?array $allowed = null
    ): stdClass {
        // A change to every team: a caller limited to some groups cannot make it (review pass 2, W1).
        group_access::require_whole($allowed);
        return activity_lock::run($contribution, function () use ($contribution, $round, $context): stdClass {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if ($round->status !== self::OPEN) {
                throw new refused('err_cannotclose');
            }
            $now = time();
            $DB->update_record('contribution_round', (object)[
                'id' => $round->id,
                'status' => self::CLOSED,
                'timedue' => min((int)$round->timedue, $now),
                'timecutoff' => min((int)$round->timecutoff, $now),
                'timemodified' => $now,
            ]);
            $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
            round_status_changed::create_from_round($round, $context, ['from' => self::OPEN, 'to' => self::CLOSED])->trigger();
            // At the cut-off (Sections 6.2, 9.1): raters past theirs who did not submit are missed, the quality check
            // runs, dependent rounds follow, teachers hear of leads who missed.
            \mod_contribution\local\participation\closing::after_close($contribution, $round);
            // The round's results are worked out at close (Section 10.6), and its integrity checks run (Section 11).
            \mod_contribution\task\calculate_activity::queue((int)$contribution->id);
            \mod_contribution\task\run_integrity_checks::queue((int)$round->id);
            // Missed and late statuses are known now: the completion states follow (Section 15.1); the due date and the
            // cut-off moved to now in the calendar (15.3).
            \mod_contribution\local\completion_rules::queue($contribution);
            \mod_contribution\local\calendar::refresh($contribution);
            return $round;
        });
    }

    /**
     * Why a closed round cannot be opened again with these dates, or null (SPEC 22.4, DT-4): the checks of the round
     * dialogue for an opened round (the due date and the cut-off only later than stored, the cut-off not before the due
     * date, not after the final release date) and one more, the cut-off still to come (DECISIONS R103-08).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (closed).
     * @param int $timedue The new due date.
     * @param int $timecutoff The new cut-off.
     * @param int|null $now The time.
     * @return string|null The reason, in words.
     */
    public static function reopen_refusal(
        stdClass $contribution,
        stdClass $round,
        int $timedue,
        int $timecutoff,
        ?int $now = null
    ): ?string {
        $now = $now ?? time();
        if ($timecutoff <= $now) {
            return get_string('err_reopen_cutoffpast', 'mod_contribution');
        }
        // Checked as the round will be, open again: its dates may move (only later), as a finished round's may not.
        $asopen = clone $round;
        $asopen->status = self::OPEN;
        $asopen->timeopen = self::reopen_opening($round, $timedue);
        $errors = round_manager::validate(
            $contribution,
            round_manager::get_type($round->roundtype),
            ['timedue' => $timedue, 'timecutoff' => $timecutoff],
            $asopen
        );
        $errors = array_intersect_key($errors, ['timedue' => true, 'timecutoff' => true, 'timerelease' => true]);
        return $errors ? implode(' ', $errors) : null;
    }

    /**
     * The round's own opening once it opens again with a due date (G-8, R103-B-19): a round that opened early, at an
     * override's opening, and opens again with a due date before its own opening has its own opening moved to when it
     * opened, so the dates stay in order for everyone and those without an override can rate at once; otherwise it
     * stays.
     *
     * @param stdClass $round The round (closed).
     * @param int $timedue The new due date.
     * @return int
     */
    public static function reopen_opening(stdClass $round, int $timedue): int {
        $opened = (int)$round->snapshottime;
        if ($opened && $opened < (int)$round->timeopen && $timedue <= (int)$round->timeopen) {
            return $opened;
        }
        return (int)$round->timeopen;
    }

    /**
     * Who will be able to rate again when a closed round opens again with these dates (SPEC 22.4): the raters who have
     * not submitted and whose own cut-off (the new one, or an override's) will be to come; "missed" goes back to "not
     * submitted" (or "draft") for those of them who were missed.
     *
     * @param stdClass $round The round (closed).
     * @param int $timedue The new due date.
     * @param int $timecutoff The new cut-off.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass {again: int[] userids, missedback: int[] userids of those who were missed}
     */
    public static function reopen_preview(
        stdClass $round,
        int $timedue,
        int $timecutoff,
        ?array $allowed = null,
        ?int $now = null
    ): stdClass {
        $now = $now ?? time();
        $was = \mod_contribution\local\participation\status::for_round($round, null, $now);
        $after = clone $round;
        $after->status = self::OPEN;
        $after->timeopen = self::reopen_opening($round, $timedue);
        $after->timedue = $timedue;
        $after->timecutoff = $timecutoff;
        $out = (object)['again' => [], 'missedback' => []];
        $pending = \mod_contribution\local\participation\status::PENDING;
        foreach (\mod_contribution\local\participation\status::for_round($after, null, $now) as $userid => $info) {
            if ($allowed !== null && !in_array((int)$info->groupid, array_map('intval', $allowed), true)) {
                continue;
            }
            if (in_array($info->status, $pending, true)) {
                $out->again[] = (int)$userid;
                if (($was[$userid]->status ?? '') === \mod_contribution\local\participation\status::MISSED) {
                    $out->missedback[] = (int)$userid;
                }
            }
        }
        return $out;
    }

    /**
     * Opens a closed round again, with the same snapshot and allocation (Section 6.2), with the new due date and cut-off
     * in the same step (SPEC 22.4, DT-4): the dates and the status are saved together under the activity's lock. Without
     * new dates the stored ones are kept; a cut-off that has passed is refused (DECISIONS R103-08), since the scheduled
     * task would close the round again within minutes and mark its raters missed again.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (closed).
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param int|null $timedue The new due date, or null to keep the stored one.
     * @param int|null $timecutoff The new cut-off, or null to keep the stored one.
     * @return stdClass The round, open.
     * @throws moodle_exception When the round is not closed, or the dates are refused (err_reopen_dates).
     */
    public static function reopen(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        ?array $allowed = null,
        ?int $timedue = null,
        ?int $timecutoff = null
    ): stdClass {
        // A change to every team: a caller limited to some groups cannot make it (review pass 2, W1).
        group_access::require_whole($allowed);
        $change = function () use ($contribution, $round, $context, $timedue, $timecutoff): stdClass {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if ($round->status !== self::CLOSED) {
                throw new refused('err_cannotreopen');
            }
            $due = $timedue ?? (int)$round->timedue;
            $cutoff = $timecutoff ?? (int)$round->timecutoff;
            if ($reason = self::reopen_refusal($contribution, $round, $due, $cutoff)) {
                throw new refused('err_reopen_dates', $reason);
            }
            $DB->update_record('contribution_round', (object)['id' => $round->id, 'status' => self::OPEN,
                'timeopen' => self::reopen_opening($round, $due), 'timedue' => $due, 'timecutoff' => $cutoff,
                'timemodified' => time()]);
            $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
            // Statuses follow the round's new dates (missed goes back to not started, or draft, for everyone whose own
            // cut-off is now to come).
            \mod_contribution\local\participation\status::refresh($round);
            round_status_changed::create_from_round($round, $context, ['from' => self::CLOSED, 'to' => self::OPEN])->trigger();
            // A round open again is not finished: its results leave the calculation until it closes again.
            \mod_contribution\task\calculate_activity::queue((int)$contribution->id);
            \mod_contribution\local\completion_rules::queue($contribution);
            \mod_contribution\local\calendar::refresh($contribution);
            return $round;
        };
        return activity_lock::run($contribution, $change);
    }
}
