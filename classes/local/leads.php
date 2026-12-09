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

use context_course;
use mod_contribution\event\lead_updated;
use stdClass;

/**
 * Team leads of an activity (D10, Section 9.6): the activity's own lead flags, or the holders of a
 * course role.
 *
 * With "Set by hand" the flags are kept in contribution_leads and edited on the leads page. With
 * "Copy from a course role" the leads are the team members who hold the role when a round opens;
 * the page shows them and nothing is stored. A round's snapshot freezes who was a lead when it opened.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class leads {
    /** @var int Teams a page of the Team leads page shows (owner's answer to M3.1-OI-4). */
    const PERPAGE = 25;

    /**
     * The teams whose leads matter: the participation groups of the activity's team grouping and of
     * every round's own grouping, in natural order by name.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed Only these groups (a teacher limited to their own groups), or null for all.
     * @return stdClass[] groupid => group record (id, name)
     */
    public static function get_teams(stdClass $contribution, ?array $allowed = null): array {
        global $DB;
        $groupings = [(int)$contribution->teamgrouping];
        foreach (
            $DB->get_fieldset_select(
                'contribution_round',
                'DISTINCT groupingid',
                'contributionid = ? AND groupingid > 0',
                [$contribution->id]
            ) as $groupingid
        ) {
            $groupings[] = (int)$groupingid;
        }
        $teams = [];
        foreach (array_unique($groupings) as $groupingid) {
            $teams += rules\membership::teams_of_grouping((int)$contribution->course, $groupingid);
        }
        if ($allowed !== null) {
            $teams = array_intersect_key($teams, array_flip(array_map('intval', $allowed)));
        }
        uasort($teams, fn($a, $b) => strnatcasecmp((string)$a->name, (string)$b->name) ?: (int)$a->id <=> (int)$b->id);
        return $teams;
    }
    /**
     * One page of the teams for the leads page (owner's answer to M3.1-OI-4, "Search box and paging"): PERPAGE
     * teams in the order of get_teams(), or the one team chosen in the search box.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param int $page The page asked for, from 0 (kept within the pages there are).
     * @param int $teamid The team chosen in the search box, or 0 for the pages.
     * @param int $perpage Teams a page.
     * @return stdClass {teams (groupid => group), allids (every team the caller sees), total, page, pages, from, to,
     *     teamid (the team shown, 0 for none), notfound (the team asked for is not one of them)}
     */
    public static function team_page(
        stdClass $contribution,
        ?array $allowed,
        int $page,
        int $teamid = 0,
        int $perpage = self::PERPAGE
    ): stdClass {
        $all = self::get_teams($contribution, $allowed);
        $total = count($all);
        $perpage = max(1, $perpage);
        $pages = max(1, (int)ceil($total / $perpage));
        $out = (object)['allids' => array_map('intval', array_keys($all)), 'total' => $total, 'pages' => $pages,
            'teamid' => 0, 'notfound' => false];
        if ($teamid && isset($all[$teamid])) {
            $out->teams = [$teamid => $all[$teamid]];
            $out->teamid = $teamid;
            $out->page = (int)floor(array_search($teamid, $out->allids, true) / $perpage);
            $out->from = $out->to = (int)array_search($teamid, $out->allids, true) + 1;
            return $out;
        }
        $out->notfound = $teamid > 0;
        $out->page = min(max(0, $page), $pages - 1);
        $out->teams = array_slice($all, $out->page * $perpage, $perpage, true);
        $out->from = $total ? $out->page * $perpage + 1 : 0;
        $out->to = $out->page * $perpage + count($out->teams);
        return $out;
    }


    /**
     * Makes one member of a team a lead, or not (the command line's set and unset).
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team.
     * @param int $userid The member.
     * @param bool $lead True to set the flag, false to remove it.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return int[] The team's leads afterwards.
     * @throws refused When the leads come from a role, the group is not a team or not the caller's, or the user is not in it.
     */
    public static function set_lead(stdClass $contribution, int $groupid, int $userid, bool $lead, ?array $allowed = null): array {
        if ($contribution->leadsource === activity_settings::LEADS_ROLE) {
            throw new refused('err_leads_fromrole');
        }
        if (!isset(self::get_teams($contribution)[$groupid])) {
            throw new refused('err_leads_notateam');
        }
        group_access::require_groups($allowed, $groupid);
        if (!groups_is_member($groupid, $userid)) {
            throw new refused('err_leads_notamember');
        }
        $current = self::get_leads($contribution)[$groupid] ?? [];
        if ($lead) {
            $current[$userid] = $userid;
        } else {
            unset($current[$userid]);
        }
        return self::set_team_leads($contribution, $groupid, array_values($current));
    }

    /**
     * The leads of each team, as stored or taken from the role.
     *
     * @param stdClass $contribution The activity.
     * @return array groupid => [userid => userid]
     */
    public static function get_leads(stdClass $contribution): array {
        global $DB;
        $out = [];
        if ($contribution->leadsource === activity_settings::LEADS_ROLE) {
            if (empty($contribution->leadroleid)) {
                return [];
            }
            $context = context_course::instance((int)$contribution->course);
            [$insql, $params] = $DB->get_in_or_equal($context->get_parent_context_ids(true), SQL_PARAMS_NAMED);
            $params['roleid'] = $contribution->leadroleid;
            $holders = array_flip($DB->get_fieldset_select(
                'role_assignments',
                'userid',
                "roleid = :roleid AND contextid $insql",
                $params
            ));
            foreach (array_keys(self::get_teams($contribution)) as $groupid) {
                foreach (groups_get_members($groupid, 'u.id') as $user) {
                    if (isset($holders[$user->id])) {
                        $out[(int)$groupid][(int)$user->id] = (int)$user->id;
                    }
                }
            }
            return $out;
        }
        foreach ($DB->get_records('contribution_leads', ['contributionid' => $contribution->id], 'groupid, userid') as $flag) {
            $out[(int)$flag->groupid][(int)$flag->userid] = (int)$flag->userid;
        }
        return $out;
    }

    /**
     * Sets the leads of one team by hand. Only members of the team can be leads. Each flag set stores
     * who set it and when, and each flag set or removed fires lead_updated (finding C16).
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team.
     * @param int[] $userids The leads (others lose the flag).
     * @return int[] The leads stored.
     */
    public static function set_team_leads(stdClass $contribution, int $groupid, array $userids): array {
        global $DB, $USER;
        $members = groups_get_members($groupid, 'u.id');
        $wanted = array_values(array_filter(array_map('intval', $userids), fn($id) => isset($members[$id])));
        $current = $DB->get_records_menu(
            'contribution_leads',
            ['contributionid' => $contribution->id, 'groupid' => $groupid],
            '',
            'userid, id'
        );
        $events = [];
        foreach ($current as $userid => $id) {
            if (!in_array((int)$userid, $wanted, true)) {
                $DB->delete_records('contribution_leads', ['id' => $id]);
                $events[] = [(int)$id, (int)$userid, lead_updated::UNSET];
            }
        }
        foreach ($wanted as $userid) {
            if (!isset($current[$userid])) {
                $id = $DB->insert_record('contribution_leads', (object)['contributionid' => $contribution->id,
                    'groupid' => $groupid, 'userid' => $userid, 'usermodified' => (int)$USER->id, 'timemodified' => time()]);
                $events[] = [(int)$id, $userid, lead_updated::SET];
            }
        }
        if ($events) {
            $context = round\round_manager::get_context($contribution);
            foreach ($events as [$id, $userid, $action]) {
                lead_updated::create_for($context, $id, $groupid, $userid, $action)->trigger();
            }
        }
        sort($wanted);
        return $wanted;
    }

    /**
     * Sets the leads of several teams at once (the leads page).
     *
     * @param stdClass $contribution The activity.
     * @param array $leads groupid => int[] userids; teams not listed are left as they are.
     * @param int[]|null $allowed Only these groups may change (a teacher limited to their own groups), or null.
     * @return int The number of leads stored for the listed teams.
     * @throws refused When a listed team is outside the caller's groups; nothing is stored then.
     */
    public static function set_leads(stdClass $contribution, array $leads, ?array $allowed = null): int {
        $teams = self::get_teams($contribution);
        foreach (array_keys($leads) as $groupid) {
            if (isset($teams[(int)$groupid])) {
                // A team outside the caller's groups is refused, before anything is stored (review pass 2, W1).
                group_access::require_groups($allowed, (int)$groupid);
            }
        }
        $count = 0;
        foreach ($leads as $groupid => $userids) {
            if (isset($teams[(int)$groupid])) {
                $count += count(self::set_team_leads($contribution, (int)$groupid, (array)$userids));
            }
        }
        return $count;
    }
}
