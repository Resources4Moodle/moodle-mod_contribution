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

$string['description'] = 'Each person\'s grade is the team\'s grade times their contribution factor: with a factor of 1.10, a team\'s grade of 70 gives 77. The factor can be set to change only a part of the team\'s grade.';
$string['pluginname'] = 'WebPA';
$string['privacy:metadata'] = 'The WebPA calculator stores no personal data; Contribution 360 keeps the results.';
$string['setting_share'] = 'Part of the team\'s grade the factor changes (%)';
$string['setting_share_help'] = 'How much of the team\'s grade the contribution factor can change. With 100%, the default, all of it; a lower number is gentler.

For example, with 40% everyone in the team keeps 60% of the team\'s grade. With a team\'s grade of 80 and a factor of 0.5, that gives 48 + 32 × 0.5 = 64.';
