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

namespace mod_contribution\local\calculation;

use stdClass;

/**
 * The stored results (contribution_result, Section 4): per person, per round, per criterion and final.
 *
 * Writing is idempotent: a row is written only when something in it changed, so the same calculation
 * twice leaves the table as it was, times included. Rows of people or rounds the calculation no longer
 * produces are removed. A result's state follows the life of a mark (owner's decision D31): calculated,
 * reviewed (a teacher accepted it; a calculation that changes it takes the mark away), released,
 * adjudicated. An adjudicated row is frozen: a calculation never rewrites or removes it, and keeps what
 * it would give in "pending" when that differs, for the review page's notice.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class result_store {
    /** @var string Worked out, not released: students do not see it and the gradebook has no value. */
    const CALCULATED = 'calculated';
    /** @var string Worked out and accepted by a teacher, not released. */
    const REVIEWED = 'reviewed';
    /** @var string Released: students see it and its grade is in the gradebook. */
    const RELEASED = 'released';
    /** @var string Released and made final: frozen, the grade locked in the gradebook (D31). */
    const ADJUDICATED = 'adjudicated';

    /** @var string[] The states, in the order of a mark's life. */
    const STATES = [self::CALCULATED, self::REVIEWED, self::RELEASED, self::ADJUDICATED];

    /** @var string[] The states students see (results page, gradebook, evidence). */
    const VISIBLE = [self::RELEASED, self::ADJUDICATED];

    /** @var string[] The fields of a frozen row whose new values are kept apart when they differ. */
    const PENDING = ['factor', 'rawgrade', 'grade'];

    /** @var string[] The fields a calculation writes and compares. */
    const FIELDS = ['groupid', 'nraters', 'rawscore', 'normscore', 'factor', 'latepenalty', 'missedpenalty',
        'qualitypenalty', 'deppenalty', 'totalpenalty', 'factorcap', 'teamgrade', 'rawgrade', 'grade', 'fallbackused', 'breakdown',
        'flags', 'isfinal', 'state'];

    /** @var string[] The fields held as numbers with five decimals. */
    const DECIMALS = ['rawscore', 'normscore', 'factor', 'latepenalty', 'missedpenalty', 'qualitypenalty', 'deppenalty',
        'totalpenalty', 'factorcap', 'teamgrade', 'rawgrade', 'grade'];

    /**
     * Writes the results of some people: each row {roundid, criterionid, userid, and the FIELDS}. Rows of
     * these people that are not given are removed.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people whose results these are.
     * @param stdClass[] $rows The results.
     * @param int $actorid Who calculated (0 for a task).
     * @param int|null $now The time.
     * @param int[]|null $changed Filled with the people whose released result changed: its factor, grade before
     *     penalties or grade (for the notice "Changes to your results", DECISIONS M5.1-02).
     * @return int[] The ids of the rows kept.
     */
    public static function save(
        stdClass $contribution,
        array $userids,
        array $rows,
        int $actorid,
        ?int $now = null,
        ?array &$changed = null
    ): array {
        global $DB;
        $now = $now ?? time();
        $context = null;
        $existing = [];
        if ($userids) {
            [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED);
            $params['c'] = $contribution->id;
            foreach ($DB->get_records_select('contribution_result', "contributionid = :c AND userid $insql", $params) as $row) {
                $existing[self::key($row)] = $row;
            }
        }
        $kept = [];
        foreach ($rows as $row) {
            $key = self::key($row);
            $record = (object)['contributionid' => $contribution->id, 'roundid' => (int)$row->roundid,
                'criterionid' => (int)$row->criterionid, 'userid' => (int)$row->userid];
            foreach (self::FIELDS as $field) {
                $value = $row->$field ?? null;
                $record->$field = in_array($field, self::DECIMALS, true) && $value !== null ? round((float)$value, 5) : $value;
            }
            foreach (['nraters', 'groupid', 'isfinal'] as $field) {
                $record->$field = (int)$record->$field;
            }
            foreach (['latepenalty', 'missedpenalty', 'qualitypenalty', 'deppenalty', 'totalpenalty'] as $field) {
                $record->$field = (float)($record->$field ?? 0);
            }
            $record->state = in_array($record->state, self::STATES, true) ? $record->state : self::CALCULATED;
            $old = $existing[$key] ?? null;
            unset($existing[$key]);
            if ($old && $old->state === self::ADJUDICATED) {
                // Frozen (D31): the stored values stay; what the calculation gives is kept apart when it differs.
                $pending = self::pending($old, $record);
                if ($pending !== ($old->pending ?? null)) {
                    $DB->set_field('contribution_result', 'pending', $pending, ['id' => $old->id]);
                }
                $kept[] = (int)$old->id;
                continue;
            }
            if ($old && $old->state === self::REVIEWED && $record->state === self::CALCULATED) {
                // A teacher accepted these values: the mark stays while the values do.
                $record->state = self::REVIEWED;
                if (!self::same($old, $record)) {
                    $record->state = self::CALCULATED;
                }
            }
            if ($old && $old->flags !== null) {
                // The gradebook's flags (a locked or overridden grade) are set by the gradebook, not by the calculation.
                $ownflags = array_filter(explode(',', (string)$old->flags), fn($f) => str_starts_with($f, 'gradebook_'));
                $merged = array_values(array_unique(array_merge(array_filter(explode(',', (string)$record->flags)), $ownflags)));
                $record->flags = $merged ? implode(',', $merged) : null;
            }
            // What was kept apart while a result was frozen goes once it is reopened and written again.
            $record->pending = null;
            if ($old && self::same($old, $record) && ($old->pending ?? null) === null) {
                $kept[] = (int)$old->id;
                continue;
            }
            if (
                $old && !$record->roundid && !$record->criterionid && $old->state === self::RELEASED
                    && $record->state === self::RELEASED && self::pending($old, $record) !== null
            ) {
                // A released result worked out again to other values: the student is told (M5.1-02).
                $changed[] = (int)$record->userid;
            }
            $record->timecalculated = $now;
            $record->usermodified = $actorid;
            $record->timereleased = $record->state === self::RELEASED ? ($old && (int)$old->timereleased ? (int)$old->timereleased
                : $now) : 0;
            if ($old) {
                $record->id = $old->id;
                $DB->update_record('contribution_result', $record);
                $kept[] = (int)$old->id;
            } else {
                $record->id = (int)$DB->insert_record('contribution_result', $record);
                $kept[] = $record->id;
            }
            // A participation penalty on the activity's result, new or changed, is logged (Section 18.2, M7-09).
            $before = $old ? (float)$old->totalpenalty : 0.0;
            if (!$record->roundid && !$record->criterionid && abs((float)$record->totalpenalty - $before) > 0.000005) {
                $context = $context ?? \mod_contribution\local\round\round_manager::get_context($contribution);
                \mod_contribution\event\penalty_applied::create_from_result($record, $context, $before)->trigger();
            }
        }
        // Rows the calculation no longer gives go, unless they are adjudicated (frozen, D31).
        $gone = array_filter($existing, fn($row) => $row->state !== self::ADJUDICATED);
        foreach ($existing as $row) {
            if ($row->state === self::ADJUDICATED) {
                $kept[] = (int)$row->id;
            }
        }
        if ($gone) {
            $DB->delete_records_list('contribution_result', 'id', array_column(array_values($gone), 'id'));
        }
        return $kept;
    }

    /**
     * What a calculation gives for a frozen row, as JSON, when it differs from the stored values; null
     * when it is the same.
     *
     * @param stdClass $old The stored (adjudicated) row.
     * @param stdClass $new The values the calculation gives.
     * @return string|null
     */
    protected static function pending(stdClass $old, stdClass $new): ?string {
        $differs = false;
        $out = [];
        foreach (self::PENDING as $field) {
            $a = $old->$field;
            $b = $new->$field ?? null;
            $out[$field] = $b === null ? null : round((float)$b, 5);
            if (($a === null) !== ($b === null) || ($a !== null && abs((float)$a - (float)$b) > 0.000005)) {
                $differs = true;
            }
        }
        return $differs ? json_encode($out) : null;
    }

    /**
     * Removes an activity's results that are not among some rows kept (people no longer in any team or
     * round).
     *
     * @param stdClass $contribution The activity.
     * @param int[] $keep The ids of the rows to keep.
     * @return int How many rows were removed.
     */
    public static function remove_others(stdClass $contribution, array $keep): int {
        global $DB;
        $keep = array_flip(array_map('intval', $keep));
        // Adjudicated rows are frozen (D31): they stay even when the calculation no longer gives them.
        $stored = $DB->get_fieldset_select(
            'contribution_result',
            'id',
            'contributionid = ? AND state <> ?',
            [$contribution->id, self::ADJUDICATED]
        );
        $ids = array_map('intval', $stored);
        $gone = array_values(array_filter($ids, fn($id) => !isset($keep[$id])));
        foreach (array_chunk($gone, 500) as $chunk) {
            $DB->delete_records_list('contribution_result', 'id', $chunk);
        }
        return count($gone);
    }

    /**
     * Whether a stored row holds the values of a new one.
     *
     * @param stdClass $old The stored row.
     * @param stdClass $new The new values.
     * @return bool
     */
    protected static function same(stdClass $old, stdClass $new): bool {
        foreach (self::FIELDS as $field) {
            $a = $old->$field;
            $b = $new->$field;
            if (in_array($field, self::DECIMALS, true)) {
                if (($a === null) !== ($b === null) || ($a !== null && abs((float)$a - (float)$b) > 0.000005)) {
                    return false;
                }
            } else if ((string)$a !== (string)$b) {
                return false;
            }
        }
        return true;
    }

    /**
     * The key of a row: round, criterion, person.
     *
     * @param stdClass $row The row.
     * @return string
     */
    protected static function key(stdClass $row): string {
        return (int)$row->roundid . ':' . (int)$row->criterionid . ':' . (int)$row->userid;
    }

    /**
     * The results of an activity in one round (0 for the final results), criterion 0, by user id.
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid The round, or 0.
     * @return stdClass[] userid => row
     */
    public static function get_round(stdClass $contribution, int $roundid): array {
        global $DB;
        $out = [];
        foreach (
            $DB->get_records('contribution_result', ['contributionid' => $contribution->id, 'roundid' => $roundid,
                'criterionid' => 0], 'userid') as $row
        ) {
            $out[(int)$row->userid] = $row;
        }
        return $out;
    }

    /**
     * Sets the state of an activity's results: of one round (its rows, criteria included), or of the
     * final results (round 0).
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid The round, or 0 for the final results.
     * @param string $state One of STATES.
     * @param int|null $now The time.
     * @return void
     */
    public static function set_state(stdClass $contribution, int $roundid, string $state, ?int $now = null): void {
        global $DB;
        $now = $now ?? time();
        // Adjudicated rows are frozen (D31): their state and release time stay.
        $params = ['contributionid' => $contribution->id, 'roundid' => $roundid, 'adjudicated' => self::ADJUDICATED];
        $where = 'contributionid = :contributionid AND roundid = :roundid AND state <> :adjudicated';
        if ($state === self::RELEASED) {
            $DB->set_field_select('contribution_result', 'timereleased', $now, "$where AND state <> 'released'", $params);
        } else {
            $DB->set_field_select('contribution_result', 'timereleased', 0, $where, $params);
        }
        $DB->set_field_select('contribution_result', 'state', $state, $where, $params);
    }
}
