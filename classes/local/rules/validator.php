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
 * Checks an allocation before a round opens (Section 7.4). Blocking findings prevent opening.
 *
 * Besides the seven codes of the specification it reports rules that need attention after a
 * restore (disabledrules), rounds without a rule that adds pairs (norules), rules that are not
 * valid any more, for example a group that was deleted (badrule), and teams that rate each other
 * both ways (mutual, D24: blocking unless the round allows it); see docs/DECISIONS.md.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class validator {
    /** @var int Default of the site setting maxratingsperrater (Section 7.4). */
    const MAX_RATINGS_DEFAULT = 25;

    /** @var int How many pairs of teams the "mutual" check names before "and N more". */
    const MUTUAL_NAMED = 5;

    /**
     * Runs every check.
     *
     * @param allocation $allocation The allocation, with its round and membership.
     * @param round_base $type The round's type.
     * @param rule[] $rules The round's rules.
     * @return warning[] Findings, most serious first.
     */
    public static function check(allocation $allocation, round_base $type, array $rules): array {
        $round = $allocation->get_round();
        $membership = $allocation->get_membership();
        $contribution = $membership->get_contribution();
        $warnings = [];

        // Rules.
        if (!array_filter($rules, fn(rule $r) => $r->adds_pairs())) {
            $warnings[] = new warning('norules', warning::BLOCKING);
        }
        $disabled = array_filter($rules, fn(rule $r) => !$r->enabled);
        if ($disabled) {
            $warnings[] = new warning('disabledrules', warning::WARNING, [], [], count($disabled));
        }
        $bad = 0;
        foreach ($rules as $rule) {
            if ($rule->enabled && $rule->validate($type->allows_self(), (int)$contribution->course)) {
                $bad++;
            }
        }
        if ($bad) {
            $warnings[] = new warning('badrule', warning::BLOCKING, [], [], $bad);
        }

        // Membership. Without a team grouping there are no teams (finding C6): the round cannot open.
        if (!$membership->get_groupingid()) {
            $warnings[] = new warning('nogrouping', warning::BLOCKING);
        }
        $multigroup = $membership->get_multigroup();
        if ($multigroup) {
            $warnings[] = new warning('multigroup', warning::BLOCKING, array_keys($multigroup));
        }
        $empty = [];
        $pairsofteam = [];
        foreach ($membership->get_teams() as $team) {
            $size = count($team->members);
            if ($size === 0) {
                $empty[] = $team->id;
            } else if ($size === 2) {
                $pairsofteam[] = $team->id;
            }
        }
        if ($pairsofteam) {
            $warnings[] = new warning('teamoftwo', warning::WARNING, [], $pairsofteam);
        }
        if ($empty) {
            $warnings[] = new warning('emptyteam', warning::INFO, [], $empty);
        }
        // Team members whom the activity's access restrictions keep out take no part (QA-11).
        $restricted = $membership->get_restricted();
        if ($restricted) {
            $warnings[] = new warning(
                'restricted',
                warning::INFO,
                $restricted,
                $membership->get_restricted_teams(),
                count($restricted)
            );
        }

        // Pairs.
        if (!$allocation->count() && array_filter($rules, fn(rule $r) => $r->adds_pairs())) {
            $warnings[] = new warning('nopairs', warning::BLOCKING);
        }
        $raters = $allocation->raters_per_ratee(true);
        $none = [];
        $below = [];
        $alone = [];
        $aloneteams = [];
        $min = self::minimum_raters($round, $type);
        $teams = $membership->get_teams();
        foreach ($membership->get_participants() as $userid => $participant) {
            if (!$type->is_expected_ratee($participant)) {
                continue;
            }
            $n = $raters[$userid] ?? 0;
            if ($n === 0 && $type->rates_own_team() && count($teams[$participant->groupid]->members ?? []) === 1) {
                // A team of one: nobody in the team can rate its member. A named check that does not
                // block, with what the teacher can do (finding C10).
                $alone[] = $userid;
                $aloneteams[] = $participant->groupid;
            } else if ($n === 0) {
                $none[] = $userid;
            } else if ($n < $min) {
                $below[] = $userid;
            }
        }
        if ($none) {
            $level = !empty($round->countsforgrade) ? warning::BLOCKING : warning::WARNING;
            $warnings[] = new warning('noraters', $level, $none);
        }
        if ($alone) {
            $warnings[] = new warning('teamofone', warning::WARNING, $alone, $aloneteams);
        }
        if ($below) {
            $warnings[] = new warning('belowmin', warning::WARNING, $below, [], (object)['count' => count($below), 'min' => $min]);
        }
        // A value below 1 (none can be saved now, audit item #31) gives the shipped limit.
        $configured = (int)get_config('mod_contribution', 'maxratingsperrater');
        $max = $configured > 0 ? $configured : self::MAX_RATINGS_DEFAULT;
        $overloaded = array_keys(array_filter($allocation->ratings_per_rater(), fn($n) => $n > $max));
        if ($overloaded) {
            $warnings[] = new warning('overload', warning::WARNING, $overloaded, [], (object)[
                'count' => count($overloaded), 'max' => $max,
            ]);
        }

        // Teams rating each other both ways (D24): blocking where the round does not allow it, a note where
        // it does, so teachers still see which teams rate each other. Optional pairs count.
        $mutual = self::mutual_pairs($allocation);
        if ($mutual) {
            $level = (int)($round->allowmutual ?? 1) ? warning::INFO : warning::BLOCKING;
            $groupids = array_values(array_unique(array_merge(...$mutual)));
            $warnings[] = new warning('mutual', $level, [], $groupids, self::mutual_a($mutual, $membership));
        }

        $warnings = array_merge($warnings, $type->validate_allocation($allocation));

        $rank = array_flip(warning::LEVELS);
        usort($warnings, fn(warning $a, warning $b) => $rank[$a->level] <=> $rank[$b->level]);
        return $warnings;
    }

    /**
     * The pairs of teams that rate each other both ways in an allocation (D24): a member of team A rates
     * someone in team B and a member of team B rates someone in team A, required or optional pairs alike.
     * Raters outside the teams are left out.
     *
     * @param allocation $allocation The allocation, with its membership.
     * @return array Pairs [team a, team b], a before b in team order, in team order.
     */
    public static function mutual_pairs(allocation $allocation): array {
        $membership = $allocation->get_membership();
        $edges = [];
        foreach ($allocation->get_pairs() as $raterid => $ratees) {
            $from = $membership->team_of((int)$raterid);
            if (!$from) {
                continue;
            }
            foreach ($ratees as $pair) {
                $to = (int)$pair->groupid;
                if ($to && $to !== $from) {
                    $edges[$from][$to] = true;
                }
            }
        }
        $order = array_keys($membership->get_teams());
        $position = array_flip($order);
        $pairs = [];
        foreach ($order as $from) {
            if (!isset($edges[$from])) {
                continue;
            }
            $tos = array_keys($edges[$from]);
            usort($tos, fn($x, $y) => ($position[$x] ?? PHP_INT_MAX) <=> ($position[$y] ?? PHP_INT_MAX));
            foreach ($tos as $to) {
                if (isset($edges[$to][$from]) && $position[$from] < ($position[$to] ?? PHP_INT_MAX)) {
                    $pairs[] = [(int)$from, (int)$to];
                }
            }
        }
        return $pairs;
    }

    /**
     * The values of the "mutual" message: how many pairs of teams, and the first of them by name.
     *
     * @param array $pairs From mutual_pairs().
     * @param membership $membership The membership, for team names.
     * @return \stdClass {count, pairs}
     */
    public static function mutual_a(array $pairs, membership $membership): \stdClass {
        $named = [];
        foreach (array_slice($pairs, 0, self::MUTUAL_NAMED) as [$a, $b]) {
            $named[] = get_string('mutualpair', 'mod_contribution', (object)['a' => $membership->team_name($a),
                'b' => $membership->team_name($b)]);
        }
        $more = count($pairs) - count($named);
        return (object)[
            'count' => count($pairs),
            'pairs' => implode('; ', $named) . ($more > 0 ? ' ' . get_string('mutualmore', 'mod_contribution', $more) : ''),
        ];
    }

    /**
     * The minimum number of raters that applies to a round: the lower of the participation policy's
     * minimum and the number of raters the type's default rules give a person (self and lead rounds:
     * one), so the policy cannot ask for more than the round type can give (finding C10).
     *
     * @param \stdClass $round The round.
     * @param round_base $type Its type.
     * @return int
     */
    public static function minimum_raters(\stdClass $round, round_base $type): int {
        $min = (int)($round->minraters ?? 0);
        $typemin = $type->default_raters();
        return $typemin === null ? $min : min($min, $typemin);
    }
}
