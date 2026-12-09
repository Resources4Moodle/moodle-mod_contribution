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

use mod_contribution\local\round\lifecycle;

/**
 * Opens the scheduled rounds whose trigger has come (Section 15.5 "open_rounds", brought forward from M7 by
 * DECISIONS M5.1-06): the opening date, the closing of the round followed, or the due date of the assignment
 * named. Every 5 minutes. A round that cannot open stays scheduled; its teachers' next step says why.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class open_rounds extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_openrounds', 'mod_contribution');
    }

    /**
     * Opens the rounds that are due.
     *
     * @return void
     */
    public function execute() {
        mtrace(get_string('task_openrounds_done', 'mod_contribution', lifecycle::open_due()));
    }
}
