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

use mod_contribution\local\activity_settings;
use mod_contribution\local\calculation\result_store;
use mod_contribution\local\participation\gates;
use stdClass;

/**
 * Which sections of a student's results page show (Section 12.4): each one only when its give-to-get gate is open
 * (Section 9.3) and the teacher turned it on (the activity's "Results page" settings).
 *
 * - The grade breakdown: the activity's result released (or adjudicated), its results gate and its grade gate both
 *   open (the breakdown ends with the grade, so a closed grade gate hides it too), and "Show the grade breakdown" on.
 * - The position in each round: the round's result released and its results gate open, and "Position in the team"
 *   set to the band or to the exact place.
 * - The 360 degree comparison: the rounds' results released and their results gates open, and "Show the 360°
 *   comparison" on (local\results\comparison says when there is something to compare).
 *
 * A setting missing from the record counts as its default: every section on, the position as a band.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sections {
    /** @var string The position as a band of thirds (the default). */
    const POSITION_BAND = 'band';
    /** @var string The position as the exact place, with the relative score. */
    const POSITION_RANK = 'rank';
    /** @var string No position. */
    const POSITION_OFF = 'off';

    /**
     * Whether the grade breakdown shows.
     *
     * @param stdClass $contribution The activity (showbreakdown).
     * @param stdClass|null $final The student's result for the activity, or null when there is none.
     * @param stdClass $closed The gates closed for the student (participation\gates::closed_for()).
     * @return bool
     */
    public static function breakdown_shown(stdClass $contribution, ?stdClass $final, stdClass $closed): bool {
        if ($final === null || (int)$final->roundid !== 0 || !in_array($final->state, result_store::VISIBLE, true)) {
            return false;
        }
        if (isset($contribution->showbreakdown) && empty($contribution->showbreakdown)) {
            return false;
        }
        return empty($closed->activity[gates::RESULTS]) && empty($closed->activity[gates::GRADE]);
    }

    /**
     * How the position shows: POSITION_BAND or POSITION_RANK, or null when the teacher turned it off. An unknown value
     * counts as the default, the band (as activity_settings::normalise() stores it).
     *
     * @param stdClass $contribution The activity (positionshow).
     * @return string|null
     */
    public static function position_mode(stdClass $contribution): ?string {
        $mode = (string)($contribution->positionshow ?? self::POSITION_BAND);
        if (!in_array($mode, activity_settings::POSITIONSHOW, true)) {
            $mode = self::POSITION_BAND;
        }
        return $mode === self::POSITION_OFF ? null : $mode;
    }

    /**
     * Whether the teacher shows the 360 degree comparison.
     *
     * @param stdClass $contribution The activity (show360).
     * @return bool
     */
    public static function comparison_on(stdClass $contribution): bool {
        return !isset($contribution->show360) || !empty($contribution->show360);
    }

    /**
     * Whether one of a round's gates is open for the student: the results gate for the sections built here; the
     * comments of a round wait for its feedback gate.
     *
     * @param stdClass $closed The gates closed for the student (participation\gates::closed_for()).
     * @param int $roundid The round.
     * @param string $gate gates::RESULTS (the default), gates::FEEDBACK or gates::GRADE.
     * @return bool
     */
    public static function round_open(stdClass $closed, int $roundid, string $gate = gates::RESULTS): bool {
        return empty($closed->rounds[$roundid][$gate]);
    }

    /**
     * The student's released round results, in the order of the rounds: released (or adjudicated), of a round that
     * still exists, whatever their gates. Each section filters them by its own gate: the sections built here by the
     * results gate (visible_rounds()), the comments a round brought by its feedback gate.
     *
     * @param stdClass[] $rows The student's results (any rounds, the activity's too).
     * @param stdClass[] $rounds The activity's rounds by id, in order (round_manager::get_rounds()).
     * @return stdClass[] roundid => result
     */
    public static function released_rounds(array $rows, array $rounds): array {
        $byround = [];
        foreach ($rows as $row) {
            if ((int)$row->roundid && (int)($row->criterionid ?? 0) === 0 && in_array($row->state, result_store::VISIBLE, true)) {
                $byround[(int)$row->roundid] = $row;
            }
        }
        $out = [];
        foreach (array_keys($rounds) as $roundid) {
            if (isset($byround[(int)$roundid])) {
                $out[(int)$roundid] = $byround[(int)$roundid];
            }
        }
        return $out;
    }

    /**
     * The student's round results they may see, in the order of the rounds: released (or adjudicated), of a round
     * that still exists, its results gate open.
     *
     * @param stdClass[] $rows The student's results (any rounds, the activity's too).
     * @param stdClass[] $rounds The activity's rounds by id, in order (round_manager::get_rounds()).
     * @param stdClass $closed The gates closed for the student (participation\gates::closed_for()).
     * @return stdClass[] roundid => result
     */
    public static function visible_rounds(array $rows, array $rounds, stdClass $closed): array {
        return array_filter(
            self::released_rounds($rows, $rounds),
            fn($roundid) => self::round_open($closed, (int)$roundid),
            ARRAY_FILTER_USE_KEY
        );
    }
}
