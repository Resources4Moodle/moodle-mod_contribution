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
 * Moderation of the comments raters wrote (Section 12.2 as the owner changed it; M6-D1 to M6-D3): the queue of the
 * justifications and prompt answers of the finished rounds, filtered by round, team, marked words and state. A teacher
 * approves a comment (the default), withholds it with a note, gives a withheld comment a new note or shows it again
 * with a note, and approves the comments of a list that nobody acted on. A comment is never edited. A teacher limited
 * to their own groups sees and moderates the comments about their teams' people only.
 *
 * Needs mod/contribution:moderate and everyone's results (docs/FEATURES.md, features moderation and moderate). Each
 * change is a form sent by POST with the session key; a GET only shows the list, a form or a confirmation. The work is
 * done by local\moderation\moderator. Links and forms name a comment by its key (local\moderation\comments::key()),
 * never by its rating id, so a round anonymous to everyone stays so (DECISIONS M5.1-05).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\moderation\moderator;
use mod_contribution\local\moderation\queue;
use mod_contribution\local\refused;
use mod_contribution\output\help_panel;
use mod_contribution\output\moderation_note_form;
use mod_contribution\output\moderation_page;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
$key = optional_param('comment', '', PARAM_ALPHANUMEXT);
$page = max(0, optional_param('page', 0, PARAM_INT));
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
$viewer = (int)$USER->id;
// Who reaches what: local\features (docs/FEATURES.md).
features::require_feature('moderation', $contribution, $cm, $context, $viewer);
$allowed = group_access::allowed_groups($cm, $viewer);
$queue = new queue(
    $contribution,
    $allowed,
    optional_param('roundid', 0, PARAM_INT),
    optional_param('groupid', 0, PARAM_INT),
    optional_param('marked', 0, PARAM_BOOL),
    optional_param('state', '', PARAM_ALPHA)
);
$filters = $queue->filters();
$back = moderation_page::url($cm, $filters, $page);

$PAGE->set_url($back);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('moderation_title', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
// Part of the review queue (Section 13.5): the review's tab, and the breadcrumb leads back to the review list.
$PAGE->set_secondary_active_tab('mod_contribution_review');
$PAGE->navbar->add(get_string('review', 'mod_contribution'), new moodle_url('/mod/contribution/review.php', ['id' => $cm->id]));
$PAGE->navbar->add(get_string('moderation_title', 'mod_contribution'), $do !== '' ? $back : null);

if ($do === 'bulk') {
    // Several comments approved or withheld with one note (SPEC 23.11): each as on its own.
    features::require_feature(features::action_feature('moderation.php', $do), $contribution, $cm, $context, $viewer);
    \mod_contribution\local\bulk\request::output(
        \mod_contribution\local\bulk\moderation::from_request($contribution, $cm, $context, $viewer, $allowed),
        $OUTPUT
    );
    exit;
}
if ($do !== '') {
    // The page's actions and their features: local\features::ACTIONS (asked before anything is shown).
    $feature = features::action_feature('moderation.php', $do);
    if ($feature === null) {
        throw new moodle_exception('invalidaction');
    }
    features::require_feature($feature, $contribution, $cm, $context, $viewer);
    try {
        if ($do === 'approveall') {
            // The comments of the list nobody acted on: exactly those the teacher saw (their digest goes with the POST).
            $waiting = $queue->waiting();
            if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
                if (!$waiting) {
                    redirect($back);
                }
                $question = get_string(
                    'moderation_approveall_confirm' . (count($waiting) === 1 ? '_one' : ''),
                    'mod_contribution',
                    count($waiting)
                );
                echo $OUTPUT->header();
                echo $OUTPUT->heading(get_string('moderation_title_approveall', 'mod_contribution'));
                echo $OUTPUT->render(new help_panel('moderationapproveall'));
                echo $OUTPUT->confirm(
                    $question,
                    new single_button(
                        moderation_page::url($cm, $filters, $page, ['do' => 'approveall', 'confirm' => 1,
                            'list' => moderator::digest($waiting)]),
                        get_string('moderation_approveall_button', 'mod_contribution'),
                        'post',
                        single_button::BUTTON_PRIMARY
                    ),
                    new single_button($back, get_string('cancel'), 'get')
                );
                echo $OUTPUT->footer();
                exit;
            }
            require_sesskey();
            $count = moderator::approve_waiting(
                $contribution,
                $allowed,
                $viewer,
                $filters['roundid'],
                $filters['groupid'],
                (bool)$filters['marked'],
                $filters['state'],
                required_param('list', PARAM_ALPHANUM)
            );
            redirect(
                $back,
                get_string('moderation_done_approveall' . ($count === 1 ? '_one' : ''), 'mod_contribution', $count),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }

        $comment = moderator::find($contribution, $key, $allowed);
        // The server side acts on the rating; the page never names it.
        $ratingid = (int)$comment->ratingid;
        $state = queue::state_of($comment);
        if ($do === 'approve' && $state === queue::APPROVED) {
            throw new refused('moderation_err_approved');
        }
        if ($do === 'approve' && $state === queue::WAITING) {
            // Approving needs no note: the queue's button sends it at once; a link from elsewhere asks first.
            if (!data_submitted() || !optional_param('confirm', 0, PARAM_BOOL)) {
                echo $OUTPUT->header();
                echo $OUTPUT->heading(get_string('moderation_title_approve', 'mod_contribution'));
                echo $OUTPUT->render(new help_panel('moderationapprove'));
                echo moderation_page::comment_html($OUTPUT, $contribution, $comment, $context);
                echo $OUTPUT->confirm(
                    get_string('moderation_approve_confirm', 'mod_contribution'),
                    new single_button(
                        moderation_page::url($cm, $filters, $page, ['do' => 'approve', 'comment' => $key, 'confirm' => 1]),
                        get_string('moderation_do_approve', 'mod_contribution'),
                        'post',
                        single_button::BUTTON_PRIMARY
                    ),
                    new single_button($back, get_string('cancel'), 'get')
                );
                echo $OUTPUT->footer();
                exit;
            }
            require_sesskey();
            moderator::approve($contribution, $ratingid, $viewer, $allowed);
            redirect(
                $back,
                get_string('moderation_done_approve', 'mod_contribution'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }

        // The note's form: withhold a comment, give a withheld one a new note, or show a withheld one again.
        $mode = $do === 'approve' ? 'show' : ($state === queue::WITHHELD ? 'note' : 'withhold');
        $form = new moderation_note_form(
            moderation_page::url($cm, $filters, $page, ['do' => $do, 'comment' => $key]),
            ['cmid' => $cm->id, 'comment' => $key, 'mode' => $mode, 'filters' => $filters, 'page' => $page,
                'html' => moderation_page::comment_html($OUTPUT, $contribution, $comment, $context),
                'current' => $state === queue::WITHHELD ? (string)$comment->note : '']
        );
        if ($form->is_cancelled()) {
            redirect($back);
        }
        if ($data = $form->get_data()) {
            if ($mode === 'show') {
                moderator::approve($contribution, $ratingid, $viewer, $allowed, (string)$data->note);
            } else {
                moderator::withhold($contribution, $ratingid, (string)$data->note, $viewer, $allowed);
            }
            redirect(
                $back,
                get_string('moderation_done_' . $mode, 'mod_contribution'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('moderation_title_' . $mode, 'mod_contribution'));
        echo $OUTPUT->render(new help_panel('moderation' . $mode));
        $form->display();
        echo $OUTPUT->footer();
        exit;
    } catch (refused $e) {
        redirect($back, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('moderation_heading', 'mod_contribution', format_string($contribution->name)));
echo $OUTPUT->render(new help_panel('moderation'));
if (features::can('moderate', $contribution, $cm, $context, $viewer)) {
    // Several at once with one note (SPEC 23.11), with the list's filters.
    echo \mod_contribution\output\bulk_page::link(new moodle_url('/mod/contribution/moderation.php', ['id' => $cm->id,
        'do' => 'bulk'] + array_filter($filters)));
}
echo $OUTPUT->render(new moderation_page($contribution, $cm, $context, $queue, $page));
echo $OUTPUT->footer();
