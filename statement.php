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
 * A student's contribution statement (Section 8.5): written before the first cross-team round opens,
 * shown beside their alias to the people who rate them across teams.
 *
 * Needs mod/contribution:writestatement. The work is done by local\rating\statement.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\rating\statement;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:writestatement', $context);
// In an activity with a cross-team round (docs/FEATURES.md).
\mod_contribution\local\features::require_feature('statement', $contribution, $cm, $context, (int)$USER->id);

$url = new moodle_url('/mod/contribution/statement.php', ['id' => $cm->id]);
$back = new moodle_url('/mod/contribution/view.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('statement', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();

$existing = statement::get($contribution, (int)$USER->id);
$reason = statement::refusal($contribution);
$form = null;
if ($reason === null) {
    $form = new \mod_contribution\form\statement_form($url, ['cmid' => $cm->id, 'context' => $context, 'user' => $USER]);
    $form->set_data(statement::form_data($contribution, $context, $existing, $cm->id));
    if ($form->is_cancelled()) {
        redirect($back);
    }
    if ($data = $form->get_data()) {
        try {
            statement::save(
                $contribution,
                $context,
                (int)$USER->id,
                $data->statement_editor['text'],
                (int)$data->statement_editor['format'],
                (int)$data->statement_editor['itemid']
            );
            redirect($back, get_string('statement_saved', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
        } catch (\mod_contribution\local\refused $e) {
            redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('statement', 'mod_contribution'));
echo $OUTPUT->render(new \mod_contribution\output\help_panel('statement'));
// A statement entered on the student's behalf from the command line is marked (SPEC 21.8).
$onbehalf = $existing ? \mod_contribution\local\onbehalf\entries::for_entry(
    \mod_contribution\local\onbehalf\entries::STATEMENT,
    (int)$existing->id
) : null;
if ($onbehalf) {
    echo $OUTPUT->notification(
        \mod_contribution\output\onbehalf_page::notice_html($contribution, $context, (int)$cm->id, $onbehalf),
        \core\output\notification::NOTIFY_INFO
    );
}
if ($form) {
    $form->display();
} else {
    echo $OUTPUT->notification(get_string($reason, 'mod_contribution'), \core\output\notification::NOTIFY_INFO);
    if ($existing) {
        echo $OUTPUT->box(
            statement::for_rating($contribution, $context, [(int)$USER->id])[(int)$USER->id] ?? '',
            'generalbox'
        );
    }
    echo $OUTPUT->single_button($back, get_string('back'), 'get');
}
echo $OUTPUT->footer();
