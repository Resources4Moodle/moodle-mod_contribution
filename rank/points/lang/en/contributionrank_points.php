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

$string['description'] = 'Each rater shares points among the people they rate. It shows how much more one person did than another. Suits most rounds within a team.';
$string['err_mingap'] = 'The gap cannot be larger than the points to share.';
$string['err_points_allequal'] = 'Everyone has the same points. Some people may get the same, but not everyone: show who did more and who did less.';
$string['err_points_gap'] = 'Any two people must get points at least {$a} apart.';
$string['err_points_range'] = 'Give each person a whole number of points from 0 to {$a}.';
$string['err_points_spread'] = 'The highest and lowest must be at least {$a->points} points apart. Yours are {$a->given} apart.';
$string['err_points_sum'] = 'The points add up to {$a->sum}; they must add up to {$a->total}.';
$string['err_points_tie'] = 'Two people have the same points. Rankings are forced: give every person a different number of points.';
$string['gap_apart'] = 'Any two people must get points at least {$a} apart.';
$string['gap_different'] = 'No two people may get the same points.';
$string['gap_none'] = 'This round asks for different points, but {$a->total} points are too few for that among {$a->people} people.';
$string['gap_smaller'] = 'This round asks for {$a->asked} apart, but {$a->total} points are too few for that among {$a->people} people.';
$string['gap_ties'] = 'Some people may get the same points, but not everyone.';
$string['list_limit'] = 'With {$a->total} points and a gap of {$a->gap}, at most {$a->people} people.';
$string['list_limit_spread'] = 'With {$a->total} points, a gap of {$a->gap} and {$a->spread} points between the highest and the lowest, at most {$a->people} people.';
$string['list_needs'] = 'at least {$a} points';
$string['list_needs_none'] = 'more than the {$a} points a round can share';
$string['newrule_confirmflat'] = 'A rater who gives everyone (nearly) the same points is asked to say why.';
$string['newrule_equalrule'] = 'Equal points: {$a}.';
$string['newrule_minspread'] = 'Minimum spread between the highest and the lowest points: {$a->spread}% ({$a->of}).';
$string['pluginname'] = 'Points';
$string['pointsleft'] = '{$a->sum} of {$a->total} points given';
$string['privacy:metadata'] = 'The Points ranking method stores no personal data; Contribution 360 keeps the ratings.';
$string['selfshare'] = 'Your share of the {$a->total} points, for a team of {$a->size} (an equal share is {$a->equal})';
$string['setting_confirmflat'] = 'Confirm a near-equal split';
$string['setting_confirmflat_help'] = 'Whether a rater who gives everyone the same points, or nearly, must say why in one line. Leave it on: without it, an equal split is the easy way out.

Teachers read the line beside the integrity flag and on the review page, without a name where raters are hidden from teachers too. Rounds made before release 1.0.3 have it off.';
$string['setting_equalrule'] = 'Equal points';
$string['setting_equalrule_allowed'] = 'Allowed';
$string['setting_equalrule_help'] = 'Whether two people may get the same points. "Ties allowed, but not everyone equal", the default, is fair to people who did the same and still asks for a difference somewhere.

* Allowed: people may get the same points, even all of them.
* Ties allowed, but not everyone equal: at least one person must get more or less than another.
* No ties: everyone gets different points.';
$string['setting_equalrule_notall'] = 'Ties allowed, but not everyone equal';
$string['setting_equalrule_noties'] = 'No ties (forced ranking, with a minimum gap)';
$string['setting_mingap'] = 'Minimum gap between points';
$string['setting_mingap_help'] = 'How far apart any two people\'s points must be under "No ties". The default is 1. A list too long for the gap uses the largest gap that fits, and the rater is told.';
$string['setting_minspread'] = 'Minimum spread (%)';
$string['setting_minspread_help'] = 'How far apart a rater\'s highest and lowest points must be at least. It stops friends from giving each other nearly the same. The default, 30% of an equal share, suits most rounds; 0 turns it off.

For example, with 100 points it asks for 10 points between the highest and the lowest of three people, and 15 between two.

In a team whose members truly did the same, raters must still show a small difference. If team-mates agree to take turns at the top, the check "Turns at the top" shows you.';
$string['setting_minspreadof'] = 'Minimum spread is a percentage of';
$string['setting_minspreadof_help'] = 'What the minimum spread is a percentage of. Leave it at "An equal share" unless your round was set up before release 1.0.5.

* An equal share: the points divided by the number of people rated. The rule is then as hard for a team of three as for one of ten.
* The total: all the points. In a large team this can ask for a very wide spread.';
$string['setting_minspreadof_share'] = 'An equal share';
$string['setting_minspreadof_total'] = 'The total';
$string['setting_nearequal'] = 'Near-equal threshold';
$string['setting_nearequal_help'] = 'How close all of a rater\'s points must be to count as nearly equal. The default, 5, suits most rounds: 5 points between the highest and the lowest when there are 100 to share.

Such a rater is asked to say why, and teachers get a flag.';
$string['setting_total'] = 'Points to share';
$string['setting_total_help'] = 'How many points each rater shares out. 100 is easy to think in.';
$string['warning_listtoolong_blocking'] = '{$a->count} lists of people to rate are too long for "No ties". {$a->limit} Too long: {$a->lists}. Give raters more points to share, lower the minimum gap, or choose "Ties allowed, but not everyone equal".';
$string['warning_listtoolong_blocking_one'] = '1 list of people to rate is too long for "No ties". {$a->limit} Too long: {$a->lists}. Give raters more points to share, lower the minimum gap, or choose "Ties allowed, but not everyone equal".';
$string['warning_listtoolong_warning'] = '{$a->count} lists of people to rate are too long for "No ties". {$a->limit} Too long: {$a->lists}. The round can open: each of these lists uses the largest gap that fits, and its rater is told.';
$string['warning_listtoolong_warning_one'] = '1 list of people to rate is too long for "No ties". {$a->limit} Too long: {$a->lists}. The round can open: this list uses the largest gap that fits, and its rater is told.';
