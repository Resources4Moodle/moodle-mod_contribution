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
 * English strings for the "Points" ranking method.
 *
 * @package    contributionrank_points
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['description'] = 'Raters share a total of points between the people they rate. The ranking is read from the points, highest first; no two people may get the same points unless the round allows equal points.';
$string['err_mingap'] = 'The gap cannot be larger than the points to share.';
$string['err_points_gap'] = 'Any two people must get points at least {$a} apart.';
$string['err_points_range'] = 'Give each person a whole number of points from 0 to {$a}.';
$string['err_points_sum'] = 'The points add up to {$a->sum}; they must add up to {$a->total}.';
$string['err_points_tie'] = 'Two people have the same points. Rankings are forced: give every person a different number of points.';
$string['pluginname'] = 'Points';
$string['pointsleft'] = '{$a->sum} of {$a->total} points given';
$string['privacy:metadata'] = 'The Points ranking method stores no personal data; Contribution 360 keeps the ratings.';
$string['selfshare'] = 'Your share of the {$a->total} points, for a team of {$a->size} (an equal share is {$a->equal})';
$string['setting_allowequal'] = 'Allow equal points';
$string['setting_allowequal_help'] = 'Off (the default): rankings are forced, so no two people may get the same points and any two must be at least the minimum gap apart.

On: raters may give people the same points, for example 25 each to four people who contributed equally. The points must still add up to the total. A course policy may ask for this.';
$string['setting_mingap'] = 'Minimum gap between points';
$string['setting_mingap_help'] = 'Any two people must get points that differ by at least this much, so there are no ties. The default is 1. It applies only while equal points are not allowed.';
$string['setting_total'] = 'Points to share';
$string['setting_total_help'] = 'With points, raters share this many points between the people they rate. The ranking is read from the points, highest first.';
