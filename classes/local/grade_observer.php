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

use mod_contribution\local\calculation\team_grades;
use mod_contribution\task\calculate_activity;

/**
 * Watches the grades of linked activities (Section 14): when someone's grade changes in an activity
 * that supplies the team grades of a Contribution 360 activity, that activity's results are worked out
 * again (queued once, however many grades change).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grade_observer {
    /**
     * A user was graded.
     *
     * @param \core\event\user_graded $event The event.
     * @return void
     */
    public static function user_graded(\core\event\user_graded $event): void {
        global $DB;
        // First one indexed question (QA-09): does the course have an activity whose team grades come from a linked
        // activity? Most grades written on a site are in courses without one, and stop here.
        $linked = self::linked_activities((int)$event->courseid);
        if (!$linked && $event->courseid) {
            return;
        }
        $itemid = (int)($event->other['itemid'] ?? 0);
        $item = $itemid ? $DB->get_record(
            'grade_items',
            ['id' => $itemid],
            'id, courseid, itemtype, itemmodule, iteminstance, itemnumber'
        ) : false;
        // Only an activity's own grade item can supply team grades; this activity's own grades are not watched.
        if (!$item || $item->itemtype !== 'mod' || $item->itemmodule === 'contribution' || (int)$item->itemnumber !== 0) {
            return;
        }
        if ((int)$item->courseid !== (int)$event->courseid) {
            $linked = self::linked_activities((int)$item->courseid);
        }
        $cm = false;
        if ($linked) {
            $cm = get_coursemodule_from_instance((string)$item->itemmodule, (int)$item->iteminstance, (int)$item->courseid);
        }
        if (!$cm) {
            return;
        }
        foreach ($linked as $id => $linkedcmid) {
            if ((int)$linkedcmid === (int)$cm->id) {
                calculate_activity::queue((int)$id);
            }
        }
    }

    /**
     * The activities of a course whose team grades come from a linked activity, with the activity they link to.
     *
     * @param int $courseid The course.
     * @return array id => linkedcmid
     */
    protected static function linked_activities(int $courseid): array {
        global $DB;
        if (!$courseid) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal([team_grades::LINKED_MEDIAN, team_grades::LINKED_EACH], SQL_PARAMS_NAMED);
        return $DB->get_records_select_menu(
            'contribution',
            "course = :course AND linkedcmid > 0 AND teamgradesource $insql",
            $params + ['course' => $courseid],
            'id',
            'id, linkedcmid'
        );
    }
}
