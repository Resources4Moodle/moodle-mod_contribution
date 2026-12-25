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

namespace mod_contribution\local;

use Throwable;

/**
 * One activity's failure in a scheduled task's loop: the scheduled tasks handle each activity, or each round, on its
 * own, so a fault in one (a course module row that is gone, say) never stops the run for the others.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task_failure {
    /**
     * Whether a transaction is open before a run begins: then it is the caller's, and report() leaves it alone.
     *
     * @return bool
     */
    public static function outer(): bool {
        global $DB;
        return $DB->is_transaction_started();
    }

    /**
     * Writes one activity's (or round's) failure to the task's output, after rolling back what it left open.
     *
     * @param Throwable $e The failure.
     * @param int $contributionid The activity.
     * @param int $roundid The round, or 0.
     * @param bool $outer Whether a transaction was open before the run began (outer()): then nothing is rolled back.
     * @return string The line written.
     */
    public static function report(Throwable $e, int $contributionid, int $roundid = 0, bool $outer = false): string {
        global $DB;
        if (!$outer && $DB->is_transaction_started()) {
            // A transaction the failure left open would hold every later change of the run (and be lost with it).
            $DB->force_transaction_rollback();
        }
        $line = 'Contribution 360: activity ' . $contributionid . ($roundid ? ', round ' . $roundid : '')
            . ' failed and was left for the next run: ' . get_class($e) . ': ' . $e->getMessage();
        mtrace($line);
        if (debugging('', DEBUG_DEVELOPER)) {
            if (!empty($e->debuginfo)) {
                mtrace('Debug info: ' . $e->debuginfo);
            }
            mtrace(format_backtrace($e->getTrace(), true));
        }
        return $line;
    }
}
