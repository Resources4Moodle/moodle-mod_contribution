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

use mod_contribution\local\calculation\team_grades;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The grade breakdown of a student's results page (Section 12.4, item 1): how the grade was worked out, line by line,
 * from the stored result: the team grade, the contribution factor, the grade before penalties, each penalty with its
 * reason in plain words ("Missed Cross-team round: minus 10%"), the grade floor when it was used, and the grade.
 *
 * Display only: the lines are the breakdown the calculation stored with the result (its JSON lines, written by the
 * calculator and the engine), so the page says what the gradebook was given and nothing is worked out again. A
 * penalty reads "minus" in words, its percentage without needless zeros; the other lines read as the gradebook's
 * feedback does (local\gradebook::breakdown_lines()), grades and factors with two decimals. A line this version has
 * no words for is left out.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class breakdown {
    /** @var string A step of the working: a value the grade is made from, or a total. */
    const STEP = 'step';
    /** @var string A penalty taken off, with its reason. */
    const PENALTY = 'penalty';
    /** @var string Something said on the way that takes nothing off: an excusal, an extension, the cap on penalties. */
    const NOTE = 'note';
    /** @var string The grade. */
    const FINAL = 'final';

    /** @var string[] The penalties for not taking part (Section 9.4): each a line of its own, the amount in words. */
    const DEDUCTIONS = ['pen_late', 'pen_late_lead', 'pen_missed', 'pen_missed_lead', 'pen_quality', 'pen_qualitymissed',
        'pen_qualitymissed_lead', 'pen_dep_late', 'pen_dep_missed'];

    /** @var string[] The lines that take nothing off. */
    const NOTES = ['pen_excused', 'pen_extended', 'pen_corelate', 'pen_capped', 'pen_capped_lead', 'teamgrade_missing',
        'nograde', 'formula_error'];

    /** @var string[] The lines whose number is a percentage. */
    const PERCENT_LINES = ['penalty', 'share', 'penaltyreview'];

    /** @var string[] The values of a penalty's line that are percentages. */
    const PERCENT_VALUES = ['value', 'sum', 'cap'];

    /**
     * The lines of a result's breakdown, in plain words.
     *
     * @param stdClass $result The result (its breakdown JSON).
     * @param stdClass $contribution The activity: its team grade source; its rounds, by name.
     * @param stdClass[]|null $rounds The activity's rounds by id, when the caller has them.
     * @return stdClass[] {key, kind (STEP, PENALTY, NOTE or FINAL), text}
     */
    public static function lines(stdClass $result, stdClass $contribution, ?array $rounds = null): array {
        $fullmarks = ($contribution->teamgradesource ?? '') === team_grades::FULL;
        $manager = get_string_manager();
        $out = [];
        foreach (json_decode((string)($result->breakdown ?? ''), true) ?: [] as $line) {
            $key = is_array($line) ? clean_param((string)($line['key'] ?? ''), PARAM_ALPHANUMEXT) : '';
            $string = self::string_for($key, $fullmarks);
            if ($key === '' || !$manager->string_exists($string, 'mod_contribution')) {
                continue;
            }
            $value = $line['value'] ?? null;
            if (is_array($value)) {
                $rounds = $rounds ?? round_manager::get_rounds((int)$contribution->id);
                $value = self::values($key, $value, $rounds, $contribution);
            } else {
                $value = self::value($key, $value);
            }
            $out[] = (object)['key' => $key, 'kind' => self::kind($key),
                'text' => get_string($string, 'mod_contribution', $value)];
        }
        return $out;
    }

    /**
     * The kind of a line, which the page shows in its own way (a penalty set in, the grade in bold).
     *
     * @param string $key The line's key, as stored.
     * @return string STEP, PENALTY, NOTE or FINAL.
     */
    public static function kind(string $key): string {
        if ($key === 'final') {
            return self::FINAL;
        }
        if (in_array($key, self::DEDUCTIONS, true) || in_array($key, ['factorcap', 'factorcapblend', 'penaltyreview'], true)) {
            return self::PENALTY;
        }
        if (in_array($key, self::NOTES, true)) {
            return self::NOTE;
        }
        return self::STEP;
    }

    /**
     * A percentage as the lines show it: up to two decimals, no needless zeros ("10", "2.5").
     *
     * @param float $value The percentage.
     * @return string
     */
    public static function percent(float $value): string {
        return format_float($value, 2, true, true);
    }

    /**
     * The string of a line: the results page's own for a penalty and the total ("minus"), the breakdown's otherwise;
     * with full marks as the team grade source the team grade reads "Full marks" (DECISIONS M4-35).
     *
     * @param string $key The line's key.
     * @param bool $fullmarks Whether the team grade is full marks.
     * @return string
     */
    protected static function string_for(string $key, bool $fullmarks): string {
        if (in_array($key, self::DEDUCTIONS, true) || $key === 'penalty') {
            return 'results_line_' . $key;
        }
        return 'breakdown_' . ($fullmarks && $key === 'teamgrade' ? 'fullmarks' : $key);
    }

    /**
     * The value of a line holding one value, ready for its string.
     *
     * @param string $key The line's key.
     * @param mixed $value The stored value.
     * @return string|null
     */
    protected static function value(string $key, $value): ?string {
        if (!is_numeric($value)) {
            return $value === null ? null : (string)$value;
        }
        if (in_array($key, self::PERCENT_LINES, true)) {
            return self::percent((float)$value);
        }
        if ($key === 'ratingsleftout' || $key === 'ratersweighted') {
            // A count of ratings.
            return (string)(int)$value;
        }
        return format_float((float)$value, 2);
    }

    /**
     * The values of a structured line, ready for its string: rounds by their name now (plain text: the lines are text,
     * which the page's template escapes, so "R&D" reads as typed), dates as dates, a penalty's percentages without
     * needless zeros, other numbers with two decimals.
     *
     * @param string $key The line's key.
     * @param array $values The stored values.
     * @param stdClass[] $rounds The activity's rounds, by id.
     * @param stdClass $contribution The activity.
     * @return stdClass
     */
    protected static function values(string $key, array $values, array $rounds, stdClass $contribution): stdClass {
        $context = null;
        $name = function ($id) use ($rounds, $contribution, &$context): string {
            $round = $rounds[(int)$id] ?? null;
            if (!$round) {
                return get_string('breakdown_roundgone', 'mod_contribution');
            }
            $context = $context ?? round_manager::get_context($contribution);
            return format_string($round->name, true, ['context' => $context, 'escape' => false]);
        };
        $penalty = str_starts_with($key, 'pen_');
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $out = new stdClass();
        foreach ($values as $field => $value) {
            if (in_array($field, ['round', 'earlier'], true)) {
                $out->$field = $name($value);
            } else if ($field === 'rounds') {
                $out->$field = implode(', ', array_map($name, (array)$value));
            } else if (in_array($field, ['due', 'cutoff'], true)) {
                $out->$field = userdate((int)$value, $format);
            } else if ($field === 'n') {
                // A count (of reviews, RB-11b).
                $out->$field = (string)(int)$value;
            } else if ($field === 'weight' && is_numeric($value)) {
                $out->$field = self::percent((float)$value);
            } else if (is_numeric($value)) {
                $out->$field = $penalty && in_array($field, self::PERCENT_VALUES, true) ? self::percent((float)$value)
                    : format_float((float)$value, 2);
            } else {
                $out->$field = (string)$value;
            }
        }
        return $out;
    }
}
