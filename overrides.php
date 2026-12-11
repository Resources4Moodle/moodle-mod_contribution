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
 * Overrides of a round's dates and network address for a student or a team (SPEC 22.1, 22.9), as quiz's overrides
 * page: a filter by round, the student overrides and the team overrides of each round, and the forms to add, edit,
 * copy and delete one (a deletion is confirmed first).
 *
 * Needs mod/contribution:manageoverrides (docs/FEATURES.md, features dateoverrides and dateoverride_edit). A teacher
 * limited to their own groups sees and changes the overrides of their students and teams only. Every change is a form
 * sent by POST with the session key; the work is done by local\participation\date_overrides.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\participation\date_overrides;
use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
$roundid = optional_param('roundid', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
features::require_feature('dateoverrides', $contribution, $cm, $context, (int)$USER->id);
if ($roundid) {
    // The filter names a round of this activity, or the address leads nowhere.
    round_manager::get_round((int)$contribution->id, $roundid);
}

$url = new moodle_url('/mod/contribution/overrides.php', ['id' => $cm->id] + ($roundid ? ['roundid' => $roundid] : []));
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('overrides', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$allowed = group_access::allowed_groups($cm, (int)$USER->id);

if ($do === 'bulk') {
    // The same override for several students or teams, or several overrides deleted (SPEC 23.11): each checked and
    // saved or deleted as on its own.
    features::require_feature(features::action_feature('overrides.php', $do), $contribution, $cm, $context, (int)$USER->id);
    $class = optional_param('what', '', PARAM_ALPHA) === 'add' ? \mod_contribution\local\bulk\overrides_add::class
        : \mod_contribution\local\bulk\overrides::class;
    \mod_contribution\local\bulk\request::output(
        $class::from_request($contribution, $cm, $context, (int)$USER->id, $allowed),
        $OUTPUT
    );
    exit;
}

$form = null;
$heading = get_string('overrides', 'mod_contribution');
$help = 'overrides';
try {
    if ($do === 'add' || $do === 'edit' || $do === 'copy') {
        $existing = null;
        if ($do === 'add') {
            $round = round_manager::get_round((int)$contribution->id, required_param('roundid', PARAM_INT));
            $mode = required_param('mode', PARAM_ALPHA) === 'group' ? 'group' : 'user';
        } else {
            [$existing, $round] = date_overrides::load($contribution, required_param('overrideid', PARAM_INT));
            if (!date_overrides::in_groups($existing, $allowed)) {
                throw new refused('err_groupslimited');
            }
            $mode = (int)$existing->userid ? 'user' : 'group';
        }
        features::require_feature('dateoverride_edit', $contribution, $cm, $context, (int)$USER->id, $round);
        $back = new moodle_url('/mod/contribution/overrides.php', ['id' => $cm->id, 'roundid' => $round->id]);
        $formurl = new moodle_url($back, ['do' => $do, 'mode' => $mode] + ($existing ? ['overrideid' => $existing->id] : []));
        $form = new \mod_contribution\form\dateoverride_form($formurl, ['cmid' => $cm->id, 'contribution' => $contribution,
            'round' => $round, 'do' => $do, 'mode' => $mode, 'existing' => $existing, 'allowed' => $allowed,
            'people' => date_overrides::people_choices($contribution, $round, $allowed),
            'teams' => date_overrides::team_choices($contribution, $round, $allowed)]);
        $heading = get_string('override_heading_' . $do . '_' . $mode, 'mod_contribution', format_string($round->name));
        $help = 'overrideedit';
        if ($form->is_cancelled()) {
            redirect($back);
        }
        if ($data = $form->get_data()) {
            $values = ['userid' => $mode === 'user' ? (int)($data->userid ?? 0) : 0,
                'groupid' => $mode === 'group' ? (int)($data->groupid ?? 0) : 0];
            foreach (['timeopen', 'timedue', 'timecutoff', 'subnetmode', 'subnet', 'reason'] as $field) {
                $values[$field] = $data->$field ?? null;
            }
            if ($do === 'edit') {
                $values['id'] = (int)$existing->id;
            }
            date_overrides::save($contribution, $round, $values, (int)$USER->id, $allowed);
            redirect($back, get_string('override_saved', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
        }
        if ($existing && !data_submitted()) {
            $defaults = ['subnetmode' => $existing->subnetmode, 'subnet' => (string)$existing->subnet,
                'reason' => (string)$existing->reason];
            foreach (date_overrides::FIELDS as $field) {
                $defaults[$field] = $existing->$field === null ? 0 : (int)$existing->$field;
            }
            if ($do === 'edit') {
                $defaults += ['userid' => (int)$existing->userid, 'groupid' => (int)$existing->groupid];
            }
            $form->set_data($defaults);
        }
    } else if ($do === 'delete') {
        [$existing, $round] = date_overrides::load($contribution, required_param('overrideid', PARAM_INT));
        features::require_feature('dateoverride_edit', $contribution, $cm, $context, (int)$USER->id, $round);
        if (!date_overrides::in_groups($existing, $allowed)) {
            throw new refused('err_groupslimited');
        }
        $back = new moodle_url('/mod/contribution/overrides.php', ['id' => $cm->id, 'roundid' => $round->id]);
        if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
            echo $OUTPUT->header();
            echo $OUTPUT->heading(get_string('override_deletehead', 'mod_contribution', format_string($round->name)));
            $continue = new single_button(
                new moodle_url($back, ['do' => 'delete', 'overrideid' => $existing->id, 'confirm' => 1]),
                get_string('override_delete', 'mod_contribution'),
                'post',
                single_button::BUTTON_DANGER
            );
            echo $OUTPUT->confirm(
                get_string('override_deleteconfirm', 'mod_contribution', (object)[
                    'who' => date_overrides::target_name($existing, $context),
                    'round' => format_string($round->name, true, ['context' => $context])]),
                $continue,
                new single_button($back, get_string('cancel'), 'get')
            );
            echo $OUTPUT->footer();
            exit;
        }
        require_sesskey();
        date_overrides::delete($contribution, (int)$existing->id, $allowed);
        redirect($back, get_string('override_deleted', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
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
    // Several at once (SPEC 23.11): the same override for several students or teams; several deleted.
    $bulk = new moodle_url($url, ['do' => 'bulk']);
    echo \mod_contribution\output\bulk_page::link(new moodle_url($bulk, ['what' => 'add']), 'bulk_link_overrideadd')
        . \mod_contribution\output\bulk_page::link($bulk, 'bulk_link_overridedelete');
    echo $OUTPUT->render(new \mod_contribution\output\overrides_page($contribution, $cm, $context, $roundid));
}
echo $OUTPUT->footer();
