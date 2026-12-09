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
 * The one door to a curriculum plugin (docs/ARCHITECTURE-curriculumstore.md, principle 2): the terms a
 * course's curriculum offers for outcome tags. The rest of the plugin, and every test, sees this
 * interface; store_source reads the Curriculum Store's public api when it is installed, no_source gives
 * nothing, and the tests use a fake.
 *
 * Terms are read by stable keys: an entry key "framework:level:code" with the record revision it belongs
 * to (record-located levels, such as course outcomes) or the framework revision pinned to that record
 * revision (framework-located levels, such as Bloom levels or programme outcomes).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface term_source {
    /**
     * Whether a curriculum plugin answers at all (installed and usable).
     *
     * @return bool
     */
    public function available(): bool;

    /**
     * The record revision a course follows: {revisionid, revisionno, recordid, name (the record's name in the
     * heading form "code version name", plain text), ispublished (whether it is the record's published revision
     * now), publishedrevisionid}.
     *
     * @param int $courseid The course.
     * @return stdClass|null Null when the course follows no record, or no curriculum plugin answers.
     */
    public function course_revision(int $courseid): ?stdClass;

    /**
     * The levels a record revision offers for tags, course outcomes first, then the other levels of the
     * frameworks pinned to it, each with its entries in display order: [levelkey => {key ("framework:level"),
     * name, framework (short name), frameworkname, fwrevisionid (0 for a record-located level), entries:
     * [entrykey => {key, code, title (plain text, short)}]}]. Retired framework entries are left out.
     *
     * @param int $revisionid The record revision.
     * @param int $courseid The course that follows it.
     * @return stdClass[]
     */
    public function levels(int $revisionid, int $courseid): array;
}
