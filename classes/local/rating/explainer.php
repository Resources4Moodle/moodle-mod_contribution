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
use mod_contribution\local\calculation\scores;
use mod_contribution\local\calculation\team_grades;
use mod_contribution\local\results\breakdown;
use mod_contribution\local\round\round_manager;
use mod_contribution\rank\method_base;
use stdClass;

/**
 * "Show me an example": a worked example built from the activity's real settings (team grade source, calculator and the
 * part of the team grade the factor changes, lowest and highest factor, what a non-rater counts as, the maximum grade),
 * with an invented team of four and an invented team grade (70 per cent of the maximum, or full marks where every team
 * starts from them).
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
    /** @var int[] The four in order, by what a place is worth: the first place 4, the last 1. */
    const ORDER = [4, 3, 2, 1];

    /**
     * The example for a round, or for the activity as a whole.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round, for its minimum number of raters; null for the activity.
     * @param string $widget How the round rates (a WIDGET_ constant of the ranking method), or '' for factors and marks
     *     only.
     * @param array $config The ranking method's configuration (total, steps).
     * @param int $userid Who reads it.
     * @return array {rows: [{name, equalcell, cell}], equal (whether everyone can get the same), marks (bool), lines:
     *     [{text}], teamgrade}
     */
    public static function example(
        stdClass $contribution,
        ?stdClass $round = null,
        string $widget = '',
        array $config = [],
        int $userid = 0
    ): array {
        $max = \mod_contribution\local\gradebook::internal_max($contribution);
        $full = $contribution->teamgradesource === team_grades::FULL;
        $teamgrade = $full ? $max : round(0.7 * $max, 2);
        $calculator = calculators::for_activity($contribution);
        $marks = $calculator->get_type() !== 'formula' && (float)($contribution->grade ?? 0) != 0;
        [$same, $different, $say] = self::values($widget, $config);
        $equal = $same ? self::work_out($contribution, $calculator, $same, $teamgrade, $max) : [];
        $apart = self::work_out($contribution, $calculator, $different, $teamgrade, $max);
        $cell = function (int $i, array $values, array $outcomes) use ($marks, $say): string {
            $said = $say ? [$say($i, $values[$i])] : [];
            $said[] = get_string('explainer_cell_factor', 'mod_contribution', format_float($outcomes[$i]->factor, 2));
            if ($marks) {
                $said[] = get_string('explainer_cell_mark', 'mod_contribution', format_float($outcomes[$i]->grade, 1));
            }
            return implode(', ', $said);
        };
        $rows = [];
        foreach (array_keys($different) as $i) {
            $rows[] = ['name' => get_string('explainer_name' . ($i + 1), 'mod_contribution'),
                'equalcell' => $same ? $cell($i, $same, $equal) : null, 'cell' => $cell($i, $different, $apart)];
        }
        return ['rows' => $rows, 'equal' => (bool)$same, 'marks' => $marks, 'lines' => array_map(
            fn($text) => ['text' => $text],
            self::lines($contribution, self::silent($contribution, $round, $userid), $widget, $marks, $teamgrade, $max)
        ), 'teamgrade' => format_float($teamgrade, 1)];
    }

    /**
     * What the invented people are given: the same for everyone, and what follows each one's work, with how a value is
     * said.
     *
     * @param string $widget How the round rates, or ''.
     * @param array $config The ranking method's configuration.
     * @return array [int[] the same for all, empty where an order allows no ties; int[] by work; callable|null fn(int
     *     $position, int $value): string]
     */
    protected static function values(string $widget, array $config): array {
        switch ($widget) {
            case method_base::WIDGET_NUMBER:
                $total = (int)($config['total'] ?? 100);
                return [self::EQUAL, self::DIFFERENT, fn(int $i, int $value) => get_string(
                    'explainer_cell_points',
                    'mod_contribution',
                    breakdown::number($value * $total / 100)
                )];
            case method_base::WIDGET_LIST:
                return [[], self::ORDER, fn(int $i) => get_string('explainer_cell_place', 'mod_contribution', $i + 1)];
            case method_base::WIDGET_SCALE:
                $steps = max(2, (int)($config['steps'] ?? 5));
                $middle = (int)ceil($steps / 2);
                $say = fn(int $i, int $value) => get_string('explainer_cell_step', 'mod_contribution', $value);
                return [array_fill(0, 4, $steps), [$steps, max($middle, $steps - 1), $middle, 1], $say];
        }
        return [self::EQUAL, self::DIFFERENT, null];
    }

    /**
     * What the activity's settings do, one sentence each.
     *
     * @param stdClass $contribution The activity.
     * @param string $silent What someone who does not rate counts as (silent()).
     * @param string $widget How the round rates, or ''.
     * @param bool $marks Whether the example has marks.
     * @param float $teamgrade The invented team grade.
     * @param float $max The maximum grade.
     * @return string[]
     */
    protected static function lines(
        stdClass $contribution,
        string $silent,
        string $widget,
        bool $marks,
        float $teamgrade,
        float $max
    ): array {
        $graded = (float)($contribution->grade ?? 0) != 0;
        $lines = [];
        if ($graded) {
            $source = ['manual' => 'manual', team_grades::FULL => 'full'][$contribution->teamgradesource] ?? 'linked';
            $lines[] = get_string('explainer_teamgrade_' . $source, 'mod_contribution', format_float($teamgrade, 1));
        }
        $lines[] = get_string(
            $widget === method_base::WIDGET_NUMBER ? 'explainer_factor' : 'explainer_factor_other',
            'mod_contribution'
        );
        $lines[] = get_string('explainer_limits', 'mod_contribution', (object)['min' => format_float(
            (float)$contribution->factorcapmin,
            2
        ), 'max' => format_float((float)$contribution->factorcapmax, 2)]);
        $calculator = calculators::for_activity($contribution);
        $share = (float)($calculator->decode($contribution->calcconfig ?? null)['share'] ?? 100);
        if ($marks && $share < 100) {
            $lines[] = get_string('explainer_share', 'mod_contribution', format_float($share, -1));
        }
        if ($graded) {
            $lines[] = get_string($marks ? 'explainer_cap' : 'explainer_formula', 'mod_contribution', format_float($max, -1));
        }
        $lines[] = $silent;
        if ($widget !== method_base::WIDGET_LIST) {
            $lines[] = get_string('explainer_equal', 'mod_contribution');
        }
        return $lines;
    }

    /**
     * What a team-mate who does not rate counts as: left out; or as having given everyone the same, as long as enough
     * people really rated, with what happens otherwise.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round, or null for the activity.
     * @param int $userid Who reads it: how many are asked to rate them counts.
     * @return string
     */
    public static function silent(stdClass $contribution, ?stdClass $round, int $userid = 0): string {
        global $DB;
        if (($contribution->missingrater ?? '') !== scores::MISSING_EQUAL) {
            return get_string('explainer_missing_leaveout', 'mod_contribution');
        }
        if (!$round || empty($round->minreal)) {
            return get_string('explainer_missing_equal', 'mod_contribution');
        }
        // The number that holds for the reader: the round's, or its share of the people asked to rate them.
        $needed = max(1, scores::needed($round, round_manager::get_type((string)$round->roundtype), $DB->count_records(
            'contribution_allocation',
            ['roundid' => $round->id, 'rateeid' => $userid, 'optional' => 0]
        )));
        return get_string($needed === 1 ? 'explainer_missing_equal_one' : 'explainer_missing_equal_n', 'mod_contribution', (object)[
            'n' => $needed, 'fewer' => get_string('explainer_fewer_' . $round->fallback, 'mod_contribution')]);
    }

    /**
     * The factors and marks of the invented team for one set of ratings, through the activity's own calculator.
     *
     * @param stdClass $contribution The activity.
     * @param \mod_contribution\calc\calculator_base $calculator Its calculator.
     * @param int[] $split What each person was given.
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
