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
 * Appeals (Section 13.4): a student appeals against their released result within the activity's days after the
 * release, with a text and an optional file; a teacher who decides appeals in the student's groups takes it into
 * review, then upholds it (with the change of the result filled in for them and made through the review's overrides)
 * or rejects it, always with a response the student reads. For teachers the page is the Appeals tab of the review
 * queue (Section 13.5); students see their own appeals here and on their results page.
 *
 * Needs mod/contribution:approveoverride with everyone's results, or mod/contribution:appeal (docs/FEATURES.md:
 * appeals, appeal_make, appeal_decide). Every change is a form sent by POST with the session key; a GET only shows a
 * form or asks. The work is done by local\appeals\appeals.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\form\appeal_decision_form;
use mod_contribution\form\appeal_form;
use mod_contribution\local\appeals\access;
use mod_contribution\local\appeals\appeals;
use mod_contribution\local\appeals\proposal;
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
$viewer = (int)$USER->id;
// Who reaches what: local\features (docs/FEATURES.md).
features::require_feature('appeals', $contribution, $cm, $context, $viewer);

$url = new moodle_url('/mod/contribution/appeals.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('appeals_title', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$staff = access::may_decide($context, $viewer);
// For teachers the appeals are a tab of the review (Section 13.5); students come to theirs from their results.
$PAGE->set_secondary_active_tab($staff ? 'mod_contribution_review' : 'mod_contribution_results');
if ($staff) {
    $PAGE->navbar->add(get_string('review', 'mod_contribution'), new moodle_url('/mod/contribution/review.php', ['id' => $cm->id]));
}
$PAGE->navbar->add(get_string('appeals_title', 'mod_contribution'), $do !== '' ? $url : null);
$allowed = group_access::allowed_groups($cm, $viewer);

if ($do === 'bulk') {
    // Several appeals taken into review or rejected with one response (SPEC 23.11): staff who decide appeals; each
    // appeal checked against its person as on its own.
    features::require_feature(features::action_feature('appeals.php', $do), $contribution, $cm, $context, $viewer);
    if (!$staff) {
        throw new refused('err_feature_capability', null, $url);
    }
    \mod_contribution\local\bulk\request::output(
        \mod_contribution\local\bulk\appeals::from_request($contribution, $cm, $context, $viewer, $allowed),
        $OUTPUT
    );
    exit;
}

$form = null;
$heading = get_string('appeals_title', 'mod_contribution');
$help = 'appeals';
try {
    if ($do === 'appeal') {
        features::require_feature('appeal_make', $contribution, $cm, $context, $viewer);
        $form = new appeal_form(new moodle_url($url, ['do' => 'appeal']), ['cmid' => $cm->id,
            'summary' => appeals::student_summary($contribution, $viewer)]);
        $draft = file_get_submitted_draft_itemid('attachment');
        file_prepare_draft_area($draft, $context->id, 'mod_contribution', appeals::FILEAREA, null, appeals::file_options());
        $form->set_data(['attachment' => $draft]);
        $heading = get_string('appeals_makehead', 'mod_contribution');
        $help = 'appealsmake';
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            appeals::make($contribution, $viewer, (string)$data->text, (int)$data->attachment);
            redirect($url, get_string('appeals_made', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    } else if ($do === 'take') {
        $appeal = appeals::load($contribution, required_param('appealid', PARAM_INT));
        features::require_feature('appeal_decide', $contribution, $cm, $context, $viewer, null, (int)$appeal->userid);
        if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
            // A link asks first; the queue's button sends the POST at once.
            echo $OUTPUT->header();
            echo $OUTPUT->heading(get_string('appeals_takehead', 'mod_contribution'));
            echo $OUTPUT->render(new \mod_contribution\output\help_panel('appealstake'));
            $lines = '';
            foreach (appeals::summary($contribution, $cm, $context, $appeal) as $line) {
                $lines .= html_writer::tag('dt', s($line['label']), ['class' => 'col-sm-3'])
                    . html_writer::tag('dd', $line['html'], ['class' => 'col-sm-9']);
            }
            echo html_writer::tag('dl', $lines, ['class' => 'row']);
            echo $OUTPUT->confirm(
                get_string('appeals_takeconfirm', 'mod_contribution'),
                new single_button(
                    new moodle_url($url, ['do' => 'take', 'appealid' => $appeal->id, 'confirm' => 1]),
                    get_string('appeals_do_take', 'mod_contribution'),
                    'post'
                ),
                new single_button($url, get_string('cancel'), 'get')
            );
            echo $OUTPUT->footer();
            exit;
        }
        require_sesskey();
        appeals::take($contribution, (int)$appeal->id, $viewer, $allowed);
        redirect($url, get_string('appeals_taken', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
    } else if ($do === 'decide') {
        $decision = required_param('decision', PARAM_ALPHA);
        if (!in_array($decision, appeal_decision_form::DECISIONS, true)) {
            throw new moodle_exception('invalidaction');
        }
        $appeal = appeals::load($contribution, required_param('appealid', PARAM_INT));
        features::require_feature('appeal_decide', $contribution, $cm, $context, $viewer, null, (int)$appeal->userid);
        $formurl = new moodle_url($url, ['do' => 'decide', 'appealid' => $appeal->id, 'decision' => $decision]);
        $form = new appeal_decision_form($formurl, ['cmid' => $cm->id, 'appeal' => $appeal, 'decision' => $decision,
            'summary' => appeals::summary($contribution, $cm, $context, $appeal),
            'prefill' => proposal::prefill($contribution, $appeal)]);
        $heading = get_string('appeals_decidehead_' . $decision, 'mod_contribution');
        $help = 'appealsdecide';
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            try {
                $done = 'appeals_decided_' . $decision;
                if ($decision === appeal_decision_form::UPHOLD) {
                    $change = proposal::from_form($data);
                    $upheld = appeals::uphold(
                        $contribution,
                        (int)$appeal->id,
                        (string)$data->response,
                        $viewer,
                        $allowed,
                        $change
                    );
                    // The teacher reads what the decision did to the result: a change made, a proposal waiting for a
                    // second teacher, or no change (a value left as it was shown is none: the review's finding 1).
                    $made = proposal::made($contribution, $upheld);
                    if ($made && $made->status === \mod_contribution\local\review\overrides::PROPOSED) {
                        $done = 'appeals_decided_uphold_proposed';
                    } else if (!$made && $change !== null) {
                        $done = 'appeals_decided_uphold_nochange';
                    }
                } else {
                    appeals::reject($contribution, (int)$appeal->id, (string)$data->response, $viewer, $allowed);
                }
                redirect($url, get_string($done, 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
            } catch (refused $e) {
                if ($e->errorcode === 'err_review_changed') {
                    // The result changed while the teacher decided: the form is built again from the result as it is.
                    redirect($formurl, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
                }
                // The form stays with what the teacher wrote; nothing was changed.
                \core\notification::error($e->getMessage());
            }
        }
    } else if ($do !== '') {
        throw new moodle_exception('invalidaction');
    }
} catch (refused $e) {
    redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
echo $OUTPUT->render(new \mod_contribution\output\help_panel($help));
if ($form) {
    $form->display();
} else {
    if ($staff) {
        if (appeals::waiting_count($contribution, $allowed)) {
            // Several at once (SPEC 23.11).
            echo \mod_contribution\output\bulk_page::link(new moodle_url($url, ['do' => 'bulk']));
        }
        echo $OUTPUT->render(new \mod_contribution\output\appeal_queue($contribution, $cm, $context));
    }
    if (has_capability('mod/contribution:appeal', $context, $viewer)) {
        echo $OUTPUT->render(new \mod_contribution\output\appeal_status($contribution, $cm, $context, $viewer));
    }
}
echo $OUTPUT->footer();
