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
 * Extensions and excusals (Section 9.8): teachers grant them per person or team, several at once, and decide
 * on students' requests; students ask for one with a reason and an optional file.
 *
 * Needs mod/contribution:manageexcusals or mod/contribution:requestexcusal (docs/FEATURES.md). Every change
 * is a form sent by POST with the session key; the work is done by local\participation\excusals.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\participation\excusals;
use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;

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
features::require_feature('excusals', $contribution, $cm, $context, (int)$USER->id);

$url = new moodle_url('/mod/contribution/excusals.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('excusals', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$allowed = group_access::allowed_groups($cm, (int)$USER->id);

if ($do === 'bulk') {
    // Several requests or excusals at once (SPEC 23.11): each decided as on its own, with its checks.
    features::require_feature(features::action_feature('excusals.php', $do), $contribution, $cm, $context, (int)$USER->id);
    \mod_contribution\local\bulk\request::output(
        \mod_contribution\local\bulk\excusals::from_request($contribution, $cm, $context, (int)$USER->id, $allowed),
        $OUTPUT
    );
    exit;
}

$form = null;
$heading = get_string('excusals', 'mod_contribution');
$help = 'excusals';
try {
    if ($do === 'grant') {
        $round = round_manager::get_round((int)$contribution->id, required_param('roundid', PARAM_INT));
        features::require_feature('excusal_grant', $contribution, $cm, $context, (int)$USER->id, $round);
        // Other dates are overrides (SPEC 22.2): the form points to the Overrides page for those who reach it.
        $overridesurl = features::can('dateoverrides', $contribution, $cm, $context, (int)$USER->id)
            ? (new moodle_url('/mod/contribution/overrides.php', ['id' => $cm->id, 'roundid' => $round->id]))->out(false)
            : null;
        $form = new \mod_contribution\form\excusal_form(new moodle_url($url, ['do' => 'grant', 'roundid' => $round->id]), [
            'cmid' => $cm->id, 'roundid' => $round->id, 'overridesurl' => $overridesurl,
            'opened' => \mod_contribution\local\round\lifecycle::is_locked($round)]);
        $heading = get_string('excusal_granthead', 'mod_contribution', format_string($round->name));
        $help = 'excusalgrant';
        // From a person's review page, for a round they missed (M51-D15): the person is chosen already.
        $person = optional_param('userid', 0, PARAM_INT);
        if ($person && \mod_contribution\local\round\lifecycle::is_locked($round) && !data_submitted()) {
            $form->set_data(['userids' => [$person]]);
        }
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            $rows = excusals::grant(
                $contribution,
                $round,
                (string)$data->kind,
                (array)($data->userids ?? []),
                (array)($data->groupids ?? []),
                (int)($data->newdue ?? 0),
                (int)($data->newcutoff ?? 0),
                (string)$data->reason,
                (int)$USER->id,
                $allowed
            );
            redirect(
                $url,
                get_string('excusal_granted', 'mod_contribution', count($rows)),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
    } else if ($do === 'decide') {
        features::require_feature('excusal_decide', $contribution, $cm, $context, (int)$USER->id);
        $decision = required_param('decision', PARAM_ALPHA);
        if (!in_array($decision, \mod_contribution\form\excusal_decision_form::DECISIONS, true)) {
            throw new refused('err_excusal_decision');
        }
        [$row, $round] = excusals::load($contribution, required_param('excusalid', PARAM_INT));
        // A teacher limited to their groups decides only for their own people and teams (audit item #37).
        if (!excusals::visible_to($contribution, $row, $allowed)) {
            throw new refused('err_groupslimited');
        }
        $form = new \mod_contribution\form\excusal_decision_form(new moodle_url($url, ['do' => 'decide',
            'excusalid' => $row->id, 'decision' => $decision]), ['cmid' => $cm->id, 'excusal' => $row,
            'decision' => $decision, 'summary' => excusals::decision_summary($context, $row, $round)]);
        $heading = get_string('excusal_decidehead_' . $decision, 'mod_contribution', format_string($round->name));
        $help = 'excusaldecide';
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            if ($decision === 'revoke') {
                excusals::revoke($contribution, (int)$row->id, (string)$data->note, (int)$USER->id, $allowed);
            } else {
                $dates = $decision === 'approve' && isset($data->newdue) ? [(int)$data->newdue, (int)($data->newcutoff ?? 0)]
                    : [null, null];
                excusals::decide(
                    $contribution,
                    (int)$row->id,
                    $decision === 'approve',
                    (string)$data->note,
                    (int)$USER->id,
                    $allowed,
                    $dates[0],
                    $dates[1]
                );
            }
            redirect(
                $url,
                get_string('excusal_decided_' . $decision, 'mod_contribution'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
    } else if ($do === 'request') {
        features::require_feature('excusal_request', $contribution, $cm, $context, (int)$USER->id);
        $rounds = [];
        $latest = 0;
        foreach (features::request_rounds($contribution, (int)$USER->id) as $round) {
            $rounds[(int)$round->id] = format_string($round->name, true, ['context' => $context]);
            $latest = max($latest, (int)$round->timedue);
        }
        $form = new \mod_contribution\form\excusal_request_form(new moodle_url($url, ['do' => 'request']), ['cmid' => $cm->id,
            'rounds' => $rounds, 'defaultdue' => $latest + DAYSECS]);
        $draft = file_get_submitted_draft_itemid('attachment');
        file_prepare_draft_area($draft, $context->id, 'mod_contribution', excusals::FILEAREA, null, excusals::file_options());
        // A link from the rating page or a reminder names its round (audit item #59).
        $chosen = optional_param('roundid', 0, PARAM_INT);
        $form->set_data(['attachment' => $draft] + (isset($rounds[$chosen]) ? ['roundid' => $chosen] : []));
        $heading = get_string('excusal_requesthead', 'mod_contribution');
        $help = 'excusalrequest';
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            $round = round_manager::get_round((int)$contribution->id, (int)$data->roundid);
            if (!isset($rounds[(int)$round->id])) {
                throw new refused('err_excusal_request_state');
            }
            excusals::request(
                $contribution,
                $round,
                (int)$USER->id,
                (string)$data->kind,
                (string)$data->kind === excusals::EXTENSION ? (int)$data->newdue : 0,
                (string)$data->reason,
                (int)$data->attachment
            );
            redirect($url, get_string('excusal_requested', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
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
    if (features::can('excusal_decide', $contribution, $cm, $context, (int)$USER->id)) {
        // Several at once (SPEC 23.11).
        echo \mod_contribution\output\bulk_page::link(new moodle_url($url, ['do' => 'bulk']));
    }
    echo $OUTPUT->render(new \mod_contribution\output\excusals_page($contribution, $cm, $context));
}
echo $OUTPUT->footer();
