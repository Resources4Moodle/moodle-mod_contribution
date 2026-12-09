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
 * Entries on a student's behalf (SPEC 21.8, 21.10): the ratings and statements entered for students from the command
 * line, each with who entered it, when, why and the evidence. A student reads their own and disputes one while it may
 * be disputed; staff who see everyone's results read those of their groups' students; the teachers who decide appeals
 * keep a disputed entry or void it, and approve, reject or withdraw a void proposed under the four-eyes rule.
 *
 * Needs local\features (docs/FEATURES.md: onbehalf, onbehalf_dispute, onbehalf_decide). Every change is a form sent by
 * POST with the session key; a GET only shows a form or asks. The work is done by local\onbehalf\entries and the
 * review's overrides.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\form\onbehalf_decision_form;
use mod_contribution\form\onbehalf_dispute_form;
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\onbehalf\entries;
use mod_contribution\local\refused;
use mod_contribution\local\review\overrides;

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
features::require_feature('onbehalf', $contribution, $cm, $context, $viewer);

$url = new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('onbehalf', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$staff = features::can_see_all_results($context, $viewer);
$PAGE->set_secondary_active_tab('mod_contribution_onbehalf');
if ($staff) {
    $PAGE->navbar->add(get_string('review', 'mod_contribution'), new moodle_url('/mod/contribution/review.php', ['id' => $cm->id]));
}
$PAGE->navbar->add(get_string('onbehalf', 'mod_contribution'), $do !== '' ? $url : null);
$allowed = group_access::allowed_groups($cm, $viewer);

$form = null;
$heading = get_string('onbehalf', 'mod_contribution');
try {
    if ($do === 'dispute') {
        features::require_feature('onbehalf_dispute', $contribution, $cm, $context, $viewer);
        $row = entries::get($contribution, required_param('entryid', PARAM_INT));
        if ((int)$row->userid !== $viewer || !entries::window_open($contribution, $row)) {
            throw new refused('err_onbehalf_disputeclosed');
        }
        $form = new onbehalf_dispute_form(new moodle_url($url, ['do' => 'dispute', 'entryid' => $row->id]), ['cmid' => $cm->id,
            'entryid' => $row->id, 'mark' => entries::mark_text($row, true)]);
        $draft = file_get_submitted_draft_itemid('attachment');
        file_prepare_draft_area(
            $draft,
            $context->id,
            'mod_contribution',
            entries::FILEAREA_DISPUTE,
            null,
            \mod_contribution\local\participation\excusals::file_options()
        );
        $form->set_data(['attachment' => $draft]);
        $heading = get_string('onbehalf_disputehead', 'mod_contribution');
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            entries::dispute($contribution, (int)$row->id, $viewer, (string)$data->text, (int)$data->attachment);
            redirect($url, get_string('onbehalf_disputed', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    } else if ($do === 'keep' || $do === 'void' || $do === 'rejectvoid') {
        if ($do === 'rejectvoid') {
            $proposal = $DB->get_record('contribution_override', ['id' => required_param('overrideid', PARAM_INT),
                'contributionid' => $contribution->id, 'target' => overrides::VOID], '*', MUST_EXIST);
            $row = overrides::void_entry_of($contribution, $proposal) ?? entries::get($contribution, 0);
        } else {
            $row = entries::get($contribution, required_param('entryid', PARAM_INT));
        }
        features::require_feature('onbehalf_decide', $contribution, $cm, $context, $viewer, null, (int)$row->userid);
        $decision = $do;
        $params = $do === 'rejectvoid' ? ['do' => $do, 'overrideid' => $proposal->id] : ['do' => $do, 'entryid' => $row->id];
        $summary = [
            ['label' => get_string('onbehalf_entry', 'mod_contribution'), 'html' => s(entries::mark_text($row, false))],
            ['label' => get_string('onbehalf_disputetext', 'mod_contribution'), 'html' => nl2br(s((string)$row->disputetext))],
        ];
        $form = new onbehalf_decision_form(new moodle_url($url, $params), ['cmid' => $cm->id, 'entryid' => $row->id,
            'decision' => $decision, 'summary' => $summary]);
        $heading = get_string('onbehalf_decidehead_' . $do, 'mod_contribution');
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            if ($do === 'keep') {
                entries::keep($contribution, (int)$row->id, (string)$data->reason, $viewer, $allowed);
                $done = 'onbehalf_kept';
            } else if ($do === 'void') {
                $voided = entries::void($contribution, (int)$row->id, (string)$data->reason, $viewer, $allowed);
                $done = $voided->disputestate === entries::VOIDED ? 'onbehalf_voided' : 'onbehalf_voidproposed';
            } else {
                overrides::reject($contribution, (int)$proposal->id, (string)$data->reason, $viewer, $allowed);
                $done = 'onbehalf_voidrejected';
            }
            redirect($url, get_string($done, 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
    } else if ($do === 'approvevoid' || $do === 'withdrawvoid') {
        $proposal = $DB->get_record('contribution_override', ['id' => required_param('overrideid', PARAM_INT),
            'contributionid' => $contribution->id, 'target' => overrides::VOID], '*', MUST_EXIST);
        $row = overrides::void_entry_of($contribution, $proposal) ?? entries::get($contribution, 0);
        features::require_feature('onbehalf_decide', $contribution, $cm, $context, $viewer, null, (int)$row->userid);
        if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
            echo $OUTPUT->header();
            echo $OUTPUT->heading(get_string('onbehalf_decidehead_' . $do, 'mod_contribution'));
            echo html_writer::tag('p', s(entries::mark_text($row, false)));
            echo html_writer::tag('p', s(overrides::describe($proposal, $contribution, $context, true) . ': '
                . (string)$proposal->reason));
            echo $OUTPUT->confirm(
                get_string('onbehalf_confirm_' . $do, 'mod_contribution'),
                new single_button(
                    new moodle_url($url, ['do' => $do, 'overrideid' => $proposal->id, 'confirm' => 1]),
                    get_string('onbehalf_do_' . $do, 'mod_contribution'),
                    'post'
                ),
                new single_button($url, get_string('cancel'), 'get')
            );
            echo $OUTPUT->footer();
            exit;
        }
        require_sesskey();
        if ($do === 'approvevoid') {
            overrides::approve($contribution, (int)$proposal->id, $viewer, $allowed);
            $done = 'onbehalf_voided';
        } else {
            overrides::withdraw($contribution, (int)$proposal->id, $viewer, $allowed);
            $done = 'onbehalf_voidwithdrawn';
        }
        redirect($url, get_string($done, 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
    } else if ($do !== '') {
        throw new moodle_exception('invalidaction');
    }
} catch (refused $e) {
    redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
}

echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
echo $OUTPUT->render(new \mod_contribution\output\help_panel('onbehalf'));
if ($form) {
    $form->display();
} else {
    echo $OUTPUT->render(new \mod_contribution\output\onbehalf_page($contribution, $cm, $context, $viewer));
}
echo $OUTPUT->footer();
