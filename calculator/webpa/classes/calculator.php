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

namespace contributioncalc_webpa;

use mod_contribution\calc\calculator_base;
use mod_contribution\calc\team_context;

/**
 * The WebPA calculator (Section 10.3, the default): the team grade scaled by the combined factor, with
 * a peer-assessed share s: grade before penalties = team grade x ((1 - s) + s x F), at most the maximum.
 *
 * With the team grade at full marks and factor limits of 0 and 1 the grade is the maximum x min(F, 1):
 * the peer part alone, which the gradebook can add to a teacher's part (owner's decision D26).
 *
 * @package    contributioncalc_webpa
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calculator extends calculator_base {
    /**
     * First in lists.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 10;
    }

    /**
     * The peer-assessed share, in percent (0 to 100, default 100).
     *
     * @return \stdClass[]
     */
    public function get_settings(): array {
        return ['share' => self::float_setting(100, 0, 100)];
    }

    /**
     * The grade of every person of the team.
     *
     * @param team_context $context The team.
     * @return \mod_contribution\calc\grade_result[] userid => result
     */
    public function calculate(team_context $context): array {
        $share = (float)($context->config['share'] ?? 100) / 100;
        $out = [];
        foreach ($context->people as $userid => $person) {
            $lines = [];
            if ($person->teamgrade === null) {
                $out[$userid] = $this->finish($context, $person, null, [['teamgrade_missing', null]], ['teamgrade_missing']);
                continue;
            }
            $team = (float)$person->teamgrade;
            $lines[] = ['teamgrade', $team];
            $lines[] = ['factor', (float)$person->factor];
            if (abs((float)$person->rawfactor - (float)$person->factor) > 0.000005) {
                $lines[] = ['factorlimited', (float)$person->rawfactor];
            }
            if ($share < 1) {
                $lines[] = ['share', $share * 100];
            }
            $rawgrade = min($context->maxgrade, $team * ((1 - $share) + $share * (float)$person->factor));
            $out[$userid] = $this->finish($context, $person, $rawgrade, $lines);
        }
        return $out;
    }
}
