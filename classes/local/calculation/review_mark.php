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

namespace mod_contribution\local\calculation;

use stdClass;

/**
 * The cross-team review mark (SPEC 23.9, the owner's scheme RB-11b, frozen 10 Dec 2026), all of it in this class:
 *
 * 1. Reviewer habit adjustment: for each reviewer and criterion, over the people that reviewer rated in the pool,
 *    z = (score - the reviewer's mean) / the reviewer's spread (0 when they gave everyone the same), put back on the
 *    scale as the pool's mean for the criterion + z x the pool's spread for it, kept between 0 and 1.
 * 2. Weighted average: for each review of a person, the criteria-weighted mean of its adjusted scores.
 * 3. Mean and spread: the person's mean m and spread s (the sample standard deviation) over their n reviews; fewer than
 *    the activity's minimum and there is no review mark.
 * 4. Ranked score r = m - k x s / sqrt(n), not below 0.
 * 5. Scaled to the pool's best: f = r / the pool's highest r (the best get 1); with the floor on, f is at least the
 *    floor mark / the maximum grade. Review mark = maximum grade x f.
 * 6. Blend: (1 - w) x the contribution mark + w x the review mark, capped at the maximum grade, the contribution mark
 *    taken after the factor cap of P12 and the calculator's own penalties; the penalties for not taking part (once on
 *    every part of the grade), the grade floor and the limits then apply as before (blend(), R103-B-31).
 *
 * Scores are the ranking method's own scores, from 0 to 1 (method_base::score()). The pool is the people of one team
 * in one cross-team round ("team": a person in several such rounds gets the mean of their marks weighted by the rounds'
 * weights) or every person reviewed in the activity's cross-team rounds ("class"). Ratings a teacher's decision left
 * out are left out; nothing is left out automatically.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_mark {
    /** @var string Each cross-team round's people of one team compared. */
    const POOL_TEAM = 'team';
    /** @var string Every person reviewed in the activity compared. */
    const POOL_CLASS = 'class';
    /** @var string[] The pools. */
    const POOLS = [self::POOL_TEAM, self::POOL_CLASS];
    /** @var int The shipped minimum of reviews. */
    const MIN_DEFAULT = 3;
    /** @var int The highest minimum of reviews. */
    const MIN_MAX = 50;
    /** @var float The shipped weight of the spread. */
    const K_DEFAULT = 1.0;
    /** @var float The highest weight of the spread. */
    const K_MAX = 5.0;
    /** @var string The criterion of a method without criteria: one, across the rounds of a class pool. */
    const OVERALL = 'overall';

    /**
     * @var array The worked example of the page "How the marks are calculated" (the owner's request): six people in two
     *     teams of three, reviewed by three people of a third team on a scale of five steps with two criteria (the first
     *     counting twice), each reviewer with a habit of their own (generous, strict, wide); the contribution marks;
     *     a review weight of 30 per cent, a minimum of 3 reviews, a spread weight of 1 and a floor mark of 40 of 100.
     *     The page works it out with this class; the unit test checks every number by hand.
     */
    const EXAMPLE = [
        'steps' => 5,
        'criteria' => ['c1' => 2.0, 'c2' => 1.0],
        'teams' => [1 => ['A', 'B', 'C'], 2 => ['D', 'E', 'F']],
        'ratings' => [
            'X' => ['A' => [5, 4], 'B' => [4, 4], 'C' => [4, 3], 'D' => [5, 5], 'E' => [4, 4], 'F' => [5, 4]],
            'Y' => ['A' => [3, 2], 'B' => [2, 2], 'C' => [2, 1], 'D' => [3, 3], 'E' => [2, 2], 'F' => [3, 3]],
            'Z' => ['A' => [5, 5], 'B' => [3, 2], 'C' => [1, 1], 'D' => [5, 4], 'E' => [2, 2], 'F' => [4, 5]],
        ],
        'contribution' => ['A' => 72.0, 'B' => 70.0, 'C' => 66.0, 'D' => 81.0, 'E' => 75.0, 'F' => 78.0],
        'max' => 100.0,
        'weight' => 30.0,
        'min' => 3,
        'k' => 1.0,
        'floormark' => 40.0,
    ];

    /**
     * The worked example in one pool, with or without the floor.
     *
     * @param string $pool POOL_TEAM or POOL_CLASS.
     * @param bool $floor With the floor mark.
     * @return stdClass[] By person's letter: {name, team, adjusted, values, m, s, n, r, f, mark, contribution, grade}.
     */
    public static function example(string $pool, bool $floor): array {
        $e = self::EXAMPLE;
        $ids = [];
        $teamof = [];
        foreach ($e['teams'] as $team => $people) {
            foreach ($people as $name) {
                $ids[$name] = count($ids) + 1;
                $teamof[$name] = $team;
            }
        }
        $reviews = [];
        $raterid = 100;
        foreach ($e['ratings'] as $given) {
            $raterid++;
            foreach ($given as $name => $steps) {
                $reviews[] = (object)['roundid' => 1, 'raterid' => $raterid, 'rateeid' => $ids[$name], 'groupid' => $teamof[$name],
                    'roundweight' => 1.0, 'scores' => ['c1' => $steps[0] / $e['steps'], 'c2' => $steps[1] / $e['steps']],
                    'weights' => $e['criteria']];
            }
        }
        $settings = (object)['weight' => $e['weight'] / 100, 'pool' => $pool, 'min' => $e['min'], 'k' => $e['k'],
            'floor' => $floor ? $e['floormark'] / $e['max'] : null];
        $marks = self::marks($reviews, $settings, $e['max']);
        $out = [];
        foreach ($ids as $name => $userid) {
            $pool = $marks[$userid]->pools[0];
            $out[$name] = (object)['name' => $name, 'team' => $teamof[$name], 'adjusted' => $pool->adjusted,
                'values' => $pool->values, 'm' => $pool->m,
                's' => $pool->s, 'n' => $pool->n, 'r' => $pool->r, 'f' => $pool->f, 'mark' => $marks[$userid]->mark,
                'contribution' => $e['contribution'][$name], 'grade' => min($e['max'], (1 - $settings->weight)
                * $e['contribution'][$name] + $settings->weight * $marks[$userid]->mark)];
        }
        return $out;
    }

    /**
     * The activity's settings of the review mark.
     *
     * @param stdClass $contribution The activity.
     * @param float $max The maximum grade.
     * @return stdClass {weight (0 to 1), pool, min, k, floor (a share of the maximum grade, or null)}
     */
    public static function settings(stdClass $contribution, float $max): stdClass {
        $floor = null;
        if (!empty($contribution->reviewfloor) && $max > 0) {
            $floor = max(0.0, min(1.0, (float)($contribution->reviewfloormark ?? 0) / $max));
        }
        return (object)[
            'weight' => max(0.0, min(100.0, (float)($contribution->reviewweight ?? 0))) / 100,
            'pool' => in_array($contribution->reviewpool ?? '', self::POOLS, true) ? $contribution->reviewpool : self::POOL_TEAM,
            'min' => max(1, (int)($contribution->reviewmin ?? self::MIN_DEFAULT)),
            'k' => max(0.0, (float)($contribution->reviewsdk ?? self::K_DEFAULT)),
            'floor' => $floor,
        ];
    }

    /**
     * Whether some reviews are compared across the class: the activity asks for the class pool and every review comes
     * from a round that rates each person on their own (R103-B-36). The settings refuse the class pool otherwise; an
     * activity that holds it anyway (a round changed by a restore or the database) is compared team by team.
     *
     * @param stdClass[] $reviews From reviews().
     * @param stdClass $settings From settings().
     * @return bool
     */
    public static function class_pool(array $reviews, stdClass $settings): bool {
        if ($settings->pool !== self::POOL_CLASS) {
            return false;
        }
        foreach ($reviews as $review) {
            if (!($review->alone ?? true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether a change of one rating in a round changes the review marks of people in other teams (G2-11): a cross-team
     * round used for the review mark of an activity that weighs it (or has a team decision on it) and compares the class.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round of the rating.
     * @return bool
     */
    public static function reaches_other_teams(stdClass $contribution, stdClass $round): bool {
        global $DB;
        if (($contribution->reviewpool ?? '') !== self::POOL_CLASS || !self::uses_round($round)) {
            return false;
        }
        return (float)($contribution->reviewweight ?? 0) > 0 || $DB->record_exists_select(
            'contribution_override',
            'contributionid = :c AND target = :t AND status = :s',
            ['c' => $contribution->id, 't' => \mod_contribution\local\review\overrides::REVIEWFACTOR,
                's' => \mod_contribution\local\review\overrides::APPLIED]
        );
    }

    /**
     * The share of a person's grade the review mark decides: 1 where a teacher decided so for them (a team decision,
     * SPEC 23.9), else the activity's review weight.
     *
     * @param stdClass $settings From settings().
     * @param stdClass|null $own The person's overrides in effect (overrides::effective()), or null.
     * @return float From 0 to 1.
     */
    public static function share(stdClass $settings, ?stdClass $own): float {
        return !empty($own->reviewfactor) ? 1.0 : $settings->weight;
    }

    /**
     * Whether a round's reviews go into the review mark: a cross-team round with its switch "Used for the review mark" on
     * (contribution_round.reviewmark, R103-B-35). The round's "counts for the grade" governs its factor only.
     *
     * @param stdClass $round The round.
     * @param \mod_contribution\local\round\type\round_base|null $type Its type, when the caller has it.
     * @return bool
     */
    public static function uses_round(stdClass $round, $type = null): bool {
        $type = $type ?? \mod_contribution\local\round\round_manager::get_type((string)$round->roundtype);
        return $type->rates_other_teams() && (int)($round->reviewmark ?? 1) === 1;
    }

    /**
     * Why an activity cannot compare its review marks across the class (R103-B-36): the rounds used for the review mark
     * whose method scores each person within their team's list (points, orders), whose scores depend on the team's size;
     * a class pool needs every such round to rate each person on their own (a scale).
     *
     * @param stdClass[] $rounds The rounds to look at (with roundtype, reviewmark, rankmethod, name).
     * @return string[] The names of the rounds that rank within a list (empty when the class pool is sound).
     */
    public static function class_pool_refusals(array $rounds): array {
        $out = [];
        foreach ($rounds as $round) {
            $method = \mod_contribution\rank\registry::exists((string)$round->rankmethod)
                ? \mod_contribution\rank\registry::get_method((string)$round->rankmethod) : null;
            if (self::uses_round($round) && (!$method || !$method->rates_each_alone())) {
                $out[] = (string)$round->name;
            }
        }
        return $out;
    }

    /**
     * The reviews of the activity's finished cross-team rounds in the grade that are used for the review mark, as the
     * ranking methods score them and as the calculation counts them (R103-B-34): submissions whose ratings count
     * (status::ratings_count()), without people withdrawn from the round or excluded from it as reviewers or as people
     * reviewed (the round's snapshot, DECISIONS M4-31), without the ratings left out by a teacher's decision or a voided
     * entry, and with the weight of a teacher's "less weight" decision.
     *
     * @param array $setup What each finished round needs, by round id (engine::round_setup()).
     * @param array $ingrade The rounds whose results may enter the grade, by id.
     * @param array $excluded roundid => [rateeid => [raterid => true]], the ratings left out.
     * @param array $weights roundid => [rateeid => [raterid => weight]], the ratings given less weight.
     * @return stdClass[] {roundid, raterid, rateeid, groupid, roundweight, weight, alone, scores: [criterion => score],
     *     weights}
     */
    public static function reviews(array $setup, array $ingrade, array $excluded, array $weights = []): array {
        global $DB;
        $out = [];
        foreach (array_keys($ingrade) as $roundid) {
            $s = $setup[$roundid] ?? null;
            if (!$s || !self::uses_round($s->round, $s->type)) {
                continue;
            }
            $gone = array_flip(array_map('intval', $DB->get_fieldset_select(
                'contribution_snapshot',
                'DISTINCT userid',
                'roundid = :roundid AND state IN (:withdrawn, :excluded)',
                ['roundid' => $roundid, 'withdrawn' => \mod_contribution\local\round\snapshot::WITHDRAWN,
                    'excluded' => \mod_contribution\local\round\snapshot::EXCLUDED]
            )));
            $rs = $DB->get_recordset_sql(
                "SELECT rt.id, a.raterid, a.rateeid, a.rateegroupid, rt.criterionid, rt.value, rt.outof, sb.status
                   FROM {contribution_rating} rt
                   JOIN {contribution_allocation} a ON a.id = rt.allocationid
                   JOIN {contribution_submission} sb ON sb.id = rt.submissionid
                  WHERE a.roundid = :roundid AND sb.status IN ('submitted', 'late', 'lowquality') AND rt.notobserved = 0
                        AND rt.value IS NOT NULL AND a.raterid <> a.rateeid
               ORDER BY a.raterid, a.rateeid, rt.criterionid",
                ['roundid' => $roundid]
            );
            $byrater = [];
            foreach ($rs as $row) {
                if (
                    !empty($excluded[$roundid][(int)$row->rateeid][(int)$row->raterid])
                        || isset($gone[(int)$row->raterid]) || isset($gone[(int)$row->rateeid])
                        || !\mod_contribution\local\participation\status::ratings_count((string)$row->status, $s->round)
                ) {
                    continue;
                }
                $byrater[(int)$row->raterid][] = $row;
            }
            $rs->close();
            foreach ($byrater as $raterid => $rows) {
                $groups = [];
                foreach ($rows as $row) {
                    $groups[(int)$row->rateeid] = (int)$row->rateegroupid;
                }
                foreach ($s->method->score($s->config, $rows) as $rateeid => $byid) {
                    $scores = [];
                    $criteria = [];
                    foreach ($byid as $criterionid => $score) {
                        $key = $criterionid ? (string)$criterionid : self::OVERALL;
                        $scores[$key] = (float)$score;
                        $criteria[$key] = $criterionid ? max(0.0, (float)($s->criteria[$criterionid] ?? 1.0)) : 1.0;
                    }
                    $out[] = (object)['roundid' => (int)$roundid, 'raterid' => (int)$raterid, 'rateeid' => (int)$rateeid,
                        'groupid' => $groups[$rateeid], 'roundweight' => max(0.0, (float)$s->round->weight),
                        'weight' => (float)($weights[$roundid][(int)$rateeid][(int)$raterid] ?? 1.0),
                        'alone' => $s->method->rates_each_alone(), 'scores' => $scores, 'weights' => $criteria];
                }
            }
        }
        return $out;
    }

    /**
     * The review marks of everyone reviewed (steps 1 to 5).
     *
     * @param stdClass[] $reviews From reviews().
     * @param stdClass $settings From settings().
     * @param float $max The maximum grade.
     * @return stdClass[] userid => {mark (or null below the minimum), pools: [{key, roundid, groupid, m, s, n, r, f,
     *     mark, weight}]}
     */
    public static function marks(array $reviews, stdClass $settings, float $max): array {
        $class = self::class_pool($reviews, $settings);
        $pools = [];
        foreach ($reviews as $review) {
            $key = $class ? self::POOL_CLASS : $review->roundid . ':' . $review->groupid;
            $pools[$key][] = $review;
        }
        $out = [];
        foreach ($pools as $key => $members) {
            foreach (self::pool($members, $settings, $max) as $userid => $person) {
                $first = reset($members);
                $person->key = (string)$key;
                $person->roundid = $class ? 0 : $first->roundid;
                $person->groupid = $class ? 0 : $first->groupid;
                $person->weight = $class ? 1.0 : $first->roundweight;
                $out[$userid] = $out[$userid] ?? (object)['mark' => null, 'pools' => []];
                $out[$userid]->pools[] = $person;
            }
        }
        foreach ($out as $person) {
            $sum = 0.0;
            $weights = 0.0;
            $count = 0;
            $plain = 0.0;
            foreach ($person->pools as $pool) {
                if ($pool->mark === null) {
                    continue;
                }
                $sum += $pool->weight * $pool->mark;
                $weights += $pool->weight;
                $plain += $pool->mark;
                $count++;
            }
            if ($count) {
                $person->mark = $weights > 0 ? $sum / $weights : $plain / $count;
            }
        }
        return $out;
    }

    /**
     * Steps 1 to 5 for one pool.
     *
     * @param stdClass[] $reviews The pool's reviews.
     * @param stdClass $settings From settings().
     * @param float $max The maximum grade.
     * @return stdClass[] userid => {adjusted (step 1, per review: criterion => score), values (step 2, one per review), m, s,
     *     n, r (null below the minimum), f, mark}
     */
    public static function pool(array $reviews, stdClass $settings, float $max): array {
        $reviews = array_values($reviews);
        // Step 1: each reviewer's habit, and the pool's, per criterion.
        $byrater = [];
        $all = [];
        foreach ($reviews as $i => $review) {
            foreach ($review->scores as $criterion => $score) {
                $byrater[$review->raterid][$criterion][$i] = $score;
                $all[$criterion][] = $score;
            }
        }
        $poolstats = array_map([self::class, 'stats'], $all);
        $adjusted = [];
        foreach ($byrater as $scoresbycriterion) {
            foreach ($scoresbycriterion as $criterion => $scores) {
                [$mean, $sd] = self::stats($scores);
                [$poolmean, $poolsd] = $poolstats[$criterion];
                foreach ($scores as $i => $score) {
                    $z = $sd > 0 ? ($score - $mean) / $sd : 0.0;
                    $adjusted[$i][$criterion] = max(0.0, min(1.0, $poolmean + $z * $poolsd));
                }
            }
        }
        // Step 2: each review's criteria-weighted mean; one value per reviewer of a person (a reviewer who reviewed the
        // person in several rounds of a class pool: the mean of those values, weighted by the rounds' weights).
        $byreviewer = [];
        $kept = [];
        foreach ($reviews as $i => $review) {
            $sum = 0.0;
            $weights = 0.0;
            foreach ($adjusted[$i] as $criterion => $score) {
                $weight = $review->weights[$criterion] ?? 1.0;
                $sum += $weight * $score;
                $weights += $weight;
            }
            $value = $weights > 0 ? $sum / $weights : array_sum($adjusted[$i]) / count($adjusted[$i]);
            $byreviewer[$review->rateeid][$review->raterid][] = [$value, (float)$review->roundweight,
                (float)($review->weight ?? 1.0)];
            $kept[$review->rateeid][] = $adjusted[$i];
        }
        // Step 3: each person's mean and spread over their n reviewers (R103-B-33), a teacher's "less weight" weighing
        // a reviewer's value less (R103-B-34); with every weight 1, the plain mean and the sample spread.
        $out = [];
        foreach ($byreviewer as $userid => $reviewers) {
            $list = [];
            $lighter = [];
            foreach ($reviewers as $entries) {
                $roundweights = array_sum(array_column($entries, 1));
                $list[] = $roundweights > 0 ? array_sum(array_map(fn($e) => $e[0] * $e[1], $entries)) / $roundweights
                    : array_sum(array_column($entries, 0)) / count($entries);
                $lighter[] = array_sum(array_column($entries, 2)) / count($entries);
            }
            $n = count($list);
            $total = array_sum($lighter);
            $m = array_sum(array_map(fn($v, $w) => $v * $w, $list, $lighter)) / $total;
            $s = $n > 1 ? sqrt(array_sum(array_map(fn($v, $w) => $w * ($v - $m) ** 2, $list, $lighter)) / $total
                * $n / ($n - 1)) : 0.0;
            // Step 4: the ranked score.
            $r = max(0.0, $m - $settings->k * $s / sqrt($n));
            $out[$userid] = (object)['adjusted' => $kept[$userid], 'values' => $list, 'm' => $m, 's' => $s, 'n' => $n,
                'r' => $n >= $settings->min ? $r : null, 'f' => null, 'mark' => null];
        }
        // Step 5: scaled to the pool's best, with the floor.
        $ranked = array_filter(array_map(fn($p) => $p->r, $out), fn($r) => $r !== null);
        $best = $ranked ? max($ranked) : 0.0;
        foreach ($out as $person) {
            if ($person->r === null) {
                continue;
            }
            $person->f = $best > 0 ? $person->r / $best : 0.0;
            if ($settings->floor !== null) {
                $person->f = max($person->f, $settings->floor);
            }
            $person->mark = $max * $person->f;
        }
        return $out;
    }

    /**
     * The mean and the spread (population standard deviation) of some scores.
     *
     * @param float[] $scores The scores.
     * @return float[] [mean, spread]
     */
    public static function stats(array $scores): array {
        $n = count($scores);
        if (!$n) {
            return [0.0, 0.0];
        }
        $mean = array_sum($scores) / $n;
        return [$mean, sqrt(array_sum(array_map(fn($v) => ($v - $mean) ** 2, $scores)) / $n)];
    }

    /**
     * Step 6: the contribution mark blended with the review mark, then the penalties for not taking part, the grade floor
     * and the limits as the calculator applies them; the breakdown says each part.
     *
     * The contribution mark is the calculator's after the factor cap of P12 and after the calculator's own penalties, and
     * every part of the grade loses the penalties for not taking part exactly once (R103-B-31): the grade before
     * penalties (the evidence, CS3) is the blend with the uncapped contribution mark; a factor cap makes the blend again
     * with the capped one; the penalties then come off the blend, or, when the calculator took them off the contribution
     * mark itself (a formula with "applies the penalties"), off the review mark's part alone.
     *
     * @param \mod_contribution\calc\grade_result $grade The calculator's result after the factor caps (changed).
     * @param stdClass $person The person as the calculator saw them (penalty, penaltylines, teamgrade).
     * @param float $share From share().
     * @param stdClass $mark The person's entry of marks().
     * @param float $max The maximum grade.
     * @param float $floorpct The activity's grade floor, percent of the team grade.
     * @return void
     */
    public static function blend(
        \mod_contribution\calc\grade_result $grade,
        stdClass $person,
        float $share,
        stdClass $mark,
        float $max,
        float $floorpct
    ): void {
        if ($share <= 0 || $mark->mark === null || $grade->rawgrade === null) {
            return;
        }
        $review = (float)$mark->mark;
        $evidence = (float)$grade->rawgrade;
        $contribution = $grade->contribution !== null ? (float)$grade->contribution : $evidence;
        $mix = fn(float $part, float $reviewpart): float => max(0.0, min($max, (1 - $share) * $part + $share * $reviewpart));
        $cap = null;
        $lines = [];
        $before = true;
        foreach ($grade->lines as $line) {
            $before = $before && $line[0] !== 'beforepenalties';
            if ($before) {
                $lines[] = $line;
            } else if ($line[0] === 'factorcap') {
                $cap = $line[1];
            }
        }
        $lines[] = ['contributionmark', $evidence];
        foreach ($mark->pools as $pool) {
            if ($pool->mark !== null) {
                $values = ['m' => round($pool->m, 4), 's' => round($pool->s, 4), 'n' => $pool->n, 'r' => round($pool->r, 4),
                    'f' => round($pool->f, 4), 'mark' => round($pool->mark, 2)];
                $lines[] = $pool->roundid ? ['reviewmark', $values + ['round' => $pool->roundid]] : ['reviewmarkclass', $values];
            }
        }
        $first = $mix($evidence, $review);
        $lines[] = ['blend', ['weight' => round($share * 100, 2), 'contribution' => round($evidence, 2),
            'review' => round($review, 2), 'grade' => round($first, 2)]];
        $lines[] = ['beforepenalties', $first];
        $blended = $first;
        if ($cap !== null) {
            // The factor cap (P12) acts on the contribution mark: the blend again with the capped one.
            $blended = $mix($contribution, $review);
            $lines[] = ['factorcapblend', ['cap' => $cap['cap'], 'rounds' => $cap['rounds'],
                'contribution' => round($contribution, 2), 'grade' => round($blended, 2)]];
        }
        foreach ($person->penaltylines ?? [] as $line) {
            $lines[] = $line;
        }
        $result = $blended;
        $penalty = (float)($person->penalty ?? 0);
        if ($penalty > 0 && $grade->penaltiesapplied) {
            // The calculator took the penalties off the contribution mark: the review mark's part loses them, once.
            $result = $mix($contribution, $review * (1 - $penalty / 100));
            $lines[] = ['penaltyreview', $penalty];
        } else if ($penalty > 0) {
            $result = $result * (1 - $penalty / 100);
            $lines[] = ['penalty', $penalty];
        }
        $floor = $person->teamgrade !== null ? $floorpct / 100 * (float)$person->teamgrade : 0.0;
        if ($floor > 0 && $result < $floor) {
            $result = $floor;
            $lines[] = ['floor', $floor];
        }
        $result = max(0.0, min($max, $result));
        $lines[] = ['final', $result];
        $grade->rawgrade = round($first, 5);
        $grade->contribution = round($blended, 5);
        $grade->grade = round($result, 5);
        $grade->lines = $lines;
    }
}
