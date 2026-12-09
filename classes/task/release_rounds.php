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

namespace mod_contribution\task;

use mod_contribution\local\calculation\release;

/**
 * Releases the rounds whose release date has come, in activities that release results round by round
 * (Section 12.3, the per-round release date), and what the final release date asks once it has passed
 * (DECISIONS M5.1-01: the activity's final release, or every closed round). Every 15 minutes.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class release_rounds extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_release', 'mod_contribution');
    }

    /**
     * Releases the rounds that are due.
     *
     * @return void
     */
    public function execute() {
        mtrace(get_string('task_released', 'mod_contribution', release::release_due()->released));
        $final = release::release_at_final_date();
        mtrace(get_string('task_releasedfinal', 'mod_contribution', $final));
    }
}
