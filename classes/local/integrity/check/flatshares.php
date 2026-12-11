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

use mod_contribution\local\calculation\engine;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\checks;
use stdClass;

/**
 * Equal and near-equal shares (SPEC 23.7, the owner's E1: "If a student gives same mark to all, or everyone gives the
 * same mark to all, the collusion becomes hard to detect"): a rater whose list on a card is level or nearly so (its
 * spread as the round's method measures it, method_base::spread(): for points the highest share less the lowest in
 * points of 100, for a scale the highest step less the lowest over the steps, whatever the level or the list's length;
 * at or below the round's near-equal threshold, or the site's for a method without one) is a warning; a team
 * where at least the site's share of the raters are (default 60 per cent) is high. A list of one person says nothing.
 *
 * In a round rated across teams the raters of one team rating a card are counted together and the flag is filed under
 * the raters' team.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flatshares extends check_base {
    /** @var array [round id, threshold] worked out once per round. */
    protected $threshold = [0, 0.0];

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'flatshares';
    }

    /**
     * The round's near-equal threshold: its method's, or the site's.
     *
     * @param stdClass $round The round.
     * @return float
     */
    protected function threshold(stdClass $round): float {
        if ($this->threshold[0] !== (int)$round->id) {
            $this->threshold = [(int)$round->id, self::threshold_of($round)];
        }
        return $this->threshold[1];
    }

    /**
     * A round's near-equal threshold in points per 100: its method's, or the site's.
     *
     * @param stdClass $round The round.
     * @return float
     */
    public static function threshold_of(stdClass $round): float {
        $setup = engine::round_setup($round);
        return $setup->method->near_equal($setup->config) ?? checks::setting('integrity_flatshares_spread');
    }

    /**
     * Whether a rater's list on a card is level or nearly so (E1): its spread, as the round's method measures it
     * (team_matrix::spread()), at or below the threshold; null for a list of fewer than two people.
     *
     * @param \mod_contribution\local\integrity\team_matrix $team The card.
     * @param int $raterid The rater.
     * @param float $threshold The round's threshold.
     * @return bool|null
     */
    public static function is_flat(\mod_contribution\local\integrity\team_matrix $team, int $raterid, float $threshold): ?bool {
        $spread = $team->spread($raterid);
        return $spread === null ? null : $spread <= $threshold + 0.000001;
    }

    /**
     * The flat raters and the flat teams of some cards.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $threshold = $this->threshold($round);
        $share = checks::setting('integrity_flatshares_team');
        $out = [];
        foreach ($teams as $groupid => $team) {
            $byteam = [];
            foreach ($team->raters() as $raterid) {
                // The spread as the round's method measures it (G2-16): the same for a scale at any level and size.
                $spread = $team->spread($raterid);
                if ($spread === null) {
                    continue;
                }
                $teamid = self::across($round) ? $team->team_of($raterid) : (int)$groupid;
                $byteam[$teamid][$raterid] = $spread <= $threshold + 0.000001;
                if ($byteam[$teamid][$raterid]) {
                    $identity = ['rater' => $raterid, 'card' => (int)$groupid];
                    $out[] = $this->flag(self::WARN, [$raterid], $teamid, $identity + ['spread' => round($spread, 2),
                        'threshold' => $threshold], $identity);
                }
            }
            foreach ($byteam as $teamid => $raters) {
                $flat = array_keys(array_filter($raters));
                if (count($raters) >= 2 && count($flat) * 100 >= $share * count($raters)) {
                    $identity = ['card' => (int)$groupid, 'team' => (int)$teamid];
                    $out[] = $this->flag(self::HIGH, $flat, (int)$teamid, $identity + ['raters' => $flat,
                        'count' => count($flat), 'of' => count($raters)], $identity);
                }
            }
        }
        return $out;
    }
}
