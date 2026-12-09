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

namespace mod_contribution\reportbuilder\local\systemreports;

use core_reportbuilder\system_report;
use mod_contribution\local\group_access;
use mod_contribution\local\round\lifecycle;
use stdClass;

/**
 * What the two tables of the allocation page share (owner's decision D21): the round they show, read
 * from the report's parameters and checked against the activity of the report's context; who may see
 * them (mod/contribution:viewreports or mod/contribution:managerounds, as the page); the viewer's own
 * groups when the activity has separate groups and they cannot see all groups (finding C6, review pass
 * 2 W1), applied in each report's SQL.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class round_report extends system_report {
    /** @var stdClass|null The round, or null when the parameters name no round of this activity. */
    protected $round = null;

    /** @var stdClass|null The activity. */
    protected $contribution = null;

    /** @var \stdClass|null The course module. */
    protected $cm = null;

    /** @var int[]|null The viewer's groups when limited to them, or null for all. */
    protected $allowed = null;

    /**
     * Reads the round named by the parameter "roundid", when it belongs to the activity of the context.
     *
     * @return void
     */
    protected function load_round(): void {
        global $DB, $USER;
        $context = $this->get_context();
        if (!$context instanceof \context_module) {
            return;
        }
        $this->cm = get_coursemodule_from_id('contribution', $context->instanceid);
        if (!$this->cm) {
            return;
        }
        $this->contribution = $DB->get_record('contribution', ['id' => $this->cm->instance]);
        $roundid = $this->get_parameter('roundid', 0, PARAM_INT);
        $round = $this->contribution ? $DB->get_record(
            'contribution_round',
            ['id' => $roundid, 'contributionid' => $this->contribution->id]
        ) : false;
        $this->round = $round ?: null;
        $this->allowed = group_access::allowed_groups($this->cm, (int)$USER->id);
    }

    /**
     * Whether the round has opened (its pairs are frozen).
     *
     * @return bool
     */
    protected function is_open(): bool {
        return $this->round !== null && lifecycle::is_locked($this->round);
    }

    /**
     * The viewer may see the table: they may see the allocation page of this round.
     *
     * @return bool
     */
    protected function can_view(): bool {
        if ($this->round === null) {
            return false;
        }
        return has_any_capability(['mod/contribution:viewreports', 'mod/contribution:managerounds'], $this->get_context());
    }

    /**
     * A list of ids for an IN clause, written into the SQL (they are integers).
     *
     * @param int[] $ids The ids.
     * @return string "(1, 2, 3)", or "(-1)" for none (no row has a negative id, while 0 means "no team").
     */
    protected static function id_list(array $ids): string {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        return '(' . ($ids ? implode(', ', $ids) : '-1') . ')';
    }
}
