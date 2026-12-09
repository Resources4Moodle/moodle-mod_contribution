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

/**
 * Brings the stored completion state of everyone who may rate in an activity in step with its rules
 * (Section 15.1), queued once when a round opens, is deleted, enabled or disabled, or the activity's
 * settings change. A person's own submission or statement updates their state at once.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class update_completion extends \core\task\adhoc_task {
    /**
     * Queues the update for an activity, once: a task already waiting for it is enough.
     *
     * @param int $contributionid The activity.
     * @return void
     */
    public static function queue(int $contributionid): void {
        $task = new self();
        $task->set_custom_data((object)['contributionid' => $contributionid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_completion', 'mod_contribution');
    }

    /**
     * Updates everyone's completion state in the activity.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $contribution = $DB->get_record('contribution', ['id' => (int)($this->get_custom_data()->contributionid ?? 0)]);
        if (!$contribution) {
            // The activity was deleted after the task was queued: nothing to do.
            return;
        }
        $count = \mod_contribution\local\completion_rules::update_all($contribution);
        mtrace(get_string('task_completion_done', 'mod_contribution', $count));
    }
}
