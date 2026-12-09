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

namespace mod_contribution\local\appeals;

use mod_contribution\local\calculation\result_store;
use mod_contribution\local\review\adjudication;
use mod_contribution\local\review\overrides;
use stdClass;

/**
 * When a student may appeal (Section 13.4): within the activity's days after their result is released
 * (`appealdays`; 0 turns appeals off), the same days a released result waits before it can be adjudicated (D31,
 * DECISIONS M4.1-06), so a result is never made final while the student may still appeal. The days count from the
 * latest release of the person's results (adjudication::window_ends()): released round by round, each round's release
 * opens its own days, as it changes the activity's result (the review's finding 3); released at once, a later Release
 * of rounds finished afterwards does the same. An adjudicated result is final and takes no appeal. One appeal of a
 * person waits at a time: after its decision they may appeal again while the days last.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class window {
    /** @var int The days for appeals a new activity starts with in its settings form (Section 13.4: 7; 0 is off). */
    const DEFAULT_DAYS = 7;

    /**
     * The activity's days for appeals after a release; 0 when appeals are off.
     *
     * @param stdClass $contribution The activity.
     * @return int
     */
    public static function days(stdClass $contribution): int {
        return max(0, (int)($contribution->appealdays ?? 0));
    }

    /**
     * When the days for appeals against a released result end: the latest release of the person's results plus the
     * activity's days.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $final The person's activity result, released.
     * @return int A time.
     */
    public static function ends(stdClass $contribution, stdClass $final): int {
        return adjudication::window_ends($contribution, $final);
    }

    /**
     * Why a person cannot appeal now, or null when they can: appeals are on, their activity result is released (not
     * adjudicated), its days for appeals have not passed, and no appeal of theirs is waiting.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param int|null $now The time.
     * @return string|null An error string identifier of mod_contribution.
     */
    public static function refusal(stdClass $contribution, int $userid, ?int $now = null): ?string {
        if (!self::days($contribution)) {
            return 'appeals_err_off';
        }
        $final = overrides::final_result($contribution, $userid);
        if ($final && $final->state === result_store::ADJUDICATED) {
            return 'appeals_err_final';
        }
        if (!$final || $final->state !== result_store::RELEASED || !(int)$final->timereleased) {
            return 'appeals_err_notreleased';
        }
        if (($now ?? time()) >= self::ends($contribution, $final)) {
            return 'appeals_err_closed';
        }
        return appeals::waiting($contribution, $userid) ? 'appeals_err_waiting' : null;
    }

    /**
     * Until when a person may appeal against their released result, or 0: appeals are off, the result is not released
     * (or adjudicated), or the days have passed. An appeal waiting does not change the date.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param int|null $now The time.
     * @return int A time, or 0.
     */
    public static function open_until(stdClass $contribution, int $userid, ?int $now = null): int {
        if (!self::days($contribution)) {
            return 0;
        }
        $final = overrides::final_result($contribution, $userid);
        if (!$final || $final->state !== result_store::RELEASED || !(int)$final->timereleased) {
            return 0;
        }
        $ends = self::ends($contribution, $final);
        return ($now ?? time()) < $ends ? $ends : 0;
    }

    /**
     * When the days for appeals ended for a person's released result, or 0 while they last (or when appeals are off or
     * nothing is released): the student is told the date that passed.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param int|null $now The time.
     * @return int A time, or 0.
     */
    public static function ended(stdClass $contribution, int $userid, ?int $now = null): int {
        if (!self::days($contribution)) {
            return 0;
        }
        $final = overrides::final_result($contribution, $userid);
        if (!$final || !in_array($final->state, result_store::VISIBLE, true) || !(int)$final->timereleased) {
            return 0;
        }
        $ends = self::ends($contribution, $final);
        return ($now ?? time()) >= $ends ? $ends : 0;
    }
}
