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
use mod_contribution\local\gradebook;
use mod_contribution\local\round\round_manager;

/**
 * What follows a release or its withdrawal in a large class: the grades written to the gradebook (or cleared), and on a
 * release the notices to the students.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class release_followup extends \core\task\adhoc_task {
    /**
     * Queues the follow-up of a release or a withdrawal.
     *
     * @param int $contributionid The activity.
     * @param int[] $roundids The rounds released, whose students are told; none for a withdrawal.
     * @param int[] $userids Only these people are told (their results were held back and follow now); none for all.
     * @param int[] $except People told apart, so not here.
     * @return void
     */
    public static function queue(int $contributionid, array $roundids, array $userids = [], array $except = []): void {
        $task = new self();
        $task->set_custom_data((object)(['contributionid' => $contributionid, 'roundids' => array_values($roundids)]
            + ($userids ? ['userids' => array_values($userids)] : []) + ($except ? ['except' => array_values($except)] : [])));
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_releasefollowup', 'mod_contribution');
    }

    /**
     * Writes the gradebook and sends the notices.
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
        $pushed = gradebook::push($contribution);
        $roundids = array_map('intval', (array)($data->roundids ?? []));
        $notified = $roundids ? release::notify(
            $contribution,
            round_manager::get_context($contribution),
            $roundids,
            array_map('intval', (array)($data->userids ?? [])),
            array_map('intval', (array)($data->except ?? []))
        ) : 0;
        mtrace(get_string('task_releasefollowup_done', 'mod_contribution', (object)['grades' => $pushed->written + $pushed->cleared,
            'told' => $notified]));
    }
}
