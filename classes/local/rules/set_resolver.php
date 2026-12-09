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

/**
 * Turns a rule's set types into users, against a round's membership (Section 7.1).
 *
 * Raters must be able to rate in the activity; they may come from outside the teams (a review panel
 * named by a group, grouping or role). People rated are always team participants, since only they
 * receive a contribution grade. Sets relative to the rater (own team, other teams, self) are worked
 * out per rater and cached per team.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_resolver {
    /** @var membership The round's membership. */
    protected $membership;

    /** @var array Cache of person-rated sets: key => [userid => groupid]. */
    protected $cache = [];

    /**
     * Sets up the resolver.
     *
     * @param membership $membership The round's membership.
     */
    public function __construct(membership $membership) {
        $this->membership = $membership;
    }

    /**
     * The raters a rule names.
     *
     * @param rule $rule The rule.
     * @return array userid => userid, in team order, then others by id.
     */
    public function raters(rule $rule): array {
        $m = $this->membership;
        $participants = $m->get_participants();
        switch ($rule->ratersettype) {
            case 'all':
                $ids = array_keys($participants);
                break;
            case 'lead':
                $ids = array_keys(array_filter($participants, fn($p) => $p->islead));
                break;
            case 'nonlead':
                $ids = array_keys(array_filter($participants, fn($p) => !$p->islead));
                break;
            case 'group':
                $ids = array_keys($m->group_members((int)$rule->raterparam));
                break;
            case 'grouping':
                $ids = array_keys($m->grouping_members((int)$rule->raterparam));
                break;
            case 'role':
                $ids = array_values(array_filter(array_keys($m->role_users((int)$rule->raterparam)), [$m, 'can_rate']));
                break;
            default:
                $ids = [];
        }
        // Team members first, in team order; then raters from outside the teams.
        $inteams = array_values(array_intersect(array_keys($participants), $ids));
        $outside = array_diff($ids, $inteams);
        sort($outside);
        $ordered = array_merge($inteams, $outside);
        return array_combine($ordered, $ordered) ?: [];
    }

    /**
     * The people a rater is to rate under a rule (before scope, cannot rows and the self rule).
     *
     * @param rule $rule The rule.
     * @param int $raterid The rater.
     * @return array userid => groupid (the person's team)
     */
    public function ratees(rule $rule, int $raterid): array {
        $m = $this->membership;
        $team = $m->team_of($raterid);
        switch ($rule->rateesettype) {
            case 'self':
                return $m->is_participant($raterid) ? [$raterid => $team] : [];
            case 'samegroup':
                return $team ? $this->cached('team:' . $team, fn() => $this->team_members($team)) : [];
            case 'othergroups_grouping':
                return $this->cached('others:' . $team, function () use ($team) {
                    $out = [];
                    foreach ($this->membership->get_participants() as $userid => $p) {
                        if ($p->groupid !== $team) {
                            $out[$userid] = $p->groupid;
                        }
                    }
                    return $out;
                });
            case 'all':
                return $this->cached('all', fn() => $this->participants_in(null));
            case 'lead':
            case 'nonlead':
                $lead = $rule->rateesettype === 'lead';
                return $this->cached($rule->rateesettype, function () use ($lead) {
                    $out = [];
                    foreach ($this->membership->get_participants() as $userid => $p) {
                        if ($p->islead === $lead) {
                            $out[$userid] = $p->groupid;
                        }
                    }
                    return $out;
                });
            case 'group':
                $param = (int)$rule->rateeparam;
                return $this->cached('group:' . $param, fn() => $this->participants_in($m->group_members($param)));
            case 'grouping':
                $param = (int)$rule->rateeparam;
                return $this->cached('grouping:' . $param, fn() => $this->participants_in($m->grouping_members($param)));
            case 'role':
                $param = (int)$rule->rateeparam;
                return $this->cached('role:' . $param, fn() => $this->participants_in($m->role_users($param)));
            default:
                return [];
        }
    }

    /**
     * The teams of the people a rater is to rate under a rule: what a scope chooses from. For sets made
     * of whole teams (everyone, the other teams) the teams are read without listing their people.
     *
     * @param rule $rule The rule.
     * @param int $raterid The rater.
     * @return int[] Team ids.
     */
    public function ratee_teams(rule $rule, int $raterid): array {
        if (in_array($rule->rateesettype, ['all', 'othergroups_grouping'], true)) {
            $own = $this->membership->team_of($raterid);
            $out = [];
            foreach ($this->membership->get_teams() as $groupid => $team) {
                if ($team->members && ($rule->rateesettype === 'all' || (int)$groupid !== $own)) {
                    $out[] = (int)$groupid;
                }
            }
            return $out;
        }
        return array_values(array_unique(array_values($this->ratees($rule, $raterid))));
    }

    /**
     * The people a rater is to rate under a rule, among the members of some teams.
     *
     * @param rule $rule The rule.
     * @param int $raterid The rater.
     * @param int[] $teams The teams, in the order the people are wanted.
     * @return array userid => groupid
     */
    public function ratees_in_teams(rule $rule, int $raterid, array $teams): array {
        if (!$teams) {
            return [];
        }
        if (in_array($rule->rateesettype, ['all', 'othergroups_grouping'], true)) {
            $own = $this->membership->team_of($raterid);
            $out = [];
            foreach ($teams as $groupid) {
                if ($rule->rateesettype !== 'othergroups_grouping' || (int)$groupid !== $own) {
                    $out += $this->team_members((int)$groupid);
                }
            }
            return $out;
        }
        $wanted = array_flip(array_map('intval', $teams));
        return array_filter($this->ratees($rule, $raterid), fn($groupid) => isset($wanted[(int)$groupid]));
    }

    /**
     * Reads a set from the cache, building it once.
     *
     * @param string $key The cache key.
     * @param callable $builder Builds the set.
     * @return array userid => groupid
     */
    protected function cached(string $key, callable $builder): array {
        if (!array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $builder();
        }
        return $this->cache[$key];
    }

    /**
     * The participants of one team.
     *
     * @param int $groupid The team.
     * @return array userid => groupid
     */
    protected function team_members(int $groupid): array {
        $team = $this->membership->get_teams()[$groupid] ?? null;
        return $team ? array_fill_keys(array_values($team->members), $groupid) : [];
    }

    /**
     * The participants among some users (all participants when null).
     *
     * @param array|null $users userid => userid, or null.
     * @return array userid => groupid
     */
    protected function participants_in(?array $users): array {
        $out = [];
        foreach ($this->membership->get_participants() as $userid => $p) {
            if ($users === null || isset($users[$userid])) {
                $out[$userid] = $p->groupid;
            }
        }
        return $out;
    }
}
