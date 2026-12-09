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

use mod_contribution\local\participation\closing;

/**
 * Applies cut-offs (Section 15.5, "close_rounds"; every 5 minutes): an open round past its cut-off closes,
 * raters past their own cut-off who did not submit become missed unless excused, the quality check runs,
 * teachers hear of leads who missed, and the calculation is queued (local\participation\closing).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class close_rounds extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_closerounds', 'mod_contribution');
    }

    /**
     * Applies the cut-offs that have passed.
     *
     * @return void
     */
    public function execute() {
        $result = closing::run();
        mtrace(get_string('task_closerounds_done', 'mod_contribution', $result));
    }
}
