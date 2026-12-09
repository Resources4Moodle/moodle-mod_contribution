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

namespace mod_contribution\local\rules;

use context_course;
use context_module;
use stdClass;

/**
 * Who takes part in a round: its teams, their members and leads (Sections 6.3 and 7.1).
 *
 * The teams are the participation groups of the round's grouping (the round's own, or else the
 * activity's team grouping; with none chosen there are no teams). A participant is a member of a team who holds
 * mod/contribution:rate in the activity, has an active enrolment and is not kept out of the activity by its access
 * restrictions by group, grouping or profile (QA-11; the others are named by get_restricted()). A participant in
 * two teams of the grouping belongs to the primary team the teacher chose; until then they are listed as unresolved
 * and left out. Before a round opens, membership is read from the course's groups; once it is open,
 * from the round's snapshot.
 *
 * Every lookup is one query (members of all teams, the eligible users, the leads), so a large course
 * costs a handful of queries, not one per user (Section 18.6).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class membership {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var stdClass The round. */
    protected $round;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The grouping that holds the teams (0: all groups). */
    protected $groupingid;
    /** @var stdClass[] groupid => {id, name, members: [userid => userid]}, in team order. */
    protected $teams = [];
    /** @var stdClass[] userid => {userid, groupid, islead}, in team order. */
    protected $participants = [];
    /** @var array userid => groupid[] for members of two or more teams without a primary team. */
    protected $multigroup = [];
    /** @var array userid => true for users who may rate in this activity. */
    protected $eligible = [];
    /** @var array userid => true for users with the capability whom the activity's access restrictions keep out. */
    protected $excluded = [];
    /** @var array userid => groupid[] for the teams' members among $excluded (QA-11). */
    protected $restricted = [];
    /** @var array Cache: groupid => [userid => userid]. */
    protected $groupcache = [];
    /** @var array Cache: groupingid => [userid => userid]. */
    protected $groupingcache = [];
    /** @var array Cache: roleid => [userid => userid]. */
    protected $rolecache = [];
    /** @var array Cache: userid => full name. */
    protected $namecache = [];
    /** @var bool True when read from the snapshot. */
    protected $fromsnapshot = false;
    /** @var int[] groupid => the team's position in the team order (frozen in the snapshot once open). */
    protected $positions = [];

    /**
     * Sets up an empty membership for a round.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     */
    protected function __construct(stdClass $contribution, stdClass $round, context_module $context) {
        $this->contribution = $contribution;
        $this->round = $round;
        $this->context = $context;
        $this->groupingid = self::grouping_of($contribution, $round);
    }

    /**
     * Membership as the course's groups stand now.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @return self
     */
    public static function current(stdClass $contribution, stdClass $round, context_module $context): self {
        $membership = new self($contribution, $round, $context);
        $membership->load_current();
        return $membership;
    }

    /**
     * Membership as frozen in the round's snapshot when it opened.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @return self
     */
    public static function from_snapshot(stdClass $contribution, stdClass $round, context_module $context): self {
        $membership = new self($contribution, $round, $context);
        $membership->load_snapshot();
        return $membership;
    }

    /**
     * The grouping whose groups are a round's teams.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @return int The grouping id, 0 for all groups of the course.
     */
    public static function grouping_of(stdClass $contribution, stdClass $round): int {
        return !empty($round->groupingid) ? (int)$round->groupingid : (int)$contribution->teamgrouping;
    }

    /**
     * The teams of a grouping: its participation groups only (finding C6), in natural order by name
     * ("Team 2" before "Team 10"), then by id. The order is worked out in PHP, so it is the same on
     * every database (finding C9). No grouping (0, "not chosen") gives no teams.
     *
     * @param int $courseid The course.
     * @param int $groupingid The grouping.
     * @return stdClass[] groupid => group record (id, name)
     */
    public static function teams_of_grouping(int $courseid, int $groupingid): array {
        if (!$groupingid) {
            return [];
        }
        $groups = groups_get_all_groups($courseid, 0, $groupingid, 'g.id, g.name, g.participation', false, true);
        uasort($groups, fn($a, $b) => strnatcasecmp((string)$a->name, (string)$b->name) ?: (int)$a->id <=> (int)$b->id);
        return $groups;
    }

    /**
     * Saves the primary team of people who are in two or more teams of a grouping (Section 6.3).
     *
     * @param stdClass $contribution The activity.
     * @param int $groupingid The grouping (0 for all groups).
     * @param array $choices userid => groupid
     * @return void
     */
    public static function set_primary_teams(stdClass $contribution, int $groupingid, array $choices): void {
        global $DB, $USER;
        foreach ($choices as $userid => $groupid) {
            $key = ['contributionid' => $contribution->id, 'groupingid' => $groupingid, 'userid' => (int)$userid];
            $record = (object)($key + ['groupid' => (int)$groupid, 'usermodified' => $USER->id, 'timemodified' => time()]);
            if ($id = $DB->get_field('contribution_primaryteam', 'id', $key)) {
                $record->id = $id;
                $DB->update_record('contribution_primaryteam', $record);
            } else {
                $DB->insert_record('contribution_primaryteam', $record);
            }
        }
    }

    /**
     * Chooses the primary team of one person who is in two or more teams of a round's grouping, for
     * every round of the activity with that grouping (the allocation page's choice, and the command
     * line's).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round whose preview shows the person.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @param int $groupid One of their teams.
     * @param int[]|null $allowed The caller's groups when limited to them (the team chosen must be one), or null.
     * @return void
     * @throws \mod_contribution\local\refused When the person is not in two teams, or the group is not one of them
     *     or not the caller's.
     */
    public static function choose_primary_team(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid,
        int $groupid,
        ?array $allowed = null
    ): void {
        $membership = self::current($contribution, $round, $context);
        $choices = $membership->get_multigroup()[$userid] ?? null;
        if ($choices === null || !in_array($groupid, $choices, true)) {
            throw new \mod_contribution\local\refused('err_primaryteam');
        }
        \mod_contribution\local\group_access::require_groups($allowed, $groupid);
        self::set_primary_teams($contribution, $membership->get_groupingid(), [$userid => $groupid]);
    }

    /**
     * The people who are in two or more teams without a primary team, with the teams they can choose
     * from (limited to the caller's groups when they are; a person with no such team is left out).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return stdClass[] userid => {name, teams: [groupid => team name]}
     */
    public static function primary_team_choices(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        ?array $allowed = null
    ): array {
        $membership = self::current($contribution, $round, $context);
        $multigroup = $membership->get_multigroup();
        $names = $membership->get_names(array_keys($multigroup));
        $mine = $allowed === null ? null : array_flip(array_map('intval', $allowed));
        $out = [];
        foreach ($multigroup as $userid => $groupids) {
            $teams = [];
            foreach ($groupids as $groupid) {
                if ($mine === null || isset($mine[$groupid])) {
                    $teams[$groupid] = $membership->team_name($groupid);
                }
            }
            if ($teams) {
                $out[$userid] = (object)['name' => $names[$userid], 'teams' => $teams];
            }
        }
        return $out;
    }

    /**
     * Reads teams, members and leads from the course's groups.
     *
     * @return void
     */
    protected function load_current(): void {
        global $DB;

        $groups = self::teams_of_grouping((int)$this->contribution->course, $this->groupingid);
        $this->positions = array_flip(array_map('intval', array_keys($groups)));
        foreach ($groups as $group) {
            $this->teams[(int)$group->id] = (object)[
                'id' => (int)$group->id,
                'name' => format_string($group->name, true, ['context' => $this->context]),
                'members' => [],
            ];
        }
        $this->eligible = $this->load_eligible();

        $memberof = [];
        if ($this->teams) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($this->teams), SQL_PARAMS_NAMED);
            $fields = 'id, groupid, userid';
            $rows = $DB->get_recordset_select('groups_members', "groupid $insql", $params, 'userid, groupid', $fields);
            foreach ($rows as $row) {
                if (isset($this->eligible[(int)$row->userid])) {
                    $memberof[(int)$row->userid][(int)$row->groupid] = (int)$row->groupid;
                } else if (isset($this->excluded[(int)$row->userid])) {
                    $this->restricted[(int)$row->userid][] = (int)$row->groupid;
                }
            }
            $rows->close();
            ksort($this->restricted);
        }

        $primary = $DB->get_records_menu(
            'contribution_primaryteam',
            ['contributionid' => $this->contribution->id, 'groupingid' => $this->groupingid],
            '',
            'userid, groupid'
        );
        $teamorder = array_flip(array_keys($this->teams));
        foreach ($memberof as $userid => $groupids) {
            if (count($groupids) > 1) {
                $chosen = (int)($primary[$userid] ?? 0);
                if (!isset($groupids[$chosen])) {
                    $ordered = array_values($groupids);
                    usort($ordered, fn($a, $b) => $teamorder[$a] <=> $teamorder[$b]);
                    $this->multigroup[$userid] = $ordered;
                    continue;
                }
                $groupid = $chosen;
            } else {
                $groupid = reset($groupids);
            }
            $this->teams[$groupid]->members[$userid] = $userid;
        }

        $leads = $this->load_leads();
        foreach ($this->teams as $team) {
            ksort($team->members);
            foreach ($team->members as $userid) {
                $this->participants[$userid] = (object)[
                    'userid' => $userid,
                    'groupid' => $team->id,
                    'islead' => isset($leads[$team->id][$userid]),
                ];
            }
        }
    }

    /**
     * Reads teams, members and leads from the round's snapshot.
     *
     * @return void
     */
    protected function load_snapshot(): void {
        global $DB;

        $this->fromsnapshot = true;
        [$insql, $params] = $DB->get_in_or_equal(['active', 'latejoin'], SQL_PARAMS_NAMED);
        $params['roundid'] = $this->round->id;
        $rows = $DB->get_records_select('contribution_snapshot', "roundid = :roundid AND state $insql", $params, 'groupid, userid');
        // Teams in the order frozen when the round opened (finding C9), whatever their names are now.
        $order = [];
        foreach ($rows as $row) {
            if ((int)$row->groupid) {
                $order[(int)$row->groupid] = min($order[(int)$row->groupid] ?? PHP_INT_MAX, (int)$row->teamorder);
            }
        }
        uksort($order, fn($a, $b) => [$order[$a], $a] <=> [$order[$b], $b]);
        $this->positions = $order;
        $groupids = array_keys($order);
        $names = $groupids ? $DB->get_records_list('groups', 'id', $groupids, '', 'id, name') : [];
        foreach ($groupids as $groupid) {
            $name = isset($names[$groupid]) ? format_string($names[$groupid]->name, true, ['context' => $this->context])
                : get_string('deletedteam', 'mod_contribution', $groupid);
            $this->teams[$groupid] = (object)['id' => $groupid, 'name' => $name, 'members' => []];
        }
        $byuser = [];
        foreach ($rows as $row) {
            $this->eligible[(int)$row->userid] = true;
            if ((int)$row->groupid) {
                $this->teams[(int)$row->groupid]->members[(int)$row->userid] = (int)$row->userid;
                $byuser[(int)$row->userid] = $row;
            }
        }
        foreach ($this->teams as $team) {
            ksort($team->members);
            foreach ($team->members as $userid) {
                $this->participants[$userid] = (object)['userid' => $userid, 'groupid' => $team->id,
                    'islead' => !empty($byuser[$userid]->islead), 'state' => $byuser[$userid]->state];
            }
        }
    }

    /**
     * Users who may rate in this activity: mod/contribution:rate and an active enrolment, and not kept out of the
     * activity by its access restrictions (QA-11). Core's filter of lists of users applies only the restrictions that
     * concern who someone is (group, grouping, profile), never dates, grades or completion, and keeps people who may
     * ignore restrictions, as mod_assign leaves such people out of its participants. Those the filter leaves out are
     * kept in $excluded, so the teams' members among them can be named (get_restricted()).
     *
     * @return array userid => true
     */
    protected function load_eligible(): array {
        $users = get_enrolled_users($this->context, 'mod/contribution:rate', 0, 'u.id', null, 0, 0, true);
        $kept = $users;
        // An activity being added is not yet on the course page: it has no restrictions to apply yet.
        $cm = $users ? (get_fast_modinfo((int)$this->contribution->course)->get_cms()[(int)$this->context->instanceid] ?? null)
            : null;
        if ($cm) {
            $kept = (new \core_availability\info_module($cm))->filter_user_list($users);
        }
        $this->excluded = array_fill_keys(array_map('intval', array_keys(array_diff_key($users, $kept))), true);
        return array_fill_keys(array_map('intval', array_keys($kept)), true);
    }

    /**
     * The members of the teams who hold mod/contribution:rate but whom only the activity's access restrictions keep
     * out (QA-11): they take no part, are neither raters nor rated. Empty for a round read from its snapshot.
     *
     * @return int[]
     */
    public function get_restricted(): array {
        return array_keys($this->restricted);
    }

    /**
     * The teams of the members get_restricted() names.
     *
     * @return int[]
     */
    public function get_restricted_teams(): array {
        $teams = [];
        foreach ($this->restricted as $groupids) {
            foreach ($groupids as $groupid) {
                $teams[$groupid] = $groupid;
            }
        }
        return array_values($teams);
    }

    /**
     * The lead flags that apply: the activity's own flags, or the holders of the lead role.
     *
     * @return array groupid => [userid => true]
     */
    protected function load_leads(): array {
        global $DB;

        $leads = [];
        if ($this->contribution->leadsource === 'role') {
            if (empty($this->contribution->leadroleid)) {
                return [];
            }
            $holders = $this->role_users((int)$this->contribution->leadroleid);
            foreach ($this->teams as $team) {
                foreach ($team->members as $userid) {
                    if (isset($holders[$userid])) {
                        $leads[$team->id][$userid] = true;
                    }
                }
            }
            return $leads;
        }
        foreach ($DB->get_records('contribution_leads', ['contributionid' => $this->contribution->id]) as $flag) {
            $leads[(int)$flag->groupid][(int)$flag->userid] = true;
        }
        return $leads;
    }

    /**
     * The round.
     *
     * @return stdClass
     */
    public function get_round(): stdClass {
        return $this->round;
    }

    /**
     * The activity.
     *
     * @return stdClass
     */
    public function get_contribution(): stdClass {
        return $this->contribution;
    }

    /**
     * The grouping that holds the teams.
     *
     * @return int 0 for all groups of the course.
     */
    public function get_groupingid(): int {
        return $this->groupingid;
    }

    /**
     * Whether this membership was read from the snapshot.
     *
     * @return bool
     */
    public function is_snapshot(): bool {
        return $this->fromsnapshot;
    }

    /**
     * The teams, in order: natural order by name before opening, the frozen order after.
     *
     * @return stdClass[] groupid => {id, name, members}
     */
    public function get_teams(): array {
        return $this->teams;
    }

    /**
     * A team's position in the team order: its place in natural order before the round opens, the
     * place frozen in the snapshot after. Positions of other teams never change when a team is added
     * or emptied, which keeps "N random teams" stable (review pass 2, W4).
     *
     * @param int $groupid The team.
     * @return int The position, or -1 for a group that is not a team.
     */
    public function get_team_position(int $groupid): int {
        return $this->positions[$groupid] ?? -1;
    }

    /**
     * The participants, in team order.
     *
     * @return stdClass[] userid => {userid, groupid, islead}
     */
    public function get_participants(): array {
        return $this->participants;
    }

    /**
     * Whether a user takes part in the round as a team member.
     *
     * @param int $userid The user.
     * @return bool
     */
    public function is_participant(int $userid): bool {
        return isset($this->participants[$userid]);
    }

    /**
     * The team of a participant.
     *
     * @param int $userid The user.
     * @return int The group id, 0 when the user is in no team.
     */
    public function team_of(int $userid): int {
        return isset($this->participants[$userid]) ? $this->participants[$userid]->groupid : 0;
    }

    /**
     * Whether a participant is a lead of their team.
     *
     * @param int $userid The user.
     * @return bool
     */
    public function is_lead(int $userid): bool {
        return !empty($this->participants[$userid]->islead);
    }

    /**
     * Members of two or more teams who have no primary team yet (Section 6.3).
     *
     * @return array userid => groupid[] (the teams, in order)
     */
    public function get_multigroup(): array {
        return $this->multigroup;
    }

    /**
     * Whether a user may rate in this activity (capability and active enrolment).
     *
     * @param int $userid The user.
     * @return bool
     */
    public function can_rate(int $userid): bool {
        return isset($this->eligible[$userid]);
    }

    /**
     * Users who may rate and are members of a group (any group of the course).
     *
     * @param int $groupid The group.
     * @return array userid => userid
     */
    public function group_members(int $groupid): array {
        global $DB;
        if (!isset($this->groupcache[$groupid])) {
            $this->groupcache[$groupid] = [];
            foreach ($DB->get_fieldset_select('groups_members', 'userid', 'groupid = ?', [$groupid]) as $userid) {
                if (isset($this->eligible[(int)$userid])) {
                    $this->groupcache[$groupid][(int)$userid] = (int)$userid;
                }
            }
            ksort($this->groupcache[$groupid]);
        }
        return $this->groupcache[$groupid];
    }

    /**
     * Users who may rate and are members of any group in a grouping.
     *
     * @param int $groupingid The grouping.
     * @return array userid => userid
     */
    public function grouping_members(int $groupingid): array {
        global $DB;
        if (!isset($this->groupingcache[$groupingid])) {
            $this->groupingcache[$groupingid] = [];
            $sql = 'SELECT DISTINCT gm.userid
                      FROM {groups_members} gm
                      JOIN {groupings_groups} gg ON gg.groupid = gm.groupid
                     WHERE gg.groupingid = ?';
            foreach ($DB->get_fieldset_sql($sql, [$groupingid]) as $userid) {
                if (isset($this->eligible[(int)$userid])) {
                    $this->groupingcache[$groupingid][(int)$userid] = (int)$userid;
                }
            }
            ksort($this->groupingcache[$groupingid]);
        }
        return $this->groupingcache[$groupingid];
    }

    /**
     * Users with a role in the course (assigned in the course or above it).
     *
     * @param int $roleid The role.
     * @return array userid => userid
     */
    public function role_users(int $roleid): array {
        global $DB;
        if (!isset($this->rolecache[$roleid])) {
            $this->rolecache[$roleid] = [];
            $coursecontext = context_course::instance((int)$this->contribution->course);
            [$insql, $params] = $DB->get_in_or_equal($coursecontext->get_parent_context_ids(true), SQL_PARAMS_NAMED);
            $params['roleid'] = $roleid;
            $select = "roleid = :roleid AND contextid $insql";
            $userids = $DB->get_fieldset_select('role_assignments', 'DISTINCT userid', $select, $params);
            foreach ($userids as $userid) {
                $this->rolecache[$roleid][(int)$userid] = (int)$userid;
            }
            ksort($this->rolecache[$roleid]);
        }
        return $this->rolecache[$roleid];
    }

    /**
     * Full names of users, for display.
     *
     * @param int[] $userids The users.
     * @return array userid => full name
     */
    public function get_names(array $userids): array {
        global $DB;
        $missing = array_diff(array_map('intval', $userids), array_keys($this->namecache));
        if ($missing) {
            $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
            foreach ($DB->get_records_list('user', 'id', $missing, '', $fields) as $user) {
                $this->namecache[(int)$user->id] = fullname($user);
            }
        }
        $out = [];
        foreach ($userids as $userid) {
            $out[(int)$userid] = $this->namecache[(int)$userid] ?? get_string('unknownuser', 'mod_contribution', (int)$userid);
        }
        return $out;
    }

    /**
     * The name of a team.
     *
     * @param int $groupid The group.
     * @return string
     */
    public function team_name(int $groupid): string {
        global $DB;
        if (isset($this->teams[$groupid])) {
            return $this->teams[$groupid]->name;
        }
        $name = $groupid ? $DB->get_field('groups', 'name', ['id' => $groupid]) : false;
        if ($name === false) {
            return get_string('noteam', 'mod_contribution');
        }
        return format_string($name, true, ['context' => $this->context]);
    }
}
