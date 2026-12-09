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
use stdClass;

/**
 * Coordinated submission (Section 11, "timing"): at least the site's number of a team's members (default 3) submitted
 * within the site's number of seconds (default 120) of each other. Each run of such submissions is one note.
 *
 * The check looks at the raters' own teams (per_team_of_raters()): the runner gives it one matrix per team of raters
 * with their submission times, each rater once, so in a round rated across teams a cluster is noted once, under the
 * raters' own team, not on every card they rated (integrity-flags-2).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class timing extends check_base {
    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'timing';
    }

    /**
     * The check looks at the raters' own teams.
     *
     * @return bool
     */
    public function per_team_of_raters(): bool {
        return true;
    }

    /**
     * The runs of submissions close together in a round.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams of raters, each with its members' submission times.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $seconds = (int)checks::setting('integrity_timing_seconds');
        $members = (int)checks::setting('integrity_timing_members');
        $out = [];
        foreach ($teams as $groupid => $team) {
            $times = array_filter($team->times);
            asort($times);
            $raters = array_keys($times);
            $values = array_values($times);
            $n = count($values);
            $i = 0;
            while ($i < $n) {
                $j = $i;
                while ($j + 1 < $n && $values[$j + 1] - $values[$i] <= $seconds) {
                    $j++;
                }
                if ($j - $i + 1 >= $members) {
                    $cluster = array_map('intval', array_slice($raters, $i, $j - $i + 1));
                    sort($cluster);
                    $out[] = $this->flag(self::INFO, $cluster, (int)$groupid, [
                        'raters' => $cluster,
                        'seconds' => $values[$j] - $values[$i]]);
                    $i = $j + 1;
                } else {
                    $i++;
                }
            }
        }
        return $out;
    }
}
