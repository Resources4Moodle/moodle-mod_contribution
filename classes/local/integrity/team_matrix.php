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

namespace mod_contribution\local\integrity;

/**
 * One team's rating matrix in a round, in memory: the relative score each rater who submitted gave each person of the
 * team (1 is an average contribution, as the calculation scores it), the round's normalised score of each person (0 to
 * 1), when each rater submitted, the justifications they wrote and, in a round rated across teams, each rater's own
 * team.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_matrix {
    /** @var int Above this many raters the shared view is worked out from the card's totals. */
    const SMALL = 30;

    /** @var int The team (group) rated. */
    public $groupid;
    /** @var array[] rater => [person rated => relative score]. */
    public $scores = [];
    /** @var float[] person rated => normalised score in the round (0 to 1). */
    public $norms = [];
    /** @var int[] rater => when they submitted. */
    public $times = [];
    /** @var array[] rater => [person rated => justification]. */
    public $texts = [];
    /** @var int[] rater => the rater's own team in the round (from its snapshot), when known. */
    public $ratergroups = [];
    /**
     * @var array[] rater => [person rated => the method's own score, from 0 to 1] (a share of the total for points, a
     *     step of the scale over its steps): how level a list is and at what level.
     */
    public $levels = [];
    /** @var array[] required rater who did not submit => [person they were to rate => true]. */
    public $silent = [];
    /** @var float[] person rated => the mean of what they received, 1 for an equal share, before any limit. */
    public $factors = [];
    /** @var array|null [sums, counts] of every rater's scores, once worked out (large cards only). */
    protected $totals = null;
    /** @var array The card's analysis (agreement:card()), by unit, once worked out: the checks share it. */
    public $analysis = [];

    /**
     * Sets the team up.
     *
     * @param int $groupid The team.
     */
    public function __construct(int $groupid) {
        $this->groupid = $groupid;
    }

    /**
     * Puts the raters and the people of every list in the order of their ids, and the numbers to nine decimals: the
     * rows come in the round's own order, and a mean differs in its last digits with the order it is taken in.
     *
     * @return void
     */
    public function in_order(): void {
        $round = fn(array $numbers) => array_map(fn($number) => is_float($number) ? round($number, 9) : $number, $numbers);
        foreach (['scores', 'levels', 'silent'] as $name) {
            ksort($this->$name);
            foreach (array_keys($this->$name) as $raterid) {
                ksort($this->$name[$raterid]);
                $this->$name[$raterid] = $round($this->$name[$raterid]);
            }
        }
        foreach (['norms', 'factors'] as $name) {
            ksort($this->$name);
            $this->$name = $round($this->$name);
        }
    }

    /**
     * The raters who submitted.
     *
     * @return int[]
     */
    public function raters(): array {
        return array_map('intval', array_keys($this->scores));
    }

    /**
     * The people rated on the card: everyone some rater scored, and everyone with a normalised score.
     *
     * @return int[]
     */
    public function people(): array {
        $people = array_fill_keys(array_keys($this->norms), true);
        foreach ($this->scores as $given) {
            $people += array_fill_keys(array_keys($given), true);
        }
        $out = array_map('intval', array_keys($people));
        sort($out);
        return $out;
    }

    /**
     * A rater's own team: from the round's snapshot when known, else the team rated (a round rated within teams).
     *
     * @param int $raterid The rater.
     * @return int
     */
    public function team_of(int $raterid): int {
        return (int)($this->ratergroups[$raterid] ?? $this->groupid);
    }

    /**
     * A rater's scores of the others, their own score left out.
     *
     * @param int $raterid The rater.
     * @return array person => relative score.
     */
    public function given(int $raterid): array {
        return array_diff_key($this->scores[$raterid] ?? [], [$raterid => 0]);
    }

    /**
     * The spread of a rater's list in points per 100 as the ranking method measures it (method_base:spread()), their
     * own score left out; from the relative scores when the method's scores are not known (check_base:spread_of()).
     *
     * @param int $raterid The rater.
     * @return float|null
     */
    public function spread(int $raterid): ?float {
        if (!isset($this->levels[$raterid])) {
            return check_base::spread_of($this->given($raterid));
        }
        $levels = array_diff_key($this->levels[$raterid], [$raterid => 0]);
        return count($levels) < 2 ? null : round(100 * (max($levels) - min($levels)), 6);
    }

    /**
     * Whether a rater's list puts everyone level at a level of its own: the method's score shared by the people of the
     * list, rounded, or null when the list is not level or the scores are not known (the identical check).
     *
     * @param int $raterid The rater.
     * @param int[] $people The people compared.
     * @return string|null
     */
    public function level_of(int $raterid, array $people): ?string {
        $levels = array_intersect_key($this->levels[$raterid] ?? [], array_flip($people));
        if (!$levels) {
            return null;
        }
        $values = array_unique(array_map(fn($v) => (string)round($v, 6), $levels));
        return count($values) === 1 ? reset($values) : null;
    }

    /**
     * The team's shared view: each person's mean relative score over the raters who rated them, own scores left out.
     *
     * @param int $without A rater whose scores are left out (to compare that rater with the others), or 0.
     * @return array person => mean relative score.
     */
    public function consensus(int $without = 0): array {
        if (count($this->scores) <= self::SMALL) {
            $sums = [];
            $counts = [];
            foreach ($this->raters() as $raterid) {
                if ($raterid === $without) {
                    continue;
                }
                foreach ($this->given($raterid) as $rateeid => $score) {
                    $sums[$rateeid] = ($sums[$rateeid] ?? 0) + $score;
                    $counts[$rateeid] = ($counts[$rateeid] ?? 0) + 1;
                }
            }
        } else {
            if ($this->totals === null) {
                $sums = [];
                $counts = [];
                foreach ($this->raters() as $raterid) {
                    foreach ($this->given($raterid) as $rateeid => $score) {
                        $sums[$rateeid] = ($sums[$rateeid] ?? 0) + $score;
                        $counts[$rateeid] = ($counts[$rateeid] ?? 0) + 1;
                    }
                }
                $this->totals = [$sums, $counts];
            }
            [$sums, $counts] = $this->totals;
            if ($without) {
                foreach ($this->given($without) as $rateeid => $score) {
                    $sums[$rateeid] -= $score;
                    $counts[$rateeid]--;
                }
            }
        }
        $out = [];
        foreach ($sums as $rateeid => $sum) {
            if ($counts[$rateeid] > 0) {
                $out[$rateeid] = $sum / $counts[$rateeid];
            }
        }
        return $out;
    }

    /**
     * A rater's order of some people: groups of people with equal scores, the best first.
     *
     * @param int $raterid The rater.
     * @param int[] $people The people to order (those the rater did not score are left out).
     * @return int[][]
     */
    public function order(int $raterid, array $people): array {
        $scores = array_intersect_key($this->given($raterid), array_flip($people));
        $groups = [];
        foreach ($scores as $rateeid => $score) {
            $groups[(string)round($score, 6)][] = (int)$rateeid;
        }
        krsort($groups, SORT_NUMERIC);
        $out = [];
        foreach ($groups as $ids) {
            sort($ids);
            $out[] = $ids;
        }
        return $out;
    }

    /**
     * The person a rater placed first alone (no one else with the same score), or null.
     *
     * @param int $raterid The rater.
     * @return int|null
     */
    public function top(int $raterid): ?int {
        $order = $this->order($raterid, array_keys($this->given($raterid)));
        return $order && count($order[0]) === 1 && count($order) > 1 ? $order[0][0] : null;
    }
}
