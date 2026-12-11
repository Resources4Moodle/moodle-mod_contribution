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

namespace mod_contribution\local;

use context_module;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\release;
use mod_contribution\local\round\lifecycle;
use stdClass;

/**
 * Who may reach which feature, under which settings and states (owner's decision D29, docs/FEATURES.md).
 *
 * Each feature is one condition: the page or action asks it before it does anything, and every link,
 * button, menu entry, navigation node and next step that leads to it shows exactly when it holds for the
 * person looking. docs/FEATURES.md lists the features with their entry points and the places of their
 * links; tests/reachability_test.php checks both directions for every role under a pairwise covering
 * of the settings, and tests/features_map_test.php that the map and the code agree.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class features {
    /**
     * @var string[] The features of the activity, each a key of docs/FEATURES.md, in the map's order (the order of
     *     use: a person's review, its changes, the comments, the flags and the appeals, the proposals decided, then
     *     "reviewed" and adjudication). The order changes no behaviour; features_map_test compares it with the map.
     */
    const ALL = [
        'view', 'templates', 'template_apply', 'template_save', 'rounds', 'round_add', 'round_edit', 'round_copy',
        'round_move', 'round_open', 'round_close', 'round_reopen', 'round_delete', 'allocation', 'allocation_edit', 'leads',
        'rate', 'statement', 'results', 'results_all', 'results_comments', 'recalculate', 'release', 'unrelease',
        'release_final', 'unrelease_final', 'teamgrades', 'export_results', 'acknowledge', 'review', 'review_person',
        'override', 'moderation', 'moderate', 'flags', 'appeals', 'appeal_make', 'appeal_decide', 'onbehalf',
        'onbehalf_dispute', 'onbehalf_decide', 'override_decide',
        'mark_reviewed', 'adjudicate', 'reopen_adjudicated', 'tags', 'excusals', 'excusal_grant', 'excusal_decide',
        'excusal_request', 'dateoverrides', 'dateoverride_edit', 'remind_pending', 'backup_raters',
    ];

    /** @var string[] The features that act on one round, and need it. */
    const ROUND_FEATURES = ['round_edit', 'round_copy', 'round_move', 'round_open', 'round_close', 'round_reopen',
        'round_delete', 'allocation', 'allocation_edit', 'rate', 'results_comments', 'release', 'unrelease', 'tags',
        'excusal_grant', 'dateoverride_edit', 'remind_pending', 'backup_raters'];

    /** @var string[] The features that act on one person's result, and need the person (M4.1). */
    const PERSON_FEATURES = ['review_person', 'override', 'reopen_adjudicated', 'override_decide', 'appeal_decide',
        'onbehalf_decide'];

    /** @var string[] The features that act on one person's result, or on everyone's when no person is given. */
    const PERSON_OR_ALL_FEATURES = ['mark_reviewed', 'adjudicate'];

    /**
     * @var array[] The capabilities of each feature: a person holds at least one of them (the map's table of
     *     capabilities; tests/features_map_test.php compares the two, and refusal() refuses everyone else with
     *     err_feature_capability). Some features also need everyone's results (viewreports or managerounds).
     */
    const CAPABILITIES = [
        'view' => ['mod/contribution:view'],
        'templates' => ['mod/contribution:managetemplates', 'mod/contribution:managesitetemplates'],
        'template_apply' => ['mod/contribution:managerounds'],
        'template_save' => ['mod/contribution:managetemplates', 'mod/contribution:managesitetemplates'],
        'rounds' => ['mod/contribution:managerounds', 'mod/contribution:viewreports'],
        'round_add' => ['mod/contribution:managerounds'],
        'round_edit' => ['mod/contribution:managerounds'],
        'round_copy' => ['mod/contribution:managerounds'],
        'round_move' => ['mod/contribution:managerounds'],
        'round_open' => ['mod/contribution:managerounds'],
        'round_close' => ['mod/contribution:managerounds'],
        'round_reopen' => ['mod/contribution:managerounds'],
        'round_delete' => ['mod/contribution:managerounds'],
        'allocation' => ['mod/contribution:managerounds', 'mod/contribution:viewreports'],
        'allocation_edit' => ['mod/contribution:managerounds'],
        'leads' => ['mod/contribution:manageleads'],
        'rate' => ['mod/contribution:rate'],
        'statement' => ['mod/contribution:writestatement'],
        'results' => ['mod/contribution:managerounds', 'mod/contribution:viewreports', 'mod/contribution:viewownresults'],
        'results_all' => ['mod/contribution:managerounds', 'mod/contribution:viewreports'],
        'results_comments' => ['mod/contribution:managerounds', 'mod/contribution:viewreports'],
        'recalculate' => ['mod/contribution:managerounds'],
        'release' => ['mod/contribution:release'],
        'unrelease' => ['mod/contribution:release'],
        'release_final' => ['mod/contribution:release'],
        'unrelease_final' => ['mod/contribution:release'],
        'teamgrades' => ['mod/contribution:managerounds'],
        'export_results' => ['mod/contribution:exportresults'],
        'acknowledge' => ['mod/contribution:viewownresults'],
        'review' => ['mod/contribution:managerounds', 'mod/contribution:viewreports'],
        'review_person' => ['mod/contribution:managerounds', 'mod/contribution:viewreports'],
        'override' => ['mod/contribution:approveoverride', 'mod/contribution:proposeoverride'],
        'moderation' => ['mod/contribution:moderate'],
        'moderate' => ['mod/contribution:moderate'],
        'flags' => ['mod/contribution:moderate'],
        'appeals' => ['mod/contribution:approveoverride', 'mod/contribution:appeal'],
        'appeal_make' => ['mod/contribution:appeal'],
        'appeal_decide' => ['mod/contribution:approveoverride'],
        // Entries made on a student's behalf from the command line (SPEC 21.8, 21.10): staff who see everyone's results,
        // and the student whose entries they are; the student disputes; the teachers who decide appeals decide.
        'onbehalf' => ['mod/contribution:managerounds', 'mod/contribution:viewreports', 'mod/contribution:rate',
            'mod/contribution:writestatement'],
        'onbehalf_dispute' => ['mod/contribution:rate', 'mod/contribution:writestatement'],
        'onbehalf_decide' => ['mod/contribution:approveoverride'],
        'override_decide' => ['mod/contribution:approveoverride'],
        'mark_reviewed' => ['mod/contribution:approveoverride'],
        'adjudicate' => ['mod/contribution:adjudicate'],
        'reopen_adjudicated' => ['mod/contribution:reopenadjudicated'],
        'tags' => ['mod/contribution:managerounds'],
        'excusals' => ['mod/contribution:manageexcusals', 'mod/contribution:requestexcusal'],
        'excusal_grant' => ['mod/contribution:manageexcusals'],
        'excusal_decide' => ['mod/contribution:manageexcusals'],
        'excusal_request' => ['mod/contribution:requestexcusal'],
        // Overrides of a round's dates and network address (SPEC 22.1, 22.8).
        'dateoverrides' => ['mod/contribution:manageoverrides'],
        'dateoverride_edit' => ['mod/contribution:manageoverrides'],
        'remind_pending' => ['mod/contribution:managerounds', 'mod/contribution:viewreports'],
        'backup_raters' => ['mod/contribution:managerounds'],
    ];

    /**
     * @var array[] The actions of the pages: page => do value => feature (the map's entries; the pages look their
     *     action's feature up here before they do anything, audit item #22).
     */
    const ACTIONS = [
        'view.php' => ['duplicate' => 'round_copy', 'moveup' => 'round_move', 'movedown' => 'round_move',
            'open' => 'round_open', 'close' => 'round_close', 'reopen' => 'round_reopen', 'delete' => 'round_delete'],
        'review.php' => ['factor' => 'override', 'grade' => 'override', 'exclude' => 'override', 'include' => 'override',
            'removefactor' => 'override', 'removegrade' => 'override', 'reviewed' => 'mark_reviewed',
            'adjudicate' => 'adjudicate', 'reopen' => 'reopen_adjudicated', 'withdraw' => 'override',
            'approveproposal' => 'override_decide', 'rejectproposal' => 'override_decide', 'team' => 'review',
            'bulk' => 'review'],
        'moderation.php' => ['approve' => 'moderate', 'withhold' => 'moderate', 'approveall' => 'moderate', 'bulk' => 'moderate'],
        // Leaving a rater out of a flag is the review's override of each rating, checked per person (Section 11, 13.3).
        'flags.php' => ['dismiss' => 'flags', 'message' => 'flags', 'exclude' => 'override', 'decide' => 'flags',
            'undo' => 'flags'],
        'appeals.php' => ['appeal' => 'appeal_make', 'take' => 'appeal_decide', 'decide' => 'appeal_decide', 'bulk' => 'appeals'],
        // A dispute of an entry made on the student's behalf, the decision on it, and the void proposed (SPEC 21.10).
        'onbehalf.php' => ['dispute' => 'onbehalf_dispute', 'keep' => 'onbehalf_decide', 'void' => 'onbehalf_decide',
            'approvevoid' => 'onbehalf_decide', 'rejectvoid' => 'onbehalf_decide', 'withdrawvoid' => 'onbehalf_decide'],
        'allocation.php' => ['remind' => 'remind_pending', 'backup' => 'backup_raters', 'keep' => 'allocation_edit',
            'reallocate' => 'allocation_edit', 'exclude' => 'allocation_edit', 'bulk' => 'allocation_edit'],
        'excusals.php' => ['grant' => 'excusal_grant', 'decide' => 'excusal_decide', 'request' => 'excusal_request',
            'bulk' => 'excusal_decide'],
        // Overrides of a round's dates (SPEC 22.1): add one for a student or a team, change, copy or delete one.
        'overrides.php' => ['add' => 'dateoverride_edit', 'edit' => 'dateoverride_edit', 'copy' => 'dateoverride_edit',
            'delete' => 'dateoverride_edit', 'bulk' => 'dateoverrides'],
        // A release or withdrawal of a round's tab is release or unrelease; of the activity's tab, release_final or
        // unrelease_final.
        'results.php' => ['recalculate' => 'recalculate', 'release' => 'release', 'unrelease' => 'unrelease',
            'teamgrades' => 'teamgrades', 'comments' => 'results_comments', 'acknowledge' => 'acknowledge',
            'howmarks' => 'results'],
        'tags.php' => ['remap' => 'tags'],
        // Renaming, deleting, sharing, exporting and importing a template are the page's; the class checks the template's
        // level (a course's: managetemplates; the site's: managesitetemplates in the system context, Section 17.2).
        'templates.php' => ['apply' => 'template_apply', 'save' => 'template_save', 'rename' => 'templates',
            'delete' => 'templates', 'share' => 'templates', 'export' => 'templates', 'import' => 'templates'],
    ];

    /**
     * The feature of a page's action (ACTIONS), or null when the page has no such action.
     *
     * @param string $page The page, as "view.php".
     * @param string $do The action.
     * @return string|null
     */
    public static function action_feature(string $page, string $do): ?string {
        return self::ACTIONS[$page][$do] ?? null;
    }

    /**
     * Why someone cannot reach a feature now, or null when they can.
     *
     * @param string $feature One of ALL.
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @param stdClass|null $round The round, for the features of ROUND_FEATURES.
     * @param int $subjectid The person whose result it is, for the features of PERSON_FEATURES (and, for
     *     PERSON_OR_ALL_FEATURES, 0 for everyone's results).
     * @return string|null An error string identifier of mod_contribution, or null.
     */
    public static function refusal(
        string $feature,
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        ?stdClass $round = null,
        int $subjectid = 0
    ): ?string {
        global $DB;
        if (!in_array($feature, self::ALL, true)) {
            throw new \coding_exception('Unknown feature ' . $feature);
        }
        if (in_array($feature, self::ROUND_FEATURES, true) && !$round) {
            throw new \coding_exception('The feature ' . $feature . ' needs a round');
        }
        if (in_array($feature, self::PERSON_FEATURES, true) && !$subjectid) {
            throw new \coding_exception('The feature ' . $feature . ' needs a person');
        }
        if (!self::reaches_activity($cm, $userid)) {
            return 'err_feature_noaccess';
        }
        $has = fn(string $capability) => has_capability($capability, $context, $userid);
        $manage = $has('mod/contribution:managerounds');
        $seesall = group_access::sees_all($cm, $userid);
        $status = $round ? (string)$round->status : '';
        switch ($feature) {
            case 'view':
                return $has('mod/contribution:view') ? null : 'err_feature_capability';
            case 'templates':
                // The course's templates (managetemplates there) or the site's (managesitetemplates in the system
                // context, Section 17.2); the page shows the levels the person manages.
                return templates\templates::levels_for((int)$cm->course, $userid) ? null : 'err_feature_capability';
            case 'template_save':
                // An activity's setup saved as a template: it needs a round to be worth saving.
                if (!templates\templates::levels_for((int)$cm->course, $userid)) {
                    return 'err_feature_capability';
                }
                return round\round_manager::get_rounds((int)$contribution->id) ? null : 'err_template_norounds';
            case 'template_apply':
                // A template sets up an activity without rounds: its rounds and its settings (the setup step of the
                // activity page, Section 5; DECISIONS M7-04). The settings need the right to edit the activity too.
                if (!$manage || !$has('moodle/course:manageactivities')) {
                    return 'err_feature_capability';
                }
                if (!$seesall) {
                    return 'err_groupslimited';
                }
                return round\round_manager::get_rounds((int)$contribution->id) ? 'err_template_hasrounds' : null;
            case 'acknowledge':
                // The student's acknowledgement of their results (Section 12.4 item 5), once released and shown.
                if (!$has('mod/contribution:viewownresults')) {
                    return 'err_feature_capability';
                }
                return results\acknowledgement::refusal($contribution, $userid);
            case 'rounds':
            case 'allocation':
                return $manage || $has('mod/contribution:viewreports') ? null : 'err_feature_capability';
            case 'allocation_edit':
                // Changes of single pairs act on the teacher's own teams; whole-round changes check the groups.
                return $manage ? null : 'err_feature_capability';
            case 'round_add':
            case 'round_edit':
            case 'round_copy':
            case 'round_move':
            case 'tags':
                // A round's settings, place and outcome tags act on every team: only teachers who see all groups
                // (DECISIONS M5.1-04, audit item #33). Tagging needs the permission to manage rounds (CS5); the
                // page explains a missing curriculum.
                if (!$manage) {
                    return 'err_feature_capability';
                }
                return $seesall ? null : 'err_groupslimited';
            case 'round_open':
            case 'round_close':
            case 'round_reopen':
            case 'round_delete':
                if (!$manage) {
                    return 'err_feature_capability';
                }
                if (!$seesall) {
                    return 'err_groupslimited';
                }
                if ($feature === 'round_delete' && review\adjudication::round_has_adjudicated($round)) {
                    // Adjudicated results are frozen (D31): the round behind them stays.
                    return 'err_delete_adjudicated';
                }
                if ($feature === 'round_reopen' && empty($round->enabled)) {
                    // A disabled round takes no ratings, so it is not opened again (audit item #17).
                    return 'err_feature_state';
                }
                if ($feature === 'round_open' && (int)$round->timecutoff <= time()) {
                    // No round opens after its cut-off: its dates come first (audit item #54).
                    return 'err_cannotopen_cutoff';
                }
                $needed = ['round_open' => lifecycle::SCHEDULED, 'round_close' => lifecycle::OPEN,
                    'round_reopen' => lifecycle::CLOSED, 'round_delete' => $status][$feature];
                return $status === $needed ? null : 'err_feature_state';
            case 'leads':
                return $has('mod/contribution:manageleads') ? null : 'err_feature_capability';
            case 'rate':
                if (!$has('mod/contribution:rate')) {
                    return 'err_feature_capability';
                }
                if (!self::rates_in($round, $userid)) {
                    return 'err_feature_state';
                }
                // While the round is open, or after it closed until the person's own extended cut-off (M5); the
                // person's own cut-off decides, and a disabled round takes nothing (DECISIONS M5.1-13, #17).
                $dates = participation\dates::for_user($round, $userid);
                if (!participation\dates::rating_open($round, $dates)) {
                    return 'err_feature_state';
                }
                // The round's required network address (SPEC 22.9), for the person asking from where they are: another
                // person's address is not known here (a notice sent to them, a teacher's page).
                if (self::is_asking($userid) && !participation\network::allows_dates($dates)) {
                    return 'err_rate_network';
                }
                // A dependency may block the person from the round (Section 6.4), unless they submitted before it did,
                // or are excused in it: an excused person is not asked, and may still rate (audit item #57).
                $stored = (string)$DB->get_field('contribution_submission', 'status', ['roundid' => $round->id,
                    'raterid' => $userid]);
                if (
                    !$dates->excused && !in_array($stored, participation\status::SUBMITTEDLIKE, true)
                        && participation\dependencies::blocking_round($round, $userid)
                ) {
                    return 'err_rate_blocked';
                }
                return null;
            case 'statement':
                if (!$has('mod/contribution:writestatement')) {
                    return 'err_feature_capability';
                }
                if (!rating\statement::in_use($contribution)) {
                    return 'err_feature_state';
                }
                // The network address of the cross-team rounds that read the statement (SPEC 22.9, DECISIONS R103-16).
                return !self::is_asking($userid) || participation\network::statement_allows($contribution, $userid)
                    ? null : 'err_statement_network';
            case 'results':
                if (self::can_see_all_results($context, $userid)) {
                    return null;
                }
                if (!$has('mod/contribution:viewownresults')) {
                    return 'err_feature_capability';
                }
                return self::has_released_results($contribution, $userid) ? null : 'err_results_notreleased';
            case 'results_all':
                return self::can_see_all_results($context, $userid) ? null : 'err_feature_capability';
            case 'results_comments':
                if (!self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                return engine::finished($round) ? null : 'err_feature_state';
            case 'recalculate':
                if (!$manage) {
                    return 'err_feature_capability';
                }
                return $seesall ? null : 'err_groupslimited';
            case 'release':
            case 'unrelease':
            case 'release_final':
            case 'unrelease_final':
                // Releasing is done from everyone's results, so it needs them too (audit item #35).
                if (!$has('mod/contribution:release') || !self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                if (!$seesall) {
                    return 'err_groupslimited';
                }
                return self::release_refusal($feature, $contribution, $round);
            case 'teamgrades':
                if (!$manage) {
                    return 'err_feature_capability';
                }
                return $contribution->teamgradesource === calculation\team_grades::MANUAL ? null : 'err_teamgrades_source';
            case 'export_results':
                return self::can_export_results($context, $userid) ? null : 'err_feature_capability';
            case 'review':
                return self::can_see_all_results($context, $userid) ? null : 'err_feature_capability';
            case 'review_person':
                if (!self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                return self::subject_refusal($contribution, $cm, $userid, $subjectid);
            case 'override':
                // The review pages show everyone's results: the review actions need them too (audit item #35). Who may
                // only propose makes a proposal; it takes effect once approved (Section 13.3, M6).
                $changes = $has('mod/contribution:approveoverride') || $has('mod/contribution:proposeoverride');
                if (!$changes || !self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                return review\overrides::refusal(
                    review\overrides::final_result($contribution, $subjectid),
                    group_access::allowed_groups($cm, $userid)
                );
            case 'override_decide':
                // Approving or rejecting the proposals waiting for the person's result (Section 13.3).
                if (!$has('mod/contribution:approveoverride') || !self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                if ($error = self::subject_refusal($contribution, $cm, $userid, $subjectid)) {
                    return $error;
                }
                return review\overrides::proposals($contribution, $subjectid) ? null : 'err_feature_state';
            case 'moderation':
            case 'moderate':
                // The moderation of comments (Section 12.2 as the owner changed it; local\moderation\access).
                return moderation\access::refusal($feature, $contribution, $cm, $context, $userid);
            case 'flags':
                // The integrity flags of the teams the teacher sees (Section 11, M6-D3): once some round has finished.
                if (!$has('mod/contribution:moderate') || !self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                foreach (round\round_manager::get_rounds((int)$contribution->id) as $candidate) {
                    if (engine::finished($candidate)) {
                        return null;
                    }
                }
                return 'err_feature_state';
            case 'appeals':
                // Appeals (Section 13.4): the teachers who decide them, the students with an appeal or the days for one.
                return appeals\access::page_refusal($contribution, $cm, $context, $userid);
            case 'appeal_make':
                return appeals\access::make_refusal($contribution, $cm, $context, $userid);
            case 'appeal_decide':
                return appeals\access::decide_refusal($contribution, $cm, $context, $userid, $subjectid);
            case 'onbehalf':
                // Entries made on a student's behalf (SPEC 21.8): staff who see everyone's results, once the activity
                // has such entries among their groups' students; a student who has some of their own.
                if (self::can_see_all_results($context, $userid)) {
                    return onbehalf\entries::for_activity($contribution, group_access::allowed_groups($cm, $userid))
                        ? null : 'err_feature_state';
                }
                if (!$has('mod/contribution:rate') && !$has('mod/contribution:writestatement')) {
                    return 'err_feature_capability';
                }
                return onbehalf\entries::for_student($contribution, $userid) ? null : 'err_feature_state';
            case 'onbehalf_dispute':
                // The student disputes an entry of theirs while it may be disputed (SPEC 21.10).
                if (!$has('mod/contribution:rate') && !$has('mod/contribution:writestatement')) {
                    return 'err_feature_capability';
                }
                foreach (onbehalf\entries::for_student($contribution, $userid) as $row) {
                    if (onbehalf\entries::window_open($contribution, $row)) {
                        return null;
                    }
                }
                return 'err_feature_state';
            case 'onbehalf_decide':
                // The teachers who decide appeals decide disputes, in their groups (SPEC 21.10): the person has an entry
                // disputed.
                if (!onbehalf\entries::may_decide($context, $userid)) {
                    return 'err_feature_capability';
                }
                $disputed = array_filter(
                    onbehalf\entries::for_student($contribution, $subjectid),
                    fn($row) => $row->disputestate === onbehalf\entries::DISPUTED
                );
                if (!$disputed) {
                    return 'err_feature_state';
                }
                return onbehalf\entries::in_groups($contribution, reset($disputed), group_access::allowed_groups($cm, $userid))
                    ? null : 'err_groupslimited';
            case 'mark_reviewed':
                if (!$has('mod/contribution:approveoverride') || !self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                return self::reviewable_refusal($contribution, $cm, $userid, $subjectid);
            case 'adjudicate':
                if (!$has('mod/contribution:adjudicate') || !self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                $allowed = group_access::allowed_groups($cm, $userid);
                if ($subjectid) {
                    return review\adjudication::refusal(
                        $contribution,
                        review\overrides::final_result($contribution, $subjectid),
                        $allowed
                    );
                }
                return review\adjudication::eligible($contribution, $allowed) ? null
                    : (review\adjudication::activity_refusal($contribution) ?? 'err_feature_state');
            case 'excusals':
                // Teachers manage extensions and excusals there; students ask for them and see their decisions (M5):
                // while there is a round they may ask in, or once they have one.
                if ($has('mod/contribution:manageexcusals')) {
                    return null;
                }
                if (!$has('mod/contribution:requestexcusal')) {
                    return 'err_feature_capability';
                }
                return self::request_rounds($contribution, $userid) || self::has_own_excusals($contribution, $userid) ? null
                    : 'err_excusal_request_none';
            case 'excusal_decide':
                return $has('mod/contribution:manageexcusals') ? null : 'err_feature_capability';
            case 'excusal_grant':
                if (!$has('mod/contribution:manageexcusals')) {
                    return 'err_feature_capability';
                }
                return !empty($round->enabled) && $status !== lifecycle::DRAFT ? null : 'err_feature_state';
            case 'excusal_request':
                if (!$has('mod/contribution:requestexcusal')) {
                    return 'err_feature_capability';
                }
                return self::request_rounds($contribution, $userid) ? null : 'err_excusal_request_none';
            case 'dateoverrides':
            case 'dateoverride_edit':
                // Overrides of a round's dates and network address (SPEC 22.1): in a round of any state (R103-11); a
                // teacher limited to their own groups sees and changes those of their students and teams only.
                return $has('mod/contribution:manageoverrides') ? null : 'err_feature_capability';
            case 'remind_pending':
                if (!$manage && !$has('mod/contribution:viewreports')) {
                    return 'err_feature_capability';
                }
                // A disabled round takes no ratings: nobody is reminded to rate in it (audit item #17).
                return $status === lifecycle::OPEN && !empty($round->enabled) ? null : 'err_feature_state';
            case 'backup_raters':
                if (!$manage) {
                    return 'err_feature_capability';
                }
                if (!$seesall) {
                    return 'err_groupslimited';
                }
                return participation\backup_raters::refusal($round) === null ? null : 'err_feature_state';
            case 'reopen_adjudicated':
            default:
                // Every feature of ALL has its case above; ALL was checked first, so this is the last of them.
                if (!$has('mod/contribution:reopenadjudicated') || !self::can_see_all_results($context, $userid)) {
                    return 'err_feature_capability';
                }
                $final = review\overrides::final_result($contribution, $subjectid);
                if (!$final || $final->state !== calculation\result_store::ADJUDICATED) {
                    return 'err_reopen_notadjudicated';
                }
                return self::subject_refusal($contribution, $cm, $userid, $subjectid);
        }
    }

    /**
     * Why someone cannot look at a person's result: none yet, or a team outside the viewer's groups.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param int $userid The viewer.
     * @param int $subjectid The person.
     * @return string|null
     */
    protected static function subject_refusal(stdClass $contribution, $cm, int $userid, int $subjectid): ?string {
        $final = review\overrides::final_result($contribution, $subjectid);
        if (!$final) {
            return 'err_review_noresult';
        }
        $allowed = group_access::allowed_groups($cm, $userid);
        if ($allowed !== null && !in_array((int)$final->groupid, array_map('intval', $allowed), true)) {
            return 'err_groupslimited';
        }
        return null;
    }

    /**
     * Why results cannot be marked as reviewed: one person's (calculated, in the viewer's groups), or any at
     * all when no person is given.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param int $userid The viewer.
     * @param int $subjectid The person, or 0.
     * @return string|null
     */
    protected static function reviewable_refusal(stdClass $contribution, $cm, int $userid, int $subjectid): ?string {
        global $DB;
        if ($subjectid) {
            if ($error = self::subject_refusal($contribution, $cm, $userid, $subjectid)) {
                return $error;
            }
            $state = review\overrides::final_result($contribution, $subjectid)->state;
            return $state === calculation\result_store::CALCULATED ? null : 'err_review_notcalculated';
        }
        $params = ['c' => $contribution->id, 'state' => calculation\result_store::CALCULATED];
        $where = 'contributionid = :c AND roundid = 0 AND criterionid = 0 AND state = :state';
        $allowed = group_access::allowed_groups($cm, $userid);
        if ($allowed !== null) {
            if (!$allowed) {
                return 'err_review_notcalculated';
            }
            [$in, $gparams] = $DB->get_in_or_equal(array_map('intval', $allowed), SQL_PARAMS_NAMED);
            $where .= " AND groupid $in";
            $params += $gparams;
        }
        return $DB->record_exists_select('contribution_result', $where, $params) ? null : 'err_review_notcalculated';
    }

    /**
     * Whether someone can reach a feature now.
     *
     * @param string $feature One of ALL.
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @param stdClass|null $round The round, for the features of ROUND_FEATURES.
     * @param int $subjectid The person whose result it is, for the person features.
     * @return bool
     */
    public static function can(
        string $feature,
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        ?stdClass $round = null,
        int $subjectid = 0
    ): bool {
        return self::refusal($feature, $contribution, $cm, $context, $userid, $round, $subjectid) === null;
    }

    /**
     * Refuses a feature someone cannot reach now: the page or action stops with the reason.
     *
     * @param string $feature One of ALL.
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @param stdClass|null $round The round, for the features of ROUND_FEATURES.
     * @param int $subjectid The person whose result it is, for the person features.
     * @return void
     * @throws refused With the reason.
     */
    public static function require_feature(
        string $feature,
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        ?stdClass $round = null,
        int $subjectid = 0
    ): void {
        if ($reason = self::refusal($feature, $contribution, $cm, $context, $userid, $round, $subjectid)) {
            // The refusal page leads back up: to the activity, or to the course for the activity itself (#61).
            $back = $feature === 'view' || $reason === 'err_feature_noaccess'
                ? new \moodle_url('/course/view.php', ['id' => (int)$cm->course])
                : new \moodle_url('/mod/contribution/view.php', ['id' => (int)$cm->id]);
            throw new refused($reason, null, $back);
        }
    }

    /**
     * Why a release or withdrawal cannot be made now (the person may release), or null.
     *
     * @param string $feature release, unrelease, release_final or unrelease_final.
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round (release and unrelease).
     * @return string|null
     */
    protected static function release_refusal(string $feature, stdClass $contribution, ?stdClass $round): ?string {
        $final = $contribution->releasemode === activity_settings::RELEASE_FINAL;
        switch ($feature) {
            case 'release':
                return release::round_refusal($contribution, $round);
            case 'unrelease':
                if ($final) {
                    return 'err_release_mode_final';
                }
                if ($round->status !== lifecycle::RELEASED) {
                    return 'err_unrelease_notreleased';
                }
                return release::has_adjudicated($contribution) ? 'err_unrelease_adjudicated' : null;
            case 'release_final':
                return release::final_refusal($contribution);
            default:
                if (!$final) {
                    return 'err_release_mode_perround';
                }
                $released = array_filter(
                    round\round_manager::get_rounds((int)$contribution->id),
                    fn($r) => $r->status === lifecycle::RELEASED
                );
                if (!$released) {
                    return 'err_unrelease_notreleased';
                }
                return release::has_adjudicated($contribution) ? 'err_unrelease_adjudicated' : null;
        }
    }

    /**
     * Whether someone reaches the activity at all, as require_login() would let them: the course (an
     * active enrolment, or a role that views the course without one) and the course module (visible to
     * them, its access restrictions met).
     *
     * @param \cm_info|stdClass $cm The course module.
     * @param int $userid The person.
     * @return bool
     */
    public static function reaches_activity($cm, int $userid): bool {
        global $USER;
        if (!$userid || isguestuser($userid)) {
            return false;
        }
        $course = get_course((int)$cm->course);
        if (!can_access_course($course, $userid, '', true)) {
            return false;
        }
        // The course check above lets the person looking in through the course's guest access too: a suspended student,
        // or someone not enrolled, of a course open to guests would reach the activity (M6, the carried tests' review).
        // An active enrolment, a role that views the course without one, or a switched role is needed.
        $coursecontext = \context_course::instance((int)$course->id);
        $switched = $userid === (int)$USER->id && is_role_switched((int)$course->id);
        if (!$switched && !is_enrolled($coursecontext, $userid, '', true) && !is_viewing($coursecontext, $userid)) {
            return false;
        }
        $info = get_fast_modinfo($course, $userid)->get_cm((int)$cm->id);
        return $info->uservisible;
    }

    /**
     * The rounds in which a person may ask for an extension or to be excused now (Section 9.8).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass[] id => round
     */
    public static function request_rounds(stdClass $contribution, int $userid): array {
        return array_filter(
            round\round_manager::get_rounds((int)$contribution->id),
            fn($round) => participation\excusals::request_refusal($round, $userid) === null
                && self::request_concerns($round, $userid)
        );
    }

    /**
     * Whether a person has an extension or excusal of their own in the activity, in any state.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return bool
     */
    protected static function has_own_excusals(stdClass $contribution, int $userid): bool {
        global $DB;
        return $DB->record_exists_sql(
            'SELECT 1 FROM {contribution_excusal} e JOIN {contribution_round} r ON r.id = e.roundid
              WHERE r.contributionid = :c AND e.userid = :u',
            ['c' => $contribution->id, 'u' => $userid]
        );
    }

    /**
     * Whether a round concerns a person for a request: they rate in it once it is open, or are in its teams before.
     *
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @return bool
     */
    protected static function request_concerns(stdClass $round, int $userid): bool {
        if ($round->status === lifecycle::OPEN) {
            return true;
        }
        return participation\dates::group_of($round, $userid) !== null;
    }

    /**
     * Whether a person is the one asking now (the current user), whose network address is known (SPEC 22.9).
     *
     * @param int $userid The person.
     * @return bool
     */
    protected static function is_asking(int $userid): bool {
        global $USER;
        return $userid === (int)($USER->id ?? 0);
    }

    /**
     * Whether a person rates someone in a round (they have pairs as rater).
     *
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @return bool
     */
    public static function rates_in(stdClass $round, int $userid): bool {
        global $DB;
        return $DB->record_exists('contribution_allocation', ['roundid' => $round->id, 'raterid' => $userid]);
    }

    /**
     * Whether someone sees everyone's results: holders of mod/contribution:viewreports or managerounds.
     *
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_see_all_results(context_module $context, int $userid): bool {
        return has_any_capability(['mod/contribution:viewreports', 'mod/contribution:managerounds'], $context, $userid);
    }

    /**
     * Whether a person has a released result in the activity (a round's or the activity's).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return bool
     */
    public static function has_released_results(stdClass $contribution, int $userid): bool {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal(calculation\result_store::VISIBLE, SQL_PARAMS_NAMED);
        $params += ['c' => $contribution->id, 'u' => $userid];
        return $DB->record_exists_select(
            'contribution_result',
            "contributionid = :c AND userid = :u AND criterionid = 0 AND state $in",
            $params
        );
    }

    /**
     * Whether someone sees their own results: mod/contribution:viewownresults, and something released.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_see_own_results(stdClass $contribution, context_module $context, int $userid): bool {
        return has_capability('mod/contribution:viewownresults', $context, $userid)
            && self::has_released_results($contribution, $userid);
    }

    /**
     * Whether someone reaches the results page at all: everyone's results, or their own released ones.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_see_results(stdClass $contribution, context_module $context, int $userid): bool {
        return self::can_see_all_results($context, $userid) || self::can_see_own_results($contribution, $context, $userid);
    }

    /**
     * Whether someone may work the results out again: mod/contribution:managerounds, seeing every group.
     *
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_recalculate($cm, context_module $context, int $userid): bool {
        return has_capability('mod/contribution:managerounds', $context, $userid) && group_access::sees_all($cm, $userid);
    }

    /**
     * Whether someone may release and withdraw results: mod/contribution:release, seeing every group.
     *
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_release($cm, context_module $context, int $userid): bool {
        return has_capability('mod/contribution:release', $context, $userid) && group_access::sees_all($cm, $userid);
    }

    /**
     * Whether someone may type team grades: mod/contribution:managerounds, and the team grades are typed
     * in this activity.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_type_teamgrades(stdClass $contribution, context_module $context, int $userid): bool {
        return $contribution->teamgradesource === calculation\team_grades::MANUAL
            && has_capability('mod/contribution:managerounds', $context, $userid);
    }

    /**
     * Whether someone may download everyone's results: mod/contribution:exportresults.
     *
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_export_results(context_module $context, int $userid): bool {
        return has_capability('mod/contribution:exportresults', $context, $userid) && self::can_see_all_results($context, $userid);
    }
}
