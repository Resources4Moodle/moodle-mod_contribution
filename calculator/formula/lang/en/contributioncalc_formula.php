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
$string['calcformula_help'] = 'How the grade is worked out before penalties. Start from the example, and change it only if you need more: [[team]] * min([[factor]], 1) is the team grade times the factor, and never more than the team grade.

With a team grade of 70, a factor of 0.9 gives 63, and one of 1.2 gives 70. You can use Moodle\'s functions min, max, average, sum, round, floor and ceil, and these:

* [[team]] the team grade, [[max]] the maximum grade, [[factor]] the contribution factor, [[penalty]] all penalties in %.
* For a round named a: [[f_a]] the person\'s factor in it, [[n_a]] how many people rated them, [[norm_a]] their score from 0 to 1, [[self_a]] where they placed themselves, [[done_a]] 1 if they submitted, [[late_a]] how many hours late, [[pen_a]] its penalty in %.

A result below 0 counts as 0, and one above the maximum as the maximum. The formula is checked when you save, and a name the activity does not have is refused.';
$string['description'] = 'You write how the grade is worked out from the team grade, the factors and other values of each round.';
$string['err_formula_empty'] = 'Write a formula, or choose another calculator.';
$string['err_formula_nonumber'] = 'The formula does not give a number.';
$string['err_formula_sample'] = 'The formula cannot be worked out with sample values: {$a}';
$string['err_formula_unknownvar'] = 'The formula uses [[{$a}]], which this activity does not have. Check the spelling, or add the round whose variable name it uses first.';
$string['pluginname'] = 'Formula';
$string['privacy:metadata'] = 'The formula calculator stores no personal data; Contribution 360 keeps the formula and the results.';
$string['setting_appliespenalties'] = 'My formula already applies penalties';
$string['setting_appliespenalties_help'] = 'Whether your formula takes the penalties off itself. Leave it off unless it uses [[penalty]], the total penalty in %, or [[pen_a]], the penalty of a round named a.

Off: penalties are taken off what the formula gives.';
