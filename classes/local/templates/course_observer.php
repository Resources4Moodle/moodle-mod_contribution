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

namespace mod_contribution\local\templates;

/**
 * A deleted course's templates go with it (QA-16): a course's templates live in the course's context, which nothing
 * lists once the course is deleted, and whose author the privacy provider can no longer find. The site's templates
 * (the system context) are never touched.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_observer {
    /**
     * Deletes the templates of the course that was deleted.
     *
     * @param \core\event\course_deleted $event The event.
     * @return void
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $contextid = (int)$event->contextid;
        if (!$contextid || $contextid === (int)\context_system::instance()->id) {
            return;
        }
        $DB->delete_records('contribution_template', ['contextid' => $contextid]);
    }
}
