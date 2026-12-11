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

use mod_contribution\local\integrity\check\favour;
use stdClass;

/**
 * Who is out of line on a card (SPEC 23.7, R103-B-48 to R103-B-55): the analysis the favour, scapegoat and bloc checks
 * share, worked out once per card.
 *
 * Each rater's list is compared with the other raters' view of the same people, each list taken over its own people
 * (check_base::within(), R103-B-22), in the ranking method's own unit (kind()): equal shares for points, steps for a
 * scale, places for an order. The residual of a rater for a person is how far the rater put the person above (or
 * below) that view.
 *
 * Who is out of line is told only by a majority of the others (R103-B-48): a rater's residual for a person counts only
 * when at least two other raters compared that person with the rest of the rater's list; a rater who singled a person
 * out (R103-B-50) by at least the least difference is an edge; the edges' own ratings are then left out of everyone
 * else's view, and the edges worked out again, until they no longer change. When they keep changing (two groups whose
 * ratings each explain the other away, as two pairs in a team of four), when an edge has fewer than two others behind
 * it, or when no rater of the card can be compared with two others at all (a team of three), the analysis says it
 * cannot tell, and the checks name nobody (R103-B-51).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class agreement {
    /** @var string Lists of values (points): residuals in equal shares of the list. */
    const VALUES = 'values';
    /** @var string Lists of steps (a scale): residuals in steps. */
    const STEPS = 'steps';
    /** @var string Orders: residuals in places. */
    const PLACES = 'places';
    /** @var int The least places a rater must move someone in an order (R103-B-49). */
    const LEAST_PLACES = 2;
    /** @var int The least steps on a scale (R103-B-49). */
    const LEAST_STEPS = 2;
    /** @var float What a scale's residual may fall short of whole steps (the others' mean step is an average). */
    const SLACK = 0.1;
    /** @var int The least other raters who compare a person with the rest of a rater's list (R103-B-48). */
    const SUPPORT = 2;
    /** @var int The most passes of the edges. */
    const PASSES = 8;
    /** @var float Rounding of comparisons. */
    const EPS = 0.000001;

    /**
     * The unit a round's lists are compared in: places for orders (the order method and order per criterion), steps for
     * a scale, equal shares otherwise (points).
     *
     * @param stdClass $round The round.
     * @return string VALUES, STEPS or PLACES.
     */
    public static function kind(stdClass $round): string {
        $method = (string)($round->rankmethod ?? '');
        if ($method === 'order' || $method === 'criteria') {
            return self::PLACES;
        }
        return $method === 'scale' ? self::STEPS : self::VALUES;
    }

    /**
     * The number of steps of a round's scale (5 when the round says none).
     *
     * @param stdClass $round The round.
     * @return int
     */
    public static function steps(stdClass $round): int {
        $config = json_decode((string)($round->rankconfig ?? ''), true);
        $steps = is_array($config) ? (int)($config['steps'] ?? 5) : 5;
        return max(2, $steps);
    }

    /**
     * A round's near-equal threshold in points per 100 (SPEC 23.6), read from its configuration: the points method's
     * own (5 when the configuration names none), the site's for the other methods (check\flatshares::threshold_of()
     * says the same through the method).
     *
     * @param stdClass $round The round.
     * @return float
     */
    public static function flat_threshold(stdClass $round): float {
        if ((string)($round->rankmethod ?? '') !== 'points') {
            return checks::setting('integrity_flatshares_spread');
        }
        $config = json_decode((string)($round->rankconfig ?? ''), true);
        return is_array($config) && isset($config['nearequal']) ? (float)$config['nearequal'] : 5.0;
    }

    /**
     * The least residual of an edge in the kind's unit (R103-B-49): the site's least difference in equal shares for
     * points (default 0.4); for a scale that share of its steps, at least two steps; two places for an order.
     *
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @return float
     */
    public static function least(string $kind, int $steps = 5): float {
        $share = checks::setting('integrity_favour_residual');
        if ($kind === self::PLACES) {
            return (float)self::LEAST_PLACES;
        }
        return $kind === self::STEPS ? max((float)self::LEAST_STEPS, $share * $steps) - self::SLACK : $share;
    }

    /**
     * The least gap of a group marking a person down in the kind's unit (R103-B-52): the site's gap in equal shares for
     * points (default 0.4); for a scale that share of its steps, at least two steps; two places for an order.
     *
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @return float
     */
    public static function gap(string $kind, int $steps = 5): float {
        $share = checks::setting('integrity_scapegoat_gap');
        if ($kind === self::PLACES) {
            return (float)self::LEAST_PLACES;
        }
        return $kind === self::STEPS ? max((float)self::LEAST_STEPS, $share * $steps) - self::SLACK : $share;
    }

    /**
     * The lists of a card: rater => [person => relative score], their own score left out, lists of two people or more.
     *
     * @param team_matrix $team The card.
     * @return array
     */
    public static function lists(team_matrix $team): array {
        $out = [];
        foreach ($team->raters() as $raterid) {
            $given = $team->given($raterid);
            if (count($given) >= 2) {
                $out[$raterid] = $given;
            }
        }
        return $out;
    }

    /**
     * The analysis of a card, worked out once per card and unit.
     *
     * @param team_matrix $team The card.
     * @param string $kind The unit (kind()).
     * @param int $steps The scale's steps.
     * @param float $flat The round's near-equal threshold (flat_threshold()).
     * @return stdClass {kind, least, residuals: rater => [person => residual], support: rater => [person => how many
     *     other raters compared the person with the rest of the rater's list], edges: rater => [person => residual],
     *     excluded: rater => [person => up or down], cannottell (bool), tellable (bool: some rater could be compared
     *     with two others)}
     */
    public static function card(team_matrix $team, string $kind, int $steps = 5, float $flat = 5.0): stdClass {
        if ($kind === self::STEPS && array_diff_key($team->scores, $team->levels)) {
            // Without the steps themselves the lists are compared as values.
            $kind = self::VALUES;
        }
        $least = self::least($kind, $steps);
        $key = $kind . ':' . $steps . ':' . $least . ':' . $flat;
        if (isset($team->analysis[$key])) {
            return $team->analysis[$key];
        }
        $lists = self::lists($team);
        $out = (object)['kind' => $kind, 'least' => $least, 'residuals' => [], 'support' => [], 'edges' => [],
            'excluded' => [], 'cannottell' => false, 'tellable' => false];
        // The ratings left out of the others' view, one at a time, the furthest first: the edges (up) and the ratings far
        // below the view (down); a rating that no longer is out of line once others are left out comes back in.
        $excluded = [];
        $seen = [self::signature([]) => true];
        $unsupported = false;
        $limit = self::PASSES * max(1, count($lists));
        for ($pass = 0; $pass < $limit; $pass++) {
            [$residuals, $support] = self::pass($team, $lists, $kind, $steps, $excluded);
            $out->residuals = $residuals;
            $out->support = $support;
            $best = null;
            $furthest = 0.0;
            $unsupported = false;
            $changed = false;
            foreach ($residuals as $raterid => $people) {
                foreach ($people as $rateeid => $residual) {
                    $backed = $support[$raterid][$rateeid] >= self::SUPPORT;
                    $out->tellable = $out->tellable || $backed;
                    $way = null;
                    if ($residual <= -$least + self::EPS && $backed) {
                        $way = 'down';
                    } else if (
                        $residual >= $least - self::EPS && self::singled(
                            $team,
                            $lists,
                            $raterid,
                            $rateeid,
                            $kind,
                            $steps
                        )
                    ) {
                        $way = $backed ? 'up' : null;
                        $unsupported = $unsupported || !$backed;
                    }
                    if (isset($excluded[$raterid][$rateeid])) {
                        if ($way !== $excluded[$raterid][$rateeid]) {
                            unset($excluded[$raterid][$rateeid]);
                            $changed = true;
                        }
                        continue;
                    }
                    if ($way && abs($residual) > $furthest + self::EPS) {
                        $best = [$raterid, $rateeid, $way];
                        $furthest = abs($residual);
                    }
                }
            }
            $excluded = array_filter($excluded);
            if ($best) {
                $excluded[$best[0]][$best[1]] = $best[2];
                $changed = true;
            }
            if (!$changed) {
                break;
            }
            $signature = self::signature($excluded);
            if (isset($seen[$signature])) {
                // The ratings explain each other away: the data cannot tell which raters are out of line.
                $out->cannottell = true;
                $excluded = [];
                [$out->residuals, $out->support] = self::pass($team, $lists, $kind, $steps, []);
                break;
            }
            $seen[$signature] = true;
        }
        $out->excluded = $excluded;
        foreach ($excluded as $raterid => $people) {
            foreach ($people as $rateeid => $way) {
                if ($way === 'up') {
                    $out->edges[$raterid][$rateeid] = round($out->residuals[$raterid][$rateeid], 3);
                }
            }
        }
        self::lone_downs($team, $lists, $out, $kind, $steps);
        self::robust($team, $lists, $out, $kind, $steps, $flat);
        if ($unsupported) {
            $out->cannottell = true;
        }
        if (!$out->residuals) {
            // No rater's list can be compared with another's at all (a team of three, where nobody else rates the same
            // two people): say so when some list puts someone ahead of the others.
            foreach ($lists as $raterid => $given) {
                foreach (array_keys($given) as $rateeid) {
                    if (self::singled($team, $lists, $raterid, (int)$rateeid, $kind, $steps)) {
                        $out->cannottell = true;
                        break 2;
                    }
                }
            }
        }
        $team->analysis[$key] = $out;
        return $out;
    }

    /**
     * One pass: each rater's residuals against the other raters' view, the edges found so far left out of that view.
     *
     * @param team_matrix $team The card.
     * @param array $lists The lists (lists()).
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @param array $excluded Ratings left out of the others' view: rater => [person => true].
     * @return array [residuals: rater => [person => residual], support: rater => [person => int]]
     */
    protected static function pass(team_matrix $team, array $lists, string $kind, int $steps, array $excluded): array {
        $ranks = $kind === self::PLACES;
        $kept = self::kept($lists, $excluded, $ranks);
        $residuals = [];
        $support = [];
        foreach ($lists as $raterid => $given) {
            $others = self::others($kept, (int)$raterid, $ranks);
            $set = [];
            foreach ($given as $rateeid => $value) {
                $count = 0;
                foreach ($others as $list) {
                    if (isset($list[$rateeid]) && count(array_intersect_key($list, $given)) >= 2) {
                        $count++;
                    }
                }
                $support[$raterid][$rateeid] = $count;
                if ($count) {
                    $set[$rateeid] = $value;
                }
            }
            if (count($set) < 2) {
                continue;
            }
            if ($ranks) {
                // An order's view of a person rests on each pair: every pair with the person needs two other raters who
                // hold both (R103-B-48); in a team of four a single rater orders each pair, and one honest swap by that
                // rater would look like two places.
                foreach (array_keys($set) as $rateeid) {
                    foreach (array_keys($set) as $otherid) {
                        if ($otherid === $rateeid) {
                            continue;
                        }
                        $voters = 0;
                        foreach ($others as $list) {
                            $voters += isset($list[$rateeid], $list[$otherid]) ? 1 : 0;
                        }
                        $support[$raterid][$rateeid] = min($support[$raterid][$rateeid], $voters);
                    }
                }
            }
            // The rater's own ratings found out of line are left out when their other ratings are measured, and each of
            // them is measured against the rest of the list alone: raising a friend, or giving someone nothing, moves
            // every other share of the list.
            $mine = array_intersect_key($excluded[$raterid] ?? [], $set);
            $rest = array_diff_key($set, $mine);
            $residuals[$raterid] = self::measure($team, $raterid, count($rest) >= 2 ? $rest : $set, $others, $kind, $steps);
            foreach (array_keys($mine) as $rateeid) {
                $over = $rest ? $rest + [$rateeid => $set[$rateeid]] : $set;
                $residuals[$raterid][$rateeid] = self::measure($team, $raterid, $over, $others, $kind, $steps)[$rateeid];
            }
        }
        return [$residuals, $support];
    }

    /**
     * A rater alone in putting some people far below the others' view, with no edge of their own, is read as having
     * singled out the rest of their list (R103-B-50): in a list of three or four, raising two friends is lowering the
     * others, and one rater marking people down is no group. Their residuals over their whole list against the others'
     * final view give their edges; the others' view is not changed.
     *
     * @param team_matrix $team The card.
     * @param array $lists The lists.
     * @param stdClass $out The analysis, its edges filled in.
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @return void
     */
    protected static function lone_downs(team_matrix $team, array $lists, stdClass $out, string $kind, int $steps): void {
        $downs = [];
        foreach ($out->excluded as $raterid => $people) {
            foreach ($people as $rateeid => $way) {
                if ($way === 'down') {
                    $downs[$rateeid][] = $raterid;
                }
            }
        }
        $kept = self::kept($lists, $out->excluded, $kind === self::PLACES);
        foreach ($out->excluded as $raterid => $people) {
            $mine = array_keys(array_filter($people, fn($way) => $way === 'down'));
            if (!$mine || isset($out->edges[$raterid])) {
                continue;
            }
            foreach ($mine as $rateeid) {
                if (count($downs[$rateeid]) > 1) {
                    continue 2;
                }
            }
            $set = array_intersect_key($lists[$raterid], array_filter($out->support[$raterid]));
            $others = self::others($kept, (int)$raterid, $kind === self::PLACES);
            $residuals = self::lone($team, (int)$raterid, $set, $others, $mine, $kind, $steps);
            foreach ($residuals as $rateeid => $residual) {
                if (
                    !in_array($rateeid, $mine, true) && $residual >= $out->least - self::EPS
                        && $out->support[$raterid][$rateeid] >= self::SUPPORT
                        && self::singled($team, $lists, $raterid, $rateeid, $kind, $steps)
                ) {
                    $out->edges[$raterid][$rateeid] = round($residual, 3);
                }
            }
        }
    }

    /**
     * A lone rater's residuals over their whole list, read as raising the people they did not put below (lone_downs()):
     * relative to the whole list for points and orders; on a scale, when the people put below are within a step of
     * where the others put them, the step differences less theirs (they are the rater's level), else as measure().
     *
     * @param team_matrix $team The card.
     * @param int $raterid The rater.
     * @param array $set person => relative score, the rater's people compared.
     * @param array $others The other raters' lists.
     * @param int[] $below The people the rater put far below the view.
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @return array person => residual.
     */
    protected static function lone(
        team_matrix $team,
        int $raterid,
        array $set,
        array $others,
        array $below,
        string $kind,
        int $steps
    ): array {
        if ($kind !== self::STEPS) {
            return self::measure($team, $raterid, $set, $others, $kind, $steps);
        }
        $differences = self::step_differences($team, $raterid, $set, $others, $steps);
        $anchor = self::median(array_values(array_intersect_key($differences, array_flip($below))) ?: [9.0]);
        if (abs($anchor) >= 1 - self::EPS) {
            // The people put below are not where the others put them either: no level to measure against.
            return self::measure($team, $raterid, $set, $others, $kind, $steps);
        }
        return array_map(fn($difference) => $difference - $anchor, $differences);
    }

    /**
     * Keeps only the edges every other rater behind them backs (R103-B-48): an edge must still be at least the least
     * difference when any one of the other raters who compared the person with the rest of the list is left out, so
     * that one honest rater's small difference the other way never doubles another's. An edge that does not hold is
     * dropped and the card cannot tell.
     *
     * @param team_matrix $team The card.
     * @param array $lists The lists.
     * @param stdClass $out The analysis, its edges filled in.
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @param float $flat The near-equal threshold.
     * @return void
     */
    protected static function robust(
        team_matrix $team,
        array $lists,
        stdClass $out,
        string $kind,
        int $steps,
        float $flat
    ): void {
        $ranks = $kind === self::PLACES;
        $kept = self::kept($lists, $out->excluded, $ranks);
        foreach ($out->edges as $raterid => $people) {
            $set = array_intersect_key($lists[$raterid], array_filter($out->support[$raterid]));
            $rest = array_diff_key($set, $out->excluded[$raterid] ?? []);
            $others = self::others($kept, (int)$raterid, $ranks);
            // Each edge measured as it was found: against the rest of the list, or over the whole list for a lone
            // rater's edges read from their ratings far below the view (lone_downs()).
            $lone = !in_array('up', $out->excluded[$raterid] ?? [], true);
            foreach (array_keys($people) as $rateeid) {
                $measured = $lone || !$rest ? $set : $rest + [$rateeid => $set[$rateeid]];
                $voices = [];
                $holds = true;
                foreach ($others as $otherid => $list) {
                    if (!isset($list[$rateeid]) || count(array_intersect_key($list, $set)) < 2) {
                        continue;
                    }
                    self::voice($voices, $team, (int)$otherid, array_intersect_key($list, $set), $ranks, $flat);
                    $without = array_diff_key($others, [$otherid => true]);
                    $below = array_keys(array_filter($out->excluded[$raterid] ?? [], fn($way) => $way === 'down'));
                    $value = ($lone ? self::lone($team, (int)$raterid, $measured, $without, $below, $kind, $steps)
                        : self::measure($team, $raterid, $measured, $without, $kind, $steps))[$rateeid] ?? 0.0;
                    $holds = $holds && $value >= $out->least - self::EPS;
                }
                // Identical flat lists are one voice, and so are copies of one list by reviewers of one team: a rater
                // contradicted only by them may be the one honest rater among copies (R103-B-48, R103-B-53).
                if (!$holds || count($voices) < self::SUPPORT) {
                    unset($out->edges[$raterid][$rateeid]);
                    $out->cannottell = true;
                }
            }
        }
        $out->edges = array_filter($out->edges);
    }

    /**
     * How many distinct voices some raters of a card are (voice()): identical flat lists one, copies of one list by
     * reviewers of one team one.
     *
     * @param team_matrix $team The card.
     * @param int[] $raterids The raters.
     * @param string $kind The unit.
     * @param float $flat The near-equal threshold.
     * @return int
     */
    public static function voices(team_matrix $team, array $raterids, string $kind, float $flat = 5.0): int {
        $voices = [];
        $lists = self::lists($team);
        foreach ($raterids as $raterid) {
            if (isset($lists[$raterid])) {
                self::voice($voices, $team, (int)$raterid, $lists[$raterid], $kind === self::PLACES, $flat);
            }
        }
        return count($voices);
    }

    /**
     * Adds a rater's list to the distinct voices behind an edge (R103-B-48). A list near-identical to one already counted
     * (the mean absolute difference over the people both hold, at least two, each list taken over them, at most the
     * site's bloc tolerance) adds no voice when both are flat (check\flatshares::is_flat(): lists that differentiate
     * nobody make one statement between them), or, in a round rated across teams, when both are by reviewers of one team
     * (who may have copied one list). Any other list is a voice of its own: team-mates rating within their team often
     * agree honestly (a whole team that agrees is the identical check's); in a team of four each other rater compares a
     * different pair, so even splits there are separate statements.
     *
     * @param array $voices The voices so far, changed: [team or "flat", list] items.
     * @param team_matrix $team The card.
     * @param int $raterid The rater whose list it is.
     * @param array $list person => score, over the people compared.
     * @param bool $ranks Orders.
     * @param float $flat The near-equal threshold.
     * @return void
     */
    protected static function voice(
        array &$voices,
        team_matrix $team,
        int $raterid,
        array $list,
        bool $ranks,
        float $flat
    ): void {
        $spread = $team->spread($raterid);
        $teamid = $spread !== null && $spread <= $flat + self::EPS ? 'flat' : $team->team_of($raterid);
        if ($teamid === 'flat' || $teamid !== (int)$team->groupid) {
            $tolerance = checks::setting('integrity_blocs_tolerance');
            foreach ($voices as $voice) {
                if ($voice[0] !== $teamid) {
                    continue;
                }
                $common = array_intersect_key($list, $voice[1]);
                if (count($common) < 2) {
                    continue;
                }
                $a = check_base::within($common, $ranks);
                $b = check_base::within(array_intersect_key($voice[1], $common), $ranks);
                $sum = 0.0;
                foreach ($a as $person => $value) {
                    $sum += abs($value - $b[$person]);
                }
                if ($sum / count($common) <= $tolerance + self::EPS) {
                    return;
                }
            }
        }
        $voices[] = [$teamid, $list];
    }

    /**
     * The other raters' lists as a rater's view takes them: without the rater's own list, and without what the others
     * gave the rater (how the others see the rater says nothing of whom the rater favours, and a partner's view of the
     * rater would carry a mutual favour into the view, A-2), each list taken over what is left.
     *
     * @param array $kept The lists as kept().
     * @param int $raterid The rater.
     * @param bool $ranks Orders.
     * @return array
     */
    protected static function others(array $kept, int $raterid, bool $ranks): array {
        $out = [];
        foreach ($kept as $otherid => $list) {
            if ((int)$otherid === $raterid) {
                continue;
            }
            if (isset($list[$raterid])) {
                unset($list[$raterid]);
                if (count($list) < 2) {
                    continue;
                }
                $list = check_base::within($list, $ranks);
            }
            $out[$otherid] = $list;
        }
        return $out;
    }

    /**
     * The lists as the others' view takes them: the ratings left out removed, each list taken over what is left.
     *
     * @param array $lists The lists.
     * @param array $excluded rater => [person => way].
     * @param bool $ranks Orders.
     * @return array rater => [person => score within what is left], lists of two people or more.
     */
    protected static function kept(array $lists, array $excluded, bool $ranks): array {
        $kept = [];
        foreach ($lists as $raterid => $given) {
            $keep = array_diff_key($given, $excluded[$raterid] ?? []);
            if (count($keep) >= 2) {
                $kept[$raterid] = check_base::within($keep, $ranks);
            }
        }
        return $kept;
    }

    /**
     * A rater's residuals over a set of their people against the other raters' view of that set, in the kind's unit.
     *
     * @param team_matrix $team The card.
     * @param int $raterid The rater.
     * @param array $set person => the rater's relative score, two people or more.
     * @param array $others The other raters' lists.
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @return array person => residual.
     */
    protected static function measure(
        team_matrix $team,
        int $raterid,
        array $set,
        array $others,
        string $kind,
        int $steps
    ): array {
        $ranks = $kind === self::PLACES;
        $own = check_base::within($set, $ranks);
        if ($ranks) {
            $view = favour::voted($others, array_keys($set));
        } else {
            $view = check_base::within(array_intersect_key(favour::fitted($others), $set), false);
        }
        $out = [];
        if ($kind === self::STEPS) {
            // A scale rates each person on their own: the rater's step less the others' mean step for the person, less
            // the rater's own leniency (the median of that difference over the rest of the list, which one rating out
            // of line does not move).
            $differences = self::step_differences($team, $raterid, $set, $others, $steps);
            foreach ($differences as $rateeid => $difference) {
                $rest = array_values(array_diff_key($differences, [$rateeid => 0]));
                $out[$rateeid] = $difference - ($rest ? self::median($rest) : 0.0);
            }
            return $out;
        }
        $unit = $kind === self::PLACES ? (count($set) + 1) / 2 : 1.0;
        foreach ($own as $rateeid => $value) {
            $out[$rateeid] = ($value - ($view[$rateeid] ?? 1.0)) * $unit;
        }
        return $out;
    }

    /**
     * On a scale, a rater's step for each person of a set less the other raters' mean step for them.
     *
     * @param team_matrix $team The card.
     * @param int $raterid The rater.
     * @param array $set person => anything, the people.
     * @param array $others The other raters' lists (whose people count).
     * @param int $steps The scale's steps.
     * @return array person => difference in steps, for the people some other rater rated.
     */
    protected static function step_differences(
        team_matrix $team,
        int $raterid,
        array $set,
        array $others,
        int $steps
    ): array {
        $out = [];
        foreach (array_keys($set) as $rateeid) {
            $sum = 0.0;
            $count = 0;
            foreach ($others as $otherid => $list) {
                if (isset($list[$rateeid])) {
                    $sum += ($team->levels[$otherid][$rateeid] ?? 0) * $steps;
                    $count++;
                }
            }
            if ($count) {
                $out[$rateeid] = ($team->levels[$raterid][$rateeid] ?? 0) * $steps - $sum / $count;
            }
        }
        return $out;
    }

    /**
     * The median of some numbers.
     *
     * @param float[] $values At least one.
     * @return float
     */
    protected static function median(array $values): float {
        sort($values);
        $n = count($values);
        return $n % 2 ? (float)$values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    /**
     * A rater's mean step over some people of their list.
     *
     * @param team_matrix $team The card.
     * @param int $raterid The rater.
     * @param int[] $people The people.
     * @param int $steps The scale's steps.
     * @return float
     */
    protected static function mean_step(team_matrix $team, int $raterid, array $people, int $steps): float {
        $levels = array_intersect_key($team->levels[$raterid] ?? [], array_flip($people));
        return $levels ? array_sum($levels) / count($levels) * $steps : 0.0;
    }

    /**
     * Whether a rater singled a person out in their own list (R103-B-50), as favour needs: for points at least half the
     * least difference above an equal share; on a scale at least a quarter of a step above their own mean step; in an
     * order above the middle of the list. A list that gives everyone about the same favours nobody.
     *
     * @param team_matrix $team The card.
     * @param array $lists The lists.
     * @param int $raterid The rater.
     * @param int $rateeid The person.
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @return bool
     */
    public static function singled(
        team_matrix $team,
        array $lists,
        int $raterid,
        int $rateeid,
        string $kind,
        int $steps
    ): bool {
        $given = $lists[$raterid] ?? [];
        if (!isset($given[$rateeid])) {
            return false;
        }
        if ($kind === self::PLACES) {
            $place = 1 + count(array_filter($given, fn($v) => $v > $given[$rateeid] + self::EPS));
            return $place < (count($given) + 1) / 2 - self::EPS;
        }
        if ($kind === self::STEPS) {
            $step = ($team->levels[$raterid][$rateeid] ?? 0) * $steps;
            return $step >= self::mean_step($team, $raterid, array_keys($given), $steps) + 0.25 - self::EPS;
        }
        $within = check_base::within($given, false);
        return $within[$rateeid] >= 1 + checks::setting('integrity_favour_residual') / 2 - self::EPS;
    }

    /**
     * How far apart a group of a card's raters and the others see the people both rated outside the group: the largest
     * difference of the group's view (its lists whole, put together as a view is) and the others' view (the ratings the
     * card's analysis found out of line left out), in the kind's unit; null with fewer than two such people.
     *
     * @param team_matrix $team The card.
     * @param string $kind The unit.
     * @param int $steps The scale's steps.
     * @param int[] $a One group of raters.
     * @param int[] $b The other.
     * @param float $flat The round's near-equal threshold.
     * @param bool $everyone Over everyone both rated, the group's members too.
     * @return float|null
     */
    public static function apart(
        team_matrix $team,
        string $kind,
        int $steps,
        array $a,
        array $b,
        float $flat = 5.0,
        bool $everyone = false
    ): ?float {
        $analysis = self::card($team, $kind, $steps, $flat);
        $kind = $analysis->kind;
        $ranks = $kind === self::PLACES;
        // The group's own lists whole; the others' as their view takes them.
        $one = array_intersect_key(self::kept(self::lists($team), [], $ranks), array_flip($a));
        $two = array_intersect_key(self::kept(self::lists($team), $analysis->excluded, $ranks), array_flip($b));
        $people = [];
        foreach ([$one, $two] as $i => $group) {
            $held = [];
            foreach ($group as $list) {
                $held += $list;
            }
            $people[$i] = $held;
        }
        // Over the people outside the group: what its members give each other is the favour check's.
        $common = array_keys(array_diff_key(array_intersect_key($people[0], $people[1]), $everyone ? [] : array_flip($a)));
        if (count($common) < 2) {
            return null;
        }
        $views = [];
        foreach ([$one, $two] as $i => $group) {
            if ($ranks) {
                $views[$i] = favour::voted($group, $common);
            } else {
                $views[$i] = check_base::within(array_intersect_key(favour::fitted($group), array_flip($common)), false);
            }
        }
        $unit = 1.0;
        if ($kind === self::PLACES) {
            $unit = (count($common) + 1) / 2;
        } else if ($kind === self::STEPS) {
            $unit = self::mean_step($team, (int)reset($a), $common, $steps);
        }
        $largest = 0.0;
        foreach ($common as $rateeid) {
            $largest = max($largest, abs($views[0][$rateeid] - $views[1][$rateeid]) * $unit);
        }
        return $largest;
    }

    /**
     * A set of ratings as one string, to compare passes.
     *
     * @param array $ratings rater => [person => true].
     * @return string
     */
    protected static function signature(array $ratings): string {
        $keys = [];
        foreach ($ratings as $raterid => $people) {
            foreach ($people as $rateeid => $way) {
                $keys[] = $raterid . ':' . $rateeid . ':' . $way;
            }
        }
        sort($keys);
        return implode(',', $keys);
    }
}
