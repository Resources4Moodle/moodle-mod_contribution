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
 * Main page of a Contribution 360 activity, and its rounds page (action=rounds, Section 5.2).
 *
 * The main page logs the view and shows the setup notice or the rounds. The rounds page lists the
 * rounds for holders of mod/contribution:managerounds or mod/contribution:viewreports; the actions on
 * a round (copy, move, open, close, reopen, delete) need managerounds and the session key, and the
 * ones that cannot be undone easily ask for confirmation first. Who reaches what is local\features
 * (docs/FEATURES.md).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\features;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
features::require_feature('view', $contribution, $cm, $context, (int)$USER->id);

if ($action !== 'rounds') {
    contribution_view($contribution, $course, $cm, $context);

    $PAGE->set_url('/mod/contribution/view.php', ['id' => $cm->id]);
    $PAGE->set_title(format_string($contribution->name));
    $PAGE->set_heading(format_string($course->fullname));

    echo $OUTPUT->header();
    echo $OUTPUT->render(new \mod_contribution\output\view_page($contribution, $context));
    echo $OUTPUT->footer();
    exit;
}

// The rounds page (docs/FEATURES.md, local\features).
features::require_feature('rounds', $contribution, $cm, $context, (int)$USER->id);
$url = new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds']);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('rounds', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();

// A change to a round: a GET (a link or a menu entry) only asks; the change itself is a POST from the
// confirmation's button, with the session key (finding C7). The work is done by the round API.
$do = optional_param('do', '', PARAM_ALPHA);
if ($do !== '') {
    // The page's actions and their features: local\features::ACTIONS (the map's entries, audit item #22).
    $feature = features::action_feature('view.php', $do);
    if ($feature === null) {
        throw new moodle_exception('invalidaction');
    }
    $round = round_manager::get_round((int)$contribution->id, required_param('roundid', PARAM_INT));
    // Asked before the confirmation: nothing is offered that would be refused.
    features::require_feature($feature, $contribution, $cm, $context, (int)$USER->id, $round);
    $name = format_string($round->name, true, ['context' => $context]);

    if ($do === 'reopen') {
        // Reopening asks for the new due date and cut-off in the same step, and says who will rate again (SPEC 22.4).
        $allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id);
        $formurl = new moodle_url($url, ['do' => 'reopen', 'roundid' => $round->id]);
        // Who rates again, worked out from the dates it names (F-9): the defaults first, the dates chosen when checked.
        $reopenform = function (int $due, int $cutoff) use ($formurl, $cm, $contribution, $round, $allowed) {
            $preview = lifecycle::reopen_preview($round, $due, $cutoff, $allowed);
            $names = array_map(fn($userid) => fullname(\core_user::get_user($userid)), $preview->again);
            return new \mod_contribution\form\reopen_form($formurl, ['cmid' => $cm->id, 'contribution' => $contribution,
                'round' => $round, 'again' => $names, 'missedback' => count($preview->missedback), 'checkdue' => $due,
                'checkcutoff' => $cutoff]);
        };
        $default = time() + HOURSECS;
        $form = $reopenform($default, $default);
        if ($form->no_submit_button_pressed()) {
            $chosen = $form->get_submitted_data();
            $form = $reopenform((int)($chosen->timedue ?? $default), (int)($chosen->timecutoff ?? $default));
        }
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            try {
                lifecycle::reopen($contribution, $round, $context, $allowed, (int)$data->timedue, (int)$data->timecutoff);
            } catch (\mod_contribution\local\refused $e) {
                redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
            }
            redirect($url, get_string('done_reopen', 'mod_contribution', $name), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('confirmtitle_reopen', 'mod_contribution', $name));
        $form->display();
        echo $OUTPUT->footer();
        exit;
    }

    // Copying destroys nothing, and a move that would change an opened round's dependencies or place is refused
    // (audit item #15; a draft's dependency on a round moved below it goes, and the page says how many): a POST does
    // them at once. A GET (the action menu) still asks.
    $destructive = !in_array($do, ['duplicate', 'moveup', 'movedown'], true);
    if (!data_submitted() || ($destructive && !optional_param('confirm', 0, PARAM_BOOL))) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('confirmtitle_' . $do, 'mod_contribution', $name));
        $continue = new single_button(
            new moodle_url($url, ['do' => $do, 'roundid' => $round->id, 'confirm' => 1]),
            get_string('confirm_button_' . $do, 'mod_contribution'),
            'post',
            $do === 'delete' ? single_button::BUTTON_DANGER : single_button::BUTTON_PRIMARY
        );
        $question = get_string('confirm_' . $do, 'mod_contribution', $name);
        if ($do === 'close' && ($own = \mod_contribution\local\round\lifecycle::own_later_cutoffs($round, time()))) {
            // As quiz, a student's own later cut-off (an override or an extension) still holds after the close (G-2).
            $question .= ' ' . get_string('confirm_close_own', 'mod_contribution', $own);
        }
        echo $OUTPUT->confirm(
            $question,
            $continue,
            new single_button($url, get_string('cancel'), 'get')
        );
        echo $OUTPUT->footer();
        exit;
    }
    require_sesskey();

    $message = '';
    $type = \core\output\notification::NOTIFY_SUCCESS;
    // The methods apply the activity's group mode: every change to a round acts on every team, so a teacher
    // limited to their own groups is refused there (DECISIONS M5.1-04).
    $allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id);
    try {
        switch ($do) {
            case 'duplicate':
                round_manager::duplicate_round($contribution, $round, $allowed);
                $message = get_string('done_duplicate', 'mod_contribution', $name);
                break;
            case 'moveup':
            case 'movedown':
                $removed = round_manager::move_round($contribution, (int)$round->id, $do === 'moveup' ? -1 : 1, $allowed);
                $message = $removed ? get_string('depsremoved', 'mod_contribution', $removed) : '';
                $type = \core\output\notification::NOTIFY_WARNING;
                break;
            case 'open':
                lifecycle::open($contribution, $round, $context, $allowed);
                $message = get_string('done_open', 'mod_contribution', $name);
                break;
            case 'close':
                lifecycle::close($contribution, $round, $context, $allowed);
                $message = get_string('done_close', 'mod_contribution', $name);
                break;
            case 'delete':
                round_manager::delete_round($contribution, $round, $allowed);
                $message = get_string('done_delete', 'mod_contribution', $name);
                break;
        }
    } catch (\mod_contribution\local\refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url, $message, null, $type);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('roundsof', 'mod_contribution', format_string($contribution->name)));
// A drag that moved a round above one it depended on removed that dependency of a round not yet opened (#15).
$removeddeps = optional_param('removeddeps', 0, PARAM_INT);
if ($removeddeps > 0) {
    echo $OUTPUT->notification(get_string('depsremoved', 'mod_contribution', $removeddeps), 'warning');
}
echo $OUTPUT->render(new \mod_contribution\output\help_panel('rounds'));
// A link from the activity's Settings or its main page names the round whose dialogue opens at once (SPEC 22.6).
$editround = optional_param('editround', 0, PARAM_INT);
echo $OUTPUT->render(new \mod_contribution\output\rounds_page($contribution, $context, $editround));
echo $OUTPUT->footer();
