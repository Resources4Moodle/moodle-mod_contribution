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
 * English strings for the WebPA calculator.
 *
 * @package    contributioncalc_webpa
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['description'] = 'Each person\'s grade is the team grade scaled by their combined factor: with a factor of 1.10 a team grade of 70 gives 77. A peer-assessed share below 100% scales only that part of the team grade.';
$string['pluginname'] = 'WebPA';
$string['privacy:metadata'] = 'The WebPA calculator stores no personal data; Contribution 360 keeps the results.';
$string['setting_share'] = 'Peer-assessed share (%)';
$string['setting_share_help'] = 'The part of the team grade that the factor scales, from 0 to 100. With 100 (the default) the grade is the team grade times the factor. With 40, 60% of the team grade is the same for everyone and the factor scales the other 40%: grade = team grade x (0.6 + 0.4 x factor).';
