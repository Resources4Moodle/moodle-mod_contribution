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

$string['description'] = 'Raters share a total of points between the people they rate. The ranking is read from the points, highest first; the round decides whether two people may get the same points.';
$string['err_mingap'] = 'The gap cannot be larger than the points to share.';
$string['err_points_allequal'] = 'Everyone has the same points. This round allows equal points for some people, not for everyone: show who did more and who did less.';
$string['err_points_gap'] = 'Any two people must get points at least {$a} apart.';
$string['err_points_range'] = 'Give each person a whole number of points from 0 to {$a}.';
$string['err_points_spread'] = 'The highest and the lowest points must be at least {$a->points} apart ({$a->spread} in 100) in this round.';
$string['err_points_sum'] = 'The points add up to {$a->sum}; they must add up to {$a->total}.';
$string['err_points_tie'] = 'Two people have the same points. Rankings are forced: give every person a different number of points.';
$string['pluginname'] = 'Points';
$string['pointsleft'] = '{$a->sum} of {$a->total} points given';
$string['privacy:metadata'] = 'The Points ranking method stores no personal data; Contribution 360 keeps the ratings.';
$string['selfshare'] = 'Your share of the {$a->total} points, for a team of {$a->size} (an equal share is {$a->equal})';
$string['setting_confirmflat'] = 'Confirm a near-equal split';
$string['setting_confirmflat_help'] = 'On (the default for new rounds): a rater who gives everyone the same, or nearly the same, points is asked "Is that what happened?" and must say why in one line before the ratings are submitted. The line is shown to teachers.

Off: no such step (rounds made before release 1.0.3 have it off).';
$string['setting_equalrule'] = 'Equal points';
$string['setting_equalrule_allowed'] = 'Allowed';
$string['setting_equalrule_help'] = 'Whether two people may get the same points.

* Allowed: raters may give people the same points, even everyone.
* Ties allowed, but not everyone equal (the default): two people may share points, but a rater cannot give everyone the same; they must show who did more and who did less.
* No ties: no two people may get the same points, and any two must be at least the minimum gap apart (forced ranking).

A list of one person is never held to this rule.';
$string['setting_equalrule_noties'] = 'No ties (forced ranking, with a minimum gap)';
$string['setting_equalrule_notall'] = 'Ties allowed, but not everyone equal';
$string['setting_mingap'] = 'Minimum gap between points';
$string['setting_mingap_help'] = 'Any two people must get points that differ by at least this much, so there are no ties. The default is 1. It applies only to the rule "No ties".';
$string['setting_minspread'] = 'Minimum spread';
$string['setting_minspread_help'] = 'The highest and the lowest points a rater gives must be at least this far apart, in points per 100 of the total (scaled to the total: 10 of 100 is 20 of 200). It answers "close marks for friends": a rater cannot give everyone nearly the same. 0 (the default) turns it off. A list of one person is never held to it.';
$string['setting_nearequal'] = 'Near-equal threshold';
$string['setting_nearequal_help'] = 'A split whose highest and lowest points are at most this far apart, in points per 100 of the total, counts as nearly equal: the rater is asked to confirm it (when "Confirm a near-equal split" is on) and the integrity check "Equal and near-equal shares" looks at it. The default is 5.';
$string['setting_total'] = 'Points to share';
$string['setting_total_help'] = 'With points, raters share this many points between the people they rate. The ranking is read from the points, highest first.';
