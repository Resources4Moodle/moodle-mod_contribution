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
 * The activity's group mode on the leads and allocation pages (finding C6, decision D13).
 *
 * In an activity with separate groups, a user without moodle/site:accessallgroups sees and edits
 * only their own groups: on the leads page only their teams, on the allocation page only the pairs
 * in which the rater or the person rated belongs to one of their groups. Changes that act on the whole
 * round (opening, closing, answering membership changes) need a user who sees every group.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class group_access {
    /**
     * The groups a user may see in the activity, or null when they may see all of them: in an activity with
     * separate groups, a user without moodle/site:accessallgroups sees the groups they belong to. The teams come
     * from the activity's team grouping (or a round's own grouping), so the user's groups are taken from the whole
     * course, whatever grouping core's "Grouping" setting of the activity names (audit item #34).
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
     * Refuses a change to a whole round when the caller is limited to some groups. The methods that
     * change rounds take the caller's allowed groups (null for all), so the page, the command line and
     * later web services apply the same limit (review pass 2, W1).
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
