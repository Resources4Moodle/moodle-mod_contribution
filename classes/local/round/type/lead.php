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
use mod_contribution\local\rules\allocation;
use mod_contribution\local\rules\warning;
use stdClass;

/**
 * The lead round (Section 6.1): leads rank the members of their team; members do not rate.
 *
 * Leads are not rated in this round, so the "no raters" check leaves them out; a team without a
 * lead is reported instead (noleads).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lead extends round_base {
    /** @var string Stored name. */
    const NAME = 'lead';

    /**
     * Starts with "Leads only rate".
     *
     * @return string
     */
    public function get_default_preset(): string {
        return 'leadsonly';
    }

    /**
     * Only the leads preset.
     *
     * @return string[]
     */
    public function get_allowed_presets(): array {
        return ['leadsonly'];
    }

    /**
     * Round D of the specification.
     *
     * @return string
     */
    public function get_variable_name(): string {
        return 'd';
    }

    /**
     * A team usually has one lead, so each member has one rater.
     *
     * @return int
     */
    public function default_raters(): ?int {
        return 1;
    }

    /**
     * Leads are not rated in a lead round.
     *
     * @param stdClass $participant {userid, groupid, islead}
     * @return bool
     */
    public function is_expected_ratee(stdClass $participant): bool {
        return !$participant->islead;
    }

    /**
     * Reports teams without a lead.
     *
     * @param allocation $a The allocation.
     * @return warning[]
     */
    public function validate_allocation(allocation $a): array {
        $membership = $a->get_membership();
        $without = [];
        foreach ($membership->get_teams() as $team) {
            if (!$team->members) {
                continue;
            }
            $hasleads = false;
            foreach ($team->members as $userid) {
                if ($membership->is_lead($userid)) {
                    $hasleads = true;
                    break;
                }
            }
            if (!$hasleads) {
                $without[] = $team->id;
            }
        }
        return $without ? [new warning('noleads', warning::WARNING, [], $without)] : [];
    }
}
