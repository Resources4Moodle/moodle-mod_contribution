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
 * Review of the results (Section 13, owner's decisions D31 and D39): the list of results with their
 * flags, one person's result with the ratings received and the record of changes, and the changes a
 * teacher makes: adjust the factor, set the grade, leave a rating out or count it again, take an
 * override away, mark as reviewed, adjudicate, reopen. Each change is a form sent by POST with the
 * session key and, for a change of a value, a reason; a GET only shows the form.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\form\review_form;
use mod_contribution\local\features;
use mod_contribution\local\gradebook;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;
use mod_contribution\local\review\adjudication;
use mod_contribution\local\review\overrides;
use mod_contribution\reportbuilder\local\entities\result;

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
// A refusal or an address that leads nowhere shows a plain page, not an error page (LK-01).
\mod_contribution\local\page_guard::start();

$id = required_param('id', PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$do = optional_param('do', '', PARAM_ALPHA);
$flagged = optional_param('flagged', 1, PARAM_BOOL);
// The list of the changes proposed and waiting (Sections 13.3 and 13.5), reached from the review list's entry.
$proposalsview = !$userid && $do === '' && optional_param('view', '', PARAM_ALPHA) === 'proposals';
[$course, $cm] = get_course_and_cm_from_cmid($id, 'contribution');
$contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/contribution:view', $context);
$viewer = (int)$USER->id;
// Who reaches what: local\features (docs/FEATURES.md).
features::require_feature($userid ? 'review_person' : 'review', $contribution, $cm, $context, $viewer, null, $userid);
$allowed = group_access::allowed_groups($cm, $viewer);

$url = new moodle_url('/mod/contribution/review.php', ['id' => $cm->id] + ($userid ? ['userid' => $userid] : []));
$PAGE->set_url($proposalsview ? new moodle_url($url, ['view' => 'proposals']) : $url);
$PAGE->set_title(format_string($contribution->name) . ': ' . get_string('review', 'mod_contribution'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
// The review has its own tab in the activity's navigation (M51-D15); the breadcrumb leads from a person's page, or from
// the list of the changes proposed, back to the review list (#63).
$PAGE->set_secondary_active_tab('mod_contribution_review');
$PAGE->navbar->add(
    get_string('review', 'mod_contribution'),
    $userid || $proposalsview ? new moodle_url('/mod/contribution/review.php', ['id' => $cm->id]) : null
);
if ($userid && ($subject = core_user::get_user($userid))) {
    $PAGE->navbar->add(fullname($subject));
}
if ($proposalsview) {
    $PAGE->navbar->add(get_string('review_proposals', 'mod_contribution'));
}

if ($do === 'team') {
    // The decisions for one team (SPEC 23.9): everyone's results are needed (feature review, asked above); each change is
    // checked per person as an override.
    features::require_feature(features::action_feature('review.php', $do), $contribution, $cm, $context, $viewer);
    $body = \mod_contribution\local\integrity\team_request::page($contribution, $cm, $context, $viewer, $allowed, $OUTPUT);
    $PAGE->navbar->add(get_string('teamdecision_title', 'mod_contribution'));
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('teamdecision_title', 'mod_contribution'));
    echo $OUTPUT->render(new \mod_contribution\output\help_panel('teamdecision'));
    echo $body;
    echo $OUTPUT->footer();
    exit;
}
if ($do === 'bulk') {
    // Several results at once (SPEC 23.11): each checked and changed as on the person's page, with its own feature.
    features::require_feature(features::action_feature('review.php', $do), $contribution, $cm, $context, $viewer);
    \mod_contribution\local\bulk\request::output(
        \mod_contribution\local\bulk\review::from_request($contribution, $cm, $context, $viewer, $allowed),
        $OUTPUT
    );
    exit;
}
if ($do !== '') {
    // The page's actions and their features: local\features::ACTIONS (the map's entries, audit item #22).
    $feature = features::action_feature('review.php', $do);
    if ($feature === null || (!$userid && !in_array($do, ['reviewed', 'adjudicate'], true))) {
        throw new moodle_exception('invalidaction');
    }
    // Asked before the form is shown: nothing is offered that would be refused.
    features::require_feature($feature, $contribution, $cm, $context, $viewer, null, $userid);
    $roundid = optional_param('roundid', 0, PARAM_INT);
    // A rater is named by their handle, never their user id; the server finds them (audit item #11).
    $handle = optional_param('rater', '', PARAM_ALPHANUM);
    $raterid = 0;
    $final = $userid ? overrides::final_result($contribution, $userid) : null;
    $entity = (new result())->configure(['result' => 'r', 'team' => 'g'], $context, $contribution);
    $person = $userid ? core_user::get_user($userid, '*', MUST_EXIST) : null;
    $a = (object)['name' => $person ? fullname($person) : '', 'factor' => $final ? result::number($final->factor) : '-',
        'grade' => $final ? $entity->grade($final->grade) : '-', 'round' => '', 'rater' => '', 'change' => '',
        'count' => $do === 'adjudicate' && !$userid ? count(adjudication::eligible($contribution, $allowed)) : 0];
    // A change is a proposal when the teacher may only propose, or under the four-eyes rule (Section 13.3).
    $propose = $feature === 'override' && $do !== 'withdraw' && overrides::must_propose($context, $viewer);
    // A decision on a proposal names the proposal (approve, reject, withdraw).
    $overrideid = optional_param('overrideid', 0, PARAM_INT);
    if (in_array($do, ['withdraw', 'approveproposal', 'rejectproposal'], true)) {
        $proposal = overrides::proposals($contribution, $userid)[$overrideid] ?? null;
        if (!$proposal) {
            throw new moodle_exception('invalidaction');
        }
        $a->change = overrides::describe($proposal, $contribution, $context, true);
    }
    $stale = $do === 'approveproposal' && !overrides::proposal_current($contribution, $proposal);
    if (in_array($do, ['exclude', 'include'], true)) {
        $round = $DB->get_record('contribution_round', ['id' => $roundid, 'contributionid' => $contribution->id], '*', MUST_EXIST);
        $raterid = \mod_contribution\local\review\details::rater_of($round, $userid, $handle);
        if (!$raterid) {
            // A handle of another person or round, or none.
            throw new moodle_exception('invalidaction');
        }
        $a->round = format_string($round->name, true, ['context' => $context]);
        $a->rater = \mod_contribution\local\review\details::rater_label($round, $userid, $raterid);
    }
    $summary = get_string('review_summary_' . $do . ($userid ? '' : '_all'), 'mod_contribution', $a);
    if ($propose) {
        $summary .= ' ' . get_string('review_willpropose', 'mod_contribution');
    }
    if ($stale) {
        // The result changed since the proposal was made: it cannot be approved as it stands (the review's finding 6).
        $summary .= ' ' . get_string('review_proposal_stale', 'mod_contribution');
    }
    if ($do === 'adjudicate' && !$userid) {
        // The results waiting for an appeal or a proposed change are left out, and named (the review's finding 4).
        $held = adjudication::held_count($contribution, $allowed);
        if ($held) {
            $summary .= ' ' . get_string('review_adjudicate_held' . ($held === 1 ? '_one' : ''), 'mod_contribution', $held);
        }
    }
    $formurl = new moodle_url($url, ['do' => $do] + ($raterid ? ['roundid' => $roundid, 'rater' => $handle] : [])
        + ($overrideid ? ['overrideid' => $overrideid] : []));
    $range = $do === 'factor' ? [(float)$contribution->factorcapmin, (float)$contribution->factorcapmax]
        : [0.0, gradebook::internal_max($contribution)];
    $form = new review_form($formurl, ['cmid' => $cm->id, 'userid' => $userid, 'do' => $do, 'roundid' => $roundid,
        'rater' => $raterid ? $handle : '', 'summary' => $summary, 'min' => $range[0], 'max' => $range[1],
        'overrideid' => $overrideid,
        'value' => $final ? ($do === 'factor' ? $final->factor : ($do === 'grade' ? $final->grade : null)) : null]);
    $back = $userid ? $url : new moodle_url($url, ['flagged' => (int)$flagged]);
    if ($form->is_cancelled()) {
        redirect($back);
    }
    if ($data = $form->get_data()) {
        $reason = (string)($data->reason ?? '');
        try {
            switch ($do) {
                case 'factor':
                    overrides::set_factor($contribution, $userid, (float)$data->value, $reason, $viewer, $allowed, $propose);
                    break;
                case 'grade':
                    overrides::set_grade($contribution, $userid, (float)$data->value, $reason, $viewer, $allowed, $propose);
                    break;
                case 'exclude':
                case 'include':
                    overrides::exclude_rating(
                        $contribution,
                        $userid,
                        $roundid,
                        $raterid,
                        $do === 'exclude',
                        $reason,
                        $viewer,
                        $allowed,
                        $propose
                    );
                    break;
                case 'removefactor':
                case 'removegrade':
                    overrides::remove($contribution, $userid, substr($do, 6), $reason, $viewer, $allowed, $propose);
                    break;
                case 'withdraw':
                    overrides::withdraw($contribution, $overrideid, $viewer, $allowed);
                    break;
                case 'approveproposal':
                    overrides::approve($contribution, $overrideid, $viewer, $allowed, $reason);
                    break;
                case 'rejectproposal':
                    overrides::reject($contribution, $overrideid, $reason, $viewer, $allowed);
                    break;
                case 'reviewed':
                    $count = overrides::mark_reviewed($contribution, $userid, $reason, $viewer, $allowed);
                    break;
                case 'adjudicate':
                    $count = adjudication::adjudicate($contribution, $userid, $reason, $viewer, $allowed);
                    break;
                case 'reopen':
                    adjudication::reopen($contribution, $userid, $reason, $viewer, $allowed);
                    break;
            }
        } catch (refused $e) {
            redirect($back, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        $message = get_string('review_done_' . ($propose ? 'proposed' : $do), 'mod_contribution', $count ?? 1);
        redirect($back, $message, null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('review_title_' . $do, 'mod_contribution'));
    echo $OUTPUT->render(new \mod_contribution\output\help_panel('review' . $do));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
if ($userid) {
    // The page names the person's raters beside their ratings: each such view is logged (Section 18.2).
    $named = \mod_contribution\local\review\details::named_rounds($contribution, $userid);
    if ($named) {
        \mod_contribution\event\identities_viewed::create_for($context, $userid, $named)->trigger();
    }
    echo $OUTPUT->heading(get_string('reviewof', 'mod_contribution', format_string($contribution->name)));
    echo $OUTPUT->render(new \mod_contribution\output\help_panel('reviewperson'));
    echo $OUTPUT->render(new \mod_contribution\output\review_page($contribution, $context, $cm, $userid));
    echo $OUTPUT->footer();
    exit;
}
if ($proposalsview) {
    // Everyone's results are needed for the list (feature review, asked above); each proposal is decided on its person's
    // page, where the features of each action apply.
    echo $OUTPUT->heading(get_string('review_proposals', 'mod_contribution'));
    echo $OUTPUT->render(new \mod_contribution\output\help_panel('reviewproposals'));
    echo $OUTPUT->render(new \mod_contribution\output\review_proposals($contribution, $cm, $context));
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->heading(get_string('reviewof', 'mod_contribution', format_string($contribution->name)));
echo $OUTPUT->render(new \mod_contribution\output\help_panel('review'));
// The list's tabs, buttons and notices: one output class, so its buttons are checked per role (audit item #21).
$list = new \mod_contribution\output\review_list($contribution, $cm, $context, (int)$flagged);
echo $OUTPUT->render_from_template('mod_contribution/results_page', $list->export_for_template($OUTPUT));
// Several results at once (SPEC 23.11).
echo \mod_contribution\output\bulk_page::link(new moodle_url($url, ['do' => 'bulk']));
$report = \core_reportbuilder\system_report_factory::create(
    \mod_contribution\reportbuilder\local\systemreports\review::class,
    $context,
    'mod_contribution',
    'review',
    (int)$flagged,
    ['flagged' => (int)$flagged]
);
echo $report->output();
// The decisions for one team (SPEC 23.9): the team chooser.
echo \mod_contribution\output\team_decision_page::chooser($contribution, $cm, $allowed);
// The distribution of the factors, for the activity and each finished round (SPEC 23.10).
echo \mod_contribution\output\distribution_section::html($contribution, $context, $OUTPUT, $allowed);
echo $OUTPUT->footer();
