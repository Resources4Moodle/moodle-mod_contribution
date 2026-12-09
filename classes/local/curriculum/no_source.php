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

use stdClass;

/**
 * No curriculum plugin: no terms. The activity works exactly as without tags; tags made before keep their
 * stored labels and their evidence (docs/ARCHITECTURE-curriculumstore.md, principle 1).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class no_source implements term_source {
    /**
     * Never available.
     *
     * @return bool
     */
    public function available(): bool {
        return false;
    }

    /**
     * No course follows a record.
     *
     * @param int $courseid The course.
     * @return stdClass|null
     */
    public function course_revision(int $courseid): ?stdClass {
        return null;
    }

    /**
     * No levels.
     *
     * @param int $revisionid The record revision.
     * @param int $courseid The course.
     * @return stdClass[]
     */
    public function levels(int $revisionid, int $courseid): array {
        return [];
    }
}
