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

namespace mod_contribution\local\round\type;

use mod_contribution\local\round\round_base;
use mod_contribution\local\round\round_settings;
use mod_contribution\local\rules\allocation;
use mod_contribution\local\rules\warning;

/**
 * The cross-team round (Section 6.1): students rank members of other teams.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class crossteam extends round_base {
    /** @var string Stored name. */
    const NAME = 'crossteam';

    /**
     * Starts with "Cross-team, paired" (Section 6.1) where the site lets teams rate each other both ways
     * by default; otherwise with "Cross-team, round robin", which never pairs two teams both ways when
     * there are three teams or more (D24, open item M3.1-OI-2).
     *
     * @return string
     */
    public function get_default_preset(): string {
        return round_settings::site_default('allowmutual')->value ? 'cross_paired' : 'cross_roundrobin';
    }

    /**
     * Teams rate other teams here, so the round has the mutual grading switch (D24).
     *
     * @return bool
     */
    public function rates_other_teams(): bool {
        return true;
    }

    /**
     * Cross-team presets and the review panel.
     *
     * @return string[]
     */
    public function get_allowed_presets(): array {
        return ['cross_all', 'cross_paired', 'cross_roundrobin', 'cross_randomn', 'panel'];
    }

    /**
     * Round B of the specification.
     *
     * @return string
     */
    public function get_variable_name(): string {
        return 'b';
    }

    /**
     * Raters come from other teams, so a team of one is rated as usual.
     *
     * @return bool
     */
    public function rates_own_team(): bool {
        return false;
    }

    /**
     * Raters see the contribution statements of the people they rate (Section 6.1).
     *
     * @return bool
     */
    public function shows_statements(): bool {
        return true;
    }

    /**
     * "Couldn't observe" is allowed by default, once per rater (Section 6.1).
     *
     * @return array
     */
    public function get_type_defaults(): array {
        return parent::get_type_defaults() + ['allownotobserved' => 1, 'notobservedcap' => 1];
    }

    /**
     * Notes leads who rate their own team in a cross-team round (leadcrosscheck, Section 7.4).
     *
     * @param allocation $a The allocation.
     * @return warning[]
     */
    public function validate_allocation(allocation $a): array {
        $membership = $a->get_membership();
        $leads = [];
        foreach ($a->get_pairs() as $raterid => $ratees) {
            if (!$membership->is_lead($raterid)) {
                continue;
            }
            $team = $membership->team_of($raterid);
            foreach ($ratees as $pair) {
                if ($pair->groupid === $team) {
                    $leads[] = $raterid;
                    break;
                }
            }
        }
        if (!$leads) {
            return [];
        }
        return [new warning('leadcrosscheck', warning::INFO, $leads)];
    }
}
