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

use mod_contribution\local\round\lifecycle;

/**
 * Course reset (decision D10, finding C4), with choices as in mod_workshop: the allocations, ratings,
 * snapshots, results, the record of changes to results (with the proposals of M6), team grades, extensions and
 * excusals of every round (reminders to be sent again), the integrity flags, the moderation of the comments and
 * the appeals with their files (M6), with the rounds back before opening (ratings belong to their pairs, results
 * to the ratings, and flags, moderation and appeals to both, so they go together); the contribution statements
 * with their files; the team leads; the primary teams; the students' overrides of the rounds' dates and the teams'
 * (two choices, as quiz's; SPEC 22.8). Rounds, their rules and settings always stay; dates (the kept overrides' too)
 * move with the course's start date.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_reset {
    /**
     * @var string[] The reset form's choices, in order; the two of the overrides of the rounds' dates as quiz's
     *     (SPEC 22.8, DECISIONS R103-13).
     */
    const CHOICES = ['reset_contribution_allocations', 'reset_contribution_statements', 'reset_contribution_leads',
        'reset_contribution_primaryteams', 'reset_contribution_useroverrides', 'reset_contribution_groupoverrides'];

    /** @var string[] Date fields of a round that move with the course's start date. */
    const ROUND_DATES = ['timeopen', 'timedue', 'timecutoff', 'timerelease'];

    /**
     * Resets the activities of a course as the reset form asks.
     *
     * @param \stdClass $data The reset form's data: courseid, the CHOICES, timeshift.
     * @return array Status rows for the reset page: component, item, error.
     */
    public static function reset(\stdClass $data): array {
        global $CFG, $DB;
        $courseid = (int)$data->courseid;
        $component = get_string('modulenameplural', 'mod_contribution');
        $status = [];
        $activities = $DB->get_records('contribution', ['course' => $courseid], 'id', 'id');
        if (!$activities) {
            return $status;
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($activities), SQL_PARAMS_NAMED);
        $rounds = "roundid IN (SELECT id FROM {contribution_round} WHERE contributionid $in)";

        if (!empty($data->reset_contribution_allocations)) {
            // The record of ratings entered on a student's behalf goes with the ratings, with its files (SPEC 21.11).
            foreach ($DB->get_records_list('contribution', 'id', array_keys($activities), '', 'id, course') as $activity) {
                onbehalf\entries::delete(
                    $activity,
                    round\round_manager::get_context($activity),
                    [onbehalf\entries::RATING]
                );
            }
            $DB->delete_records_select(
                'contribution_rating',
                "submissionid IN (SELECT id FROM {contribution_submission} WHERE $rounds)",
                $params
            );
            // The evidence answers and nominations go with the ratings (SPEC 23.13), and the decisions on the flags.
            rating\evidence::delete_for_submissions($rounds, $params);
            $DB->delete_records_select('contribution_decision', "contributionid $in", $params);
            $DB->delete_records_select('contribution_submission', $rounds, $params);
            $DB->delete_records_select('contribution_allocation', $rounds, $params);
            $DB->delete_records_select('contribution_snapshot', $rounds, $params);
            // The stored preview names the course's people too; it is made again when next viewed.
            $DB->delete_records_select('contribution_preview', $rounds, $params);
            $DB->delete_records_select('contribution_preview_team', $rounds, $params);
            // Results come from the ratings and team grades from the teams' work: they go with them (M4).
            $DB->delete_records_select('contribution_result', "contributionid $in", $params);
            $DB->delete_records_select('contribution_teamgrade', "contributionid $in", $params);
            // The record of changes to the results goes with them (M4.1), and so do the integrity flags, the
            // moderation of the comments and the appeals with their files (M6).
            $DB->delete_records_select('contribution_override', "contributionid $in", $params);
            $DB->delete_records_select('contribution_flag', $rounds, $params);
            $DB->delete_records_select('contribution_moderation', "contributionid $in", $params);
            $DB->delete_records_select('contribution_appeal', "contributionid $in", $params);
            // The acknowledgements of the results go with the results (M7).
            $DB->delete_records_select('contribution_ack', "contributionid $in", $params);
            foreach ($DB->get_records_list('contribution', 'id', array_keys($activities), '', 'id, course') as $activity) {
                get_file_storage()->delete_area_files(
                    round\round_manager::get_context($activity)->id,
                    'mod_contribution',
                    appeals\appeals::FILEAREA
                );
            }
            // Extensions and excusals (with their files) belong to the people of the rounds; reminders are sent
            // again in the new run of the course (M5).
            foreach ($DB->get_records_list('contribution', 'id', array_keys($activities), '', 'id, course') as $activity) {
                participation\excusals::delete_for_rounds(
                    round\round_manager::get_context($activity),
                    array_keys(round\round_manager::get_rounds((int)$activity->id))
                );
            }
            $DB->set_field_select('contribution_reminder', 'sent', 0, $rounds, $params);
            $DB->set_field_select('contribution_reminder', 'timesent', 0, $rounds, $params);
            // The notice of an own opening is a reminder too: an override kept tells its people again (G-4).
            $DB->set_field_select('contribution_dateoverride', 'opennotified', 0, $rounds, $params);
            $DB->set_field_select('contribution_round', 'leadremindersent', 0, "contributionid $in", $params);
            $DB->set_field_select('contribution_round', 'releasedtime', 0, "contributionid $in", $params);
            $DB->set_field_select('contribution_round', 'allocationfrozen', 0, "contributionid $in", $params);
            $DB->set_field_select('contribution_round', 'snapshottime', 0, "contributionid $in", $params);
            $DB->set_field_select('contribution_round', 'snapshotack', null, "contributionid $in", $params);
            $DB->set_field_select('contribution_round', 'status', lifecycle::DRAFT, "contributionid $in", $params);
            if (empty($data->reset_gradebook_grades)) {
                // The grades came from the results: they go with them, unless the gradebook reset does it.
                require_once($CFG->dirroot . '/mod/contribution/lib.php');
                foreach ($DB->get_records_list('contribution', 'id', array_keys($activities)) as $activity) {
                    contribution_grade_item_update($activity, 'reset');
                }
            }
            $status[] = ['component' => $component, 'item' => get_string('reset_allocations_done', 'mod_contribution'),
                'error' => false];
        }
        if (!empty($data->reset_contribution_statements)) {
            foreach ($DB->get_records_list('contribution', 'id', array_keys($activities), '', 'id, course') as $activity) {
                rating\statement::delete($activity, round\round_manager::get_context($activity));
                // The record of statements entered on a student's behalf goes with the statements (SPEC 21.11).
                onbehalf\entries::delete(
                    $activity,
                    round\round_manager::get_context($activity),
                    [onbehalf\entries::STATEMENT]
                );
            }
            $status[] = ['component' => $component, 'item' => get_string('reset_statements_done', 'mod_contribution'),
                'error' => false];
        }
        if (!empty($data->reset_contribution_leads)) {
            $DB->delete_records_select('contribution_leads', "contributionid $in", $params);
            $status[] = ['component' => $component, 'item' => get_string('reset_leads_done', 'mod_contribution'),
                'error' => false];
        }
        if (!empty($data->reset_contribution_primaryteams)) {
            $DB->delete_records_select('contribution_primaryteam', "contributionid $in", $params);
            $status[] = ['component' => $component, 'item' => get_string('reset_primaryteams_done', 'mod_contribution'),
                'error' => false];
        }
        // The overrides of the rounds' dates (SPEC 22.8): the students' and the teams', each its own choice, as quiz's.
        $roundids = array_keys($DB->get_records_select('contribution_round', "contributionid $in", $params, '', 'id'));
        foreach (['user' => 'reset_contribution_useroverrides', 'group' => 'reset_contribution_groupoverrides'] as $which => $key) {
            if (!empty($data->$key)) {
                participation\date_overrides::delete_for_rounds($roundids, $which);
                $status[] = ['component' => $component, 'item' => get_string(
                    'reset_' . $which . 'overrides_done',
                    'mod_contribution'
                ), 'error' => false];
            }
        }

        if (!empty($data->timeshift)) {
            $shift = (int)$data->timeshift;
            foreach (self::ROUND_DATES as $field) {
                $DB->execute(
                    "UPDATE {contribution_round} SET $field = $field + :shift WHERE contributionid $in AND $field > 0",
                    ['shift' => $shift] + $params
                );
            }
            // The overrides kept move with the rounds.
            foreach (participation\date_overrides::FIELDS as $field) {
                $DB->execute(
                    "UPDATE {contribution_dateoverride} SET $field = $field + :shift
                      WHERE roundid IN (SELECT id FROM {contribution_round} WHERE contributionid $in) AND $field > 0",
                    ['shift' => $shift] + $params
                );
            }
            shift_course_mod_dates('contribution', ['hardreleasedate'], $shift, $courseid);
            $status[] = ['component' => $component, 'item' => get_string('reset_datesmoved', 'mod_contribution'), 'error' => false];
        }

        $overrides = !empty($data->reset_contribution_useroverrides) || !empty($data->reset_contribution_groupoverrides);
        if (!empty($data->reset_contribution_allocations) || !empty($data->timeshift) || $overrides) {
            // A round back before opening is ready or a draft as its settings allow.
            foreach ($DB->get_records_select('contribution_round', "contributionid $in", $params) as $round) {
                lifecycle::refresh_planned_status($round);
            }
            // The rounds' calendar events follow their new dates and states (Section 15.3, M7).
            foreach ($DB->get_records_list('contribution', 'id', array_keys($activities), '', 'id, course') as $activity) {
                calendar::refresh($activity);
            }
        }
        return $status;
    }
}
