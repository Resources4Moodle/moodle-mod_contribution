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
use mod_contribution\local\integrity\checks;
use mod_contribution\local\integrity\team_matrix;
use stdClass;

/**
 * Blocs (SPEC 23.7, the owner's E5): raters of the same card whose lists agree far more than the round's raters usually
 * agree, and together disagree with the card's other raters. Two raters' difference is the mean absolute difference of
 * their relative scores over the people both rated (other than themselves, at least two); a pair is near-identical when
 * it is at most the site's tolerance (default 0.05) and at most the site's share (default 25 per cent) of the round's
 * median difference. Near-identical pairs that join up form a group. A group that holds every rater of its team on the
 * card is no bloc (R103-B-40): a whole team that agrees an order, or splits its points in the same proportions, is the
 * identical check's.
 *
 * A group is a bloc only when it disagrees with the view of at least two other raters of the card (R103-B-53): the
 * largest difference of the two views (agreement::apart()) at least half the least difference of favour, in the
 * method's own unit. A group that agrees with the others is honest agreement, however close; a group of all the raters
 * but one has only one other rater to compare with, so the ratings cannot tell whether the group copied or the one is
 * out of line, and the card gets one note ("info") naming nobody. Two raters a warning, three or more high.
 *
 * The round's median is known only once every card has been read: the differences are counted in steps of 0.001 as the
 * cards come (so a round of any size costs little memory), the near-identical pairs and each card's raters kept, and
 * the blocs found after.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class blocs extends check_base {
    /** @var int[] Differences counted in steps of 0.001: step => how many pairs. */
    protected $histogram = [];
    /** @var array Near-identical pairs: card => [[rater a, rater b, difference, team]]. */
    protected $close = [];
    /** @var int The round the counts belong to. */
    protected $roundid = 0;
    /** @var array card => [the raters' team => how many of its raters rated the card]. */
    protected $ofteam = [];
    /** @var team_matrix[] The cards that hold near-identical pairs, to compare a group with the card's other raters. */
    protected $cards = [];

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'blocs';
    }

    /**
     * The mean absolute difference of two raters over the people both rated other than themselves, or null with fewer
     * than two.
     *
     * @param team_matrix $team The card.
     * @param int $a A rater.
     * @param int $b Another.
     * @param bool $ranks Whether the round ranks people by their order.
     * @return float|null
     */
    public static function difference(team_matrix $team, int $a, int $b, bool $ranks = false): ?float {
        $ga = array_diff_key($team->given($a), [$b => 0]);
        $gb = array_diff_key($team->given($b), [$a => 0]);
        $common = array_intersect_key($ga, $gb);
        if (count($common) < 2) {
            return null;
        }
        // Both taken over the people in common, as if each list had held them alone (check_base::within()).
        $ga = self::within($common, $ranks);
        $gb = self::within(array_intersect_key($gb, $common), $ranks);
        $sum = 0.0;
        foreach (array_keys($common) as $rateeid) {
            $sum += abs($ga[$rateeid] - $gb[$rateeid]);
        }
        return $sum / count($common);
    }

    /**
     * Counts the differences of some cards and keeps the near-identical pairs; the flags come in after().
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[] None.
     */
    public function run(stdClass $round, array $teams): array {
        if ($this->roundid !== (int)$round->id) {
            $this->histogram = [];
            $this->close = [];
            $this->ofteam = [];
            $this->cards = [];
            $this->roundid = (int)$round->id;
        }
        $tolerance = checks::setting('integrity_blocs_tolerance');
        $ranks = self::ranks($round);
        foreach ($teams as $groupid => $team) {
            $raters = $team->raters();
            foreach ($raters as $raterid) {
                $teamid = self::across($round) ? $team->team_of($raterid) : (int)$groupid;
                $this->ofteam[(int)$groupid][$teamid] = ($this->ofteam[(int)$groupid][$teamid] ?? 0) + 1;
            }
            foreach ($raters as $i => $a) {
                foreach (array_slice($raters, $i + 1) as $b) {
                    $difference = self::difference($team, $a, $b, $ranks);
                    if ($difference === null) {
                        continue;
                    }
                    $step = (int)round($difference * 1000);
                    $this->histogram[$step] = ($this->histogram[$step] ?? 0) + 1;
                    $sameteam = $team->team_of($a) === $team->team_of($b);
                    if ($difference <= $tolerance + 0.000001 && (!self::across($round) || $sameteam)) {
                        $this->close[(int)$groupid][] = [$a, $b, $difference, self::across($round) ? $team->team_of($a)
                            : (int)$groupid];
                        $this->cards[(int)$groupid] = $team;
                    }
                }
            }
        }
        return [];
    }

    /**
     * The round's median difference, from the counts.
     *
     * @return float|null
     */
    protected function median(): ?float {
        $total = array_sum($this->histogram);
        if (!$total) {
            return null;
        }
        ksort($this->histogram);
        $seen = 0;
        $median = 0;
        foreach ($this->histogram as $step => $count) {
            $median = $step;
            $seen += $count;
            if ($seen * 2 >= $total) {
                break;
            }
        }
        return $median / 1000;
    }

    /**
     * The blocs of the round: near-identical pairs, well below the round's usual difference, joined up per card.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $found Not used.
     * @return stdClass[]
     */
    public function after(stdClass $round, array $found): array {
        $median = $this->median();
        $share = checks::setting('integrity_blocs_share') / 100;
        $kind = agreement::kind($round);
        $steps = agreement::steps($round);
        $flat = agreement::flat_threshold($round);
        $out = [];
        foreach ($this->close as $card => $pairs) {
            $parent = [];
            $find = function (int $x) use (&$parent, &$find): int {
                $parent[$x] = $parent[$x] ?? $x;
                if ($parent[$x] !== $x) {
                    $parent[$x] = $find($parent[$x]);
                }
                return $parent[$x];
            };
            $teams = [];
            foreach ($pairs as [$a, $b, $difference, $team]) {
                // Far more than usual: a round where everyone agrees closely (a median of 0) has no bloc.
                if ($median === null || $median <= 0 || $difference > $share * $median + 0.000001) {
                    continue;
                }
                $parent[$find($b)] = $find($a);
                $teams[$a] = $team;
                $teams[$b] = $team;
            }
            $blocs = [];
            foreach (array_keys($teams) as $rater) {
                $blocs[$find($rater)][] = $rater;
            }
            $matrix = $this->cards[(int)$card];
            $used = agreement::card($matrix, $kind, $steps, $flat)->kind;
            $unclear = false;
            foreach ($blocs as $members) {
                sort($members);
                $team = $teams[$members[0]];
                if (count($members) >= ($this->ofteam[(int)$card][(int)$team] ?? PHP_INT_MAX)) {
                    // Every rater of the team agrees: the identical check's, not a bloc (G2-5, R103-B-40).
                    continue;
                }
                // Compared with the card's other raters (R103-B-53): agreeing with them is no bloc; with one other
                // rater only, the ratings cannot tell who is out of line.
                $others = array_values(array_diff(array_keys(agreement::lists($matrix)), $members));
                $apart = agreement::apart($matrix, $used, $steps, $members, $others, $flat);
                // Two raters may agree by chance on a short list: a pair needs the whole least difference, a group of
                // three or more half of it.
                $least = agreement::least($used, $steps) / (count($members) >= 3 ? 2 : 1);
                if ($apart === null && count($others) < agreement::SUPPORT) {
                    // All but one of a team rated within it: nobody outside the group to compare over but the one;
                    // compared over everyone, for a note only.
                    $apart = agreement::apart($matrix, $used, $steps, $members, $others, $flat, true);
                }
                if ($apart === null || $apart < $least - 0.000001) {
                    continue;
                }
                if (
                    count($members) >= count($others)
                        || agreement::voices($matrix, $others, $used, $flat) < agreement::SUPPORT
                ) {
                    // As many raters in the group as outside it, or one rater outside: who is out of line cannot be told.
                    $unclear = true;
                    continue;
                }
                $identity = ['raters' => $members, 'card' => (int)$card];
                $out[] = $this->flag(count($members) >= 3 ? self::HIGH : self::WARN, $members, (int)$team, $identity + [
                    'median' => round($median, 3), 'apart' => round($apart, 3)], $identity);
            }
            if ($unclear) {
                $out[] = $this->cannot_tell((int)$card);
            }
        }
        $this->close = [];
        $this->histogram = [];
        $this->ofteam = [];
        $this->cards = [];
        return $out;
    }
}
