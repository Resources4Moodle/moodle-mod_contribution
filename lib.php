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
 * Activity callbacks for mod_contribution (Contribution 360).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_contribution\local\activity_settings;

/**
 * Reports which Moodle features the module supports.
 *
 * @param string $feature A FEATURE_xx constant.
 * @return mixed True or a value if supported, false if not, null if unknown.
 */
function contribution_supports($feature) {
    if (defined('FEATURE_GRADE_HAS_PENALTY') && $feature === FEATURE_GRADE_HAS_PENALTY) {
        // Moodle 5.0+ core grade penalties may take the late part (Section 9.4); 4.5 does not have the feature.
        return true;
    }
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_GRADE_HAS_GRADE:
        case FEATURE_GROUPS:
        case FEATURE_GROUPINGS:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_COMPLETION_HAS_RULES:
            // The activity's own rules (Section 15.1, D28): completion\custom_completion.
            return true;
        case FEATURE_GRADE_OUTCOMES:
            // Outcomes can be attached like to any activity (D25).
            return true;
        case FEATURE_ADVANCED_GRADING:
            // The grade is calculated, never typed: rubrics belong to the activity where a teacher marks (D26).
            return false;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ASSESSMENT;
        default:
            return null;
    }
}

/**
 * Adds a new activity instance.
 *
 * @param stdClass $data Data from the activity form.
 * @param mod_contribution_mod_form|null $mform The form, if any.
 * @return int The id of the new instance.
 */
function contribution_add_instance(stdClass $data, $mform = null): int {
    global $DB;

    $data->timecreated = time();
    $data->timemodified = $data->timecreated;
    // Every field the site locks takes the site's value, whatever sent the data (QA-01).
    activity_settings::apply_locks($data);
    activity_settings::normalise($data);
    $data->id = $DB->insert_record('contribution', $data);

    contribution_grade_item_update($data);
    contribution_apply_template_rounds($data);
    if (!empty($data->coursemodule) && !empty($data->completionexpected)) {
        // The completion's "Expect completed on" date in the calendar, as core's activities make it (QA-05).
        \core_completion\api::update_completion_date_event(
            $data->coursemodule,
            'contribution',
            $data->id,
            (int)$data->completionexpected
        );
    }
    return $data->id;
}

/**
 * Makes the rounds of the template chosen in the activity form's "Start from" (Section 17.2), once the activity exists:
 * the form already carries the template's settings, which the teacher saw and saved. Only an activity without rounds
 * takes a template's rounds, and only a template the course offers.
 *
 * @param stdClass $data The form's data, with id (the instance) and coursemodule.
 * @return void
 */
function contribution_apply_template_rounds(stdClass $data): void {
    global $DB;
    $templateid = (int)($data->templateid ?? 0);
    if (!$templateid || empty($data->coursemodule)) {
        return;
    }
    $template = $DB->get_record('contribution_template', ['id' => $templateid]);
    $contribution = $DB->get_record('contribution', ['id' => $data->id]);
    $templates = \mod_contribution\local\templates\templates::class;
    if (!$template || !$contribution || !$templates::offered_in($template, (int)$contribution->course)) {
        return;
    }
    // The rounds belong to the course module's context: core links the course module to the activity only after
    // add_instance returns, so it is linked here first (the same value core then writes).
    $DB->set_field('course_modules', 'instance', $contribution->id, ['id' => $data->coursemodule]);
    if (!contribution_has_rounds((int)$contribution->id)) {
        $templates::apply_rounds($contribution, $template);
    }
}

/**
 * Whether an activity has rounds.
 *
 * @param int $contributionid The activity.
 * @return bool
 */
function contribution_has_rounds(int $contributionid): bool {
    global $DB;
    return $DB->record_exists('contribution_round', ['contributionid' => $contributionid]);
}

/**
 * Updates an existing activity instance.
 *
 * @param stdClass $data Data from the activity form; $data->instance is the instance id.
 * @param mod_contribution_mod_form|null $mform The form, if any.
 * @return bool True on success.
 */
function contribution_update_instance(stdClass $data, $mform = null): bool {
    global $DB, $USER;

    $data->id = $data->instance;
    $data->timemodified = time();
    $old = $DB->get_record('contribution', ['id' => $data->id], '*', MUST_EXIST);
    // Every field the site locks keeps the activity's stored value, whatever sent the data (QA-01).
    activity_settings::apply_locks($data, $old);
    activity_settings::normalise($data);
    $oldpolicy = $old->policypreset;
    if ((int)$old->hardreleasedate !== (int)($data->hardreleasedate ?? $old->hardreleasedate)) {
        // A new final release date: a notice that the results could not be released may come again (M5.1-01).
        $data->releasenotice = 0;
    }
    // The section "Round dates" (SPEC 22.5): the changed dates of the rounds the person may change, checked first against
    // the final release date being saved, then written with the activity in one transaction (DECISIONS R103-12).
    $cm = !empty($data->coursemodule) ? get_coursemodule_from_id('contribution', (int)$data->coursemodule) : null;
    $changes = [];
    if ($cm) {
        $target = clone $old;
        $target->hardreleasedate = (int)($data->hardreleasedate ?? $old->hardreleasedate);
        $changes = \mod_contribution\local\round_dates::changes($target, $cm, (array)$data, (int)$USER->id);
        $errors = \mod_contribution\local\round_dates::validate($target, $changes);
        if ($errors) {
            throw new \mod_contribution\local\refused('err_roundinvalid', implode('; ', $errors));
        }
    }
    $transaction = $DB->start_delegated_transaction();
    try {
        $DB->update_record('contribution', $data);
        if ($changes) {
            \mod_contribution\local\round_dates::apply($DB->get_record('contribution', ['id' => $data->id]), $changes);
        }
        $transaction->allow_commit();
    } catch (\Throwable $e) {
        $transaction->rollback($e);
    }

    $gradebook = \mod_contribution\local\gradebook::class;
    $oldmax = $gradebook::internal_max($old);
    $newmax = $gradebook::internal_max((object)['grade' => $data->grade ?? $old->grade]);
    if (abs($oldmax - $newmax) >= 0.000005 && empty($data->grade_rescalegrades)) {
        // The maximum the grades are worked out of changed and the form did not ask whether to rescale (no grades in
        // the gradebook yet): the typed team grades keep their share of the maximum (QA-06, M4-11 amended by QA1-01).
        // When the form asked, "No" keeps them as they are and "Yes" has core call
        // contribution_rescale_activity_grades() afterwards.
        \mod_contribution\local\calculation\team_grades::rescale($old, $oldmax, $newmax);
    }

    if ($oldpolicy !== $data->policypreset) {
        // Choosing a policy fills in every round's participation fields (Section 5.1).
        \mod_contribution\local\round\round_manager::apply_policy($DB->get_record('contribution', ['id' => $data->id]));
    }
    contribution_grade_item_update($data);
    if ((int)$old->hardreleasedate !== (int)($data->hardreleasedate ?? $old->hardreleasedate)) {
        // Grades the grade gate hid until the old final release date are hidden until the new one (Section 9.3).
        \mod_contribution\local\participation\gates::move_release_date(
            $DB->get_record('contribution', ['id' => $data->id]),
            (int)$old->hardreleasedate
        );
    }
    if ($DB->record_exists('contribution_result', ['contributionid' => $data->id])) {
        // The settings may change the results (maximum, calculator, team grades): work them out again.
        \mod_contribution\task\calculate_activity::queue((int)$data->id);
    }
    foreach (\mod_contribution\local\completion_rules::RULES as $rule) {
        if ((int)($old->$rule ?? 0) !== (int)($data->$rule ?? 0)) {
            // A rule changed: everyone's stored state is worked out again, those without one too.
            \mod_contribution\local\completion_rules::queue($DB->get_record('contribution', ['id' => $data->id]));
            break;
        }
    }
    // An activity still without rounds may start from a template (Section 17.2); the events carry its name (15.3).
    contribution_apply_template_rounds($data);
    \mod_contribution\local\calendar::refresh($DB->get_record('contribution', ['id' => $data->id]));
    if (!empty($data->coursemodule)) {
        // The completion's "Expect completed on" date: made, moved, or cleared when there is none (QA-05).
        \core_completion\api::update_completion_date_event(
            $data->coursemodule,
            'contribution',
            $data->id,
            !empty($data->completionexpected) ? (int)$data->completionexpected : null
        );
    }
    return true;
}

/**
 * Brings the calendar events of the activities in step with their rounds (Section 15.3): of one activity, of a course,
 * or of the whole site. Core calls it from its refresh task and when a course's events are rebuilt.
 *
 * @param int $courseid The course, or 0 for every course.
 * @param int|stdClass|null $instance One activity (id or record), or null.
 * @param cm_info|stdClass|null $cm The course module, unused.
 * @return bool
 */
function contribution_refresh_events($courseid = 0, $instance = null, $cm = null): bool {
    global $DB;
    if ($instance) {
        $record = is_object($instance) ? $instance : $DB->get_record('contribution', ['id' => (int)$instance]);
        if ($record) {
            \mod_contribution\local\calendar::refresh($record);
        }
        return true;
    }
    $params = $courseid ? ['course' => (int)$courseid] : [];
    $activities = $DB->get_recordset('contribution', $params, 'id', 'id, course');
    foreach ($activities as $record) {
        \mod_contribution\local\calendar::refresh($record);
    }
    $activities->close();
    return true;
}

/**
 * The action of a round's due date in the timeline (Section 15.3): "Rate your team" until the person has submitted.
 *
 * @param calendar_event $event The event.
 * @param \core_calendar\action_factory $factory Core's factory.
 * @param int $userid The person, 0 for the current user.
 * @return \core_calendar\local\event\entities\action_interface|null
 */
function mod_contribution_core_calendar_provide_event_action(
    calendar_event $event,
    \core_calendar\action_factory $factory,
    $userid = 0
) {
    global $USER;
    return \mod_contribution\local\calendar::action($event, $factory, (int)($userid ?: $USER->id));
}

/**
 * Whether a round's event shows to a person: the teachers who see the rounds, and the people of the round.
 *
 * @param calendar_event $event The event.
 * @param int $userid The person, 0 for the current user.
 * @return bool
 */
function mod_contribution_core_calendar_is_event_visible(calendar_event $event, $userid = 0): bool {
    global $USER;
    return \mod_contribution\local\calendar::visible($event, (int)($userid ?: $USER->id));
}

/**
 * The words of an action event in the calendar's upcoming list: a round's own ("Ratings due"); for any other event of
 * the activity (core's "Expect completed on") core's words, as mod_assign gives them (QA-05).
 *
 * @param string $eventtype The event type.
 * @return string
 */
function mod_contribution_core_calendar_get_event_action_string(string $eventtype): string {
    $parsed = \mod_contribution\local\calendar::parse($eventtype);
    if ($parsed) {
        return get_string('calendar_action_' . $parsed[0], 'mod_contribution');
    }
    return get_string('requiresaction', 'calendar', get_string('modulename', 'mod_contribution'));
}

/**
 * Deletes an activity instance and everything that belongs to it.
 *
 * Files in the module context are removed by core when the context is deleted.
 *
 * @param int $id The instance id.
 * @return bool True on success, false if the instance does not exist.
 */
function contribution_delete_instance($id): bool {
    global $DB;

    if (!$contribution = $DB->get_record('contribution', ['id' => $id])) {
        return false;
    }

    $params = ['contributionid' => $contribution->id];
    $rounds = 'SELECT r.id FROM {contribution_round} r WHERE r.contributionid = :contributionid';
    $DB->delete_records_select(
        'contribution_rating',
        "submissionid IN (SELECT s.id
                            FROM {contribution_submission} s
                            JOIN {contribution_round} r ON r.id = s.roundid
                           WHERE r.contributionid = :contributionid)",
        $params
    );
    // The evidence answers and nominations of its submissions, and the rounds' questions (SPEC 23.3, 23.4).
    \mod_contribution\local\rating\evidence::delete_for_submissions("roundid IN ($rounds)", $params);
    $DB->delete_records_select('contribution_question', "roundid IN ($rounds)", $params);
    $roundtables = [
        'contribution_criteria', 'contribution_rule', 'contribution_round_dep', 'contribution_snapshot',
        'contribution_allocation', 'contribution_submission', 'contribution_excusal', 'contribution_flag',
        'contribution_reminder', 'contribution_preview', 'contribution_preview_team', 'contribution_moderation',
        'contribution_dateoverride',
    ];
    foreach ($roundtables as $table) {
        $DB->delete_records_select($table, "roundid IN ($rounds)", $params);
    }
    $DB->delete_records('contribution_round', $params);

    // The record of entries made on a student's behalf goes with the activity (SPEC 21.6); its files go with the context.
    $instancetables = [
        'contribution_leads', 'contribution_primaryteam', 'contribution_statement', 'contribution_result',
        'contribution_teamgrade', 'contribution_override', 'contribution_appeal', 'contribution_ack', 'contribution_tag',
        'contribution_onbehalf', 'contribution_decision',
    ];
    foreach ($instancetables as $table) {
        $DB->delete_records($table, $params);
    }

    $DB->delete_records('event', ['modulename' => 'contribution', 'instance' => $contribution->id]);
    contribution_grade_item_delete($contribution);
    $DB->delete_records('contribution', ['id' => $contribution->id]);
    return true;
}

/**
 * Creates or updates the activity's grade item (itemnumber 0, "Contribution").
 *
 * Grades are pushed only when results are released (Section 14); until then the item has no values.
 * Grade type None has no item (D25): an existing one is deleted.
 *
 * @param stdClass $contribution The instance record, optionally with cmidnumber.
 * @param mixed $grades Null, 'reset', or grade objects/arrays keyed by user id.
 * @return int GRADE_UPDATE_OK, GRADE_UPDATE_FAILED, GRADE_UPDATE_MULTIPLE or GRADE_UPDATE_ITEM_LOCKED.
 */
function contribution_grade_item_update(stdClass $contribution, $grades = null): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    if ((int)$contribution->grade === 0) {
        // Grade type None: no grade item at all (D25). Results are still worked out and stored; nothing is
        // pushed, and an item left from an earlier grade type goes.
        return \mod_contribution\local\gradebook::item($contribution) ? contribution_grade_item_delete($contribution)
            : GRADE_UPDATE_OK;
    }
    $params = ['itemname' => $contribution->name];
    if (isset($contribution->cmidnumber)) {
        $params['idnumber'] = $contribution->cmidnumber;
    }

    if ($contribution->grade > 0) {
        $params['gradetype'] = GRADE_TYPE_VALUE;
        $params['grademax'] = $contribution->grade;
        $params['grademin'] = 0;
    } else {
        $params['gradetype'] = GRADE_TYPE_SCALE;
        $params['scaleid'] = -$contribution->grade;
    }

    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }

    return grade_update(
        'mod/contribution',
        $contribution->course,
        'mod',
        'contribution',
        $contribution->id,
        0,
        $grades,
        $params
    );
}

/**
 * Deletes the activity's grade item.
 *
 * @param stdClass $contribution The instance record.
 * @return int GRADE_UPDATE_OK or GRADE_UPDATE_FAILED.
 */
function contribution_grade_item_delete(stdClass $contribution): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    return grade_update(
        'mod/contribution',
        $contribution->course,
        'mod',
        'contribution',
        $contribution->id,
        0,
        null,
        ['deleted' => 1]
    );
}

/**
 * Updates the activity's grades in the gradebook (Section 14): the released results are written, the
 * grades of results no longer released are cleared; locked items and grades are never written.
 *
 * @param stdClass $contribution The instance record.
 * @param int $userid A user id, or 0 for all users.
 * @param bool $nullifnone Whether to write a null grade when the user has none (always done for results
 *     that are no longer released).
 * @return void
 */
function contribution_update_grades(stdClass $contribution, $userid = 0, $nullifnone = true): void {
    \mod_contribution\local\gradebook::push($contribution, $userid ? [(int)$userid] : null);
}

/**
 * The grades of the released results (Section 14: nothing before release).
 *
 * @param stdClass $contribution The instance record.
 * @param int $userid A user id, or 0 for all users.
 * @return array userid => grade object {userid, rawgrade, feedback, feedbackformat, dategraded}
 */
function contribution_get_user_grades(stdClass $contribution, $userid = 0): array {
    return \mod_contribution\local\gradebook::user_grades($contribution, (int)$userid);
}

/**
 * Rescales after a change of the maximum, when the teacher asks for it: the team grades typed in the
 * activity follow the new maximum, and the results are worked out again (Section 14).
 *
 * @param stdClass $course The course.
 * @param stdClass $cm The course module.
 * @param float $oldmin The old minimum.
 * @param float $oldmax The old maximum.
 * @param float $newmin The new minimum.
 * @param float $newmax The new maximum.
 * @return bool True when done.
 */
function contribution_rescale_activity_grades($course, $cm, $oldmin, $oldmax, $newmin, $newmax): bool {
    global $DB;
    $contribution = $DB->get_record('contribution', ['id' => $cm->instance]);
    if (!$contribution) {
        return false;
    }
    \mod_contribution\local\calculation\team_grades::rescale($contribution, (float)$oldmax, (float)$newmax);
    \mod_contribution\task\calculate_activity::queue((int)$contribution->id);
    return true;
}

/**
 * Reports whether a scale is used by one Contribution 360 activity.
 *
 * @param int $contributionid The activity.
 * @param int $scaleid The scale id.
 * @return bool True if the activity is graded on the scale.
 */
function contribution_scale_used($contributionid, $scaleid): bool {
    global $DB;

    return $scaleid && $DB->record_exists('contribution', ['id' => $contributionid, 'grade' => -$scaleid]);
}

/**
 * Reports whether a scale is used by any Contribution 360 activity.
 *
 * @param int $scaleid The scale id.
 * @return bool True if the scale is used.
 */
function contribution_scale_used_anywhere($scaleid): bool {
    global $DB;

    return $scaleid && $DB->record_exists('contribution', ['grade' => -$scaleid]);
}

/**
 * Supplies the information the course page needs, including the description when it is shown there,
 * and the activity's own completion rules when completion is automatic (Section 15.1).
 *
 * @param stdClass $coursemodule The course module record (with instance, showdescription, completion).
 * @return cached_cm_info|false The information, or false if the instance is missing.
 */
function contribution_get_coursemodule_info($coursemodule) {
    global $CFG, $DB;
    require_once($CFG->libdir . '/completionlib.php');

    $fields = 'id, name, intro, introformat, ' . implode(', ', \mod_contribution\local\completion_rules::RULES);
    $contribution = $DB->get_record('contribution', ['id' => $coursemodule->instance], $fields);
    if (!$contribution) {
        return false;
    }

    $info = new cached_cm_info();
    $info->name = $contribution->name;
    if (!empty($coursemodule->showdescription)) {
        $info->content = format_module_intro('contribution', $contribution, $coursemodule->id, false);
    }
    if ((int)($coursemodule->completion ?? 0) === COMPLETION_TRACKING_AUTOMATIC) {
        foreach (\mod_contribution\local\completion_rules::RULES as $rule) {
            $info->customdata['customcompletionrules'][$rule] = (int)$contribution->$rule;
        }
    }
    return $info;
}

/**
 * The descriptions of the completion rules an activity uses, for the pages that list them (the bulk
 * completion settings, the activity's completion report).
 *
 * @param cm_info|stdClass $cm The course module, with completion and customdata['customcompletionrules'].
 * @return string[]
 */
function contribution_get_completion_active_rule_descriptions($cm): array {
    if (empty($cm->customdata['customcompletionrules']) || (int)$cm->completion !== COMPLETION_TRACKING_AUTOMATIC) {
        return [];
    }
    $descriptions = [];
    foreach ($cm->customdata['customcompletionrules'] as $rule => $value) {
        if ($value && in_array($rule, \mod_contribution\local\completion_rules::RULES, true)) {
            $descriptions[] = get_string('completiondetail:' . $rule, 'mod_contribution');
        }
    }
    return $descriptions;
}

/**
 * Adds the activity's own pages to its navigation: Rounds (managerounds or viewreports), Results
 * (local\features::can_see_results()), Review (viewreports or managerounds, M51-D15), Team grades (managerounds, team grades
 * typed in the activity: RB-12), Extensions and excusals
 * (manageexcusals or requestexcusal, M5), Overrides (manageoverrides, SPEC 22.1), Team leads (manageleads) and Templates
 * (managetemplates, or managesitetemplates in the system context, M7).
 *
 * @param settings_navigation $settingsnav The settings navigation.
 * @param navigation_node $node The activity's node.
 * @return void
 */
function contribution_extend_settings_navigation(settings_navigation $settingsnav, navigation_node $node): void {
    global $DB, $USER;
    $cm = $settingsnav->get_page()->cm;
    if (!$cm) {
        return;
    }
    $context = context_module::instance($cm->id);
    $contribution = $DB->get_record('contribution', ['id' => $cm->instance]);
    if (!$contribution) {
        return;
    }
    // Each node shows exactly when its page opens for the user (local\features, docs/FEATURES.md), in the order of
    // the work: the rounds, their results and their review before the release (M51-D15), the extensions and
    // excusals asked for while they run, then the team leads, set once (audit item #60).
    $pages = [
        'rounds' => ['rounds', new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds'])],
        'results' => ['results', new moodle_url('/mod/contribution/results.php', ['id' => $cm->id])],
        'review' => ['review', new moodle_url('/mod/contribution/review.php', ['id' => $cm->id])],
        // The team grades typed in the activity, for who types them (RB-12: every place that takes marks has a route).
        'teamgrades' => ['teamgrades_nav', new moodle_url('/mod/contribution/results.php', ['id' => $cm->id,
            'do' => 'teamgrades'])],
        // Entries made on a student's behalf from the command line (SPEC 21.8): once there are some to read.
        'onbehalf' => ['onbehalf', new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id])],
        'excusals' => ['excusals', new moodle_url('/mod/contribution/excusals.php', ['id' => $cm->id])],
        // Overrides of the rounds' dates and network addresses for a student or a team (SPEC 22.1), beside the requests
        // for more time.
        'dateoverrides' => ['overrides', new moodle_url('/mod/contribution/overrides.php', ['id' => $cm->id])],
        'leads' => ['leads', new moodle_url('/mod/contribution/leads.php', ['id' => $cm->id])],
        // The templates of the setup (Section 17.2, M7): set once, so after the work of a run.
        'templates' => ['templates', new moodle_url('/mod/contribution/templates.php', ['id' => $cm->id])],
    ];
    foreach ($pages as $feature => [$label, $url]) {
        if (\mod_contribution\local\features::can($feature, $contribution, $cm, $context, (int)$USER->id)) {
            $node->add(
                get_string($label, 'mod_contribution'),
                $url,
                navigation_node::TYPE_SETTING,
                null,
                'mod_contribution_' . $feature
            );
        }
    }
}

/**
 * Hides the activity from someone who looks into the course only through its guest access: a guest, someone not
 * enrolled, or a student whose enrolment is suspended (their role still holds the activity's view) in a course open to
 * guests. The course page then offers no link and require_login() refuses the activity's pages, as
 * local\features::reaches_activity() refuses them every feature (M6). Reads no modinfo, which is being built.
 *
 * Where require_login() sends them is core's: Moodle 4.5 leads back to the course page; from 5.1, core works out whether
 * the activity shows on the course page before this callback runs, so for the suspended student, whose role holds the
 * view capability, the name stays on the course page without a link and core's "Not available" page answers the
 * activity's addresses (a guest and someone not enrolled lack the capability, so core hides it from them itself).
 *
 * @param cm_info $cm The course module, for the user whose course information is built.
 * @return void
 */
function contribution_cm_info_dynamic(cm_info $cm): void {
    global $USER;
    $userid = (int)$cm->get_modinfo()->get_user_id();
    if (!$userid) {
        return;
    }
    $context = context_course::instance((int)$cm->course);
    $switched = $userid === (int)$USER->id && is_role_switched((int)$cm->course);
    if (!$switched && !is_enrolled($context, $userid, '', true) && !is_viewing($context, $userid)) {
        $cm->set_user_visible(false);
    }
}

/**
 * Adds the activity's choices to the course reset form: four checkboxes, each with its help, as in mod_workshop
 * (course_reset::CHOICES; the first also deletes the integrity flags, the moderation and the appeals of M6).
 *
 * @param MoodleQuickForm $mform The reset form.
 * @return void
 */
function contribution_reset_course_form_definition($mform): void {
    $mform->addElement('header', 'contributionheader', get_string('modulenameplural', 'mod_contribution'));
    foreach (\mod_contribution\local\course_reset::CHOICES as $choice) {
        $mform->addElement('advcheckbox', $choice, get_string($choice, 'mod_contribution'));
        $mform->addHelpButton($choice, $choice, 'mod_contribution');
    }
}

/**
 * The defaults of the activity's reset choices: everything ticked.
 *
 * @param stdClass $course The course.
 * @return array Choice => default.
 */
function contribution_reset_course_form_defaults($course): array {
    return array_fill_keys(\mod_contribution\local\course_reset::CHOICES, 1);
}

/**
 * Resets the course's activities as the reset form asks.
 *
 * @param stdClass $data The reset form's data.
 * @return array Status rows: component, item, error.
 */
function contribution_reset_userdata($data): array {
    return \mod_contribution\local\course_reset::reset($data);
}

/**
 * Serves the activity's files: the files of contribution statements, to their author, to staff who see
 * the reports, and to the people who rate the author in a cross-team round (Section 8.5); the file of a
 * request for an extension or excusal, to the student who asked and to the teachers who decide (9.8); the
 * file of an appeal, to the student who appealed and to the teachers who decide it (13.4). Always as a
 * download (audit A1-02).
 *
 * @param stdClass $course The course.
 * @param stdClass $cm The course module.
 * @param context $context The context.
 * @param string $filearea The file area.
 * @param array $args The item id and the file's path.
 * @param bool $forcedownload Whether to force a download.
 * @param array $options Options for send_stored_file().
 * @return bool False when the file cannot be served (otherwise the file is sent and the script ends).
 */
function contribution_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB, $USER;
    $onbehalf = [\mod_contribution\local\onbehalf\entries::FILEAREA_EVIDENCE,
        \mod_contribution\local\onbehalf\entries::FILEAREA_DISPUTE];
    $areas = array_merge([\mod_contribution\local\rating\statement::FILEAREA,
        \mod_contribution\local\participation\excusals::FILEAREA, \mod_contribution\local\appeals\appeals::FILEAREA], $onbehalf);
    if ($context->contextlevel != CONTEXT_MODULE || !in_array($filearea, $areas, true)) {
        return false;
    }
    require_course_login($course, true, $cm);
    $itemid = (int)array_shift($args);
    $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
    if (in_array($filearea, $onbehalf, true)) {
        // The evidence of an entry made on a student's behalf and the file of the student's dispute (SPEC 21.8): to the
        // student, and to staff who see the student's results in their groups; always as a download.
        if (!\mod_contribution\local\onbehalf\entries::can_read_file($contribution, $cm, $context, $itemid, (int)$USER->id)) {
            return false;
        }
    } else if ($filearea === \mod_contribution\local\appeals\appeals::FILEAREA) {
        // The file of an appeal (Section 13.4, M6): to the student who appealed and to the teachers who decide it in their
        // own groups; always as a download.
        if (!\mod_contribution\local\appeals\appeals::can_read_file($contribution, $cm, $context, $itemid, (int)$USER->id)) {
            return false;
        }
    } else if ($filearea === \mod_contribution\local\participation\excusals::FILEAREA) {
        // The file of a request (Section 9.8): to the student who asked, and to teachers who decide on it in
        // their own groups (audit item #12); always as a download, never shown in the browser (#13).
        $row = $DB->get_record('contribution_excusal', ['id' => $itemid]);
        $round = $row ? $DB->get_record('contribution_round', ['id' => $row->roundid, 'contributionid' => $contribution->id])
            : null;
        if (
            !$round
                || !\mod_contribution\local\participation\excusals::can_read_file(
                    $contribution,
                    $cm,
                    $context,
                    $row,
                    (int)$USER->id
                )
        ) {
            return false;
        }
    } else if (!\mod_contribution\local\rating\statement::can_read($contribution, $context, $itemid, (int)$USER->id)) {
        return false;
    }
    // Every file here comes from a student, so it is always sent as a download, never opened in the browser: a page or
    // an SVG uploaded with a statement cannot run script in the Moodle site of the teacher or rater who opens it (audit
    // A1-02, as core's forum and assignment do). An image in a statement still shows, as images ignore the download.
    $forcedownload = true;
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';
    $file = get_file_storage()->get_file($context->id, 'mod_contribution', $filearea, $itemid, $filepath, (string)$filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    // @codeCoverageIgnoreStart
    // Sends the file with its headers and ends the script: a unit test cannot run it (its output has begun), as core's
    // own tests of file serving stop before it.
    send_stored_file($file, 0, 0, $forcedownload, $options);
    // @codeCoverageIgnoreEnd
}

/**
 * Records that a user viewed the activity: triggers the event and the view completion, and brings the
 * viewer's state of the activity's own completion rules in step.
 *
 * @param stdClass $contribution The instance record.
 * @param stdClass $course The course record.
 * @param cm_info|stdClass $cm The course module.
 * @param context_module $context The module context.
 * @return void
 */
function contribution_view(stdClass $contribution, stdClass $course, $cm, context_module $context): void {
    global $CFG, $USER;
    require_once($CFG->libdir . '/completionlib.php');

    $event = \mod_contribution\event\course_module_viewed::create([
        'objectid' => $contribution->id,
        'context' => $context,
    ]);
    $event->add_record_snapshot('course', $course);
    $event->add_record_snapshot('contribution', $contribution);
    $event->trigger();

    $completion = new completion_info($course);
    $completion->set_module_viewed($cm);
    if (has_capability('mod/contribution:rate', $context)) {
        \mod_contribution\local\completion_rules::update_user($contribution, (int)$USER->id);
    }
}
