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
 * Restore task for mod_contribution.
 *
 * @package    mod_contribution
 * @category   backup
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/contribution/backup/moodle2/restore_contribution_stepslib.php');

/**
 * Provides the steps to restore one Contribution 360 activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_contribution_activity_task extends restore_activity_task {
    /**
     * The activity has no restore settings of its own.
     *
     * @return void
     */
    protected function define_my_settings() {
    }

    /**
     * Adds the structure step.
     *
     * @return void
     */
    protected function define_my_steps() {
        $this->add_step(new restore_contribution_activity_structure_step('contribution_structure', 'contribution.xml'));
    }

    /**
     * Lists the contents whose links must be decoded.
     *
     * @return restore_decode_content[] The contents.
     */
    public static function define_decode_contents() {
        return [
            new restore_decode_content('contribution', ['intro'], 'contribution'),
            new restore_decode_content('contribution_statement', ['text'], 'contribution_statement'),
        ];
    }

    /**
     * Lists the rules that decode links to the activity's pages.
     *
     * @return restore_decode_rule[] The rules.
     */
    public static function define_decode_rules() {
        return [
            new restore_decode_rule('CONTRIBUTIONVIEWBYID', '/mod/contribution/view.php?id=$1', 'course_module'),
            new restore_decode_rule('CONTRIBUTIONINDEX', '/mod/contribution/index.php?id=$1', 'course'),
        ];
    }

    /**
     * Lists the log rules for the activity.
     *
     * @return restore_log_rule[] The rules.
     */
    public static function define_restore_log_rules() {
        return [
            new restore_log_rule('contribution', 'add', 'view.php?id={course_module}', '{contribution}'),
            new restore_log_rule('contribution', 'update', 'view.php?id={course_module}', '{contribution}'),
            new restore_log_rule('contribution', 'view', 'view.php?id={course_module}', '{contribution}'),
        ];
    }

    /**
     * Lists the course-level log rules for the activity.
     *
     * The info template is '' rather than null: the rule matches it with preg_match_all(), which
     * deprecates null subjects from PHP 8.1. Both mean "no info".
     *
     * @return restore_log_rule[] The rules.
     */
    public static function define_restore_log_rules_for_course() {
        return [
            new restore_log_rule('contribution', 'view all', 'index.php?id={course}', ''),
        ];
    }

    /**
     * Re-links references to other course modules once every activity has been restored.
     *
     * The linked assignment and an "open when the assignment is due" trigger point to other course
     * modules. When they were restored too, they are mapped. When restoring into the same course
     * (duplicate, import) and the module still exists there, the reference is kept. Otherwise the team
     * grade falls back to manual entry and the trigger to a date (Section 17.1).
     *
     * @return void
     */
    public function after_restore() {
        global $DB;

        $contribution = $DB->get_record('contribution', ['id' => $this->get_activityid()], 'id, course, linkedcmid');
        if (!$contribution) {
            return;
        }

        if ($contribution->linkedcmid) {
            $newcmid = $this->map_course_module((int)$contribution->linkedcmid, (int)$contribution->course);
            if ($newcmid) {
                $DB->set_field('contribution', 'linkedcmid', $newcmid, ['id' => $contribution->id]);
            } else {
                $DB->set_field('contribution', 'linkedcmid', null, ['id' => $contribution->id]);
                $DB->set_field('contribution', 'teamgradesource', 'manual', ['id' => $contribution->id]);
            }
        }

        // Outcome tags (M4.1): restored into the same course they stay as they were; into another course (or
        // site) they are moved by key to the curriculum it follows, or flagged unresolved.
        if (!$this->is_samesite() || (int)$this->get_info()->original_course_id !== (int)$contribution->course) {
            \mod_contribution\local\curriculum\tags::after_restore($contribution);
        }

        $rounds = $DB->get_records(
            'contribution_round',
            ['contributionid' => $contribution->id, 'opentrigger' => 'aftercmdue'],
            '',
            'id, opentriggerref'
        );
        foreach ($rounds as $round) {
            $newcmid = $round->opentriggerref ? $this->map_course_module(
                (int)$round->opentriggerref,
                (int)$contribution->course
            ) : 0;
            if ($newcmid) {
                $DB->set_field('contribution_round', 'opentriggerref', $newcmid, ['id' => $round->id]);
            } else {
                $DB->update_record('contribution_round', (object)[
                    'id' => $round->id,
                    'opentrigger' => 'date',
                    'opentriggerref' => 0,
                ]);
            }
        }

        // The rounds' events are made again for the restored rounds (Section 15.3): core restored the events of the
        // backup with the old rounds' ids in their types.
        \mod_contribution\local\calendar::refresh($contribution);
    }

    /**
     * Finds the restored id of a course module, or keeps the old one when it still exists in the target course.
     *
     * @param int $oldcmid The course module id in the backup.
     * @param int $courseid The target course id.
     * @return int The course module id to use, or 0 if there is none.
     */
    protected function map_course_module(int $oldcmid, int $courseid): int {
        global $DB;

        $mapping = restore_dbops::get_backup_ids_record($this->get_restoreid(), 'course_module', $oldcmid);
        if ($mapping && !empty($mapping->newitemid)) {
            return (int)$mapping->newitemid;
        }
        if ($DB->record_exists('course_modules', ['id' => $oldcmid, 'course' => $courseid, 'deletioninprogress' => 0])) {
            return $oldcmid;
        }
        return 0;
    }
}
