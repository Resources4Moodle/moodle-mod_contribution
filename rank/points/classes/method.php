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

namespace contributionrank_points;

use mod_contribution\rank\method_base;
use stdClass;

/**
 * Ranking by points (Section 8.2): the rater shares a total of points; the sum must equal the
 * total, no two values may be equal, and any two must differ by at least the minimum gap.
 *
 * @package    contributionrank_points
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class method extends method_base {
    /**
     * Second in lists.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 20;
    }

    /**
     * The points to share (2 to 10000), the minimum gap (1 to 10000), and whether two people may get
     * the same points (owner's decision D27: a per-round switch, off by default, so forced ranking stays
     * the default).
     *
     * @return \stdClass[]
     */
    public function get_settings(): array {
        return [
            'total' => self::int_setting(100, 2, 10000),
            'mingap' => self::int_setting(1, 1, 10000),
            'allowequal' => self::bool_setting(false),
        ];
    }

    /**
     * The minimum gap applies only while equal points are not allowed, so it is hidden when they are.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_form_rules(\MoodleQuickForm $mform): void {
        $mform->hideIf($this->element_name('mingap'), $this->element_name('allowequal'), 'checked');
    }

    /**
     * The gap may not be larger than the total.
     *
     * @param array $config The configuration.
     * @param array $criteria Not used.
     * @return array Errors by setting key.
     */
    protected function check_config(array $config, array $criteria): array {
        return $config['mingap'] > $config['total'] ? ['mingap' => get_string('err_mingap', 'contributionrank_points')] : [];
    }

    /**
     * A number per person.
     *
     * @return string
     */
    public function get_widget(): string {
        return self::WIDGET_NUMBER;
    }

    /**
     * The total and the minimum gap, for the page's running total.
     *
     * @param array $config The configuration.
     * @return array
     */
    public function export_for_page(array $config): array {
        return ['total' => (int)$config['total'], 'mingap' => (int)$config['mingap'],
            'allowequal' => (int)!empty($config['allowequal'])];
    }

    /**
     * Points are whole numbers from 0 to the total. On submission the points of a list add up to the
     * total and, unless the round allows equal points (D27), no two are equal and any two differ by at
     * least the minimum gap (Section 8.2). In a self-placement list the rater gives themselves their
     * share of the total.
     *
     * @param array $config The configuration.
     * @param stdClass $card The card.
     * @param array $values Row key => points.
     * @param bool $complete True on submission.
     * @return string[] Errors.
     */
    protected function check_values(array $config, stdClass $card, array $values, bool $complete): array {
        $total = (int)$config['total'];
        $points = [];
        foreach ($values as $value) {
            if ((float)$value !== floor((float)$value) || $value < 0 || $value > $total) {
                return [get_string('err_points_range', 'contributionrank_points', $total)];
            }
            $points[] = (int)$value;
        }
        if (!$complete || !empty($card->selfplacement) || !$points) {
            return [];
        }
        $errors = [];
        if (array_sum($points) !== $total) {
            $errors[] = get_string('err_points_sum', 'contributionrank_points', (object)['sum' => array_sum($points),
                'total' => $total]);
        }
        if (!empty($config['allowequal'])) {
            return $errors;
        }
        sort($points);
        for ($i = 1; $i < count($points); $i++) {
            if ($points[$i] === $points[$i - 1]) {
                $errors[] = get_string('err_points_tie', 'contributionrank_points');
                break;
            }
            if ($points[$i] - $points[$i - 1] < (int)$config['mingap']) {
                $errors[] = get_string('err_points_gap', 'contributionrank_points', (int)$config['mingap']);
                break;
            }
        }
        return $errors;
    }

    /**
     * Points score their share of the total.
     *
     * @param array $config The configuration.
     * @param float $value The points.
     * @param int $outof The list's size (not needed: the share is of the total).
     * @return float
     */
    protected function score_value(array $config, float $value, int $outof): float {
        return (int)$config['total'] > 0 ? $value / (int)$config['total'] : 0.0;
    }
}
