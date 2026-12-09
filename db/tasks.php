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
 * Scheduled tasks of mod_contribution (Section 15.5). M4 adds the release of rounds on their release
 * date, M5 the cut-offs, reminders and gates, M5.1 the opening of rounds and the release at the final release
 * date, M7 the daily clean-up of old drafts. The adhoc tasks (calculation, integrity checks, one person's results,
 * completion, the release's follow-up) are queued by the code that needs them.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => '\mod_contribution\task\release_rounds',
        'blocking' => 0,
        'minute' => '*/15',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    // Openings (Section 15.5, brought forward from M7 by DECISIONS M5.1-06): rounds open when their trigger comes.
    [
        'classname' => '\mod_contribution\task\open_rounds',
        'blocking' => 0,
        'minute' => '*/5',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    // Cut-offs (Section 15.5, M5): rounds past their cut-off close, raters past theirs become missed.
    [
        'classname' => '\mod_contribution\task\close_rounds',
        'blocking' => 0,
        'minute' => '*/5',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    // Reminders (Section 9.9, M5).
    [
        'classname' => '\mod_contribution\task\send_reminders',
        'blocking' => 0,
        'minute' => '*/15',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    // The grade gates open at the final release date (Section 9.3, decision D11, M5).
    [
        'classname' => '\mod_contribution\task\release_gates',
        'blocking' => 0,
        'minute' => 'R',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    // Old drafts: the ratings never submitted of rounds released long ago (Section 15.5, M7).
    [
        'classname' => '\mod_contribution\task\cleanup_drafts',
        'blocking' => 0,
        'minute' => 'R',
        'hour' => 'R',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
