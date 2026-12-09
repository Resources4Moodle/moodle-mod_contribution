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

namespace contributionrank_criteria;

use mod_contribution\rank\method_base;
use stdClass;

/**
 * Ranking by order per criterion (Section 8.2): one order list per criterion of the round, each
 * completed separately. The round's criteria (name, description, weight) are kept by the core
 * module, so that each can be mapped to outcomes.
 *
 * @package    contributionrank_criteria
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class method extends method_base {
    /**
     * Third in lists.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 30;
    }

    /**
     * Ranks per criterion.
     *
     * @return bool
     */
    public function uses_criteria(): bool {
        return true;
    }

    /**
     * An ordered list per criterion.
     *
     * @return string
     */
    public function get_widget(): string {
        return self::WIDGET_LIST;
    }

    /**
     * A round ranked per criterion needs at least one criterion.
     *
     * @param array $config The configuration (none).
     * @param array $criteria The round's criteria.
     * @return array Errors by element.
     */
    protected function check_config(array $config, array $criteria): array {
        return $criteria ? [] : ['criteria' => get_string('err_nocriteria', 'contributionrank_criteria')];
    }

    /**
     * Each criterion's list follows the rules of an order list (strict permutation, no ties).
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
     * Position p of k scores (k - p + 1) / k, per criterion.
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
