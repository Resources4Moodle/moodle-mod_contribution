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

/**
 * Keeps team leads and primary teams in step with the course's groups (decision D10, finding C4).
 * A deleted group takes its lead flags and primary-team choices with it; a person who leaves a
 * group stops being its lead and loses it as their primary team. Snapshots of rounds that have
 * opened are history and stay.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class group_observer {
    /**
     * A group was deleted.
     *
     * @param \core\event\group_deleted $event The event.
     * @return void
     */
    public static function group_deleted(\core\event\group_deleted $event): void {
        global $DB;
        $groupid = (int)$event->objectid;
        $DB->delete_records('contribution_leads', ['groupid' => $groupid]);
        $DB->delete_records('contribution_primaryteam', ['groupid' => $groupid]);
    }

    /**
     * Someone was removed from a group.
     *
     * @param \core\event\group_member_removed $event The event.
     * @return void
     */
    public static function group_member_removed(\core\event\group_member_removed $event): void {
        global $DB;
        $conditions = ['groupid' => (int)$event->objectid, 'userid' => (int)$event->relateduserid];
        $DB->delete_records('contribution_leads', $conditions);
        $DB->delete_records('contribution_primaryteam', $conditions);
    }
}
