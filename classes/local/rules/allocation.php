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

use stdClass;

/**
 * The rater to person-rated pairs of a round, as the allocator made them or as stored (Section 7.2).
 *
 * A pair is required (from a "must" row) or optional (only from "may" rows). Pairs are kept in nested
 * arrays (rater => person rated), which stays small enough for a course of 600 rating everyone in
 * other teams (Section 18.6).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allocation {
    /** @var stdClass The round. */
    protected $round;
    /** @var membership The membership the pairs were made from. */
    protected $membership;
    /** @var array raterid => [rateeid => [groupid, optional]] */
    protected $pairs = [];

    /**
     * Starts an empty allocation.
     *
     * @param stdClass $round The round.
     * @param membership $membership Its membership.
     */
    public function __construct(stdClass $round, membership $membership) {
        $this->round = $round;
        $this->membership = $membership;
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
     * The membership the pairs were made from.
     *
     * @return membership
     */
    public function get_membership(): membership {
        return $this->membership;
    }

    /**
     * Adds a pair; a required pair is never made optional by a later "may".
     *
     * @param int $raterid The rater.
     * @param int $rateeid The person rated.
     * @param int $groupid The person rated's team.
     * @param bool $optional True for a pair that only a "may" row gives.
     * @return void
     */
    public function add(int $raterid, int $rateeid, int $groupid, bool $optional = false): void {
        if (isset($this->pairs[$raterid][$rateeid])) {
            if (!$optional) {
                $this->pairs[$raterid][$rateeid][1] = false;
            }
            return;
        }
        $this->pairs[$raterid][$rateeid] = [$groupid, $optional];
    }

    /**
     * Removes a pair.
     *
     * @param int $raterid The rater.
     * @param int $rateeid The person rated.
     * @return void
     */
    public function remove(int $raterid, int $rateeid): void {
        unset($this->pairs[$raterid][$rateeid]);
        if (empty($this->pairs[$raterid])) {
            unset($this->pairs[$raterid]);
        }
    }

    /**
     * Whether a pair exists.
     *
     * @param int $raterid The rater.
     * @param int $rateeid The person rated.
     * @return bool
     */
    public function has(int $raterid, int $rateeid): bool {
        return isset($this->pairs[$raterid][$rateeid]);
    }

    /**
     * Whether an existing pair is optional.
     *
     * @param int $raterid The rater.
     * @param int $rateeid The person rated.
     * @return bool
     */
    public function is_optional(int $raterid, int $rateeid): bool {
        return !empty($this->pairs[$raterid][$rateeid][1]);
    }

    /**
     * Every pair.
     *
     * @return array raterid => [rateeid => (object){groupid, optional}]
     */
    public function get_pairs(): array {
        $out = [];
        foreach ($this->pairs as $raterid => $ratees) {
            foreach ($ratees as $rateeid => [$groupid, $optional]) {
                $out[$raterid][$rateeid] = (object)['groupid' => $groupid, 'optional' => $optional];
            }
        }
        return $out;
    }

    /**
     * The people one rater rates.
     *
     * @param int $raterid The rater.
     * @return array rateeid => [groupid, optional]
     */
    public function ratees_of(int $raterid): array {
        return $this->pairs[$raterid] ?? [];
    }

    /**
     * Raters with at least one pair.
     *
     * @return int[]
     */
    public function get_raters(): array {
        return array_keys($this->pairs);
    }

    /**
     * Number of pairs.
     *
     * @param bool $requiredonly Count only required pairs.
     * @return int
     */
    public function count(bool $requiredonly = false): int {
        $n = 0;
        foreach ($this->pairs as $ratees) {
            foreach ($ratees as [, $optional]) {
                if (!$requiredonly || !$optional) {
                    $n++;
                }
            }
        }
        return $n;
    }

    /**
     * How many people each rater rates.
     *
     * @param bool $requiredonly Count only required pairs.
     * @return array raterid => count (raters with no pairs left out)
     */
    public function ratings_per_rater(bool $requiredonly = false): array {
        $out = [];
        foreach ($this->pairs as $raterid => $ratees) {
            $n = 0;
            foreach ($ratees as [, $optional]) {
                if (!$requiredonly || !$optional) {
                    $n++;
                }
            }
            if ($n) {
                $out[$raterid] = $n;
            }
        }
        return $out;
    }

    /**
     * How many raters each person has.
     *
     * @param bool $requiredonly Count only required pairs.
     * @return array rateeid => count (people with no rater left out)
     */
    public function raters_per_ratee(bool $requiredonly = false): array {
        $out = [];
        foreach ($this->pairs as $ratees) {
            foreach ($ratees as $rateeid => [, $optional]) {
                if (!$requiredonly || !$optional) {
                    $out[$rateeid] = ($out[$rateeid] ?? 0) + 1;
                }
            }
        }
        return $out;
    }

    /**
     * A copy holding only the pairs in which the rater or the person rated is one of some people (a
     * teacher limited to their own groups; finding C6).
     *
     * @param int[] $userids The people.
     * @return self
     */
    public function restricted_to(array $userids): self {
        $keep = array_flip(array_map('intval', $userids));
        $copy = new self($this->round, $this->membership);
        foreach ($this->pairs as $raterid => $ratees) {
            foreach ($ratees as $rateeid => [$groupid, $optional]) {
                if (isset($keep[$raterid]) || isset($keep[$rateeid])) {
                    $copy->add($raterid, $rateeid, $groupid, $optional);
                }
            }
        }
        return $copy;
    }

    /**
     * A copy holding only the pairs of some raters (the matrix of one team, D21).
     *
     * @param int[] $raterids The raters.
     * @return self
     */
    public function only_raters(array $raterids): self {
        $copy = new self($this->round, $this->membership);
        foreach (array_map('intval', $raterids) as $raterid) {
            foreach ($this->pairs[$raterid] ?? [] as $rateeid => [$groupid, $optional]) {
                $copy->add($raterid, $rateeid, $groupid, $optional);
            }
        }
        return $copy;
    }

    /**
     * The preview summary (Section 7.4): totals, ratings per rater and raters per person.
     *
     * @return stdClass {pairs, required, optional, perrater: {min, median, max}, perratee: {min, median, max}}
     */
    public function summary(): stdClass {
        $required = $this->count(true);
        $all = $this->count();
        $perrater = array_values($this->ratings_per_rater());
        $perratee = $this->raters_per_ratee(true);
        // People in the round with no rater count as 0 raters.
        foreach (array_keys($this->membership->get_participants()) as $userid) {
            $perratee[$userid] = $perratee[$userid] ?? 0;
        }
        return (object)[
            'pairs' => $all,
            'required' => $required,
            'optional' => $all - $required,
            'perrater' => self::spread($perrater),
            'perratee' => self::spread(array_values($perratee)),
        ];
    }

    /**
     * Minimum, median and maximum of a list of counts.
     *
     * @param int[] $values The counts.
     * @return stdClass {min, median, max}; all 0 for an empty list.
     */
    public static function spread(array $values): stdClass {
        if (!$values) {
            return (object)['min' => 0, 'median' => 0, 'max' => 0];
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        $median = $n % 2 ? $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
        return (object)['min' => $values[0], 'median' => $median, 'max' => $values[$n - 1]];
    }
}
