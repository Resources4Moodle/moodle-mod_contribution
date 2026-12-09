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
 * The self-placement round (Section 6.1), stored as "self": each student places themselves among
 * their team; feedback only by default. The only type in which a rater may rate themselves. (The
 * class is not called "self", which PHP reserves.)
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class self_placement extends round_base {
    /** @var string Stored name. */
    const NAME = 'self';

    /**
     * Starts with "Self only".
     *
     * @return string
     */
    public function get_default_preset(): string {
        return 'selfonly';
    }

    /**
     * Only the self preset.
     *
     * @return string[]
     */
    public function get_allowed_presets(): array {
        return ['selfonly'];
    }

    /**
     * Feedback only by default.
     *
     * @return bool
     */
    public function is_feedback_only_default(): bool {
        return true;
    }

    /**
     * Round C of the specification.
     *
     * @return string
     */
    public function get_variable_name(): string {
        return 'c';
    }

    /**
     * Each person rates only themselves, so has one rater.
     *
     * @return int
     */
    public function default_raters(): ?int {
        return 1;
    }

    /**
     * Raters place themselves.
     *
     * @return bool
     */
    public function allows_self(): bool {
        return true;
    }
}
