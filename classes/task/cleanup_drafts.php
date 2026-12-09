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

use mod_contribution\local\rating\drafts;

/**
 * Deletes old drafts (Section 15.5, "cleanup_drafts"; daily): the ratings of submissions never submitted in rounds
 * released more than the site's number of days ago (local\rating\drafts).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_drafts extends \core\task\scheduled_task {
    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_cleanupdrafts', 'mod_contribution');
    }

    /**
     * Deletes the drafts whose time has come.
     *
     * @return void
     */
    public function execute() {
        mtrace(get_string('task_cleanupdrafts_done', 'mod_contribution', drafts::cleanup()));
    }
}
