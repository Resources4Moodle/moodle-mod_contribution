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

/**
 * English strings for the formula calculator.
 *
 * @package    contributioncalc_formula
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['calcformula'] = 'Formula';
$string['calcformula_help'] = 'The grade before penalties, written with variables in double square brackets and Moodle\'s calculation functions (min, max, average, sum, round, floor, ceil). For example: [[team]] * min([[factor]], 1).

Variables of the activity: [[team]] the team grade, [[max]] the maximum grade, [[factor]] the combined factor after the limits, [[penalty]] the total penalty in percent, [[teacher]] a teacher\'s mark (0 for now).

Variables of each round, by its variable name (for a round named a): [[f_a]] the round factor (1 when the round is missing or left out), [[n_a]] the number of raters, [[norm_a]] the normalised score from 0 to 1, [[self_a]] the self-placement score, [[done_a]] 1 when the person submitted the round, [[late_a]] the hours late, [[pen_a]] the round\'s penalty in percent.

A result below 0 counts as 0 and one above the maximum as the maximum. The formula is checked when you save: a variable the activity does not have is named in the error.

A round that caps the factor of someone who did not rate on time ("Cap the factor at") caps [[factor]] and the round factors [[f_...]] alike for that person; a formula that names neither cannot be used with such a cap.';
$string['description'] = 'The grade before penalties comes from your own formula of the team grade, the factors and the other values of each round.';
$string['err_formula_empty'] = 'Write a formula, or choose another calculator.';
$string['err_formula_nonumber'] = 'The formula does not give a number.';
$string['err_formula_sample'] = 'The formula cannot be worked out with sample values: {$a}';
$string['err_formula_unknownvar'] = 'The formula uses [[{$a}]], which this activity does not have. Check the spelling, or add the round whose variable name it uses first.';
$string['pluginname'] = 'Formula';
$string['privacy:metadata'] = 'The formula calculator stores no personal data; Contribution 360 keeps the formula and the results.';
$string['setting_appliespenalties'] = 'My formula already applies penalties';
$string['setting_appliespenalties_help'] = 'Off (the default): the penalties are taken off the formula\'s result, so they are always built into the grade. On: the formula\'s result is the grade, and the formula itself uses [[penalty]] or the rounds\' [[pen_...]] values, so each penalty is taken off once.';
