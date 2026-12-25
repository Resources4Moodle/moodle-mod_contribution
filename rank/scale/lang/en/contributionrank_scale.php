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
 * English strings for the "Scale, per criterion" ranking method.
 *
 * @package    contributionrank_scale
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['description'] = 'Raters give each person a step on a scale, for example from 1 to 5, for each criterion. People are not compared with each other, so it suits rounds in which other teams rate.';
$string['err_level'] = 'Everyone has the same rating on every criterion. Show a difference on at least one criterion: who did more, and who did less?';
$string['err_nocriteria'] = 'Rating on a scale needs at least one criterion.';
$string['err_steps'] = 'Choose a step from 1 to {$a}.';
$string['newrule_confirmlevel'] = 'A rater who rates everyone (nearly) the same is asked to say why.';
$string['newrule_levelrule'] = 'A rater may not give everyone the same rating on every criterion.';
$string['pluginname'] = 'Scale, per criterion';
$string['privacy:metadata'] = 'The scale ranking method stores no personal data; Contribution 360 keeps the ratings.';
$string['scalehigh'] = 'a great deal';
$string['scalelow'] = 'very little';
$string['setting_confirmlevel'] = 'Ask why when ratings are level';
$string['setting_confirmlevel_help'] = 'Whether a rater who rates everyone the same, or nearly, must say why in one line. Leave it on unless your raters find it in the way.

Teachers read the line beside the integrity flag and on the review page, without a name where raters are hidden from teachers too. Rounds made before release 1.0.5 have it off.';
$string['setting_levelrule'] = 'Rule on level ratings';
$string['setting_levelrule_allowed'] = 'Allowed';
$string['setting_levelrule_help'] = 'Whether a rater may give everyone the same rating on every criterion. The default asks for a difference on at least one criterion, so that every list says something.

* Not everyone the same on every criterion: two people may still get the same, and everyone may be equal on some criteria.
* Allowed: any ratings are taken. Rounds made before release 1.0.5 have this.';
$string['setting_levelrule_notall'] = 'Not everyone the same on every criterion';
$string['setting_steps'] = 'Steps on the scale';
$string['setting_steps_help'] = 'How many steps the scale has, from 1 (very little) up. The default, 5, is familiar to most students.';
$string['stepof'] = '{$a->step} of {$a->steps}';
