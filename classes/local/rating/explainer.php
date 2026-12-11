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

namespace mod_contribution\local\rating;

use mod_contribution\calc\registry as calculators;
use mod_contribution\calc\team_context;
use stdClass;

/**
 * "How your points become marks" (SPEC 23.5, the owner's C2): a worked example built from the activity's real settings
 * (team grade source, calculator and its peer share, factor limits, what a non-rater counts as, the maximum grade), with
 * an invented team of four and an invented team grade (70 per cent of the maximum). It shows that an equal split gives
 * everyone, the one who did little included, the same mark, and what a differentiated split does: each share over the
 * mean share is the factor, within the limits, and the activity's own calculator turns it into a mark, at most the
 * maximum grade. The formula calculator's marks depend on the teacher's formula: the example stops at the factors.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class explainer {
    /** @var int[] The invented equal split of 100 points among four. */
    const EQUAL = [25, 25, 25, 25];
    /** @var int[] The invented differentiated split of 100 points: the fourth did little. */
    const DIFFERENT = [35, 30, 25, 10];

    /**
     * The example for a points round.
     *
     * @param stdClass $contribution The activity.
     * @param int $total The round's points to share.
     * @return array {rows: [{name, equalpoints, equalfactor, equalgrade, points, factor, grade}], marks (bool), lines:
     *     [{text}], teamgrade, max}
     */
    public static function example(stdClass $contribution, int $total): array {
        $max = \mod_contribution\local\gradebook::internal_max($contribution);
        $teamgrade = round(0.7 * $max, 2);
        $calculator = calculators::for_activity($contribution);
        $marks = $calculator->get_type() !== 'formula';
        $equal = self::work_out($contribution, $calculator, self::EQUAL, $teamgrade, $max);
        $different = self::work_out($contribution, $calculator, self::DIFFERENT, $teamgrade, $max);
        $rows = [];
        $cell = function (float $points, stdClass $outcome) use ($marks): string {
            $a = (object)['points' => format_float($points, -1), 'factor' => format_float($outcome->factor, 2),
                'mark' => $marks ? format_float((float)$outcome->grade, 1) : ''];
            return get_string($marks ? 'explainer_cell_mark' : 'explainer_cell', 'mod_contribution', $a);
        };
        foreach (self::EQUAL as $i => $points) {
            $rows[] = [
                'name' => get_string('explainer_name' . ($i + 1), 'mod_contribution'),
                'equalcell' => $cell($points * $total / 100, $equal[$i]),
                'cell' => $cell(self::DIFFERENT[$i] * $total / 100, $different[$i]),
            ];
        }
        $lines = [];
        $lines[] = get_string(
            'explainer_teamgrade_' . ($contribution->teamgradesource === 'manual' ? 'manual' : 'linked'),
            'mod_contribution',
            format_float($teamgrade, 1)
        );
        $lines[] = get_string('explainer_factor', 'mod_contribution');
        $lines[] = get_string('explainer_limits', 'mod_contribution', (object)['min' => format_float(
            (float)$contribution->factorcapmin,
            2
        ), 'max' => format_float((float)$contribution->factorcapmax, 2)]);
        $share = (float)($calculator->decode($contribution->calcconfig ?? null)['share'] ?? 100);
        if ($marks && $share < 100) {
            $lines[] = get_string('explainer_share', 'mod_contribution', format_float($share, -1));
        }
        $lines[] = get_string($marks ? 'explainer_cap' : 'explainer_formula', 'mod_contribution', format_float($max, -1));
        $lines[] = get_string(
            'explainer_missing_' . (($contribution->missingrater ?? '') === 'equal' ? 'equal' : 'leaveout'),
            'mod_contribution'
        );
        $lines[] = get_string('explainer_equal', 'mod_contribution');
        return ['rows' => $rows, 'marks' => $marks, 'lines' => array_map(fn($text) => ['text' => $text], $lines),
            'teamgrade' => format_float($teamgrade, 1), 'max' => format_float($max, -1)];
    }

    /**
     * The factors and marks of the invented team for one split, through the activity's own calculator.
     *
     * @param stdClass $contribution The activity.
     * @param \mod_contribution\calc\calculator_base $calculator Its calculator.
     * @param int[] $split Points of 100, one per person.
     * @param float $teamgrade The invented team grade.
     * @param float $max The maximum grade.
     * @return stdClass[] By position: {factor, grade}.
     */
    protected static function work_out(
        stdClass $contribution,
        \mod_contribution\calc\calculator_base $calculator,
        array $split,
        float $teamgrade,
        float $max
    ): array {
        $context = team_context::make($contribution, 0, $max, $calculator->decode($contribution->calcconfig ?? null), []);
        $mean = array_sum($split) / count($split);
        $out = [];
        foreach ($split as $i => $points) {
            $raw = $points / $mean;
            $factor = max($context->factormin, min($context->factormax, $raw));
            $context->people[$i + 1] = (object)['userid' => $i + 1, 'groupid' => 0, 'teamgrade' => $teamgrade,
                'rawfactor' => $raw, 'factor' => $factor, 'penalty' => 0.0, 'penaltylines' => [], 'factorcap' => null,
                'participation' => [], 'flags' => [], 'rounds' => [], 'teacher' => 0.0, 'nraters' => 3];
            $out[$i] = (object)['factor' => $factor, 'grade' => null];
        }
        if ($calculator->get_type() !== 'formula') {
            foreach ($calculator->calculate($context) as $userid => $result) {
                $out[$userid - 1]->grade = (float)$result->grade;
            }
        }
        return $out;
    }
}
