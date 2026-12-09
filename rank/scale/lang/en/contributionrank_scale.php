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

$string['description'] = 'Raters rate each person on a scale, once for each criterion of the round, for example from 1 (very little) to 5 (a great deal). People are rated one by one, so two people may get the same step.';
$string['err_nocriteria'] = 'Rating on a scale needs at least one criterion.';
$string['err_steps'] = 'Choose a step from 1 to {$a}.';
$string['pluginname'] = 'Scale, per criterion';
$string['privacy:metadata'] = 'The scale ranking method stores no personal data; Contribution 360 keeps the ratings.';
$string['scalehigh'] = 'a great deal';
$string['scalelow'] = 'very little';
$string['setting_steps'] = 'Steps on the scale';
$string['setting_steps_help'] = 'Raters choose a step from 1 (very little) to this number (a great deal) for each person and criterion. The default is 5.';
$string['stepof'] = '{$a->step} of {$a->steps}';
