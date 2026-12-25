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

namespace mod_contribution\local\calculation;

use context_module;
use mod_contribution\event\stricter_count_used;
use mod_contribution\local\gradebook;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;
use mod_contribution\local\round\activity_lock;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The stricter count of a round released before release 1.0.5.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stricter_count {
    /**
     * Whether a round still has the older count.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function offered(stdClass $round): bool {
        return !(int)($round->minreal ?? 1);
    }

    /**
     * Who would change, and by how much, if a round took the stricter count now: each person whose factor in the round,
     * or whose factor or grade in the activity, would be stored differently.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @return stdClass[] userid => {userid, groupid, round: [before, after], factor: [before, after], grade: [before,
     *     after]}, each null or a number of five decimals.
     */
    public static function preview(stdClass $contribution, stdClass $round): array {
        global $DB;
        $done = engine::calculate($contribution, false, 0, null, (int)$round->id);
        $stored = [];
        $rows = $DB->get_records_select(
            'contribution_result',
            'contributionid = :c AND criterionid = 0 AND (roundid = 0 OR roundid = :r)',
            ['c' => $contribution->id, 'r' => $round->id],
            'id',
            'id, userid, groupid, roundid, factor, grade, state'
        );
        foreach ($rows as $row) {
            $stored[(int)$row->userid][(int)$row->roundid ? 'round' : 'final'] = $row;
        }
        $number = fn($value) => $value === null ? null : round((float)$value, 5);
        $out = [];
        foreach ($done->people as $userid => $person) {
            $old = $stored[$userid] ?? [];
            $value = function (string $which, string $field, $after) use ($old, $number): array {
                $row = $old[$which] ?? null;
                $before = $number($row->$field ?? null);
                return [$before, $row && $row->state === result_store::ADJUDICATED ? $before : $number($after)];
            };
            $line = (object)['userid' => (int)$userid, 'groupid' => (int)$person->groupid,
                'round' => $value('round', 'factor', $person->rounds[(int)$round->id]->f ?? null),
                'factor' => $value('final', 'factor', $person->factorcap ?? $person->factor),
                'grade' => $value('final', 'grade', $person->grade)];
            foreach ([$line->round, $line->factor, $line->grade] as [$before, $after]) {
                if ($before !== $after) {
                    $out[(int)$userid] = $line;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Gives a round the stricter count: the results are worked out again under the activity's lock, the grades that are
     * released go to the gradebook, each student whose released result changed is told as after any other change, and
     * the event names how many results changed.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $userid Who does it.
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused.
     * @return stdClass {round, changed (how many people)}
     * @throws refused err_groupslimited, err_strictercount
     */
    public static function apply(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid,
        ?array $allowed = null
    ): stdClass {
        group_access::require_whole($allowed);
        return activity_lock::run($contribution, function () use ($contribution, $round, $context, $userid): stdClass {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if (!self::offered($round)) {
                throw new refused('err_strictercount');
            }
            $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
            $changed = count(self::preview($contribution, $round));
            $DB->update_record('contribution_round', (object)['id' => $round->id, 'minreal' => 1, 'timemodified' => time()]);
            engine::run($contribution, $userid);
            gradebook::push($contribution);
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            stricter_count_used::create_from_round($round, $context, ['changed' => $changed])->trigger();
            \mod_contribution\local\completion_rules::queue($contribution);
            return (object)['round' => $round, 'changed' => $changed];
        }, engine::LOCKWAIT);
    }
}
