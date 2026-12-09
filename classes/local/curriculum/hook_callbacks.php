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

namespace mod_contribution\local\curriculum;

/**
 * Callbacks of hooks other plugins dispatch (db/hooks.php). The Curriculum Store asks, before it retires or
 * deletes a syllabus record, whether a consumer uses it; this activity answers always, with the number of
 * outcome tags made under the record's revisions, so a record is never removed under them.
 *
 * Without the Curriculum Store the hook is never dispatched and this class is never loaded.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hook_callbacks {
    /**
     * Answers the store's "is this record in use?" (always, with 0 when no tag uses it).
     *
     * @param \tool_curriculumstore\hook\record_usage $hook The hook.
     * @return void
     */
    public static function record_usage(\tool_curriculumstore\hook\record_usage $hook): void {
        $usage = tags::usage($hook->revisionids);
        $hook->add_usage(
            'mod_contribution',
            $usage->tags,
            $usage->tags ? get_string('recordusage', 'mod_contribution', $usage) : ''
        );
    }
}
