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
 * The rating page of a round (Section 8): a rater orders, scores or rates the people they rate, saves
 * a draft and submits.
 *
 * Needs mod/contribution:rate. Every change is a POST with the session key; the work is done by
 * local\rating (form_data reads the form, submission saves and checks). Without scripts, the move
 * buttons send the form and the order is saved as a draft.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\rating\form_data;
use mod_contribution\local\rating\submission;
use mod_contribution\local\rating\task;
use mod_contribution\local\round\round_manager;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$roundid = required_param('roundid', PARAM_INT);
$editing = optional_param('edit', 0, PARAM_BOOL);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:rate', $context);
$round = round_manager::get_round((int)$contribution->id, $roundid);
$url = new moodle_url('/mod/contribution/rate.php', ['id' => $cm->id, 'roundid' => $round->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . format_string($round->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
// The rating page belongs to the activity's own tab; the breadcrumb names the round (audit item #63).
$PAGE->set_secondary_active_tab('modulepage');
$PAGE->navbar->add(format_string($round->name));

// While the round is open (or until the person's own extended cut-off), for someone with people to rate in it
// (docs/FEATURES.md, DECISIONS M4-26). A student a dependency blocks is told which round (Section 6.4).
$refusal = \mod_contribution\local\features::refusal('rate', $contribution, $cm, $context, (int)$USER->id, $round);
if ($refusal === 'err_rate_blocked') {
    $earlier = \mod_contribution\local\participation\dependencies::blocking_round($round, (int)$USER->id);
    echo $OUTPUT->header();
    echo $OUTPUT->heading(format_string($round->name));
    echo $OUTPUT->notification(
        get_string('rate_blocked', 'mod_contribution', format_string($earlier->name ?? '')),
        \core\output\notification::NOTIFY_WARNING
    );
    echo $OUTPUT->continue_button(new moodle_url('/mod/contribution/view.php', ['id' => $cm->id]));
    echo $OUTPUT->footer();
    exit;
}
if ($refusal === 'err_rate_network' || $refusal === 'err_feature_state') {
    // The round's required network address, or the student's own opening still to come (SPEC 22.9, 22.3 (a)): a plain
    // message that names the round (never the addresses), and the way back.
    $dates = \mod_contribution\local\participation\dates::for_user($round, (int)$USER->id);
    $key = $refusal === 'err_rate_network' ? 'rate_network'
        : (\mod_contribution\local\participation\dates::opens_later($round, $dates) ? 'rate_opensown' : null);
    if ($key) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading(format_string($round->name));
        echo $OUTPUT->notification(
            get_string($key, 'mod_contribution', (object)['round' => format_string($round->name),
            'open' => userdate((int)$dates->open, get_string('strftimedatetimeshort', 'langconfig'))]),
            \core\output\notification::NOTIFY_WARNING
        );
        echo $OUTPUT->continue_button(new moodle_url('/mod/contribution/view.php', ['id' => $cm->id]));
        echo $OUTPUT->footer();
        exit;
    }
}
\mod_contribution\local\features::require_feature('rate', $contribution, $cm, $context, (int)$USER->id, $round);

$task = task::for_rater($contribution, $round, $context, (int)$USER->id);
$before = submission::get((int)$round->id, (int)$USER->id);
$submission = submission::view($task);
$firstvisit = !$before && $submission;

$shown = null;
$errors = [];
$action = optional_param('action', '', PARAM_ALPHA);
$move = optional_param('move', '', PARAM_RAW_TRIMMED);
if (($raw = data_submitted()) && ($action !== '' || $move !== '')) {
    require_sesskey();
    // The form's arrays are nested (list[card][criterion], feedback[pair][prompt]); form_data checks every key.
    $post = [];
    $names = ['list', 'value', 'notobserved', 'justification', 'feedback', 'answer', 'nominate', 'proposalreason', 'flatreason'];
    foreach ($names as $name) {
        $post[$name] = form_data::clean_array((array)($raw->$name ?? []));
    }
    if ($move !== '') {
        $post = form_data::apply_move($task, $post, $move);
    }
    [$values, $notobserved, $texts, $errors, $extras] = form_data::from_post($task, $post);
    $submit = $action === 'submit' && $move === '';
    $wassubmitted = $submission && submission::is_submitted((string)$submission->status);
    // A move without scripts saves a draft, except while changing a submission (shown, not saved).
    if (!$errors && ($submit || !$wassubmitted)) {
        try {
            $seconds = optional_param('activeseconds', 0, PARAM_INT);
            $result = submission::save($task, $values, $notobserved, $texts, $submit, $seconds, false, null, $extras);
            $errors = $result->errors;
            if (!$errors && $move === '') {
                $lowquality = \mod_contribution\local\participation\status::LOWQUALITY;
                if ($submit && $result->quality && $result->quality->status === $lowquality) {
                    // The quality check failed (Section 9.7): the student sees why and may submit again.
                    redirect(
                        $url,
                        get_string('rate_submit_lowquality', 'mod_contribution'),
                        null,
                        \core\output\notification::NOTIFY_WARNING
                    );
                }
                $message = get_string($submit ? 'rate_submit_done' : 'rate_savedraft_done', 'mod_contribution');
                redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
            }
            if ($errors && $submit) {
                \core\notification::error(get_string(
                    $result->saved ? 'rate_submit_failed' : 'rate_resubmit_failed',
                    'mod_contribution'
                ));
            }
        } catch (\mod_contribution\local\refused $e) {
            redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
    }
    $submission = submission::get((int)$round->id, (int)$USER->id);
    $shown = [$values, $notobserved, $texts, $extras];
    $editing = $editing || $wassubmitted;
}

$page = new \mod_contribution\output\rate_page($task, $submission, $shown, $errors, (bool)$editing, (bool)$firstvisit);

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($round->name));
echo $OUTPUT->render(new \mod_contribution\output\help_panel('rate'));
// The ratings entered on the student's behalf from the command line are marked (SPEC 21.8).
$onbehalf = $submission ? \mod_contribution\local\onbehalf\entries::for_entry(
    \mod_contribution\local\onbehalf\entries::RATING,
    (int)$submission->id
) : null;
if ($onbehalf) {
    echo $OUTPUT->notification(
        \mod_contribution\output\onbehalf_page::notice_html($contribution, $context, (int)$cm->id, $onbehalf),
        \core\output\notification::NOTIFY_INFO
    );
}
if ($task->is_empty()) {
    echo $OUTPUT->notification(get_string('rate_nothing', 'mod_contribution'), \core\output\notification::NOTIFY_INFO);
} else {
    echo $OUTPUT->render($page);
}
echo $OUTPUT->footer();
