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
 * Message providers of mod_contribution (Section 15.4). M3.1 adds "new people to rate" (owner's decision
 * D23), M4 "results released", M5 and M6 theirs, M7 "round open" and "flags ready". Section 15.4's "overdue" is the
 * reminders after the due date (DECISIONS M5-13); its "override_proposed" and "override_decided" are "review" (M6-05).
 * Each user's notification preferences decide how a notice reaches them; popup and email are on by default, and the
 * mobile app's push notifications (airnotifier) for the notices students receive, as core's assignment and quiz have
 * them (QA-04).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$messageproviders = [
    // Results of a round, or of the activity, were released (Section 12.3, 15.4).
    'released' => [
        'capability' => 'mod/contribution:viewownresults',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // A teacher changed a released result, or reopened an adjudicated one (M4.1).
    'resultchanged' => [
        'capability' => 'mod/contribution:viewownresults',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // A teacher's change in an open round gave the rater new people to rate.
    'newpairs' => [
        'capability' => 'mod/contribution:rate',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // A reminder to rate, with the person's due date, the penalty and what stays hidden (Section 9.9, M5).
    'reminder' => [
        'capability' => 'mod/contribution:rate',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // A team lead missed a round (Section 9.6, M5): to the teachers of the lead's team.
    'lead_missed' => [
        'capability' => 'mod/contribution:viewreports',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED,
        ],
    ],
    // Extensions and excusals (Section 9.8, M5): a new request to the teachers, a decision to the student.
    'excusal' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // The final release date passed but the results could not be released (DECISIONS M5.1-01): to the teachers
    // who release.
    'releasewaiting' => [
        'capability' => 'mod/contribution:release',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // The final release date released results that were flagged and not reviewed (DECISIONS M5.1-23): to the
    // teachers who release, naming the people.
    'finalreleased' => [
        'capability' => 'mod/contribution:release',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // The review (Section 13.3, M6): a change of a result proposed (to the teachers who approve), a proposal decided
    // (to its proposer).
    'review' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // Appeals (Section 13.4, M6): a new appeal to the teachers who decide it, a decision with its response to the student.
    'appeal' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // A teacher writes, from an integrity flag, to the people it concerns (Section 11): the teacher's own words only.
    'flagmessage' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // A round opened: to its raters, with their due date (Section 15.4, M7).
    'roundopen' => [
        'capability' => 'mod/contribution:rate',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // A rating or a statement was entered on the student's behalf from the command line (SPEC 21.9): to the student, at
    // once, with who entered it, why and how to dispute it.
    'onbehalfentry' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'airnotifier' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
    // The integrity checks raised new flags: to the teachers who look at them, counted in their groups (15.4, M7).
    'flags_ready' => [
        'capability' => 'mod/contribution:moderate',
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED,
        ],
    ],
];
