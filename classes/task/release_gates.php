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

use mod_contribution\local\participation\gates;

/**
 * Opens the grade gates at the final release date (Section 9.3 and decision D11, "release_gates"; hourly):
 * grades the gate hid in the gradebook are shown (local\participation\gates::release_due()). The per-round
 * release dates are the task release_rounds.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class release_gates extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_releasegates', 'mod_contribution');
    }

    /**
     * Opens the gates whose final release date has come.
     *
     * @return void
     */
    public function execute() {
        mtrace(get_string('task_releasegates_done', 'mod_contribution', gates::release_due()->shown));
    }
}
