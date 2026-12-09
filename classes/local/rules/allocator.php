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

use mod_contribution\local\round\round_base;

/**
 * Turns rules and membership into rater to person-rated pairs (Section 7.2).
 *
 * 1. Every enabled must and may row gives candidate pairs; may-only pairs are optional.
 * 2. Every pair a cannot row matches is removed: cannot always wins.
 * 3. A rater never rates themselves, except in a round type that allows it (self); this cannot
 *    be switched off.
 * 4. Scopes choose teams: randomn gives each rater team the N teams that follow it in a permutation
 *    of the teams seeded with the round id, so every team is rated by exactly N teams where the
 *    numbers allow; roundrobin gives the next team in team order; paired splits the teams into fixed
 *    pairs in team order (a triad when the count is odd). Team order is natural order by name, worked
 *    out in PHP, and frozen in the snapshot when a round opens. All members of a team get the same
 *    teams; raters outside the teams get every candidate (randomn: the least-chosen N).
 *
 * Aliases and display order are given when the round opens (alias_manager); storage and freezing are
 * the round's lifecycle.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allocator {
    /** @var membership The round's membership. */
    protected $membership;
    /** @var round_base The round's type. */
    protected $type;
    /** @var set_resolver Resolves rule sets. */
    protected $resolver;
    /** @var int The seed of randomn. */
    protected $seed;
    /** @var array|null groupid => position in team order, worked out once. */
    protected $positions = null;
    /** @var int[]|null The teams in the seeded order of randomn, worked out once. */
    protected $permuted = null;
    /** @var array|null groupid => place in that order. */
    protected $places = null;

    /**
     * Sets up the allocator for a round.
     *
     * @param membership $membership The round's membership (its round gives the seed).
     * @param round_base $type The round's type.
     * @param int|null $seed The seed for randomn; the round id when null.
     */
    public function __construct(membership $membership, round_base $type, ?int $seed = null) {
        $this->membership = $membership;
        $this->type = $type;
        $this->resolver = new set_resolver($membership);
        $this->seed = $seed ?? (int)$membership->get_round()->id;
    }

    /**
     * Makes the pairs.
     *
     * @param rule[] $rules The round's rules, in order; disabled rows are skipped.
     * @return allocation
     */
    public function allocate(array $rules): allocation {
        $allocation = new allocation($this->membership->get_round(), $this->membership);

        foreach ($rules as $rule) {
            if (!$rule->adds_pairs()) {
                continue;
            }
            $loads = array_fill_keys(array_keys($this->membership->get_teams()), 0);
            $selections = [];
            $optional = $rule->effect === rule::MAY;
            foreach ($this->resolver->raters($rule) as $raterid) {
                if ($rule->scope !== 'all') {
                    // A scope chooses teams: the rater team's teams are worked out once, from the teams of
                    // the candidates, and only then are the people of the chosen teams listed, so a course
                    // of a thousand teams never lists everyone else for every rater (Section 18.6).
                    $ownteam = $this->membership->team_of($raterid);
                    $key = $ownteam ? 't' . $ownteam : 'u' . $raterid;
                    if (!isset($selections[$key])) {
                        $teams = $this->resolver->ratee_teams($rule, $raterid);
                        $chosen = $teams ? array_keys($this->select_teams($rule, $ownteam, $teams, $loads)) : [];
                        // In team order, so each rater's list is in the same order as without a scope.
                        usort($chosen, fn($a, $b) => $this->membership->get_team_position($a)
                            <=> $this->membership->get_team_position($b));
                        $selections[$key] = $chosen;
                    }
                    $candidates = $this->resolver->ratees_in_teams($rule, $raterid, $selections[$key]);
                } else {
                    $candidates = $this->resolver->ratees($rule, $raterid);
                }
                foreach ($candidates as $rateeid => $groupid) {
                    $allocation->add($raterid, $rateeid, $groupid, $optional);
                }
            }
        }

        foreach ($rules as $rule) {
            if (!$rule->enabled || $rule->effect !== rule::CANNOT) {
                continue;
            }
            foreach ($this->resolver->raters($rule) as $raterid) {
                foreach (array_keys($this->resolver->ratees($rule, $raterid)) as $rateeid) {
                    $allocation->remove($raterid, $rateeid);
                }
            }
        }

        if (!$this->type->allows_self()) {
            foreach ($allocation->get_raters() as $raterid) {
                $allocation->remove($raterid, $raterid);
            }
        }
        return $allocation;
    }

    /**
     * Chooses the teams a rater team rates under a scope.
     *
     * @param rule $rule The rule (scope and N).
     * @param int $ownteam The rater's team, 0 for a rater outside the teams.
     * @param int[] $candidateteams Teams of the candidate people.
     * @param array $loads groupid => times chosen so far under this rule; updated.
     * @return array groupid => true
     */
    protected function select_teams(rule $rule, int $ownteam, array $candidateteams, array &$loads): array {
        $order = array_keys($this->membership->get_teams());
        $position = $this->positions ??= array_flip($order);
        // The candidates in team order: the team order filtered, rather than a sort for every rater team.
        $candidateteams = array_keys(array_intersect_key($position, array_flip($candidateteams)));
        if (!$candidateteams) {
            return [];
        }
        if (!$ownteam && $rule->scope !== 'randomn') {
            // Round robin and pairs are defined between teams; a rater outside the teams rates all candidates.
            return array_fill_keys($candidateteams, true);
        }

        switch ($rule->scope) {
            case 'randomn':
                // A seeded permutation of the teams; a rater team rates the N teams that follow it in
                // the permutation, wrapping round, so with every team rating N others every team is
                // rated by exactly N teams (finding C9). Raters outside the teams take the least-chosen
                // teams, in permutation order. The permutation is worked out once per allocation.
                $permutation = $this->permuted ??= $this->permutation($order);
                $place = $this->places ??= array_flip($permutation);
                if ($ownteam && isset($place[$ownteam])) {
                    // The teams that follow the rater's team, wrapping round: the permutation rotated.
                    $start = $place[$ownteam];
                    $following = array_merge(array_slice($permutation, $start + 1), array_slice($permutation, 0, $start));
                    $candidateteams = array_keys(array_intersect_key(array_flip($following), array_flip($candidateteams)));
                } else {
                    usort($candidateteams, fn($a, $b) => [$loads[$a] ?? 0, $place[$a]] <=> [$loads[$b] ?? 0, $place[$b]]);
                }
                $candidateteams = array_values(array_filter($candidateteams, fn($g) => $g !== $ownteam));
                $chosen = array_slice($candidateteams, 0, max(1, (int)$rule->scopen));
                foreach ($chosen as $groupid) {
                    $loads[$groupid] = ($loads[$groupid] ?? 0) + 1;
                }
                return array_fill_keys($chosen, true);

            case 'roundrobin':
                $count = count($order);
                $start = $position[$ownteam] ?? -1;
                for ($step = 1; $step <= $count; $step++) {
                    $next = $order[($start + $step + $count) % $count];
                    if ($next !== $ownteam && in_array($next, $candidateteams, true)) {
                        return [$next => true];
                    }
                }
                return [];

            case 'paired':
                $block = self::pair_block($order, $ownteam);
                return array_fill_keys(array_values(array_intersect($candidateteams, $block)), true);

            default:
                return array_fill_keys($candidateteams, true);
        }
    }

    /**
     * The seeded order of the teams used by "N random teams": each team gets a key worked out from the
     * seed and its own position in the team order, and the teams are sorted by key. A team's place
     * relative to the others therefore never depends on which other teams are present, so moving,
     * emptying or adding a team after opening changes nobody else's teams (review pass 2, W4). Positions
     * come from natural order by name, so the same seed gives the same pairs on every database.
     *
     * @param int[] $order All teams, in team order.
     * @return int[] The teams, permuted.
     */
    protected function permutation(array $order): array {
        $keys = [];
        foreach ($order as $groupid) {
            $position = $this->membership->get_team_position($groupid);
            $keys[$groupid] = crc32('mod_contribution:randomn:' . $this->seed . ':' . $position);
        }
        usort($order, fn($a, $b) => [$keys[$a], $a] <=> [$keys[$b], $b]);
        return $order;
    }

    /**
     * The teams paired with a team: teams in order split into pairs, the last three forming a triad
     * when the number of teams is odd.
     *
     * @param int[] $order All teams, in order.
     * @param int $team The team.
     * @return int[] The other teams of its pair or triad; empty when it has none.
     */
    public static function pair_block(array $order, int $team): array {
        $count = count($order);
        $index = array_search($team, $order, true);
        if ($index === false || $count < 2) {
            return [];
        }
        $start = intdiv($index, 2) * 2;
        $size = 2;
        if ($count % 2 === 1 && $start >= $count - 3) {
            // The last three teams form a triad.
            $start = $count - 3;
            $size = 3;
        }
        $block = array_slice($order, $start, $size);
        return array_values(array_diff($block, [$team]));
    }
}
