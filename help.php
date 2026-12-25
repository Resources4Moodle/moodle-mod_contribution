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
 * The activity's help: "What the words mean" and "How the marks are calculated", for everyone who may open the
 * activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\features;
use mod_contribution\output\glossary_page;
use mod_contribution\output\howmarks_page;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page.
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$topic = optional_param('topic', 'words', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
features::require_feature('help', $contribution, $cm, $context, (int)$USER->id);
// The page's topics and their titles.
$topics = ['words' => 'glossary', 'marks' => 'howmarks'];
if (!isset($topics[$topic])) {
    throw new moodle_exception('invalidaction');
}
$title = get_string($topics[$topic], 'mod_contribution');

$url = new moodle_url('/mod/contribution/help.php', ['id' => $cm->id, 'topic' => $topic]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . $title);
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$PAGE->navbar->add($title);

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
if ($topic === 'words') {
    echo $OUTPUT->render(new glossary_page());
} else {
    echo $OUTPUT->render(new howmarks_page($contribution, features::can_see_all_results($context, (int)$USER->id)));
}
$other = $topic === 'words' ? 'marks' : 'words';
echo html_writer::div(html_writer::link(
    new moodle_url($url, ['topic' => $other]),
    get_string($topics[$other], 'mod_contribution')
), 'mt-3');
echo $OUTPUT->single_button(new moodle_url('/mod/contribution/view.php', ['id' => $cm->id]), get_string('back'), 'get');
echo $OUTPUT->footer();
