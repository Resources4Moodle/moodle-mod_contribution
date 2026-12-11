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

/**
 * The within-team round (Section 6.1): members rank the other members of their own team.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class inteam extends round_base {
    /** @var string Stored name. */
    const NAME = 'inteam';

    /**
     * Starts with "Within team, leads protected".
     *
     * @return string
     */
    public function get_default_preset(): string {
        return 'inteam_leadsprotected';
    }

    /**
     * The within-team presets and the review panel.
     *
     * @return string[]
     */
    public function get_allowed_presets(): array {
        return ['inteam', 'inteam_leadsprotected', 'panel'];
    }

    /**
     * Round A of the specification.
     *
     * @return string
     */
    public function get_variable_name(): string {
        return 'a';
    }

    /**
     * A new within-team round starts with the site's evidence questions and the nominations (SPEC 23.3, 23.4).
     *
     * @return bool
     */
    public function asks_evidence(): bool {
        return true;
    }
}
