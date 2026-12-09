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

namespace contributioncalc_formula;

/**
 * The formula engine (Section 10.4): a teacher's formula with variables written as [[name]], worked out
 * with core's calc_formula (lib/mathslib.php) and its functions (min, max, average, sum, round, floor,
 * ceil and others).
 *
 * calc_formula takes parameters named with lowercase letters only, so each [[name]] is replaced by a
 * letters-only name before the formula is parsed. A formula is checked on save: every variable must be
 * one the activity defines (the error names the first unknown one), and the formula must give a number
 * for sample values. When a person's values make it fail (a division by zero, say) that person gets no
 * grade and a flag for review; a result below 0 is 0 and above the maximum is the maximum (finish()).
 *
 * @package    contributioncalc_formula
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class formula {
    /** @var string[] Variables of the activity: team grade, maximum, combined factor, total penalty, teacher mark. */
    const GENERAL = ['team', 'max', 'factor', 'penalty', 'teacher'];

    /** @var string[] Variables of each round, written <prefix>_<round variable name>. */
    const PERROUND = ['f', 'n', 'norm', 'self', 'done', 'late', 'pen'];

    /** @var float The largest number a formula may give before it is treated as an error. */
    const HUGE = 1e12;

    /**
     * Every variable a formula may use in an activity whose rounds have these variable names.
     *
     * @param string[] $varnames The rounds' variable names.
     * @return string[]
     */
    public static function variables(array $varnames): array {
        $out = self::GENERAL;
        foreach ($varnames as $varname) {
            foreach (self::PERROUND as $prefix) {
                $out[] = $prefix . '_' . $varname;
            }
        }
        return $out;
    }

    /**
     * The variables a formula names, in order of first use.
     *
     * @param string $formula The formula.
     * @return string[]
     */
    public static function named(string $formula): array {
        preg_match_all('/\[\[([^\[\]]*)\]\]/', $formula, $matches);
        return array_values(array_unique(array_map('trim', $matches[1])));
    }

    /**
     * Sample values for checking a formula on save: a team grade of 80% of the maximum, factors of 1,
     * three raters, a middle normalised score, every round submitted on time, no penalty.
     *
     * @param string[] $varnames The rounds' variable names.
     * @param float $max The maximum grade.
     * @return array name => value
     */
    public static function sample_values(array $varnames, float $max): array {
        $values = ['team' => 0.8 * $max, 'max' => $max, 'factor' => 1.0, 'penalty' => 0.0, 'teacher' => 0.0];
        $sample = ['f' => 1.0, 'n' => 3.0, 'norm' => 0.5, 'self' => 1.0, 'done' => 1.0, 'late' => 0.0, 'pen' => 0.0];
        foreach ($varnames as $varname) {
            foreach ($sample as $prefix => $value) {
                $values[$prefix . '_' . $varname] = $value;
            }
        }
        return $values;
    }

    /**
     * Checks a formula: not empty, only known variables, a number for the sample values.
     *
     * @param string $formula The formula, without or with a leading "=".
     * @param string[] $varnames The rounds' variable names.
     * @param float $max The maximum grade.
     * @return string|null The error, or null when the formula is right.
     */
    public static function check(string $formula, array $varnames, float $max): ?string {
        if (trim($formula) === '') {
            return get_string('err_formula_empty', 'contributioncalc_formula');
        }
        $known = self::variables($varnames);
        foreach (self::named($formula) as $name) {
            if (!in_array($name, $known, true)) {
                return get_string('err_formula_unknownvar', 'contributioncalc_formula', s($name));
            }
        }
        $result = self::evaluate($formula, self::sample_values($varnames, $max));
        return is_string($result) ? get_string('err_formula_sample', 'contributioncalc_formula', s($result)) : null;
    }

    /**
     * Works out a formula with the values given.
     *
     * @param string $formula The formula, without or with a leading "=".
     * @param array $values Variable name => number.
     * @return float|string The result, or the reason it could not be worked out.
     */
    public static function evaluate(string $formula, array $values) {
        global $CFG;
        require_once($CFG->libdir . '/mathslib.php');
        $params = [];
        $index = 0;
        $missing = null;
        $expression = preg_replace_callback('/\[\[([^\[\]]*)\]\]/', function ($match) use (&$params, &$index, &$missing, $values) {
            $name = trim($match[1]);
            if (!array_key_exists($name, $values)) {
                $missing = $missing ?? $name;
                return '0';
            }
            $param = self::param_name($index++);
            $params[$param] = (float)$values[$name];
            return $param;
        }, ltrim(trim($formula), '='));
        if ($missing !== null) {
            return get_string('err_formula_unknownvar', 'contributioncalc_formula', s($missing));
        }
        $calc = new \calc_formula('=' . $expression, $params);
        $result = $calc->evaluate();
        if ($result === false) {
            $error = $calc->get_error();
            return $error ? (string)$error : get_string('err_formula_nonumber', 'contributioncalc_formula');
        }
        if (!is_numeric($result) || !is_finite((float)$result) || abs((float)$result) > self::HUGE) {
            return get_string('err_formula_nonumber', 'contributioncalc_formula');
        }
        return (float)$result;
    }

    /**
     * A parameter name made of lowercase letters only, as calc_formula needs: qa, qb ... qz, qba ...
     *
     * @param int $index The parameter's number, from 0.
     * @return string
     */
    protected static function param_name(int $index): string {
        $letters = '';
        do {
            $letters = chr(ord('a') + $index % 26) . $letters;
            $index = intdiv($index, 26);
        } while ($index > 0);
        return 'q' . $letters;
    }
}
