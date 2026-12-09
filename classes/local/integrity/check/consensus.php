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
use mod_contribution\local\integrity\stats;
use stdClass;

/**
 * Outlier raters and low agreement (Section 11, "consensus"): Kendall's tau between each rater's order and the shared
 * order of the team's other raters (their mean relative scores) flags a rater below the site's threshold (default
 * -0.2); Kendall's W of the team below its threshold (default 0.2) is a note. Each rater's reliability,
 * (tau + 1) / 2 kept within 0.1 and 1, goes into the flags' details; it changes no grade.
 *
 * A rater is judged only against at least MINOTHERS other raters, so two raters are never each other's "consensus"
 * (integrity-flags-9); over three people tau can only be -1, -1/3, 1/3 or 1, so there a rater below the threshold is a
 * note, and a warning from MINPEOPLE people compared. In a round rated across teams the flag about a rater is filed
 * under the rater's own team and names the team rated (integrity-flags-2); the team's low agreement stays with the
 * team rated, whose people it concerns.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class consensus extends check_base {
    /** @var int The fewest other raters a rater is compared with. */
    const MINOTHERS = 2;

    /** @var int From this many people compared a rater below the threshold is a warning; with fewer, a note. */
    const MINPEOPLE = 4;

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'consensus';
    }

    /**
     * The outlier raters and the teams with low agreement of a round.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $taumin = checks::setting('integrity_consensus_tau');
        $wmin = checks::setting('integrity_consensus_w');
        $out = [];
        foreach ($teams as $groupid => $team) {
            $reliability = [];
            $lists = [];
            $raters = $team->raters();
            foreach ($raters as $raterid) {
                $lists[$raterid] = $team->given($raterid);
                if (count($raters) - 1 < self::MINOTHERS) {
                    continue;
                }
                $shared = array_diff_key($team->consensus($raterid), [$raterid => 0]);
                $tau = stats::kendall_tau($lists[$raterid], $shared);
                if ($tau === null) {
                    continue;
                }
                $reliability[$raterid] = round(stats::reliability($tau), 3);
                if ($tau < $taumin) {
                    $compared = count(array_intersect_key($lists[$raterid], $shared));
                    $out[] = $this->flag(
                        $compared >= self::MINPEOPLE ? self::WARN : self::INFO,
                        [$raterid],
                        $team->team_of($raterid),
                        ['rater' => $raterid, 'tau' => round($tau, 3), 'reliability' => $reliability[$raterid],
                            'compared' => $compared, 'card' => (int)$groupid],
                        ['rater' => $raterid, 'card' => (int)$groupid]
                    );
                }
            }
            $w = stats::kendall_w($lists);
            if ($w !== null && $w < $wmin) {
                $people = $team->people();
                $out[] = $this->flag(self::INFO, $people, (int)$groupid, ['w' => round($w, 3),
                    'reliability' => $reliability, 'people' => $people, 'card' => (int)$groupid], ['team' => (int)$groupid]);
            }
        }
        return $out;
    }
}
