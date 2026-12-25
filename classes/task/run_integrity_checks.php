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

use mod_contribution\local\integrity\runner;

/**
 * Runs the integrity checks of a round that finished, queued when the round closes and when a late submission changes
 * it; queued twice before it runs, it runs once.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_integrity_checks extends \core\task\adhoc_task {
    /**
     * Queues the checks of a round, once, as soon as possible: a task of the round that waits for later (execute())
     * runs now.
     *
     * @param int $roundid The round.
     * @return void
     */
    public static function queue(int $roundid): void {
        \core\task\manager::reschedule_or_queue_adhoc_task(self::for_round($roundid, time() - 1));
    }

    /**
     * The task of a round.
     *
     * @param int $roundid The round.
     * @param int $from When it runs, at the earliest.
     * @return self
     */
    protected static function for_round(int $roundid, int $from): self {
        $task = new self();
        $task->set_custom_data((object)['roundid' => $roundid]);
        $task->set_next_run_time($from);
        return $task;
    }

    /**
     * The task's name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_integrity', 'mod_contribution');
    }

    /**
     * Runs the checks; a round deleted or opened again since has nothing to check.
     *
     * @return void
     */
    public function execute() {
        global $DB;
        $round = $DB->get_record('contribution_round', ['id' => (int)($this->get_custom_data()->roundid ?? 0)]);
        if (!$round) {
            return;
        }
        $result = runner::run($round);
        if ($result->until) {
            // A task of its own: this one is removed when it ends.
            \core\task\manager::queue_adhoc_task(self::for_round((int)$round->id, $result->until + 1));
            mtrace(get_string('task_integrity_waits', 'mod_contribution', userdate($result->until)));
            return;
        }
        if ($result->skipped) {
            mtrace(get_string('task_integrity_skipped', 'mod_contribution'));
            return;
        }
        mtrace(get_string('task_integrity_done', 'mod_contribution', $result->flags));
    }
}
