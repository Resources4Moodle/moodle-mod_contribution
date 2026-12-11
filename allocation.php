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
 * The allocation of a round: preview before it opens, the frozen pairs and their edits after (Section 7.4),
 * with the Pairs and Teams tables and the matrix of everyone or of one team (owner's decision D21).
 *
 * Holders of mod/contribution:viewreports or mod/contribution:managerounds see the page; only
 * managerounds may choose primary teams, answer membership changes or edit pairs. Every change is a
 * POST with the session key; re-allocating and excluding are confirmed first (finding C7). With
 * separate groups, a teacher who cannot see all groups sees and edits only their own groups; the
 * methods called enforce it (review pass 2, W1). The page holds no logic of its own.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\form\pair_form;
use mod_contribution\form\primaryteam_form;
use mod_contribution\form\reallocate_form;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;
use mod_contribution\local\round\allocation_store;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\new_pairs_notice;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\snapshot;
use mod_contribution\local\rules\membership;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$roundid = required_param('roundid', PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
$teamid = optional_param('teamid', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
$round = round_manager::get_round((int)$contribution->id, $roundid);
\mod_contribution\local\features::require_feature('allocation', $contribution, $cm, $context, (int)$USER->id, $round);
$canmanage = \mod_contribution\local\features::can('allocation_edit', $contribution, $cm, $context, (int)$USER->id, $round);
$locked = lifecycle::is_locked($round);
$allowed = group_access::allowed_groups($cm, (int)$USER->id);

$url = new moodle_url('/mod/contribution/allocation.php', ['id' => $cm->id, 'roundid' => $round->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('allocation', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
// The page belongs to the Rounds tab, and the breadcrumb leads back to it (audit item #63).
$PAGE->set_secondary_active_tab('mod_contribution_rounds');
$PAGE->navbar->add(
    get_string('rounds', 'mod_contribution'),
    new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds'])
);
$PAGE->navbar->add(format_string($round->name));

if ($do === 'bulk') {
    // Several pairs removed at once (SPEC 23.11): each as on its own.
    $feature = \mod_contribution\local\features::action_feature('allocation.php', $do);
    \mod_contribution\local\features::require_feature($feature, $contribution, $cm, $context, (int)$USER->id, $round);
    \mod_contribution\local\bulk\request::output(
        \mod_contribution\local\bulk\allocation::from_request($contribution, $cm, $context, (int)$USER->id, $allowed),
        $OUTPUT
    );
    exit;
}

// Remind pending now (Section 9.9) and Add backup raters (Section 9.5), M5: GET asks, the change is a POST.
if ($do === 'remind' || $do === 'backup') {
    $feature = \mod_contribution\local\features::action_feature('allocation.php', $do);
    \mod_contribution\local\features::require_feature($feature, $contribution, $cm, $context, (int)$USER->id, $round);
    $roundname = format_string($round->name, true, ['context' => $context]);
    if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
        $a = $roundname;
        if ($do === 'backup') {
            $plan = \mod_contribution\local\participation\backup_raters::plan($contribution, $round);
            $a = (object)['round' => $roundname, 'people' => $plan->people, 'raters' => count($plan->raters),
                'teams' => count($plan->short)];
        }
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('confirmtitle_' . $do, 'mod_contribution', $roundname));
        echo $OUTPUT->confirm(
            get_string('confirm_' . $do, 'mod_contribution', $a),
            new single_button(new moodle_url($url, ['do' => $do, 'confirm' => 1]), get_string(
                'confirm_button_' . $do,
                'mod_contribution'
            ), 'post', single_button::BUTTON_PRIMARY),
            new single_button($url, get_string('cancel'), 'get')
        );
        echo $OUTPUT->footer();
        exit;
    }
    require_sesskey();
    try {
        if ($do === 'remind') {
            $sent = \mod_contribution\local\participation\reminders::remind_pending($contribution, $round, $allowed);
            $message = get_string('reminded_pending', 'mod_contribution', $sent);
        } else {
            $done = \mod_contribution\local\participation\backup_raters::add($contribution, $round, $context, $allowed);
            $message = get_string('backup_added', 'mod_contribution', $done);
        }
    } catch (refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
}

// Answers to membership changes: GET only asks; the change is a POST from a button (W2).
if ($do !== '') {
    \mod_contribution\local\features::require_feature('allocation_edit', $contribution, $cm, $context, (int)$USER->id, $round);
    if (!in_array($do, ['keep', 'reallocate', 'exclude'], true)) {
        throw new moodle_exception('invalidaction');
    }
    $userid = $do === 'exclude' ? required_param('userid', PARAM_INT) : 0;
    // Only a person of the round is named in the confirmation (audit A1-03); excluding checks the same again.
    if ($do === 'exclude' && !snapshot::knows($contribution, $round, $context, $userid)) {
        throw new moodle_exception('invalidaction');
    }
    $roundname = format_string($round->name, true, ['context' => $context]);
    $reallocateform = null;
    if ($do === 'reallocate') {
        // Re-allocating is confirmed in a form with the tick box for the notices of new people to rate (D23).
        $reallocateform = new reallocate_form($url, ['cmid' => $cm->id, 'roundid' => $round->id,
            'notify' => $round->notifynewpairs]);
        if ($reallocateform->is_cancelled()) {
            redirect($url);
        }
        $reallocatedata = $reallocateform->get_data();
        $confirmed = (bool)$reallocatedata;
    } else {
        $confirmed = data_submitted() && ($do === 'keep' || optional_param('confirm', 0, PARAM_BOOL));
    }
    if (!$confirmed) {
        $a = $do === 'exclude' ? (object)['name' => fullname(core_user::get_user($userid, '*', MUST_EXIST)),
            'round' => $roundname] : $roundname;
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('confirmtitle_' . $do, 'mod_contribution', $a));
        if ($reallocateform) {
            echo $OUTPUT->box(get_string('confirm_reallocate', 'mod_contribution', $a), 'generalbox');
            $reallocateform->display();
        } else {
            $continue = new single_button(
                new moodle_url($url, ['do' => $do, 'userid' => $userid, 'confirm' => 1]),
                get_string('confirm_button_' . $do, 'mod_contribution'),
                'post',
                single_button::BUTTON_DANGER
            );
            echo $OUTPUT->confirm(
                get_string('confirm_' . $do, 'mod_contribution', $a),
                $continue,
                new single_button($url, get_string('cancel'), 'get')
            );
        }
        echo $OUTPUT->footer();
        exit;
    }
    require_sesskey();
    try {
        if ($do === 'keep') {
            snapshot::keep($contribution, $round, $context, $allowed);
            $message = get_string('changes_kept', 'mod_contribution');
        } else if ($do === 'reallocate') {
            $notified = 0;
            $added = snapshot::reallocate($contribution, $round, $context, $allowed, !empty($reallocatedata->notify), $notified);
            $message = get_string('changes_reallocated', 'mod_contribution', $added) . new_pairs_notice::sent_message($notified);
        } else {
            snapshot::exclude($contribution, $round, $context, $userid, $allowed);
            $message = get_string('changes_excluded', 'mod_contribution', fullname(core_user::get_user($userid)));
        }
    } catch (refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url, $message);
}

$forms = '';
if ($canmanage && !$locked) {
    $people = membership::primary_team_choices($contribution, $round, $context, $allowed);
    if ($people) {
        $primaryform = new primaryteam_form($url, ['cmid' => $cm->id, 'roundid' => $round->id, 'people' => $people]);
        $choices = $primaryform->get_choices();
        if ($choices !== null) {
            try {
                foreach ($choices as $userid => $groupid) {
                    membership::choose_primary_team($contribution, $round, $context, $userid, $groupid, $allowed);
                }
            } catch (refused $e) {
                redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
            }
            redirect($url, get_string('primaryteam_saved', 'mod_contribution', count($choices)));
        }
        $forms .= $OUTPUT->heading(get_string('primaryteam_heading', 'mod_contribution'), 4) . $primaryform->render();
    }
}
if ($canmanage && in_array($round->status, [lifecycle::OPEN, lifecycle::CLOSED], true)) {
    // The people and the team are chosen in type-to-search boxes (D22); the round's methods check every id.
    $pairform = new pair_form($url, ['cmid' => $cm->id, 'roundid' => $round->id, 'notify' => $round->notifynewpairs]);
    if ($data = $pairform->get_data()) {
        $notify = !empty($data->notify);
        $notified = 0;
        try {
            if ($data->pairaction === pair_form::ADD) {
                $notified = allocation_store::add_pair(
                    $contribution,
                    $round,
                    $context,
                    (int)$data->raterid,
                    (int)$data->rateeid,
                    $allowed,
                    $notify
                );
            } else if ($data->pairaction === pair_form::REMOVE) {
                allocation_store::remove_pair(
                    $contribution,
                    $round,
                    $context,
                    (int)$data->raterid,
                    (int)$data->rateeid,
                    $allowed
                );
            } else {
                allocation_store::move_rater(
                    $contribution,
                    $round,
                    $context,
                    (int)$data->raterid,
                    (int)$data->groupid,
                    $allowed,
                    $notify,
                    $notified
                );
            }
        } catch (refused $e) {
            redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        $done = get_string('pair_done_' . $data->pairaction, 'mod_contribution');
        redirect($url, $done . new_pairs_notice::sent_message($notified));
    }
    $forms .= $OUTPUT->heading(get_string('pairs_heading', 'mod_contribution'), 4) . $pairform->render()
        // Several pairs at once (SPEC 23.11).
        . \mod_contribution\output\bulk_page::link(new moodle_url($url, ['do' => 'bulk']), 'bulk_link_pairs');
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('allocationof', 'mod_contribution', format_string($round->name, true, ['context' => $context])));
echo $OUTPUT->render(new \mod_contribution\output\help_panel($locked ? 'allocationopen' : 'allocation'));
// The ratings of this round entered on students' behalf from the command line (SPEC 21.8).
$note = \mod_contribution\output\onbehalf_page::staff_note($contribution, $cm, $context, (int)$USER->id, (int)$round->id);
if ($note !== '') {
    echo $OUTPUT->notification($note, \core\output\notification::NOTIFY_INFO, false);
}
echo $OUTPUT->render(new \mod_contribution\output\allocation_page($contribution, $round, $context, $forms, $allowed, $teamid));
echo $OUTPUT->footer();
