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
 * Results of an activity (basic, as release needs it).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\release;
use mod_contribution\local\calculation\team_grades;
use mod_contribution\local\features;
use mod_contribution\local\gradebook;
use mod_contribution\local\round\round_manager;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page.
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$roundid = optional_param('roundid', 0, PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
$userid = (int)$USER->id;
// Who reaches what: local\features.
features::require_feature('results', $contribution, $cm, $context, $userid);
$staff = features::can_see_all_results($context, $userid);
$round = null;
if ($roundid) {
    $round = round_manager::get_round((int)$contribution->id, $roundid);
}

$url = new moodle_url('/mod/contribution/results.php', ['id' => $cm->id] + ($roundid ? ['roundid' => $roundid] : []));
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('results', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();

// How the marks are calculated has moved to the activity's help; a link kept from before leads there.
if ($do === 'howmarks') {
    redirect(new moodle_url('/mod/contribution/help.php', ['id' => $cm->id, 'topic' => 'marks']));
}

// The stricter count of a round released before release 1.0.5: who changes and by how much, then the confirmation.
if ($do === 'strictercount') {
    if (!$round) {
        throw new moodle_exception('invalidaction');
    }
    features::require_feature('stricter_count', $contribution, $cm, $context, $userid, $round);
    $name = format_string($round->name, true, ['context' => $context]);
    if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('confirmtitle_strictercount', 'mod_contribution', $name));
        echo $OUTPUT->render(new \mod_contribution\output\stricter_count_page($contribution, $round, $context));
        echo $OUTPUT->confirm(
            get_string('confirm_strictercount', 'mod_contribution', $name),
            new single_button(
                new moodle_url($url, ['do' => $do, 'confirm' => 1]),
                get_string('strictercount_use', 'mod_contribution'),
                'post',
                single_button::BUTTON_PRIMARY
            ),
            new single_button($url, get_string('cancel'), 'get')
        );
        echo $OUTPUT->footer();
        exit;
    }
    require_sesskey();
    try {
        $done = \mod_contribution\local\calculation\stricter_count::apply($contribution, $round, $context, $userid);
    } catch (\mod_contribution\local\refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $message = get_string('done_strictercount', 'mod_contribution', (object)['round' => $name, 'changed' => $done->changed]);
    redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
}

// Changes: recalculate, release, withdraw.
if (in_array($do, ['recalculate', 'release', 'unrelease'], true)) {
    $feature = $do === 'recalculate' ? 'recalculate' : $do . ($round ? '' : '_final');
    // Asked before the confirmation: nothing is offered that would be refused.
    features::require_feature($feature, $contribution, $cm, $context, $userid, $round);
    $which = $round ? 'round' : 'final';
    $name = $round ? format_string($round->name, true, ['context' => $context]) : format_string($contribution->name);
    if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
        echo $OUTPUT->header();
        $key = $do === 'recalculate' ? 'recalculate' : $do . '_' . $which;
        echo $OUTPUT->heading(get_string('confirmtitle_' . $key, 'mod_contribution', $name));
        if ($do === 'release' && ($notice = \mod_contribution\output\results_page::unreviewed_notice($contribution, $cm))) {
            // A release is never blocked; its confirmation names the flagged results nobody reviewed.
            echo $OUTPUT->notification($notice, \core\output\notification::NOTIFY_WARNING);
        }
        // Nor by the comments with marked words nobody looked at, nor by open integrity flags: it names them.
        $moderationnotice = \mod_contribution\output\moderation_release_notice::notice($contribution, $cm, $round);
        if ($do === 'release' && $moderationnotice) {
            echo $OUTPUT->notification($moderationnotice, \core\output\notification::NOTIFY_WARNING);
        }
        // The teams this release holds back, and the ones held before that it frees, named before it is confirmed.
        if ($do === 'release' && ($held = \mod_contribution\output\results_page::hold_notice($contribution, $round, $context))) {
            echo $OUTPUT->notification($held, \core\output\notification::NOTIFY_WARNING, false);
        }
        // The open flags of what this release releases: the round's, or the unreleased finished rounds'
        // (integrity-flags-11).
        if ($do === 'release' && ($open = \mod_contribution\local\integrity\flag_store::release_count($contribution, $round))) {
            $link = html_writer::link(
                new moodle_url('/mod/contribution/flags.php', ['id' => $cm->id, 'status' => 'open']
                    + ($round ? ['roundid' => $round->id] : [])),
                get_string('flags_title', 'mod_contribution')
            );
            echo $OUTPUT->notification(
                get_string('release_flags_open', 'mod_contribution', $open) . ' ' . $link,
                \core\output\notification::NOTIFY_WARNING
            );
        }
        echo $OUTPUT->confirm(
            get_string('confirm_' . $key, 'mod_contribution', $name),
            new single_button(
                new moodle_url($url, ['do' => $do, 'confirm' => 1]),
                get_string('confirm_button_' . $key, 'mod_contribution'),
                'post',
                single_button::BUTTON_PRIMARY
            ),
            new single_button($url, get_string('cancel'), 'get')
        );
        echo $OUTPUT->footer();
        exit;
    }
    require_sesskey();
    try {
        if ($do === 'recalculate') {
            $result = engine::run($contribution, $userid);
            gradebook::push($DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST));
            $message = get_string('done_recalculate', 'mod_contribution', (object)['people' => count($result->people),
                'teams' => $result->teams]);
        } else if ($do === 'release') {
            $result = $round ? release::release_round($contribution, $round, $context, $userid)
                : release::release_final($contribution, $context, $userid);
            $message = $result->deferred ? get_string('done_release_deferred', 'mod_contribution', $result->people)
                : get_string('done_release', 'mod_contribution', $result->notified);
            $teams = array_unique(array_merge([], ...array_values($result->held)));
            $message .= $teams ? ' ' . get_string(
                'done_release_held' . (count($teams) === 1 ? '_one' : ''),
                'mod_contribution',
                count($teams)
            ) : '';
        } else {
            $result = $round ? release::unrelease_round($contribution, $round, $context, $userid)
                : release::unrelease_final($contribution, $context, $userid);
            $message = get_string($result->deferred ? 'done_unrelease_deferred' : 'done_unrelease', 'mod_contribution');
        }
    } catch (\mod_contribution\local\refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
}

// Team grades typed in the activity.
if ($do === 'teamgrades') {
    features::require_feature('teamgrades', $contribution, $cm, $context, $userid);
    $allowedgroups = \mod_contribution\local\group_access::allowed_groups($cm, $userid);
    $teams = [];
    $grouping = \mod_contribution\local\rules\membership::teams_of_grouping((int)$course->id, (int)$contribution->teamgrouping);
    foreach ($grouping as $group) {
        if ($allowedgroups === null || in_array((int)$group->id, $allowedgroups)) {
            $teams[(int)$group->id] = format_string($group->name, true, ['context' => $context]);
        }
    }
    $formurl = new moodle_url('/mod/contribution/results.php', ['id' => $cm->id, 'do' => 'teamgrades']);
    $form = new \mod_contribution\form\team_grades_form($formurl, ['cmid' => $cm->id, 'teams' => $teams,
        'grades' => team_grades::typed($contribution), 'max' => gradebook::internal_max($contribution)]);
    if ($form->is_cancelled()) {
        redirect($url);
    }
    if (($grades = $form->get_grades()) !== null) {
        try {
            foreach ($grades as $groupid => $grade) {
                team_grades::set($contribution, $groupid, $grade, $userid, $allowedgroups);
            }
        } catch (\mod_contribution\local\refused $e) {
            redirect($formurl, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        \mod_contribution\task\calculate_activity::queue((int)$contribution->id);
        redirect(
            new moodle_url('/mod/contribution/results.php', ['id' => $cm->id]),
            get_string('teamgrades_saved', 'mod_contribution'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('teamgrades', 'mod_contribution'));
    echo $OUTPUT->render(new \mod_contribution\output\help_panel('teamgrades'));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// A student acknowledges their results, with an optional action plan: the form posts here.
if ($do === 'acknowledge') {
    features::require_feature('acknowledge', $contribution, $cm, $context, $userid);
    $ackform = new \mod_contribution\form\acknowledge_form(
        new moodle_url('/mod/contribution/results.php', ['id' => $cm->id]),
        ['cmid' => $cm->id, 'ack' => \mod_contribution\local\results\acknowledgement::get($contribution, $userid)]
    );
    if ($data = $ackform->get_data()) {
        try {
            \mod_contribution\local\results\acknowledgement::acknowledge($contribution, $userid, (string)($data->actionplan ?? ''));
        } catch (\mod_contribution\local\refused $e) {
            redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        redirect($url, get_string('ack_saved', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect($url);
}

// The comments a person received in a finished round (staff, for people in the groups they see; never who wrote them).
if ($do === 'comments') {
    if (!$round) {
        throw new moodle_exception('invalidaction');
    }
    features::require_feature('results_comments', $contribution, $cm, $context, $userid, $round);
    $personid = required_param('userid', PARAM_INT);
    // Only a person of the round is named here, whatever groups the viewer sees.
    if (!\mod_contribution\local\round\snapshot::knows($contribution, $round, $context, $personid)) {
        throw new moodle_exception('invalidaction');
    }
    $person = core_user::get_user($personid, '*', MUST_EXIST);
    $allowedgroups = \mod_contribution\local\group_access::allowed_groups($cm, $userid);
    if ($allowedgroups !== null && !array_intersect($allowedgroups, groups_get_user_groups($course->id, $person->id)[0])) {
        throw new \mod_contribution\local\refused('err_groupslimited', null, $url);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('results_commentsof', 'mod_contribution', (object)['name' => fullname($person),
        'round' => format_string($round->name, true, ['context' => $context])]));
    $received = \mod_contribution\local\rating\comments::received($round, (int)$person->id);
    $notice = \mod_contribution\local\review\itemised::reason($round, (int)$person->id);
    if ($notice !== null) {
        // Hidden from the teachers too: not until the round has closed and two raters have submitted.
        $received = [];
        echo $OUTPUT->notification($notice, \core\output\notification::NOTIFY_INFO, false);
    }
    echo $OUTPUT->render_from_template('mod_contribution/results_comments', ['comments' => array_map(fn($c) => [
        'justification' => $c->justification, 'answers' => $c->answers], $received), 'hascomments' => !empty($received),
        'backurl' => $url->out(false)]);
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('resultsof', 'mod_contribution', format_string($contribution->name)));
echo $OUTPUT->render(new \mod_contribution\output\help_panel($staff ? 'results' : 'ownresults'));
echo $OUTPUT->render(new \mod_contribution\output\results_page($contribution, $context, $cm, $roundid));
if (!$staff) {
    // The student's appeals: until when they may appeal, the button, each appeal's status and response.
    echo $OUTPUT->render(new \mod_contribution\output\appeal_status($contribution, $cm, $context, $userid));
    // The comments the student received, by the rounds' comment visibility, and their own comments a teacher withheld,
    // with the notes; each renders nothing when there is nothing to show.
    echo $OUTPUT->render(new \mod_contribution\output\moderation_received($contribution, $context, $userid));
    echo $OUTPUT->render(new \mod_contribution\output\moderation_written($contribution, $userid));
    // Where the student stands among the class, when the activity shows it.
    echo \mod_contribution\output\distribution_section::for_student($contribution, $userid, $OUTPUT);
    // Acknowledge the results, with an optional action plan, when the teacher asks for it.
    if (features::can('acknowledge', $contribution, $cm, $context, $userid)) {
        $ack = \mod_contribution\local\results\acknowledgement::get($contribution, $userid);
        echo $OUTPUT->heading(get_string('ack_heading', 'mod_contribution'), 3);
        echo html_writer::tag('p', get_string('ack_intro', 'mod_contribution'));
        if ($ack) {
            echo $OUTPUT->notification(get_string('ack_done', 'mod_contribution', userdate($ack->timeack)), 'info', false);
        }
        (new \mod_contribution\form\acknowledge_form(
            new moodle_url('/mod/contribution/results.php', ['id' => $cm->id]),
            ['cmid' => $cm->id, 'ack' => $ack]
        ))->display();
    }
}
if ($staff) {
    // Entries made on students' behalf from the command line count in these results; staff are pointed to them (21.8).
    $note = \mod_contribution\output\onbehalf_page::staff_note($contribution, $cm, $context, $userid, $roundid);
    if ($note !== '') {
        echo $OUTPUT->notification($note, \core\output\notification::NOTIFY_INFO, false);
    }
    $report = \core_reportbuilder\system_report_factory::create(
        \mod_contribution\reportbuilder\local\systemreports\results::class,
        $context,
        'mod_contribution',
        'results',
        $roundid,
        ['roundid' => $roundid]
    );
    echo $report->output();
}
echo $OUTPUT->footer();
