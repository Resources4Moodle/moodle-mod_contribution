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

use mod_contribution\local\calculation\engine;
use mod_contribution\local\refused;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Cut-offs (Sections 6.2 and 9.1; the scheduled task close_rounds, every 5 minutes).
 *
 * An open round closes once its own cut-off has passed (as "Close now" does; the calculation is queued).
 * When a round closes, by the task or by hand, every rater whose own cut-off has passed and who did not
 * submit becomes missed (unless excused), the quality check runs on every submission, the rounds that depend
 * on it follow (a block applies), and teachers hear of leads who missed (when the lead policy says so). A
 * person whose override gives a later cut-off keeps rating after the round has closed; once their own cut-off passes,
 * the task marks them missed in the same way and queues the calculation again. A person whose override gives an earlier
 * cut-off is marked missed when it passes, while the round is still open (SPEC 22.3 (c)).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class closing {
    /** @var int Extended cut-offs that passed within this many seconds are looked at on each run. */
    const WINDOW = DAYSECS;

    /**
     * Closes the open rounds past their cut-off and applies the extended cut-offs that have passed. Each round is
     * handled on its own (QA-07): a failure is written to the task's output and counted, and the run goes on.
     *
     * @param int|null $now The time.
     * @return stdClass {closed, missed, busy, failed}
     */
    public static function run(?int $now = null): stdClass {
        global $DB;
        $now = $now ?? time();
        $out = (object)['closed' => 0, 'missed' => 0, 'busy' => 0, 'failed' => 0];
        $outer = \mod_contribution\local\task_failure::outer();
        $due = $DB->get_records_select(
            'contribution_round',
            'status = :open AND enabled = 1 AND timecutoff > 0 AND timecutoff < :now',
            ['open' => lifecycle::OPEN, 'now' => $now],
            'contributionid, sortorder'
        );
        foreach ($due as $round) {
            try {
                $contribution = $DB->get_record('contribution', ['id' => $round->contributionid]);
                if (!$contribution) {
                    continue;
                }
                lifecycle::close($contribution, $round, round_manager::get_context($contribution));
                $out->closed++;
            } catch (refused $e) {
                // Another change holds the activity: the next run closes it.
                $out->busy++;
            } catch (\Throwable $e) {
                \mod_contribution\local\task_failure::report($e, (int)$round->contributionid, (int)$round->id, $outer);
                $out->failed++;
            }
        }
        // Own cut-offs of overrides that passed in the window (SPEC 22.3 (c)): a later one in a finished round, an earlier
        // one in a round still open. A due date counts too: with no cut-off of its own, an override's cut-off is its due
        // date when that is later than the round's.
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT r.id
               FROM {contribution_dateoverride} o
               JOIN {contribution_round} r ON r.id = o.roundid
              WHERE ((o.timecutoff < :now1 AND o.timecutoff >= :since1) OR (o.timedue < :now2 AND o.timedue >= :since2))
                    AND r.status IN (:open, :closed, :review, :released) AND r.enabled = 1",
            ['now1' => $now, 'since1' => $now - self::WINDOW, 'now2' => $now, 'since2' => $now - self::WINDOW,
                'open' => lifecycle::OPEN, 'closed' => lifecycle::CLOSED, 'review' => lifecycle::REVIEW,
                'released' => lifecycle::RELEASED]
        );
        // And the cut-offs (or due dates) of approved extensions and requests for more time (R103-22), as 1.0.2 had them.
        $rows += $DB->get_records_sql(
            "SELECT DISTINCT r.id
               FROM {contribution_excusal} e
               JOIN {contribution_round} r ON r.id = e.roundid
              WHERE e.status = :approved AND e.kind = :extension
                    AND ((e.newcutoff < :now1 AND e.newcutoff >= :since1) OR (e.newdue < :now2 AND e.newdue >= :since2))
                    AND r.status IN (:open, :closed, :review, :released) AND r.enabled = 1",
            ['approved' => excusals::APPROVED, 'extension' => excusals::EXTENSION, 'now1' => $now,
                'since1' => $now - self::WINDOW, 'now2' => $now, 'since2' => $now - self::WINDOW, 'open' => lifecycle::OPEN,
                'closed' => lifecycle::CLOSED, 'review' => lifecycle::REVIEW, 'released' => lifecycle::RELEASED]
        );
        foreach (array_keys($rows) as $roundid) {
            $round = $DB->get_record('contribution_round', ['id' => $roundid]);
            $contribution = $round ? $DB->get_record('contribution', ['id' => $round->contributionid]) : null;
            if (!$contribution) {
                continue;
            }
            try {
                $out->missed += count(self::after_cutoff($contribution, $round, $now));
            } catch (\Throwable $e) {
                \mod_contribution\local\task_failure::report($e, (int)$contribution->id, (int)$round->id, $outer);
                $out->failed++;
            }
        }
        return $out;
    }

    /**
     * The cut-offs of one activity now (the command line's "close"): its open rounds past their cut-off close,
     * and the statuses of its finished rounds are brought in step (extended cut-offs that have passed).
     *
     * @param stdClass $contribution The activity.
     * @param int|null $now The time.
     * @return stdClass {closed, missed}
     */
    public static function run_for(stdClass $contribution, ?int $now = null): stdClass {
        $now = $now ?? time();
        $out = (object)['closed' => 0, 'missed' => 0];
        $context = round_manager::get_context($contribution);
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (
                $round->status === lifecycle::OPEN && !empty($round->enabled) && (int)$round->timecutoff
                    && (int)$round->timecutoff < $now
            ) {
                lifecycle::close($contribution, $round, $context);
                $out->closed++;
            } else if (engine::finished($round)) {
                $out->missed += count(self::after_cutoff($contribution, $round, $now));
            }
        }
        return $out;
    }

    /**
     * What follows a round's closing (called by lifecycle::close() inside the activity's lock): statuses,
     * the quality check of every submission, dependent rounds, the notice about leads.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round, closed.
     * @param int|null $now The time.
     * @return int[] The raters who became missed.
     */
    public static function after_close(stdClass $contribution, stdClass $round, ?int $now = null): array {
        global $DB;
        $raters = $DB->get_fieldset_select(
            'contribution_submission',
            'raterid',
            "roundid = :roundid AND status IN ('submitted', 'late', 'lowquality')",
            ['roundid' => $round->id]
        );
        foreach ($raters as $raterid) {
            quality::apply($round, (int)$raterid);
        }
        return self::after_cutoff($contribution, $round, $now, false);
    }

    /**
     * Brings the statuses of a round in step after a cut-off passed, and what follows: dependent rounds, the
     * notice about leads who missed, and the calculation when the round has finished.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int|null $now The time.
     * @param bool $queue Whether to queue the calculation (closing queues it already).
     * @return int[] The raters who became missed.
     */
    public static function after_cutoff(stdClass $contribution, stdClass $round, ?int $now = null, bool $queue = true): array {
        $now = $now ?? time();
        $changed = status::refresh($round, null, $now);
        if (!$changed) {
            return [];
        }
        $missed = array_map('intval', array_keys(array_filter($changed, fn($s) => $s === status::MISSED)));
        dependencies::refresh_dependants($round, array_map('intval', array_keys($changed)));
        if ($missed) {
            $infos = status::for_round($round, $missed, $now);
            $leads = array_keys(array_filter($infos, fn($i) => !empty($i->islead)));
            reminders::lead_missed($contribution, $round, $leads);
        }
        if ($queue && engine::finished($round)) {
            \mod_contribution\task\calculate_activity::queue((int)$contribution->id);
            \mod_contribution\task\run_integrity_checks::queue((int)$round->id);
        }
        return $missed;
    }
}
