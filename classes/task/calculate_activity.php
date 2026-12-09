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

use mod_contribution\local\calculation\engine;
use mod_contribution\local\refused;

/**
 * Calculates an activity's results (Section 10.6, the "calculate_round" task of Section 15.5), queued
 * when a round closes or reopens, when a teacher asks for a recalculation, and when a grade in the
 * linked activity changes. It works on the whole activity, one team at a time, under the activity's
 * lock, and is idempotent; queued twice for one activity before it runs, it runs once. Released results
 * are pushed to the gradebook afterwards.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calculate_activity extends \core\task\adhoc_task {
    /**
     * Queues the calculation of an activity, once: a task already waiting for it is enough.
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
        return get_string('task_calculate', 'mod_contribution');
    }

    /**
     * Calculates the activity; when another change holds its lock, the task fails and Moodle runs it
     * again later.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $data = $this->get_custom_data();
        $contribution = $DB->get_record('contribution', ['id' => (int)($data->contributionid ?? 0)]);
        if (!$contribution) {
            // The activity was deleted after the task was queued: nothing to do.
            return;
        }
        try {
            $result = engine::run($contribution, 0, (int)($data->wait ?? engine::LOCKWAIT));
        } catch (refused $e) {
            throw new \moodle_exception('err_busy', 'mod_contribution');
        }
        // Released results reach the gradebook (and results no longer released leave it).
        \mod_contribution\local\gradebook::push($DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST));
        mtrace(get_string('task_calculated', 'mod_contribution', (object)['teams' => $result->teams,
            'people' => count($result->people)]));
    }
}
