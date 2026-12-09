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
 * The templates of an activity's setup (Section 17.2), reached from the activity: the course's templates and the site's,
 * with "Use for this activity" (an activity without rounds: its settings and rounds, the setup step of Section 5),
 * "Save this activity as a template", rename, delete, share a course's template with the site, export to and import
 * from a .json file. A course's templates need mod/contribution:managetemplates, the site's
 * mod/contribution:managesitetemplates in the system context (local\templates\templates checks each template's level).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\form\template_form;
use mod_contribution\local\features;
use mod_contribution\local\refused;
use mod_contribution\local\templates\templates;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
$viewer = (int)$USER->id;
// Who reaches what: local\features (docs/FEATURES.md). The page lists what the person manages; "Use for this activity"
// is for an activity without rounds.
$feature = $do === '' ? 'templates' : features::action_feature('templates.php', $do);
if ($feature === null) {
    throw new moodle_exception('invalidaction');
}
// Applying a template needs its own feature only; every other action the page's, and saving its own too.
$pagefeature = $feature === 'template_apply' ? 'template_apply' : 'templates';
features::require_feature($pagefeature, $contribution, $cm, $context, $viewer);
if ($feature === 'template_save') {
    features::require_feature('template_save', $contribution, $cm, $context, $viewer);
}

$url = new moodle_url('/mod/contribution/templates.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('templates', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$PAGE->set_secondary_active_tab('mod_contribution_templates');
$PAGE->navbar->add(get_string('templates', 'mod_contribution'), $url);
$courseid = (int)$course->id;
$template = null;
if (in_array($do, ['apply', 'rename', 'delete', 'share', 'export'], true)) {
    $template = templates::get_if_offered(required_param('templateid', PARAM_INT), $courseid);
    if (!$template) {
        throw new refused('err_template_missing', null, $url);
    }
}
$name = $template ? format_string($template->name, true, ['context' => $context]) : '';

// Export: the template as a .json file other sites import (Section 17.2). Nothing changes; the session key is asked all
// the same, as for every action of the page.
if ($do === 'export') {
    require_sesskey();
    send_file(templates::export($template), templates::export_filename($template), 0, 0, true, true, 'application/json');
}

// Use a template for this activity: a GET asks, the POST from the confirmation makes the rounds and settings (C7).
// Delete and share the same way.
if (in_array($do, ['apply', 'delete', 'share'], true)) {
    if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('template_confirmtitle_' . $do, 'mod_contribution', $name));
        echo $OUTPUT->confirm(
            get_string('template_confirm_' . $do, 'mod_contribution', $name),
            new single_button(
                new moodle_url($url, ['do' => $do, 'templateid' => $template->id, 'confirm' => 1]),
                get_string('template_confirmbutton_' . $do, 'mod_contribution'),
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
        if ($do === 'apply') {
            $contribution = templates::apply_settings($contribution, $template);
            $done = templates::apply_rounds($contribution, $template);
            $message = get_string('template_applied', 'mod_contribution', $done);
            redirect(
                new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds']),
                $message,
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } else if ($do === 'delete') {
            templates::delete($template, $courseid, $viewer);
            $message = get_string('template_deleted', 'mod_contribution', $name);
        } else {
            templates::share($template, $courseid, $viewer);
            $message = get_string('template_shared', 'mod_contribution', $name);
        }
    } catch (refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
}

// Save this activity as a template, rename one, import one: each a form of its own.
if (in_array($do, ['save', 'rename', 'import'], true)) {
    $levels = templates::levels_for($courseid, $viewer);
    $custom = ['cmid' => $cm->id, 'mode' => $do, 'levels' => $levels, 'template' => $template];
    $form = new template_form(new moodle_url($url, ['do' => $do]), $custom);
    if ($form->is_cancelled()) {
        redirect($url);
    }
    if ($data = $form->get_data()) {
        try {
            if ($do === 'save') {
                $saved = templates::save_from_activity(
                    $contribution,
                    (string)$data->level,
                    (string)$data->name,
                    (string)($data->description ?? ''),
                    !empty($data->withname),
                    $viewer
                );
                $message = get_string('template_saved', 'mod_contribution', format_string($saved->name));
            } else if ($do === 'rename') {
                templates::rename($template, $courseid, (string)$data->name, (string)($data->description ?? ''), $viewer);
                $message = get_string('template_renamed', 'mod_contribution', format_string($data->name));
            } else {
                $json = (string)$form->get_file_content('templatefile');
                $imported = templates::import((string)$data->level, $courseid, $json, $viewer, (string)($data->name ?? ''));
                $message = get_string('template_imported', 'mod_contribution', format_string($imported->name));
            }
        } catch (refused $e) {
            $back = new moodle_url($url, ['do' => $do] + ($template ? ['templateid' => $template->id] : []));
            redirect($back, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        redirect($url, $message, null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('template_heading_' . $do, 'mod_contribution', $name));
    echo $OUTPUT->render(new \mod_contribution\output\help_panel('template' . $do));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// The list: the course's templates, then the site's, each with what the person may do with it.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('templatesof', 'mod_contribution', format_string($contribution->name)));
echo $OUTPUT->render(new \mod_contribution\output\help_panel('templates'));
$canapply = features::can('template_apply', $contribution, $cm, $context, $viewer);
$buttons = [];
if (features::can('template_save', $contribution, $cm, $context, $viewer)) {
    $saveurl = new moodle_url($url, ['do' => 'save']);
    $label = get_string('template_save', 'mod_contribution');
    $buttons[] = $OUTPUT->single_button($saveurl, $label, 'get', ['type' => single_button::BUTTON_PRIMARY]);
}
$buttons[] = $OUTPUT->single_button(new moodle_url($url, ['do' => 'import']), get_string('template_import', 'mod_contribution'));
echo html_writer::div(implode(' ', $buttons), 'mb-3');
$table = new html_table();
$table->caption = get_string('templates', 'mod_contribution');
$table->head = [get_string('template_name', 'mod_contribution'), get_string('template_level', 'mod_contribution'),
    get_string('template_description', 'mod_contribution'), get_string('actions')];
$table->attributes['class'] = 'generaltable mod-contribution-templates';
$link = fn(array $params, string $label) => html_writer::link(new moodle_url($url, $params), $label);
foreach (templates::for_course($courseid) as $row) {
    $actions = [];
    $params = ['templateid' => $row->id, 'sesskey' => sesskey()];
    if ($canapply) {
        $actions[] = $link(['do' => 'apply'] + $params, get_string('template_apply', 'mod_contribution'));
    }
    $actions[] = $link(['do' => 'export'] + $params, get_string('template_export', 'mod_contribution'));
    if (templates::can_manage($row, $courseid, $viewer)) {
        $actions[] = $link(['do' => 'rename', 'templateid' => $row->id], get_string('template_rename', 'mod_contribution'));
        $actions[] = $link(['do' => 'delete'] + $params, get_string('delete'));
    }
    if (templates::level($row) === templates::COURSE && templates::can_manage_level(templates::SITE, $courseid, $viewer)) {
        $actions[] = $link(['do' => 'share'] + $params, get_string('template_share', 'mod_contribution'));
    }
    $table->data[] = [
        format_string($row->name, true, ['context' => $context]),
        get_string('template_level_' . templates::level($row), 'mod_contribution'),
        s((string)$row->description),
        implode(' | ', $actions),
    ];
}
if (empty($table->data)) {
    echo $OUTPUT->notification(get_string('template_none_yet', 'mod_contribution'), 'info', false);
} else {
    echo html_writer::table($table);
}
echo $OUTPUT->footer();
