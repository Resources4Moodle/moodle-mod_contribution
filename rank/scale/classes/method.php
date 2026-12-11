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

namespace contributionrank_scale;

use mod_contribution\rank\method_base;
use stdClass;

/**
 * Rating each criterion on a scale (decision D12, as WebPA and similar tools do): for every criterion
 * of the round, the rater gives each person a step from 1 to the number of steps. People are rated
 * one by one, so two people may get the same step (docs/DECISIONS.md, M3-06).
 *
 * @package    contributionrank_scale
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class method extends method_base {
    /**
     * Fourth in lists.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 40;
    }

    /**
     * Rates per criterion.
     *
     * @return bool
     */
    public function uses_criteria(): bool {
        return true;
    }

    /**
     * Each person is placed on the scale on their own (the review mark's class pool may compare them, R103-B-36).
     *
     * @return bool
     */
    public function rates_each_alone(): bool {
        return true;
    }

    /**
     * The number of steps (2 to 10, default 5).
     *
     * @return \stdClass[]
     */
    public function get_settings(): array {
        return ['steps' => self::int_setting(5, 2, 10)];
    }

    /**
     * A round rated on a scale needs at least one criterion.
     *
     * @param array $config The configuration.
     * @param array $criteria The round's criteria.
     * @return array Errors by element.
     */
    protected function check_config(array $config, array $criteria): array {
        return $criteria ? [] : ['criteria' => get_string('err_nocriteria', 'contributionrank_scale')];
    }

    /**
     * A step per person.
     *
     * @return string
     */
    public function get_widget(): string {
        return self::WIDGET_SCALE;
    }

    /**
     * The number of steps, for the page.
     *
     * @param array $config The configuration.
     * @return array
     */
    public function export_for_page(array $config): array {
        return ['steps' => (int)$config['steps']];
    }

    /**
     * Each value is a whole step from 1 to the number of steps.
     *
     * @param array $config The configuration.
     * @param stdClass $card The card.
     * @param array $values Row key => step.
     * @param bool $complete True on submission.
     * @return string[] Errors.
     */
    protected function check_values(array $config, stdClass $card, array $values, bool $complete): array {
        $steps = (int)$config['steps'];
        foreach ($values as $value) {
            if ((float)$value !== floor((float)$value) || $value < 1 || $value > $steps) {
                return [get_string('err_steps', 'contributionrank_scale', $steps)];
            }
        }
        return [];
    }

    /**
     * Step s of n scores s / n.
     *
     * @param array $config The configuration.
     * @param float $value The step.
     * @param int $outof Not used.
     * @return float
     */
    protected function score_value(array $config, float $value, int $outof): float {
        return (int)$config['steps'] > 0 ? $value / (int)$config['steps'] : 0.0;
    }

    /**
     * On a scale, the ends are the lowest and the highest step.
     *
     * @param array $config The configuration.
     * @param stdClass $card The card.
     * @param array $values Row key => step.
     * @return string[] Row keys.
     */
    public function extreme_keys(array $config, stdClass $card, array $values): array {
        $steps = (int)$config['steps'];
        return array_keys(array_filter($values, fn($v) => (int)$v === 1 || (int)$v === $steps));
    }
}
