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
use mod_contribution\local\participation\gates;
use mod_contribution\local\refused;
use mod_contribution\local\round\activity_lock;

/**
 * Works out again the results of some people's teams after a change that concerns them only (Section 15.5,
 * "recalculate_user"): an extension or excusal approved, granted or revoked after their round finished. The
 * teams' results are written under the activity's lock, released results reach the gradebook, and the grade
 * gates follow.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recalculate_user extends \core\task\adhoc_task {
    /**
     * Queues the recalculation of some people of an activity.
     *
     * @param int $contributionid The activity.
     * @param int[] $userids The people.
     * @return void
     */
    public static function queue(int $contributionid, array $userids): void {
        $userids = array_values(array_unique(array_map('intval', $userids)));
        sort($userids);
        $task = new self();
        $task->set_custom_data((object)['contributionid' => $contributionid, 'userids' => $userids]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_recalculateuser', 'mod_contribution');
    }

    /**
     * Works out the people's teams again; when another change holds the activity's lock, the task fails and
     * Moodle runs it again later.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $data = $this->get_custom_data();
        $contribution = $DB->get_record('contribution', ['id' => (int)($data->contributionid ?? 0)]);
        $userids = array_map('intval', (array)($data->userids ?? []));
        if (!$contribution || !$userids) {
            return;
        }
        try {
            $people = activity_lock::run($contribution, function () use ($contribution, $userids): array {
                return engine::recalculate_people($contribution, $userids);
            }, engine::LOCKWAIT);
        } catch (refused $e) {
            throw new \moodle_exception('err_busy', 'mod_contribution');
        }
        $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
        \mod_contribution\local\gradebook::push($contribution, $people);
        mtrace(get_string('task_recalculateuser_done', 'mod_contribution', count($people)));
    }
}
