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

use mod_contribution\calc\registry as calculators;
use mod_contribution\local\calculation\scores;
use mod_contribution\local\calculation\team_grades;
use stdClass;

/**
 * What a student's numbers mean, one plain sentence each: their contribution factor, and their factor in each round
 * with who put them there, why a round counts as an equal share or is left out, and whether it counts at all.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class words {
    /**
     * What the contribution factor means for the grade: the share of the team's grade the student receives; with a
     * review mark, a teacher's own formula or a grade the teacher set, only what the factor says of the contribution.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $final The student's result for the activity (factor, breakdown).
     * @return string
     */
    public static function factor(stdClass $contribution, stdClass $final): string {
        $factor = (float)$final->factor;
        $keys = array_column(json_decode((string)($final->breakdown ?? ''), true) ?: [], 'value', 'key');
        $calculator = calculators::for_activity($contribution);
        if ($calculator->get_type() !== 'webpa' || array_intersect_key($keys, ['blend' => 0, 'gradeset' => 0, 'nograde' => 0])) {
            return get_string('words_factor_only', 'mod_contribution', (object)['factor' => format_float($factor, 2),
                'percent' => breakdown::number($factor * 100, 0)]);
        }
        $share = (float)($keys['share'] ?? 100) / 100;
        $full = ($contribution->teamgradesource ?? '') === team_grades::FULL;
        return get_string($full ? 'words_factor_full' : 'words_factor', 'mod_contribution', (object)[
            'factor' => format_float($factor, 2),
            'percent' => breakdown::number(100 * (1 - $share + $share * $factor), $share < 1 ? 1 : 0)]);
    }

    /**
     * What a student's factor in a round means.
     *
     * @param stdClass $round The round.
     * @param stdClass $row The student's result in it (factor, fallbackused, flags).
     * @param bool $shielded Whether the number is not shown (local\results\shield).
     * @return string
     */
    public static function round(stdClass $round, stdClass $row, bool $shielded): string {
        $out = [];
        $flags = explode(',', (string)($row->flags ?? ''));
        $fallback = (string)($row->fallbackused ?? '');
        if (in_array(scores::FLAG_TEAM_NONPARTICIPATION, $flags, true)) {
            $out[] = get_string('words_round_nobody', 'mod_contribution');
        } else if ($fallback !== '') {
            $out[] = get_string('words_round_fallback_' . $fallback, 'mod_contribution');
        } else if ($shielded) {
            $out[] = get_string('words_round_toofew', 'mod_contribution');
        } else if ($row->factor !== null) {
            $out[] = get_string('words_round_' . $round->roundtype, 'mod_contribution', breakdown::number(
                100 * (float)$row->factor,
                0
            ));
        }
        if (empty($round->countsforgrade)) {
            $out[] = get_string('words_round_notcounted', 'mod_contribution');
        }
        return implode(' ', $out);
    }

    /**
     * What a student's place in a round means.
     *
     * @param stdClass|null $place The place (local\results\position:place()).
     * @param bool $rank Whether the exact place is shown, or only the third.
     * @return string Empty for someone not placed: the place itself says why.
     */
    public static function place(?stdClass $place, bool $rank): string {
        if (empty($place->placed)) {
            return '';
        }
        if (!$rank) {
            return get_string('words_place_' . $place->band, 'mod_contribution');
        }
        $above = (int)$place->place - 1;
        return get_string(['words_place_first', 'words_place_one'][$above] ?? 'words_place_rank', 'mod_contribution', $above);
    }
}
