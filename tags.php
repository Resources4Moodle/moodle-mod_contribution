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
 * The outcome tags of a round (owner's decisions CS1 to CS7): the round and each of its criteria carry
 * entries of the course's curriculum, each with a share. Needs mod/contribution:managerounds (CS5). The
 * curriculum plugin is optional: without it, or in a course that follows no record, tags already made stay
 * and are shown from their labels. Outdated tags (made under an earlier revision) can be moved to the
 * current curriculum. Once the round's results are released, a change needs a reason (CS6).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\form\tags_form;
use mod_contribution\local\curriculum\tags;
use mod_contribution\local\features;
use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$roundid = required_param('roundid', PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
$round = round_manager::get_round((int)$contribution->id, $roundid);
$viewer = (int)$USER->id;
// Who reaches what: local\features (docs/FEATURES.md).
features::require_feature('tags', $contribution, $cm, $context, $viewer, $round);

$url = new moodle_url('/mod/contribution/tags.php', ['id' => $cm->id, 'roundid' => $round->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('tags', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
// The page belongs to the Rounds tab, and the breadcrumb leads back to it (audit item #63).
$PAGE->set_secondary_active_tab('mod_contribution_rounds');
$PAGE->navbar->add(
    get_string('rounds', 'mod_contribution'),
    new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds'])
);
$PAGE->navbar->add(get_string('tags', 'mod_contribution'));
$name = format_string($round->name, true, ['context' => $context]);
$curriculum = tags::curriculum($contribution);
$locked = tags::locked($round);

// Moving outdated tags to the current curriculum: a GET asks (with the reason a released round needs), the
// POST from the confirmation does it.
if ($do === 'remap') {
    if (data_submitted() && confirm_sesskey()) {
        try {
            $done = tags::remap(
                $contribution,
                optional_param('reason', '', PARAM_TEXT),
                $viewer,
                \mod_contribution\local\group_access::allowed_groups($cm, $viewer)
            );
        } catch (refused $e) {
            redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        redirect($url, get_string('tags_remapped', 'mod_contribution', $done), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('tags_remap', 'mod_contribution'));
    echo $OUTPUT->render_from_template('mod_contribution/tags_remap', [
        'action' => (new moodle_url($url, ['do' => 'remap']))->out(false),
        'sesskey' => sesskey(),
        'text' => get_string('tags_remap_confirm', 'mod_contribution', $curriculum->revision ? (object)[
            'name' => $curriculum->revision->name, 'revision' => $curriculum->revision->revisionno] : (object)['name' => '-',
            'revision' => '-']),
        'locked' => $locked,
        'cancel' => $url->out(false),
    ]);
    echo $OUTPUT->footer();
    exit;
}

// The items: the round, and each criterion of a round ranked per criterion.
$items = ['r' => (object)['criterionid' => 0, 'name' => get_string('tags_item_round', 'mod_contribution', $name),
    'inherits' => false]];
$method = \mod_contribution\rank\registry::exists((string)$round->rankmethod)
    ? \mod_contribution\rank\registry::get_method((string)$round->rankmethod) : null;
if ($method && $method->uses_criteria()) {
    foreach ($DB->get_records('contribution_criteria', ['roundid' => $round->id], 'sortorder, id') as $criterion) {
        $items['c' . $criterion->id] = (object)['criterionid' => (int)$criterion->id, 'inherits' => true,
            'name' => get_string('tags_item_criterion', 'mod_contribution', format_string(
                $criterion->name,
                true,
                ['context' => $context]
            ))];
    }
}
$roundtags = tags::for_round((int)$round->id);
$bykey = [];
foreach ($items as $key => $item) {
    $bykey[$key] = $roundtags[$item->criterionid] ?? [];
}
$options = [];
foreach ($curriculum->levels as $level) {
    $group = format_string($level->name) . ' (' . format_string($level->frameworkname) . ')';
    foreach ($level->entries as $entrykey => $entry) {
        $options[$group][$entrykey] = tags::label($entry);
    }
}
$form = new tags_form($url, ['cmid' => $cm->id, 'roundid' => $round->id, 'items' => $items, 'tags' => $bykey,
    'options' => $options, 'locked' => $locked, 'showoutcomes' => (int)$round->showoutcomes]);
if ($form->is_cancelled()) {
    redirect(new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds']));
}
if ($data = $form->get_data()) {
    $reason = (string)($data->reason ?? '');
    try {
        foreach ($form->chosen($data) as $key => $chosen) {
            $before = array_map(fn($row) => round((float)$row->share, 2), $bykey[$key]);
            $unchanged = array_keys($before) == array_keys($chosen) && !array_filter(
                array_keys($chosen),
                fn($k) => $chosen[$k] !== null && abs($chosen[$k] - $before[$k]) > 0.001
            ) && !array_filter($bykey[$key], fn($row) => $row->status === tags::CHANGED);
            if (!$unchanged) {
                tags::save_item(
                    $contribution,
                    $round,
                    $items[$key]->criterionid,
                    $chosen,
                    $reason,
                    $viewer,
                    \mod_contribution\local\group_access::allowed_groups($cm, $viewer)
                );
            }
        }
    } catch (refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    tags::set_showoutcomes($round, !empty($data->showoutcomes));
    redirect($url, get_string('tags_saved', 'mod_contribution'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('tagsof', 'mod_contribution', $name));
echo $OUTPUT->render(new \mod_contribution\output\help_panel('tags'));
$notices = [];
if (!$curriculum->available) {
    $notices[] = get_string('tags_nostore', 'mod_contribution');
} else if (!$curriculum->revision) {
    $notices[] = get_string('tags_norecord', 'mod_contribution');
} else {
    $notices[] = get_string('tags_follows', 'mod_contribution', (object)['name' => s($curriculum->revision->name),
        'revision' => s($curriculum->revision->revisionno)]);
    if (!$curriculum->revision->ispublished && $curriculum->revision->publishedrevisionid) {
        $notices[] = get_string('tags_newerpublished', 'mod_contribution');
    }
}
$all = tags::for_activity((int)$contribution->id);
$outdated = count(array_filter($all, fn($row) => tags::outdated($row, $curriculum->revision)));
$changed = count(array_filter($all, fn($row) => $row->status === tags::CHANGED));
$unresolved = count(array_filter($all, fn($row) => $row->status === tags::UNRESOLVED));
if ($locked) {
    $notices[] = get_string('tags_locked', 'mod_contribution');
}
if ($changed) {
    $notices[] = get_string('tags_changed', 'mod_contribution', $changed);
}
if ($unresolved) {
    $notices[] = get_string('tags_unresolved', 'mod_contribution', $unresolved);
}
foreach ($notices as $notice) {
    echo $OUTPUT->notification($notice, 'info', false);
}
if ($outdated) {
    echo $OUTPUT->notification(get_string('tags_outdated', 'mod_contribution', $outdated), 'warning', false);
    echo $OUTPUT->single_button(new moodle_url($url, ['do' => 'remap']), get_string('tags_remap', 'mod_contribution'), 'get');
}
$form->display();
echo $OUTPUT->footer();
