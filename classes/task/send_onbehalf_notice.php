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
 * Tells a student at once that a rating or their statement was entered on their behalf from the command line (SPEC
 * 21.9, message provider onbehalfentry): what, when, by whom, why and how to dispute it, in their language and time
 * zone. Queued by local\onbehalf\entries::record() for each new row; returns quietly when the row or its activity is
 * gone.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_onbehalf_notice extends \core\task\adhoc_task {
    /**
     * Queues the notice of one row.
     *
     * @param int $id The row of contribution_onbehalf.
     * @return void
     */
    public static function queue(int $id): void {
        $task = new self();
        $task->set_custom_data((object)['id' => $id]);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_sendonbehalfnotice', 'mod_contribution');
    }

    /**
     * Sends the notice.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $data = $this->get_custom_data();
        $row = $DB->get_record('contribution_onbehalf', ['id' => (int)($data->id ?? 0)]);
        $contribution = $row ? $DB->get_record('contribution', ['id' => $row->contributionid]) : null;
        if (!$row || !$contribution) {
            return;
        }
        $sent = \mod_contribution\local\onbehalf\notices::entry_made($contribution, $row);
        mtrace(get_string($sent ? 'task_sendonbehalfnotice_sent' : 'task_sendonbehalfnotice_notsent', 'mod_contribution'));
    }
}
