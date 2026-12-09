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
 * Team leads of an activity (D10, Section 9.6): tick the leads of each team, or see the leads a
 * course role gives. Needs mod/contribution:manageleads. At scale (owner's answer to M3.1-OI-4, "Search
 * box and paging"): a type-to-search box shows one team, and the teams come in pages whose buttons save
 * the ticks of the page before moving.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\form\leads_form;
use mod_contribution\form\team_picker_form;
use mod_contribution\local\activity_settings;
use mod_contribution\local\leads;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$page = optional_param('page', 0, PARAM_INT);
$teamid = optional_param('teamid', 0, PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:manageleads', $context);
\mod_contribution\local\features::require_feature('leads', $contribution, $cm, $context, (int)$USER->id);

// With separate groups, a teacher who cannot see all groups sees and sets the leads of their own teams only.
$allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id);
$slice = leads::team_page($contribution, $allowed, $page, $teamid);

$baseurl = new moodle_url('/mod/contribution/leads.php', ['id' => $cm->id]);
$url = new moodle_url($baseurl, $slice->teamid ? ['teamid' => $slice->teamid] : ($slice->page ? ['page' => $slice->page] : []));
$PAGE->set_url($url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('leads', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();

// Team members who may rate in this activity can be leads; only the teams of this page are read.
$eligible = get_enrolled_users($context, 'mod/contribution:rate', 0, 'u.id', null, 0, 0, true);
$namefields = 'u.id, ' . implode(', ', array_map(fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));
$teams = [];
foreach ($slice->teams as $group) {
    $members = [];
    foreach (groups_get_members($group->id, $namefields, 'u.lastname, u.firstname, u.id') as $user) {
        if (isset($eligible[$user->id])) {
            $members[(int)$user->id] = fullname($user);
        }
    }
    $teams[(int)$group->id] = (object)['id' => (int)$group->id,
        'name' => format_string($group->name, true, ['context' => $context]), 'members' => $members];
}
$readonly = $contribution->leadsource === activity_settings::LEADS_ROLE;
$leads = leads::get_leads($contribution);
$pages = $slice->teamid ? 1 : $slice->pages;
$labels = [];
if ($pages > 1) {
    // The "Go to" list names the first and last team of each page.
    $names = array_values(array_map(fn($g) => format_string($g->name, true, ['context' => $context]), leads::get_teams(
        $contribution,
        $allowed
    )));
    for ($i = 0; $i < $pages; $i++) {
        $labels[$i] = get_string('leads_pagelabel', 'mod_contribution', (object)['page' => $i + 1,
            'first' => $names[$i * leads::PERPAGE], 'last' => $names[min(count($names), ($i + 1) * leads::PERPAGE) - 1]]);
    }
}
$form = new leads_form($url, ['cmid' => $cm->id, 'teams' => $teams, 'leads' => $leads, 'readonly' => $readonly,
    'page' => $slice->page, 'pages' => $pages, 'pagelabels' => $labels]);
if (!$readonly && ($chosen = $form->get_leads()) !== null) {
    try {
        $count = leads::set_leads($contribution, $chosen, $allowed);
    } catch (\mod_contribution\local\refused $e) {
        redirect($url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $target = $form->get_target_page();
    redirect(
        $target === null ? $url : new moodle_url($baseurl, $target ? ['page' => $target] : []),
        get_string('leads_saved', 'mod_contribution', $count)
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('leadsof', 'mod_contribution', format_string($contribution->name)));
echo $OUTPUT->render(new \mod_contribution\output\help_panel('leads'));
// Chips and the next step (O5): the activity's, and how many of the teams the viewer sees have no lead.
$status = \mod_contribution\local\status::activity($contribution, $context, (int)$USER->id, null, $cm);
$chips = $status->chips;
$chips[] = \mod_contribution\local\status::leads($slice->allids, $leads);
echo $OUTPUT->render_from_template('mod_contribution/chips', ['chips' => \mod_contribution\output\status_export::chips($chips)]);
echo $OUTPUT->render_from_template(
    'mod_contribution/next_step',
    ['next' => \mod_contribution\output\status_export::next($status->next, (int)$cm->id)]
);
if ($allowed !== null) {
    echo $OUTPUT->notification(get_string('groupslimited_leads', 'mod_contribution'), 'info', false);
}
if ($readonly) {
    $rolerecord = $contribution->leadroleid ? $DB->get_record('role', ['id' => $contribution->leadroleid]) : false;
    $role = $rolerecord ? role_get_name($rolerecord, $context) : '-';
    echo $OUTPUT->notification(get_string('leads_fromrole', 'mod_contribution', $role), 'info', false);
}
if ($slice->notfound) {
    echo $OUTPUT->notification(get_string('leads_teamnotfound', 'mod_contribution'), 'warning', false);
}
if ($slice->total > leads::PERPAGE || $slice->teamid) {
    // The search box: one team, found by typing part of its name (D22), sent by GET.
    $custom = ['cmid' => $cm->id, 'roundid' => 0, 'teamid' => $slice->teamid, 'scope' => 'leads',
        'teamname' => $slice->teamid ? $teams[$slice->teamid]->name : ''];
    $picker = new team_picker_form($baseurl, $custom, 'get', '', ['id' => 'mod_contribution-leadspicker']);
    $picker->display();
    if ($slice->teamid) {
        echo html_writer::div(html_writer::link($baseurl, get_string('leads_allteams', 'mod_contribution')), 'mb-3');
    } else {
        echo html_writer::div(get_string('leads_pageof', 'mod_contribution', (object)['from' => $slice->from,
            'to' => $slice->to, 'total' => $slice->total]) . ($readonly ? '' : ' ' . get_string(
                'leads_pagesave',
                'mod_contribution'
            )), 'mb-3');
    }
}
if ($readonly && $pages > 1) {
    // Nothing to save: plain links between the pages.
    echo $OUTPUT->paging_bar($slice->total, $slice->page, leads::PERPAGE, $baseurl);
}
$form->display();
echo $OUTPUT->footer();
