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

namespace contributionrank_order;

use mod_contribution\rank\method_base;
use stdClass;

/**
 * Ranking by order (Section 8.2): the rater puts the people rated in order, 1 to n, with no ties by
 * construction. It has no settings of its own.
 *
 * @package    contributionrank_order
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class method extends method_base {
    /**
     * First in lists: the default method.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 10;
    }

    /**
     * An ordered list.
     *
     * @return string
     */
    public function get_widget(): string {
        return self::WIDGET_LIST;
    }

    /**
     * Positions form a strict permutation of 1 to k, k being the people observed (Section 8.3); in a
     * self-placement list the rater's own position is 1 to the size of their team.
     *
     * @param array $config The configuration (none).
     * @param stdClass $card The card.
     * @param array $values Row key => position.
     * @param bool $complete True on submission.
     * @return string[] Errors.
     */
    protected function check_values(array $config, stdClass $card, array $values, bool $complete): array {
        return self::check_positions($card, $values, $complete);
    }

    /**
     * Position p of k scores (k - p + 1) / k: 1 for the first, 1/k for the last.
     *
     * @param array $config The configuration.
     * @param float $value The position.
     * @param int $outof The list's size.
     * @return float
     */
    protected function score_value(array $config, float $value, int $outof): float {
        return $outof > 0 ? ($outof - $value + 1) / $outof : 0.0;
    }
}
