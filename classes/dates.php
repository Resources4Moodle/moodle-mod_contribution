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

namespace mod_contribution;

use core\activity_dates;
use mod_contribution\local\calendar;
use mod_contribution\local\participation\dates as own_dates;

/**
 * The activity's dates on the course page and in its header (Section 15.3): "Opens" (or "Opened"), "Due" and
 * "Cut-off" of the next active round (local\calendar::next_round()); for a student with an extension or an override,
 * their own opening, due date and cut-off. A round that opens after another round or at an assignment's due date shows
 * no opening date until it has opened. Nothing when no round is coming or open for the person.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dates extends activity_dates {
    /**
     * The dates of the next active round.
     *
     * @return array[] Each {dataid, label, timestamp}.
     */
    protected function get_dates(): array {
        global $DB;
        $contribution = $DB->get_record('contribution', ['id' => $this->cm->instance]);
        if (!$contribution) {
            return [];
        }
        $userid = (int)$this->userid;
        $context = \context_module::instance($this->cm->id);
        // A person who rates sees their own dates; a teacher the round's.
        $own = $userid && has_capability('mod/contribution:rate', $context, $userid)
            && !has_any_capability(['mod/contribution:managerounds', 'mod/contribution:viewreports'], $context, $userid);
        $round = calendar::next_round($contribution, $own ? $userid : 0);
        if (!$round) {
            return [];
        }
        $dates = $own ? own_dates::for_user($round, $userid) : own_dates::for_round($round)[0];
        $now = time();
        $out = [];
        $opened = $round->status !== local\round\lifecycle::SCHEDULED;
        // A student's own opening (an override's) is theirs to see, as their due date and cut-off are (G-7).
        $open = $own && (int)$dates->open ? (int)$dates->open : (int)$round->timeopen;
        if ($open > 0 && ($round->opentrigger === 'date' || $opened)) {
            $out[] = [
                'dataid' => 'timeopen',
                'label' => get_string($open > $now ? 'activitydate:opens' : 'activitydate:opened', 'core_course'),
                'timestamp' => $open,
            ];
        }
        $out[] = ['dataid' => 'timedue', 'label' => get_string('activitydate_due', 'mod_contribution'),
            'timestamp' => (int)$dates->due];
        if ((int)$dates->cutoff > (int)$dates->due) {
            $out[] = ['dataid' => 'timecutoff', 'label' => get_string('activitydate_cutoff', 'mod_contribution'),
                'timestamp' => (int)$dates->cutoff];
        }
        return $out;
    }
}
