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
 * Ranking by points (Section 8.2): the rater shares a total of points; the sum must equal the total.
 *
 * The round's rule on equal points (SPEC 23.6, the owner's D of 10 December 2026): equal points allowed; ties allowed
 * but not everyone equal (the default of new rounds); or no ties, any two at least the minimum gap apart (the rule of
 * every round made before 1.0.3 that did not allow equal points). A minimum spread between the highest and the lowest
 * share may be asked; a list whose spread is at or below the near-equal threshold asks the rater to confirm it with a
 * line (the confirm step, C3). A list of one person is never held to these rules (R103-B-08).
 *
 * @package    contributionrank_points
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class method extends method_base {
    /** @var string Equal points allowed. */
    const EQUAL_ALLOWED = 'allowed';
    /** @var string Ties allowed, but not everyone equal. */
    const EQUAL_NOTALL = 'notall';
    /** @var string No two equal, and the minimum gap. */
    const EQUAL_NOTIES = 'noties';

    /**
     * Second in lists.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 20;
    }

    /**
     * The points to share (2 to 10000), the rule on equal points, the minimum gap (1 to 10000, for "no ties"), the minimum
     * spread and the near-equal threshold (points per 100 of the total, 0 to 100) and whether a near-equal split asks
     * for a confirmation.
     *
     * @return \stdClass[]
     */
    public function get_settings(): array {
        return [
            'total' => self::int_setting(100, 2, 10000),
            'equalrule' => self::select_setting(self::EQUAL_NOTALL, [self::EQUAL_ALLOWED, self::EQUAL_NOTALL,
                self::EQUAL_NOTIES]),
            'mingap' => self::int_setting(1, 1, 10000),
            'minspread' => self::int_setting(0, 0, 100),
            'nearequal' => self::int_setting(5, 0, 100),
            'confirmflat' => self::bool_setting(true),
        ];
    }

    /**
     * A configuration of a release before 1.0.3 (a backup, a template): "allow equal points" on is the rule "allowed",
     * off is "no ties"; no minimum spread and no confirm step, as those rounds had (DECISIONS R103-B-09).
     *
     * @param array $config As stored.
     * @return array
     */
    protected function read_older_config(array $config): array {
        if (array_key_exists('allowequal', $config) && !array_key_exists('equalrule', $config)) {
            $config['equalrule'] = !empty($config['allowequal']) ? self::EQUAL_ALLOWED : self::EQUAL_NOTIES;
            $config += ['minspread' => 0, 'nearequal' => 5, 'confirmflat' => 0];
        }
        unset($config['allowequal']);
        return $config;
    }

    /**
     * The minimum gap applies only to the rule "no ties", so it is shown only then.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_form_rules(\MoodleQuickForm $mform): void {
        $mform->hideIf($this->element_name('mingap'), $this->element_name('equalrule'), 'neq', self::EQUAL_NOTIES);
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
     * The settings the page's script reads: the total, the rule, the gap, the spread, the threshold and the confirm step.
     *
     * @param array $config The configuration.
     * @return array
     */
    public function export_for_page(array $config): array {
        return ['total' => (int)$config['total'], 'mingap' => (int)$config['mingap'],
            'equalrule' => (string)$config['equalrule'], 'minspread' => (int)$config['minspread'],
            'nearequal' => (int)$config['nearequal'], 'confirmflat' => (int)!empty($config['confirmflat'])];
    }

    /**
     * The round's near-equal threshold.
     *
     * @param array $config The configuration.
     * @return float|null
     */
    public function near_equal(array $config): ?float {
        return (float)$config['nearequal'];
    }

    /**
     * Whether a near-equal split asks for a confirmation.
     *
     * @param array $config The configuration.
     * @return bool
     */
    public function confirms_flat(array $config): bool {
        return !empty($config['confirmflat']);
    }

    /**
     * Points are shares of a total: the evidence answers can propose them.
     *
     * @return bool
     */
    public function proposes(): bool {
        return true;
    }

    /**
     * Points are whole numbers from 0 to the total. On submission the points of a list add up to the total and follow
     * the round's rules (SPEC 23.6): no one equal to anyone else with the minimum gap ("no ties"), not everyone equal
     * ("ties but not everyone equal"), and the minimum spread; a list of one person is held to the total only. In a
     * self-placement list the rater gives themselves their share of the total.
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
        if (count($points) < 2) {
            return $errors;
        }
        sort($points);
        if ($config['equalrule'] === self::EQUAL_NOTIES) {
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
        } else if ($config['equalrule'] === self::EQUAL_NOTALL && count(array_unique($points)) === 1) {
            $errors[] = get_string('err_points_allequal', 'contributionrank_points');
        }
        $minspread = (int)$config['minspread'];
        if ($minspread > 0 && $total > 0 && 100 * (end($points) - reset($points)) / $total < $minspread - 0.000001) {
            $errors[] = get_string('err_points_spread', 'contributionrank_points', (object)['spread' => $minspread,
                'points' => format_float($minspread * $total / 100, -1)]);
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
