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
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Give-to-get gates (Section 9.3): what a student does not see of a round until they have submitted their
 * own ratings.
 *
 * - Feedback (1): the comments received in the round (shown to students with the full results page, M6).
 * - Results (2): their factor, place and the breakdown of the round, and of the activity's result made with it.
 * - Grade (4): their grade, in the gradebook hidden until the final release date (grade_grade hidden-until).
 *
 * A gate is open when the round does not use it for the person (a lead's gates come from the lead policy,
 * Section 9.6), or when their status is submitted, late, excused or not required; a low-quality submission
 * keeps the gates closed (with the quality mode "flag" the status stays submitted). A dependency that hides
 * a student's results (6.4) keeps the results gate closed whatever they do. At the final release date the
 * grade gate opens for everyone (decision D11); the feedback and results gates open then too, unless the
 * site keeps them closed (setting "gatesafterrelease").
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gates {
    /** @var string The feedback gate. */
    const FEEDBACK = 'feedback';
    /** @var string The results gate. */
    const RESULTS = 'results';
    /** @var string The grade gate. */
    const GRADE = 'grade';

    /** @var int[] The bits of the gates. */
    const BITS = [self::FEEDBACK => policy::GATE_FEEDBACK, self::RESULTS => policy::GATE_RESULTS,
        self::GRADE => policy::GATE_GRADE];

    /**
     * The gates a round uses for a person: the round's, or the lead policy's for a lead.
     *
     * @param stdClass $round The round.
     * @param bool $islead Whether the person led their team in the round.
     * @return int Bitmask.
     */
    public static function used(stdClass $round, bool $islead): int {
        if ($islead) {
            return (int)policy::lead_policy($round->leadpolicy ?? null)['gates'];
        }
        return (int)$round->gates;
    }

    /**
     * Whether the gates stay closed after the final release date (site setting; by default every gate opens).
     *
     * @return bool
     */
    public static function kept_after_release(): bool {
        return (bool)get_config('mod_contribution', 'gatesafterrelease');
    }

    /**
     * Whether a gate is open for a person in a round.
     *
     * @param stdClass $contribution The activity (hardreleasedate).
     * @param stdClass $round The round.
     * @param stdClass|null $info The person's information in the round (status::for_round()), or null when
     *     they do not rate in it (every gate open).
     * @param string $gate FEEDBACK, RESULTS or GRADE.
     * @param int|null $now The time.
     * @return bool
     */
    public static function is_open(stdClass $contribution, stdClass $round, ?stdClass $info, string $gate, ?int $now = null): bool {
        $now = $now ?? time();
        if (!$info) {
            return true;
        }
        $released = !empty($contribution->hardreleasedate) && $now >= (int)$contribution->hardreleasedate;
        if ($released && ($gate === self::GRADE || !self::kept_after_release())) {
            return true;
        }
        if ($gate === self::RESULTS && !empty($info->hidesresults)) {
            return false;
        }
        if (!(self::used($round, !empty($info->islead)) & self::BITS[$gate])) {
            return true;
        }
        return in_array($info->status, status::GATES_OPEN, true);
    }

    /**
     * The gates closed for a person on the activity's result and on each finished round: per gate, the
     * rounds that close it, with why and what to do.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param int|null $now The time.
     * @param array|null $infos What infos_for() gives, when the caller read it for many people at once.
     * @return stdClass {activity: [gate => roundid[]], rounds: [roundid => [gate => true]], reasons: [{roundid, gate,
     *     text, canrate}]}
     */
    public static function closed_for(stdClass $contribution, int $userid, ?int $now = null, ?array $infos = null): stdClass {
        $now = $now ?? time();
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $ingrade = engine::rounds_in_grade($contribution, $rounds);
        $out = (object)['activity' => [], 'rounds' => [], 'reasons' => []];
        $context = round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $format = get_string('strftimedate', 'langconfig');
        $infos = $infos ?? self::infos_for($contribution, [$userid], $now);
        $released = !empty($contribution->hardreleasedate) && $now >= (int)$contribution->hardreleasedate;
        foreach ($rounds as $roundid => $round) {
            if (!engine::finished($round)) {
                continue;
            }
            $info = $infos[(int)$roundid][$userid] ?? null;
            foreach (array_keys(self::BITS) as $gate) {
                if (self::is_open($contribution, $round, $info, $gate, $now)) {
                    continue;
                }
                $out->rounds[(int)$roundid][$gate] = true;
                if (isset($ingrade[$roundid])) {
                    $out->activity[$gate][] = (int)$roundid;
                }
                // Plain text: the templates that print a reason escape it themselves (M6, the results review's finding 8).
                $a = (object)['round' => format_string($round->name, true, ['context' => $context, 'escape' => false]),
                    'date' => userdate((int)$contribution->hardreleasedate, $format)];
                // The "Rate now" link exactly when the rating page opens for the person (audit item #21): their own dates,
                // a submission still to make or one to make again after a failed check (#20).
                $canstill = in_array($info->status, array_merge(status::PENDING, [status::LOWQUALITY]), true)
                    && \mod_contribution\local\features::can('rate', $contribution, $cm, $context, $userid, $round);
                if ($gate === self::RESULTS && !empty($info->hidesresults)) {
                    $earlier = $rounds[(int)$info->hidesresults] ?? null;
                    $a->earlier = $earlier ? format_string($earlier->name, true, ['context' => $context, 'escape' => false]) : '';
                    $key = 'gate_reason_' . $gate . '_dependency' . ($released ? '_kept' : '');
                } else if ($info->status === status::LOWQUALITY) {
                    $key = 'gate_reason_' . $gate . '_quality';
                } else if ($canstill) {
                    $key = 'gate_reason_' . $gate . '_submit';
                } else if ($released) {
                    // The site keeps the gate closed after the final release date (audit item #55).
                    $key = 'gate_reason_' . $gate . '_kept';
                } else {
                    $key = 'gate_reason_' . $gate . '_release';
                }
                // Every gate gives its reason; the feedback gate's stands in for the comments the person received
                // (output\moderation_received, M6), the others head the results page.
                $out->reasons[] = (object)['roundid' => (int)$roundid, 'gate' => $gate,
                    'text' => get_string($key, 'mod_contribution', $a), 'canrate' => $canstill];
            }
        }
        return $out;
    }

    /**
     * The final release date of activities has come (decision D11; the scheduled task release_gates, hourly):
     * every grade the grade gate hid is shown (the hiding taken away), and the event gate_released is logged
     * once per activity. Activities whose date passed in the last day are looked at, so a missed run is
     * caught up; a run again changes nothing. Each activity is handled on its own (QA-07): a failure is written to the
     * task's output and counted, and the run goes on.
     *
     * @param int|null $now The time.
     * @return stdClass {shown: grades shown, failed: activities whose grades could not be shown}
     */
    public static function release_due(?int $now = null): stdClass {
        global $DB;
        $now = $now ?? time();
        $out = (object)['shown' => 0, 'failed' => 0];
        $outer = \mod_contribution\local\task_failure::outer();
        $activities = $DB->get_records_select(
            'contribution',
            'hardreleasedate > :since AND hardreleasedate <= :now AND grade <> 0',
            ['since' => $now - DAYSECS, 'now' => $now]
        );
        foreach ($activities as $contribution) {
            try {
                $userids = $DB->get_fieldset_select(
                    'contribution_result',
                    'DISTINCT userid',
                    'contributionid = ? AND roundid = 0 AND criterionid = 0',
                    [$contribution->id]
                );
                $changed = self::sync_gradebook($contribution, array_map('intval', $userids), $now);
                $out->shown += $changed;
                if ($changed) {
                    \mod_contribution\event\gate_released::create_from_activity($contribution, $changed)->trigger();
                }
            } catch (\Throwable $e) {
                \mod_contribution\local\task_failure::report($e, (int)$contribution->id, 0, $outer);
                $out->failed++;
            }
        }
        return $out;
    }

    /**
     * The final release date of an activity changed: the grades the grade gate hid until the old date are hidden
     * until the new one (a date already passed shows them), so the gate still ends at the final release (D11).
     *
     * @param stdClass $contribution The activity, with its new date.
     * @param int $old The old final release date.
     * @return int How many grades were moved.
     */
    public static function move_release_date(stdClass $contribution, int $old): int {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $new = (int)$contribution->hardreleasedate;
        $item = (int)$contribution->grade !== 0 ? \mod_contribution\local\gradebook::item($contribution) : null;
        if (!$item || !$old || $old === $new) {
            return 0;
        }
        $moved = 0;
        foreach (\grade_grade::fetch_all(['itemid' => $item->id, 'hidden' => $old]) ?: [] as $grade) {
            $grade->set_hidden($new > time() ? $new : 0, false);
            $moved++;
        }
        return $moved;
    }

    /**
     * What the finished rounds of an activity know of some people as raters, read once per round.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people.
     * @param int|null $now The time.
     * @return array roundid => [userid => status::for_round() item]
     */
    public static function infos_for(stdClass $contribution, array $userids, ?int $now = null): array {
        $out = [];
        foreach (round_manager::get_rounds((int)$contribution->id) as $roundid => $round) {
            if (engine::finished($round)) {
                $out[(int)$roundid] = status::for_round($round, $userids, $now);
            }
        }
        return $out;
    }

    /**
     * Brings the gradebook's hidden-until in step with the grade gates (Section 9.3): a person whose grade
     * gate is closed in a round of the activity's grade has their grade hidden until the final release date;
     * once it opens (they submitted, or were excused) the hiding this set is taken away. A grade a teacher
     * hid in another way is left as it is.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people.
     * @param int|null $now The time.
     * @return int How many grades changed.
     */
    public static function sync_gradebook(stdClass $contribution, array $userids, ?int $now = null): int {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $now = $now ?? time();
        $release = (int)$contribution->hardreleasedate;
        $item = (int)$contribution->grade !== 0 ? \mod_contribution\local\gradebook::item($contribution) : null;
        if (!$item || !$userids || !$release) {
            return 0;
        }
        $userids = array_map('intval', $userids);
        $grades = \grade_grade::fetch_users_grades($item, $userids, false);
        $infos = $now < $release ? self::infos_for($contribution, $userids, $now) : [];
        $changed = 0;
        // Only grades that exist come back (fetch_users_grades() without the missing ones).
        foreach ($grades as $userid => $grade) {
            $closed = $now < $release
                && !empty(self::closed_for($contribution, (int)$userid, $now, $infos)->activity[self::GRADE]);
            $ours = (int)$grade->hidden === $release;
            if ($closed && (int)$grade->hidden === 0) {
                // A grade a teacher hid (for good, or until a date of their own) stays theirs to show.
                $grade->set_hidden($release, false);
                $changed++;
            } else if (!$closed && $ours) {
                $grade->set_hidden(0, false);
                $changed++;
            }
        }
        return $changed;
    }
}
