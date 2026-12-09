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
 * Shared or copied justifications (Section 11, "text_similarity"): two raters' justifications about the same person
 * whose character trigrams have a Jaccard similarity of the site's threshold or more (default 0.8), as the quality
 * check measures it. Justifications shorter than MINLENGTH characters are not compared: short words of praise are
 * alike by nature. A warning for each such pair.
 *
 * Each text is split into trigrams once, and the pairs are found by prefix filtering (stats::similar_pairs()), so a
 * person rated by hundreds in a round rated across teams does not cost every pair (integrity-flags-5). The flag is
 * filed under the raters' own team, whose teachers look after them (integrity-flags-2): within a team that is the team;
 * across teams, raters of two different teams give one flag in each team.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class textsimilarity extends check_base {
    /** @var int The shortest justification compared, in characters. */
    const MINLENGTH = 20;

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'textsimilarity';
    }

    /**
     * The pairs of nearly identical justifications of a round.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $min = checks::setting('integrity_textsimilarity_min');
        $out = [];
        foreach ($teams as $groupid => $team) {
            $about = [];
            foreach ($team->texts as $raterid => $texts) {
                foreach ($texts as $rateeid => $text) {
                    $text = trim(strip_tags((string)$text));
                    if (\core_text::strlen($text) >= self::MINLENGTH) {
                        $about[$rateeid][(int)$raterid] = stats::trigrams($text);
                    }
                }
            }
            foreach ($about as $rateeid => $sets) {
                foreach (stats::similar_pairs($sets, $min) as [$a, $b, $similarity]) {
                    $teamsof = [(int)$groupid];
                    if (self::across($round)) {
                        $teamsof = array_values(array_unique([$team->team_of($a), $team->team_of($b)]));
                    }
                    foreach ($teamsof as $teamid) {
                        $out[] = $this->flag(
                            self::WARN,
                            [$a, $b, $rateeid],
                            $teamid,
                            ['raters' => [(int)$a, (int)$b], 'person' => (int)$rateeid, 'similarity' => round($similarity, 2),
                                'card' => (int)$groupid],
                            ['raters' => [(int)$a, (int)$b], 'person' => (int)$rateeid]
                        );
                    }
                }
            }
        }
        return $out;
    }
}
