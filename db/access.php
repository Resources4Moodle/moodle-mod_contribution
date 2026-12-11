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
 * Capabilities of mod_contribution (Section 16).
 *
 * Only the capabilities some code checks are defined; each other capability of Section 16 arrives
 * with the milestone that checks it (docs/DECISIONS.md, R1-05), because a capability's name is
 * permanent once sites give it to roles. Team leads get no capability here: their extra rights come
 * from the activity's lead flag through a code check, gated by an activity setting.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$capabilities = [
    // Checked by core when the activity is added to a course.
    'mod/contribution:addinstance' => [
        'riskbitmask' => RISK_XSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
        'clonepermissionsfrom' => 'moodle/course:manageactivities',
    ],
    'mod/contribution:view' => [
        'captype' => 'read',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'student' => CAP_ALLOW,
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Who takes part in rounds: the participants are the team members who hold it (DECISIONS M2-04).
    'mod/contribution:rate' => [
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],
    // Writes a contribution statement, shown beside the author's alias in cross-team rounds (Section 8.5).
    'mod/contribution:writestatement' => [
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],
    // Shows who rates whom: personal information.
    'mod/contribution:viewreports' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Sets who rates whom and sees the pairs: configuration and personal information.
    'mod/contribution:managerounds' => [
        'riskbitmask' => RISK_CONFIG | RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Sees one's own results once they are released (Section 12.4; the full results page arrives in M6).
    'mod/contribution:viewownresults' => [
        'captype' => 'read',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],
    // Releases and withdraws results: grades reach or leave the gradebook (Section 12.3).
    'mod/contribution:release' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Downloads everyone's results.
    'mod/contribution:exportresults' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Proposes changes of results (adjust a factor, set a grade, leave a rating out), which take effect once someone
    // holding approveoverride approves them (Section 13.3, M6); and responds to appeals.
    'mod/contribution:proposeoverride' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Changes results (adjusts a factor, sets a grade, leaves a rating out) and marks them as reviewed (M4.1;
    // Section 13: makes a change take effect, its own or one proposed by others, M6).
    'mod/contribution:approveoverride' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Makes released results final: frozen, and the grade locked in the gradebook (D31).
    'mod/contribution:adjudicate' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Reopens an adjudicated result: the separate permission of D31 ("Frozen, reopen by permission"),
    // managers only by default, so an adjudicated mark is reopened by someone other than its teacher unless a
    // site decides otherwise.
    'mod/contribution:reopenadjudicated' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Lists the members of every team with their lead flags.
    'mod/contribution:manageleads' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Asks for an extension or to be excused from a round, with a reason and an optional file (Section 9.8, M5).
    'mod/contribution:requestexcusal' => [
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],
    // Grants extensions and excusals, decides on requests and revokes them, for the people of one's groups (M5).
    'mod/contribution:manageexcusals' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Adds, changes, copies and deletes the overrides of a round's dates for a student or a team (SPEC 22.1), for the
    // people and teams of one's groups; approving a student's request for more time makes one too (R103-03). The upgrade
    // gives it to every role that holds manageexcusals, with the same permission (R103-09).
    'mod/contribution:manageoverrides' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
        'clonepermissionsfrom' => 'mod/contribution:manageexcusals',
    ],
    // Moderates the comments raters wrote (approve, or withhold with a note) and reviews the integrity checks'
    // flags (dismiss with a note), for the people of one's groups (Sections 11 and 12.2, M6). It also writes to the
    // people a flag names, in the teacher's own words, hence RISK_SPAM (audit A1-05).
    'mod/contribution:moderate' => [
        'riskbitmask' => RISK_PERSONAL | RISK_SPAM,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Appeals against one's own released result, with a text and an optional file (Section 13.4, M6).
    'mod/contribution:appeal' => [
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],
    // Saves an activity's setup as a template of the course, and renames, deletes, exports and imports the course's
    // templates (Section 17.2, M7).
    'mod/contribution:managetemplates' => [
        'riskbitmask' => RISK_CONFIG,
        'captype' => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],
    // Enters a rating or a contribution statement on a student's behalf from the command line, with a reason and the
    // evidence (SPEC 21.2): held by the operator in the activity's context. No role holds it until an administrator
    // gives it, and the site setting "onbehalfenabled" must be on too.
    'mod/contribution:enteronbehalf' => [
        'riskbitmask' => RISK_PERSONAL | RISK_DATALOSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_MODULE,
        'archetypes' => [],
    ],
    // The same for the site's templates, which every course offers, and shares a course's template with the whole
    // site (Section 17.2, M7). Checked in the system context only.
    'mod/contribution:managesitetemplates' => [
        'riskbitmask' => RISK_CONFIG,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
];
