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

namespace mod_contribution\local\review;

use mod_contribution\local\calculation\hold;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\runner;
use stdClass;

/**
 * What the review list says about a person because of their team, beside the flags of their own result: the team's
 * results are held back at release, waiting for a decision or ready to be released; the team's lead gave everyone the
 * same in a round the lead alone decides.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_marks {
    /**
     * The marks of an activity's people.
     *
     * @param stdClass $contribution The activity.
     * @return array userid => string[]
     */
    public static function for_activity(stdClass $contribution): array {
        $out = [];
        $teams = hold::teams($contribution);
        if ($teams->waiting || $teams->ready) {
            $ready = hold::ready($contribution);
            $rows = hold::rows((int)$contribution->id);
            foreach (hold::people($contribution) as $userid => $rounds) {
                // Ready only when every hold on the person is: until then a flag still waits for a decision.
                $waits = false;
                foreach (array_keys($rounds) as $roundid) {
                    $waits = $waits || array_diff_key($rows[$roundid] ?? [], $ready[$roundid] ?? []);
                }
                $out[$userid][] = get_string($waits ? 'review_mark_held' : 'review_mark_ready', 'mod_contribution');
            }
        }
        foreach (self::level_leads((int)$contribution->id) as $userid => $names) {
            foreach ($names as $name) {
                $out[$userid][] = get_string('review_mark_lead', 'mod_contribution', $name);
            }
        }
        return $out;
    }

    /**
     * The people of the teams whose lead gave everyone the same, while the flag is undecided.
     *
     * @param int $contributionid The activity.
     * @return array userid => string[] The rounds' names.
     */
    protected static function level_leads(int $contributionid): array {
        global $DB;
        $rows = $DB->get_recordset_sql(
            "SELECT f.id, f.details, f.roundid, f.groupid, r.name
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :c AND r.roundtype = 'lead' AND f.checktype = :type AND f.severity = :severity
                    AND f.status = :open
           ORDER BY r.sortorder, f.id",
            ['c' => $contributionid, 'type' => hold::CHECK, 'severity' => check_base::HIGH, 'open' => runner::OPEN]
        );
        $out = [];
        foreach ($rows as $row) {
            if (empty(json_decode((string)$row->details, true)['lead'])) {
                continue;
            }
            $members = $DB->get_fieldset_select(
                'contribution_snapshot',
                'DISTINCT userid',
                'roundid = ? AND groupid = ?',
                [$row->roundid, $row->groupid]
            );
            foreach ($members as $userid) {
                $out[(int)$userid][] = format_string($row->name);
            }
        }
        $rows->close();
        return $out;
    }
}
