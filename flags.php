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
 * The integrity flags: the findings of the integrity checks about the teams the teacher sees, filtered by state, round,
 * check and team, a page at a time, and the teacher's actions on a flag: "Dismiss" with a note, "Leave a rater out"
 * (the review's override of each rating the rater gave the team, a proposal when the teacher must propose) and "Write
 * to the people" (message provider flagmessage).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\integrity\flag_store;
use mod_contribution\local\refused;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page.
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
$viewer = (int)$USER->id;
// Who reaches what: local\features.
features::require_feature('flags', $contribution, $cm, $context, $viewer);
$allowed = group_access::allowed_groups($cm, $viewer);

$filters = \mod_contribution\output\flags_page::clean_filters([
    'status' => optional_param('status', '', PARAM_ALPHA),
    'roundid' => optional_param('roundid', 0, PARAM_INT),
    'checktype' => optional_param('checktype', '', PARAM_ALPHA),
    'groupid' => optional_param('groupid', 0, PARAM_INT),
    'severity' => optional_param('severity', '', PARAM_ALPHA),
    'minsize' => optional_param('minsize', 0, PARAM_INT),
    'sort' => optional_param('sort', '', PARAM_ALPHA),
]);
$page = optional_param('page', 0, PARAM_INT);
$url = new moodle_url('/mod/contribution/flags.php', ['id' => $cm->id]);
$PAGE->set_url(new moodle_url($url, array_filter($filters) + ($page ? ['page' => $page] : [])));
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('flags_title', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$PAGE->set_secondary_active_tab('mod_contribution_review');
$PAGE->navbar->add(get_string('review', 'mod_contribution'), new moodle_url('/mod/contribution/review.php', ['id' => $cm->id]));
$PAGE->navbar->add(get_string('flags_title', 'mod_contribution'), $do !== '' ? $url : null);

if ($do !== '') {
    // The page's actions and their features: local\features:ACTIONS (asked before anything is shown).
    $feature = features::action_feature('flags.php', $do);
    if ($feature === null) {
        throw new moodle_exception('invalidaction');
    }
    if (!in_array($feature, features::PERSON_FEATURES, true)) {
        features::require_feature($feature, $contribution, $cm, $context, $viewer);
    }
    if ($do === 'decide' || $do === 'undo') {
        // One decision for a cluster or a selection, and its undoing: local\integrity\decisions decides.
        $back = new moodle_url($url, array_filter($filters));
        $result = $do === 'decide'
            ? \mod_contribution\local\integrity\decision_request::decide(
                $contribution,
                $cm,
                $context,
                $viewer,
                $allowed,
                $filters,
                $back
            )
            : \mod_contribution\local\integrity\decision_request::undo($contribution, $cm, $context, $viewer, $allowed, $back);
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('decision_title_' . $do, 'mod_contribution'));
        echo $OUTPUT->render(new \mod_contribution\output\help_panel('flagsdecide'));
        echo $result;
        echo $OUTPUT->footer();
        exit;
    }
    $flagid = required_param('flagid', PARAM_INT);
    $flag = flag_store::get($contribution, $allowed, $flagid);
    $actionable = $flag && ($do === 'message' ? in_array($flag->status, flag_store::MESSAGEABLE, true)
        : $flag->status === \mod_contribution\local\integrity\runner::OPEN);
    if (!$actionable) {
        redirect($url, get_string('err_flag_notopen', 'mod_contribution'), null, \core\output\notification::NOTIFY_ERROR);
    }
    $round = $DB->get_record('contribution_round', ['id' => $flag->roundid], '*', MUST_EXIST);
    // What the flag says, and what the raters of its list wrote when asked why.
    $lines = new \mod_contribution\local\review\lines($round, [flag_store::card($flag, $round)]);
    $summary = implode(' ', array_merge(
        [flag_store::describe($flag, $round)],
        $lines->of_flag($flag, flag_store::user_names(\mod_contribution\local\review\lines::people_of($flag)))
    ));
    $actionurl = new moodle_url($url, ['do' => $do, 'flagid' => $flagid]);
    if ($do === 'dismiss') {
        $form = new \mod_contribution\form\flag_dismiss_form(
            $actionurl,
            ['cmid' => $cm->id, 'flagid' => $flagid, 'summary' => $summary]
        );
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            try {
                flag_store::dismiss($contribution, $flagid, (string)$data->note, $viewer, $allowed);
            } catch (refused $e) {
                redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
            }
            redirect($url, get_string('flags_dismissed', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    } else if ($do === 'exclude') {
        // Leaving a rater out is the review's override of each rating (feature override, checked per person).
        if (!flag_store::can_exclude($flag, $round, $context, $viewer, $allowed)) {
            throw new refused('err_feature_capability', null, $url);
        }
        $raters = [];
        foreach (flag_store::raters($flag) as $raterid) {
            $user = core_user::get_user($raterid);
            $raters[$raterid] = $user ? fullname($user) : '-';
        }
        $form = new \mod_contribution\local\integrity\action_form($actionurl, ['cmid' => $cm->id, 'flagid' => $flagid,
            'do' => 'exclude', 'summary' => $summary, 'raters' => $raters,
            'propose' => \mod_contribution\local\review\overrides::must_propose($context, $viewer)]);
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            try {
                $done = flag_store::exclude_rater(
                    $contribution,
                    $cm,
                    $context,
                    $flagid,
                    (int)$data->raterid,
                    (string)$data->reason,
                    $viewer,
                    $allowed
                );
            } catch (refused $e) {
                redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
            }
            $message = get_string($done->proposed ? 'flags_excluded_proposed' : 'flags_excluded', 'mod_contribution', $done);
            if ($done->refused) {
                $message .= ' ' . get_string('flags_excluded_refused', 'mod_contribution', $done->refused);
            }
            redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
        }
    } else if ($do === 'message') {
        $recipients = flag_store::recipients($cm, $flag, $round, $allowed);
        if (\mod_contribution\local\review\itemised::guards($round)) {
            $to = get_string('flags_message_team', 'mod_contribution', (object)['count' => count($recipients),
                'team' => format_string((string)groups_get_group_name((int)$flag->groupid), true, ['context' => $context])]);
        } else if ($round->anonymity === 'anon_all') {
            $to = get_string('flags_message_count', 'mod_contribution', count($recipients));
        } else {
            $to = implode(', ', array_map(fn($userid) => fullname(core_user::get_user($userid)), $recipients));
        }
        $form = new \mod_contribution\local\integrity\action_form($actionurl, ['cmid' => $cm->id, 'flagid' => $flagid,
            'do' => 'message', 'summary' => $summary, 'recipients' => $recipients ? $to
                : get_string('err_flag_message_nobody', 'mod_contribution')]);
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            try {
                $sent = flag_store::message($contribution, $cm, $flagid, (string)$data->text, $viewer, $allowed);
            } catch (refused $e) {
                redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
            }
            $message = get_string('flags_message_sent', 'mod_contribution', $sent);
            redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('flags_' . $do . '_title', 'mod_contribution'));
    echo $OUTPUT->render(new \mod_contribution\output\help_panel('flags' . $do));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('flags_title', 'mod_contribution'));
echo $OUTPUT->render(new \mod_contribution\output\help_panel('flags'));
echo $OUTPUT->render(new \mod_contribution\output\flags_page($contribution, $cm, $context, $filters, $page));
echo $OUTPUT->footer();
