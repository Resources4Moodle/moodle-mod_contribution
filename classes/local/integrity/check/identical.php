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

use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\checks;
use mod_contribution\local\integrity\team_matrix;
use stdClass;

/**
 * Identical orders (Section 11, "identical_vectors"): every rater of a team (at least the site's number, default 3)
 * gave the same order of the others, apart from where each rater would stand. Each two raters are compared over the
 * people both rated other than themselves, when there are at least two; orders that put everyone level are compared
 * too since release 1.0.3 (SPEC 23.7, the owner's E1: a team that agreed to give everyone the same is found), level
 * lists being the same only at the same level of the method's scores (R103-B-39). High severity.
 *
 * In a round rated across teams the raters of a card come from many teams; the check then asks whether the raters of
 * one team gave the team rated the same order (a team that agreed its ratings of another team), and files the flag
 * under the raters' team (integrity-flags-2).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class identical extends check_base {
    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'identical';
    }

    /**
     * The teams of a round whose raters gave identical orders.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $min = (int)checks::setting('integrity_identical_raters');
        $out = [];
        foreach ($teams as $groupid => $team) {
            $groups = [(int)$groupid => $team->raters()];
            if (self::across($round)) {
                $groups = [];
                foreach ($team->raters() as $raterid) {
                    $groups[$team->team_of($raterid)][] = $raterid;
                }
                ksort($groups);
            }
            foreach ($groups as $teamid => $raters) {
                if (count($raters) >= $min && self::agree($team, $raters)) {
                    $identity = ['raters' => $raters, 'card' => (int)$groupid];
                    $out[] = $this->flag(self::HIGH, $raters, (int)$teamid, $identity, $identity);
                }
            }
        }
        return $out;
    }

    /**
     * Whether some raters all gave the same order, compared two by two over the people both rated other than
     * themselves (at least two), and at least one pair was compared.
     *
     * @param team_matrix $team The card.
     * @param int[] $raters The raters.
     * @return bool
     */
    protected static function agree(team_matrix $team, array $raters): bool {
        $raters = array_values($raters);
        $compared = 0;
        foreach ($raters as $i => $a) {
            foreach (array_slice($raters, $i + 1) as $b) {
                $common = array_keys(array_diff_key(
                    array_intersect_key($team->given($a), $team->given($b)),
                    [$a => 0, $b => 0]
                ));
                if (count($common) < 2) {
                    continue;
                }
                $ordera = $team->order($a, $common);
                $orderb = $team->order($b, $common);
                // Two orders that put everyone level are identical too (SPEC 23.7, E1: no longer skipped), when at the
                // same level: all 5s and all 3s on a scale are not the same ratings (G2-14).
                $levels = count($ordera) === 1 && $team->level_of($a, $common) !== $team->level_of($b, $common);
                if ($ordera !== $orderb || $levels) {
                    return false;
                }
                $compared++;
            }
        }
        return $compared > 0;
    }
}
