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
use stdClass;

/**
 * Scapegoating (SPEC 23.7, the owner's E5, the residuals turned negative, R103-B-52): a group of at least two raters
 * who put one person far below that person's other raters. The person's raters' residuals (agreement::card(): each
 * rater's view of the person against the others', in the method's own unit), lowest first, are split where the gap is
 * widest; the split is clear when the means either side are at least the gap apart (default 0.4 of an equal share for
 * points; for a scale that share of its steps, at least two; two places for an order), the scores either side of it at
 * least half the gap apart, and the lower group at least half the gap below the others' view.
 *
 * A clear split names the lower group (high severity) only when it is fewer than the raters above it and those are at
 * least two (R103-B-48): with as many or more raters below, the ratings cannot tell a group marking an ordinary
 * member down from an honest majority with one or two friends of a member who did little (G2-12), so the card gets one
 * note ("info") naming nobody. A group of two can be named when the person has five raters or more (a team of six);
 * a group of three when they have seven or more. A rater with a favour edge is left out of the split (raising a friend
 * lowers the others of their list), and a lower group that holds a flat list (check\flatshares::is_flat()) is no group
 * marking down: such a list differentiates nobody.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scapegoat extends check_base {
    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'scapegoat';
    }

    /**
     * The clear split of a person's raters, or null: the split of the scores, lowest first, where the gap is widest, with
     * two raters or more below it and one or more above, the means at least the gap apart and the scores either side at
     * least half the gap apart.
     *
     * @param array $scores rater => residual for the person.
     * @param float $gap The least difference of the means.
     * @return array|null [the raters below, the raters above].
     */
    public static function split(array $scores, float $gap): ?array {
        asort($scores);
        $raters = array_keys($scores);
        $values = array_values($scores);
        $best = null;
        $widest = -1.0;
        for ($k = 2; $k < count($values); $k++) {
            $width = $values[$k] - $values[$k - 1];
            $low = array_slice($values, 0, $k);
            $high = array_slice($values, $k);
            $apart = array_sum($high) / count($high) - array_sum($low) / count($low);
            if ($apart >= $gap - 0.000001 && $width >= $gap / 2 - 0.000001 && $width > $widest) {
                $widest = $width;
                $best = [array_slice($raters, 0, $k), array_slice($raters, $k)];
            }
        }
        return $best;
    }

    /**
     * The lower group of a person's raters that the ratings can name, or null (R103-B-52): a clear split whose lower
     * group is fewer than the raters above it, those being at least two voices (agreement::voices(): copies of one list
     * by reviewers of one team are one voice).
     *
     * @param array $scores rater => residual for the person.
     * @param float $gap The least difference of the means.
     * @param callable|null $voices fn(int[] raters): int, how many voices some raters are; the raters themselves when
     *     none is given.
     * @return int[]|null The raters below the split.
     */
    public static function lower_group(array $scores, float $gap, ?callable $voices = null): ?array {
        $split = self::split($scores, $gap);
        if (!$split || count($split[0]) >= count($split[1])) {
            return null;
        }
        $above = $voices ? $voices($split[1]) : count($split[1]);
        return $above >= agreement::SUPPORT ? $split[0] : null;
    }

    /**
     * The people of some cards a group of raters marked down; a note for a card whose ratings cannot tell.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $kind = agreement::kind($round);
        $steps = agreement::steps($round);
        $flat = agreement::flat_threshold($round);
        $out = [];
        foreach ($teams as $groupid => $team) {
            $analysis = agreement::card($team, $kind, $steps, $flat);
            $gap = agreement::gap($analysis->kind, $steps);
            $byperson = [];
            foreach ($analysis->residuals as $raterid => $residuals) {
                if (isset($analysis->edges[$raterid])) {
                    // A rater who favours someone lowers the others of their list as they raise the friend: that is
                    // the favour check's, not marking down.
                    continue;
                }
                foreach ($residuals as $rateeid => $residual) {
                    $byperson[$rateeid][$raterid] = $residual;
                }
            }
            $unclear = false;
            ksort($byperson);
            $voices = fn(array $raters): int => agreement::voices($team, $raters, $analysis->kind, $flat);
            foreach ($byperson as $rateeid => $scores) {
                $split = self::split($scores, $gap);
                if (!$split || array_filter($split[0], fn($r) => flatshares::is_flat($team, (int)$r, $flat))) {
                    // A flat list differentiates nobody and marks nobody down (the flat-shares check's).
                    continue;
                }
                $low = self::lower_group($scores, $gap, $voices);
                if (!$low) {
                    $unclear = true;
                    continue;
                }
                sort($low);
                $identity = ['person' => (int)$rateeid, 'card' => (int)$groupid];
                $out[] = $this->flag(self::HIGH, array_merge($low, [(int)$rateeid]), (int)$groupid, $identity + [
                    'raters' => $low], $identity);
            }
            if ($unclear) {
                $out[] = $this->cannot_tell((int)$groupid);
            }
        }
        return $out;
    }
}
