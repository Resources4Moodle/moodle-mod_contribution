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

namespace mod_contribution\local\integrity\check;

use mod_contribution\local\integrity\agreement;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\team_matrix;
use stdClass;

/**
 * Favour edges (SPEC 23.7, the owner's E5: "The student who puts similar or close marks for friends have to be
 * addressed", R103-B-48 to R103-B-51): a rater who put a person far above the other raters' view of that person, in the
 * ranking method's own unit (equal shares for points, steps for a scale, places for an order), and singled that person
 * out in their own list. The analysis is agreement::card(): the other raters' view leaves each list over its own people
 * (an agreed order is not favour, R103-B-22); the contributions that reproduce the other lists best (fitted()) for
 * points and scales, the order their pairwise votes give (voted()) for orders; at least two other raters behind every
 * edge; the edges' own ratings left out of everyone else's view (so a mutual pair does not make the honest members look
 * like one, A-2).
 *
 * An edge is one way a warning; both ways between two people (mutual favour), on one card or across the cards of a
 * round rated across teams (two teams that review each other), is high. Where the ratings cannot tell who is out of
 * line, the card gets one note ("info") that names nobody. The patterns check (E4) finds the same edges again across
 * rounds, within-team and cross-team alike.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class favour extends check_base {
    /** @var int The most rounds of fitting the contributions. */
    const ITERATIONS = 200;

    /** @var array The round's edges so far: [rater, person, residual, card, team]; the flags come in after(). */
    protected $found = [];
    /** @var int[] The cards of the round whose ratings cannot tell who is out of line. */
    protected $unclear = [];
    /** @var int The round the edges belong to. */
    protected $roundid = 0;

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'favour';
    }

    /**
     * The contributions that reproduce some lists best, each list taken as made over its own people: c such that each
     * list's relative score of a person is near c(person) over the mean of c over the list's people. Consistent lists
     * are reproduced exactly; the fit is found by repeated averaging, scaled to a mean of 1.
     *
     * @param array $lists rater => [person => relative score].
     * @return array person => contribution (mean 1).
     */
    public static function fitted(array $lists): array {
        $c = [];
        foreach ($lists as $list) {
            $c += array_fill_keys(array_keys($list), 1.0);
        }
        for ($i = 0; $c && $i < self::ITERATIONS; $i++) {
            $sums = [];
            $counts = [];
            foreach ($lists as $list) {
                $mean = array_sum(array_intersect_key($c, $list)) / count($list);
                foreach ($list as $person => $value) {
                    $sums[$person] = ($sums[$person] ?? 0.0) + $value * $mean;
                    $counts[$person] = ($counts[$person] ?? 0) + 1;
                }
            }
            $next = [];
            foreach ($sums as $person => $sum) {
                $next[$person] = $sum / $counts[$person];
            }
            $mean = array_sum($next) / count($next);
            if ($mean <= 0) {
                // Everyone scored 0 by everyone: nobody stands out.
                return array_fill_keys(array_keys($c), 1.0);
            }
            $change = 0.0;
            foreach ($next as $person => $value) {
                $next[$person] = $value / $mean;
                $change = max($change, abs($next[$person] - $c[$person]));
            }
            $c = $next;
            if ($change < 0.000000001) {
                break;
            }
        }
        return $c;
    }

    /**
     * The order some lists' pairwise votes give some people, scored as a list of those people (check_base::within()):
     * one person above another when more of the lists that hold both put them above; level when they tie or no list
     * holds both.
     *
     * @param array $lists rater => [person => relative score].
     * @param int[] $people The people.
     * @return array person => score within the set.
     */
    public static function voted(array $lists, array $people): array {
        $people = array_values($people);
        $wins = array_fill_keys($people, 0);
        foreach ($people as $i => $p) {
            foreach (array_slice($people, $i + 1) as $q) {
                $vote = 0;
                foreach ($lists as $list) {
                    if (isset($list[$p], $list[$q])) {
                        $vote += $list[$p] <=> $list[$q];
                    }
                }
                $wins[$p] += $vote <=> 0;
                $wins[$q] -= $vote <=> 0;
            }
        }
        return self::within($wins, true);
    }

    /**
     * Each rater's residuals on a card against the other raters' view (agreement::card()), in the unit given.
     *
     * @param team_matrix $team The card.
     * @param string $kind The unit (agreement::kind()).
     * @param int $steps The scale's steps.
     * @param float $flat The round's near-equal threshold.
     * @return array rater => [person => residual]
     */
    public static function residuals(
        team_matrix $team,
        string $kind = agreement::VALUES,
        int $steps = 5,
        float $flat = 5.0
    ): array {
        return agreement::card($team, $kind, $steps, $flat)->residuals;
    }

    /**
     * The edges of a card: a rater who put a person at least the least difference above the others' view, singled them
     * out, with at least two other raters behind it.
     *
     * @param team_matrix $team The card.
     * @param string $kind The unit (agreement::kind()).
     * @param int $steps The scale's steps.
     * @param float $flat The round's near-equal threshold.
     * @return array rater => [person => residual]
     */
    public static function edges(
        team_matrix $team,
        string $kind = agreement::VALUES,
        int $steps = 5,
        float $flat = 5.0
    ): array {
        return agreement::card($team, $kind, $steps, $flat)->edges;
    }

    /**
     * Keeps the edges of some cards; the flags come in after(), once every card is read, so that two people of
     * different teams who favour each other across the cards of the round are found.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[] None.
     */
    public function run(stdClass $round, array $teams): array {
        if ($this->roundid !== (int)$round->id) {
            $this->found = [];
            $this->unclear = [];
            $this->roundid = (int)$round->id;
        }
        $kind = agreement::kind($round);
        $steps = agreement::steps($round);
        $flat = agreement::flat_threshold($round);
        foreach ($teams as $groupid => $team) {
            $analysis = agreement::card($team, $kind, $steps, $flat);
            if ($analysis->cannottell) {
                $this->unclear[(int)$groupid] = (int)$groupid;
            }
            foreach ($analysis->edges as $raterid => $people) {
                foreach ($people as $rateeid => $residual) {
                    $teamid = self::across($round) ? $team->team_of($raterid) : (int)$groupid;
                    $this->found[] = [$raterid, (int)$rateeid, $residual, (int)$groupid, $teamid];
                }
            }
        }
        return [];
    }

    /**
     * The favour flags of the round: one per edge, or one per pair that favour each other (on one card or across two);
     * one note per card whose ratings cannot tell who is out of line.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $found Not used.
     * @return stdClass[]
     */
    public function after(stdClass $round, array $found): array {
        $byedge = [];
        foreach ($this->found as $edge) {
            $byedge[$edge[0] . ':' . $edge[1]][] = $edge;
        }
        $out = [];
        $done = [];
        foreach ($this->found as [$raterid, $rateeid, $residual, $card, $teamid]) {
            $back = $byedge[$rateeid . ':' . $raterid] ?? null;
            if ($back) {
                $pair = [min($raterid, $rateeid), max($raterid, $rateeid)];
                if (isset($done[implode(':', $pair)])) {
                    continue;
                }
                $done[implode(':', $pair)] = true;
                // A pair that favour each other is one flag, under the lower id's team.
                $mine = $raterid === $pair[0] ? [$raterid, $rateeid, $residual, $card, $teamid] : $back[0];
                $theirs = $raterid === $pair[0] ? $back[0] : [$raterid, $rateeid, $residual, $card, $teamid];
                $cards = array_values(array_unique([$mine[3], $theirs[3]]));
                sort($cards);
                $identity = ['pair' => $pair, 'cards' => $cards];
                $out[] = $this->flag(self::HIGH, $pair, (int)$mine[4], $identity + ['mutual' => 1, 'raters' => $pair,
                    'residuals' => [$mine[2], $theirs[2]], 'residual' => max($mine[2], $theirs[2])], $identity);
            } else {
                $identity = ['rater' => $raterid, 'person' => $rateeid, 'card' => $card];
                $details = $identity + ['residual' => $residual];
                $out[] = $this->flag(self::WARN, [$raterid, $rateeid], $teamid, $details, $identity);
            }
        }
        foreach ($this->unclear as $card) {
            $out[] = $this->cannot_tell($card);
        }
        $this->found = [];
        $this->unclear = [];
        return $out;
    }
}
