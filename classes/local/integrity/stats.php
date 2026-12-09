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
 * The statistics of the integrity checks (Section 11): Kendall's tau-b, Spearman's rho and Kendall's W, and the
 * trigram similarity of justifications with the search for similar pairs.
 *
 * The rank statistics take scores keyed by person (higher is better) and use the people both lists have. Each keeps
 * its work bounded at the SPEC 18.6 scale: Kendall's W compares a bounded number of pairs of raters on a large card,
 * and the similar pairs are found without comparing every pair of texts.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stats {
    /**
     * Kendall's tau-b of two lists of scores over the people both have: from -1 (opposite orders) to 1 (the same
     * order), ties allowed; null with fewer than three people or when either list gives everyone the same score.
     *
     * @param array $x person => score.
     * @param array $y person => score.
     * @return float|null
     */
    public static function kendall_tau(array $x, array $y): ?float {
        $keys = array_values(array_intersect(array_keys($x), array_keys($y)));
        $n = count($keys);
        if ($n < 3) {
            return null;
        }
        $concordant = 0;
        $discordant = 0;
        $tiesx = 0;
        $tiesy = 0;
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $dx = $x[$keys[$i]] <=> $x[$keys[$j]];
                $dy = $y[$keys[$i]] <=> $y[$keys[$j]];
                if ($dx === 0) {
                    $tiesx++;
                }
                if ($dy === 0) {
                    $tiesy++;
                }
                if ($dx !== 0 && $dy !== 0) {
                    if ($dx === $dy) {
                        $concordant++;
                    } else {
                        $discordant++;
                    }
                }
            }
        }
        $pairs = $n * ($n - 1) / 2;
        $denominator = sqrt(($pairs - $tiesx) * ($pairs - $tiesy));
        return $denominator > 0 ? ($concordant - $discordant) / $denominator : null;
    }

    /**
     * Spearman's rho of two lists of scores over the people both have (the correlation of their ranks, equal
     * scores sharing the mean of their ranks): from -1 to 1; null with fewer than three people or when either
     * list gives everyone the same score.
     *
     * @param array $x person => score.
     * @param array $y person => score.
     * @return float|null
     */
    public static function spearman(array $x, array $y): ?float {
        $keys = array_values(array_intersect(array_keys($x), array_keys($y)));
        if (count($keys) < 3) {
            return null;
        }
        $rx = self::ranks(array_intersect_key($x, array_flip($keys)));
        $ry = self::ranks(array_intersect_key($y, array_flip($keys)));
        $mx = array_sum($rx) / count($rx);
        $my = array_sum($ry) / count($ry);
        $sxy = 0.0;
        $sxx = 0.0;
        $syy = 0.0;
        foreach ($keys as $key) {
            $sxy += ($rx[$key] - $mx) * ($ry[$key] - $my);
            $sxx += ($rx[$key] - $mx) ** 2;
            $syy += ($ry[$key] - $my) ** 2;
        }
        return $sxx > 0 && $syy > 0 ? $sxy / sqrt($sxx * $syy) : null;
    }

    /** @var int Up to this many raters every pair is compared for Kendall's W; above it, PAIRS_MAX pairs (Section 18.6). */
    const PAIRWISE_RATERS = 30;

    /** @var int About how many pairs of raters Kendall's W compares on a card of more than PAIRWISE_RATERS raters. */
    const PAIRS_MAX = 2000;

    /**
     * The pairs of raters Kendall's W compares: every pair up to PAIRWISE_RATERS raters; above it each rater with the
     * next k raters in order, round the list (k = PAIRS_MAX / m, at most (m - 1) / 2), so every rater is compared k
     * times, no pair twice, and the work stays bounded on a card rated by hundreds (a round rated across teams).
     *
     * @param int $m How many raters.
     * @return int[][] Pairs of positions [i, j].
     */
    public static function rater_pairs(int $m): array {
        $out = [];
        if ($m <= self::PAIRWISE_RATERS) {
            for ($i = 0; $i < $m; $i++) {
                for ($j = $i + 1; $j < $m; $j++) {
                    $out[] = [$i, $j];
                }
            }
            return $out;
        }
        $k = max(1, min(intdiv($m - 1, 2), intdiv(self::PAIRS_MAX, $m)));
        for ($i = 0; $i < $m; $i++) {
            for ($d = 1; $d <= $k; $d++) {
                $out[] = [$i, ($i + $d) % $m];
            }
        }
        return $out;
    }

    /**
     * Kendall's W of a team's raters, from their mean pairwise Spearman's rho, W = ((m - 1) * mean rho + 1) / m, which
     * allows for raters who did not rate everyone (each pair over the people both rated): from 0 (no agreement) to 1
     * (the same order); null when fewer than two pairs of raters can be compared. On a card of more than
     * PAIRWISE_RATERS raters the mean is taken over the pairs of rater_pairs().
     *
     * @param array[] $lists rater => [person => score].
     * @return float|null
     */
    public static function kendall_w(array $lists): ?float {
        $raters = array_keys($lists);
        $rhos = [];
        $compared = [];
        foreach (self::rater_pairs(count($raters)) as [$i, $j]) {
            $a = $raters[$i];
            $b = $raters[$j];
            // Each rater's own score is left out, so a self-rating cannot make two raters disagree.
            $rho = self::spearman(
                array_diff_key($lists[$a], [$a => 0, $b => 0]),
                array_diff_key($lists[$b], [$a => 0, $b => 0])
            );
            if ($rho !== null) {
                $rhos[] = $rho;
                $compared[$a] = true;
                $compared[$b] = true;
            }
        }
        if (count($rhos) < 2) {
            return null;
        }
        $m = count($compared);
        $w = (($m - 1) * (array_sum($rhos) / count($rhos)) + 1) / $m;
        return max(0.0, min(1.0, $w));
    }

    /**
     * The ranks of scores, 1 for the lowest, equal scores sharing the mean of their ranks.
     *
     * @param array $scores person => score.
     * @return array person => rank.
     */
    public static function ranks(array $scores): array {
        asort($scores);
        $keys = array_keys($scores);
        $ranks = [];
        $i = 0;
        $n = count($keys);
        while ($i < $n) {
            $j = $i;
            while ($j + 1 < $n && $scores[$keys[$j + 1]] == $scores[$keys[$i]]) {
                $j++;
            }
            $rank = ($i + $j) / 2 + 1;
            for ($k = $i; $k <= $j; $k++) {
                $ranks[$keys[$k]] = $rank;
            }
            $i = $j + 1;
        }
        return $ranks;
    }

    /**
     * The character trigrams of a text as the quality check takes them (lower case, spaces collapsed; a text shorter
     * than three characters is its own trigram), split once so a text compared with many others is read once.
     *
     * @param string $text The text.
     * @return array trigram => true
     */
    public static function trigrams(string $text): array {
        $text = \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        for ($i = 0; $i + 3 <= count($chars); $i++) {
            $out[$chars[$i] . $chars[$i + 1] . $chars[$i + 2]] = true;
        }
        if (!$out && $text !== '') {
            $out[$text] = true;
        }
        return $out;
    }

    /**
     * The Jaccard index of two sets of trigrams (0 to 1), as the quality check measures it.
     *
     * @param array $a One set (keys).
     * @param array $b The other.
     * @return float
     */
    public static function jaccard(array $a, array $b): float {
        if (!$a && !$b) {
            return 0.0;
        }
        $union = count($a + $b);
        return $union ? count(array_intersect_key($a, $b)) / $union : 0.0;
    }

    /**
     * The pairs of sets whose Jaccard index reaches a threshold, without comparing every pair: the sets are taken from
     * the smallest, each indexed by the prefix of its trigrams in the order of the rarest first, and a set is compared
     * only with those sharing a trigram of its prefix and not too small to reach the threshold (prefix filtering; two
     * sets with an index of at least t share a trigram of their prefixes of length |s| - ceil(t |s|) + 1). With a
     * threshold of 0 or less every pair is compared.
     *
     * @param array[] $sets id => [trigram => true].
     * @param float $min The threshold.
     * @return array[] [id, id, index] for each pair reaching it, the lower id first.
     */
    public static function similar_pairs(array $sets, float $min): array {
        $ids = array_keys($sets);
        $out = [];
        if ($min <= 0) {
            foreach ($ids as $i => $a) {
                foreach (array_slice($ids, $i + 1) as $b) {
                    $out[] = [min($a, $b), max($a, $b), self::jaccard($sets[$a], $sets[$b])];
                }
            }
            return $out;
        }
        $frequency = [];
        foreach ($sets as $set) {
            foreach ($set as $gram => $unused) {
                $frequency[$gram] = ($frequency[$gram] ?? 0) + 1;
            }
        }
        usort($ids, fn($a, $b) => [count($sets[$a]), $a] <=> [count($sets[$b]), $b]);
        $index = [];
        foreach ($ids as $x) {
            $grams = array_map('strval', array_keys($sets[$x]));
            // One order for every set (the rarest first, then byte order), as the prefix filter needs.
            usort($grams, fn($g, $h) => ($frequency[$g] <=> $frequency[$h]) ?: strcmp($g, $h));
            $size = count($grams);
            $prefix = array_slice($grams, 0, max(1, $size - (int)ceil($min * $size - 1e-9) + 1));
            $candidates = [];
            foreach ($prefix as $gram) {
                foreach ($index[$gram] ?? [] as $y) {
                    $candidates[$y] = true;
                }
            }
            foreach (array_keys($candidates) as $y) {
                // Taken from the smallest: |y| <= |x|, and an index of t needs |y| >= t |x|.
                if (count($sets[$y]) < $min * $size - 1e-9) {
                    continue;
                }
                $similarity = self::jaccard($sets[$x], $sets[$y]);
                if ($similarity >= $min) {
                    $out[] = [min($x, $y), max($x, $y), $similarity];
                }
            }
            foreach ($prefix as $gram) {
                $index[$gram][] = $x;
            }
        }
        usort($out, fn($p, $q) => [$p[0], $p[1]] <=> [$q[0], $q[1]]);
        return $out;
    }

    /**
     * The reliability of a rater (Section 11): (tau + 1) / 2 kept within 0.1 and 1.
     *
     * @param float $tau The rater's Kendall's tau with the team's shared order.
     * @return float
     */
    public static function reliability(float $tau): float {
        return max(0.1, min(1.0, ($tau + 1) / 2));
    }
}
