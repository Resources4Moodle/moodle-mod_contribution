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

use context_module;

/**
 * The activity's group mode on the leads and allocation pages.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class group_access {
    /**
     * The groups a user may see in the activity, or null when they may see all of them: in an activity with separate
     * groups, a user without moodle/site:accessallgroups sees the groups they belong to.
     *
     * @param \cm_info|\stdClass $cm The course module.
     * @param int $userid The user.
     * @return int[]|null Group ids, or null for all groups.
     */
    public static function allowed_groups($cm, int $userid): ?array {
        $context = context_module::instance($cm->id);
        if (
            (int)groups_get_activity_groupmode($cm) !== SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $context, $userid)
        ) {
            return null;
        }
        return array_map('intval', array_keys(groups_get_all_groups((int)$cm->course, $userid, 0, 'g.id')));
    }

    /**
     * Whether a user sees every group of the activity.
     *
     * @param \cm_info|\stdClass $cm The course module.
     * @param int $userid The user.
     * @return bool
     */
    public static function sees_all($cm, int $userid): bool {
        return self::allowed_groups($cm, $userid) === null;
    }

    /**
     * Refuses a change to a whole round when the caller is limited to some groups.
     *
     * @param int[]|null $allowed The caller's groups, or null when they see all groups.
     * @return void
     * @throws refused err_groupslimited when limited.
     */
    public static function require_whole(?array $allowed): void {
        if ($allowed !== null) {
            throw new refused('err_groupslimited');
        }
    }

    /**
     * Refuses a change that touches teams outside the caller's groups.
     *
     * @param int[]|null $allowed The caller's groups, or null for all.
     * @param int ...$groupids The teams the change touches (0: outside every team).
     * @return void
     * @throws refused err_groupslimited when one of the teams is not the caller's.
     */
    public static function require_groups(?array $allowed, int ...$groupids): void {
        if ($allowed === null) {
            return;
        }
        $mine = array_flip(array_map('intval', $allowed));
        foreach ($groupids as $groupid) {
            if (!isset($mine[$groupid])) {
                throw new refused('err_groupslimited');
            }
        }
    }

    /**
     * Refuses a person none of whose teams is among the caller's groups: their teams in one round, or in any round of
     * the activity (a round may take its teams from a grouping of its own).
     *
     * @param int[]|null $allowed The caller's groups, or null for all.
     * @param \stdClass $contribution The activity.
     * @param int $userid The person.
     * @param \stdClass|null $round The round, or null for the activity.
     * @return void
     * @throws refused err_groupslimited
     */
    public static function require_person(?array $allowed, \stdClass $contribution, int $userid, ?\stdClass $round = null): void {
        if ($allowed === null) {
            return;
        }
        $rounds = $round ? [$round] : round\round_manager::get_rounds((int)$contribution->id);
        $groupings = array_map(fn($one) => rules\membership::grouping_of($contribution, $one), $rounds);
        foreach (array_unique($groupings ?: [(int)$contribution->teamgrouping]) as $groupingid) {
            $teams = groups_get_all_groups((int)$contribution->course, $userid, $groupingid, 'g.id');
            if (array_intersect(array_map('intval', array_keys($teams)), array_map('intval', $allowed))) {
                return;
            }
        }
        throw new refused('err_groupslimited');
    }

    /**
     * The people of some groups, among a round's members: the members of those teams.
     *
     * @param rules\membership $membership The round's membership.
     * @param int[] $groupids The groups.
     * @return int[] User ids.
     */
    public static function people_of(rules\membership $membership, array $groupids): array {
        $out = [];
        $teams = $membership->get_teams();
        foreach ($groupids as $groupid) {
            foreach ($teams[$groupid]->members ?? [] as $userid) {
                $out[(int)$userid] = (int)$userid;
            }
        }
        return array_values($out);
    }
}
