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
 * Ranking by points: the rater shares a total of points; the sum must equal the total.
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

    /** @var int The most points a round can share out (the limit of "Points to share"). */
    const MOST_POINTS = 10000;

    /** @var string The minimum spread is a percentage of the total (every configuration made before release 1.0.5). */
    const SPREAD_TOTAL = 'total';
    /** @var string The minimum spread is a percentage of an equal share: the total over the people of the list. */
    const SPREAD_SHARE = 'share';

    /**
     * Second in lists.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 20;
    }

    /**
     * The points to share (2 to 10000), the rule on equal points, the minimum gap (1 to 10000, for "no ties"), the
     * minimum spread (0 to 100 per cent) and what it is a percentage of, the near-equal threshold (points per 100 of
     * the total, 0 to 100) and whether a near-equal split asks for a confirmation.
     *
     * @return \stdClass[]
     */
    public function get_settings(): array {
        return [
            'total' => self::int_setting(100, 2, self::MOST_POINTS),
            'equalrule' => self::select_setting(self::EQUAL_NOTALL, [self::EQUAL_ALLOWED, self::EQUAL_NOTALL,
                self::EQUAL_NOTIES]),
            'mingap' => self::int_setting(1, 1, 10000),
            'minspread' => self::int_setting(30, 0, 100),
            'minspreadof' => self::select_setting(self::SPREAD_SHARE, [self::SPREAD_SHARE, self::SPREAD_TOTAL]),
            'nearequal' => self::int_setting(5, 0, 100),
            'confirmflat' => self::bool_setting(true),
        ];
    }

    /**
     * A configuration of a release before 1.0.3 (a backup, a template): "allow equal points" on is the rule "allowed",
     * off is "no ties"; no minimum spread and no confirm step, as those rounds had.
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
        if (array_key_exists('minspread', $config) && !array_key_exists('minspreadof', $config)) {
            $config['minspreadof'] = self::SPREAD_TOTAL;
        }
        return $config;
    }

    /**
     * The minimum gap applies only to the rule "no ties", so it is shown only then, with the longest list it allows
     * under it.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_form_rules(\MoodleQuickForm $mform): void {
        $limit = $this->element_name(self::LIMIT);
        $mform->insertElementBefore($mform->createElement('static', $limit, ''), $this->element_name('minspread'));
        foreach ([$this->element_name('mingap'), $limit] as $element) {
            $mform->hideIf($element, $this->element_name('equalrule'), 'neq', self::EQUAL_NOTIES);
        }
        if ($this->site_default('mingap')->advanced) {
            $mform->setAdvanced($limit);
        }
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
     * The rules of a new points round an older configuration does not have: the rule on equal points where they are
     * allowed, the confirm step, the minimum spread.
     *
     * @param array $config The configuration, complete.
     * @return stdClass[] key => {set, text}
     */
    public function newer_rules(array $config): array {
        $new = $this->normalise_config([]);
        $name = fn(string $key) => get_string('setting_' . $key . '_' . $new[$key], 'contributionrank_points');
        $out = [];
        if ($config['equalrule'] === self::EQUAL_ALLOWED && $new['equalrule'] !== self::EQUAL_ALLOWED) {
            $out['equalrule'] = (object)['set' => ['equalrule' => $new['equalrule']],
                'text' => get_string('newrule_equalrule', 'contributionrank_points', $name('equalrule'))];
        }
        if (!$config['minspread'] && $new['minspread']) {
            $out['minspread'] = (object)[
                'set' => ['minspread' => $new['minspread'], 'minspreadof' => $new['minspreadof']],
                'text' => get_string('newrule_minspread', 'contributionrank_points', (object)['spread' => $new['minspread'],
                    'of' => $name('minspreadof')])];
        }
        if (!$config['confirmflat'] && $new['confirmflat']) {
            $out['confirmflat'] = (object)['set' => ['confirmflat' => 1],
                'text' => get_string('newrule_confirmflat', 'contributionrank_points')];
        }
        return $out;
    }

    /**
     * How many points apart the highest and the lowest of a list must be at least: the minimum spread of an equal share
     * or of the total, rounded up to whole points; 0 when none is asked, for a list of one person, and, for a spread of
     * an equal share, where everyone may get the same points.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list.
     * @return int
     */
    public function least_apart(array $config, int $count): int {
        $spread = (int)$config['minspread'];
        $share = $config['minspreadof'] === self::SPREAD_SHARE;
        if ($spread <= 0 || $count < 2 || ($share && $config['equalrule'] === self::EQUAL_ALLOWED)) {
            return 0;
        }
        return (int)ceil($spread * (int)$config['total'] / ($share ? $count : 1) / 100 - 0.000001);
    }

    /**
     * The gap that applies to a list under "no ties": the round's, or the largest one with which so many people can
     * still be given different points that add up to the total and are as far apart as the minimum spread asks. 0 where
     * not even a gap of 1 fits: then two people may get the same, but not everyone.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list.
     * @return int|null Null where the round has another rule, and for a list of one person.
     */
    public function least_gap(array $config, int $count): ?int {
        if ($config['equalrule'] !== self::EQUAL_NOTIES || $count < 2) {
            return null;
        }
        $total = (int)$config['total'];
        $gap = min(max(1, (int)$config['mingap']), intdiv($total, intdiv($count * ($count - 1), 2)));
        $others = intdiv(($count - 1) * ($count - 2), 2);
        return $others ? min($gap, intdiv($total - $this->least_apart($config, $count), $others)) : $gap;
    }

    /**
     * What a rater reads about the gap of a list: the round's, or a smaller one and why.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list.
     * @return string Empty where the round has another rule.
     */
    public function gap_text(array $config, int $count): string {
        $gap = $this->least_gap($config, $count);
        if ($gap === null) {
            return '';
        }
        $asked = max(1, (int)$config['mingap']);
        $key = !$gap ? 'gap_ties' : ($gap > 1 ? 'gap_apart' : 'gap_different');
        $text = get_string($key, 'contributionrank_points', $gap);
        if ($gap === $asked) {
            return $text;
        }
        $a = (object)['asked' => $asked, 'total' => (int)$config['total'], 'people' => $count];
        return $text . ' ' . get_string($gap ? 'gap_smaller' : 'gap_none', 'contributionrank_points', $a);
    }

    /**
     * The most people a list can have for "no ties" with the round's gap; null where a list may have any length.
     *
     * @param array $config The configuration, within its limits.
     * @return int|null At least 2.
     */
    public function longest_list(array $config): ?int {
        if ($config['equalrule'] !== self::EQUAL_NOTIES) {
            return null;
        }
        $count = 2;
        while ($this->least_gap($config, $count + 1) === max(1, (int)$config['mingap'])) {
            $count++;
        }
        return $count;
    }

    /**
     * The longest list in words, for the teacher who sets the round up: "With 100 points and a gap of 10, at most 5
     * people."
     *
     * @param array $config The configuration, as typed.
     * @return string Empty where a list may have any length, and while a number typed is not one the setting takes.
     */
    public function list_limit(array $config): string {
        $longest = $this->validate_config($config, []) ? null : $this->longest_list($config);
        if ($longest === null) {
            return '';
        }
        $a = (object)['total' => (int)$config['total'], 'gap' => (int)$config['mingap'], 'people' => $longest,
            'spread' => $this->least_apart($config, $longest + 1)];
        // The minimum spread is named where it is what stops a longer list.
        $spread = $this->least_gap(['minspread' => 0] + $config, $longest + 1) === $a->gap;
        return get_string($spread ? 'list_limit_spread' : 'list_limit', 'contributionrank_points', $a);
    }

    /**
     * What a list of so many people would need so that "no ties" with the round's gap can be kept: the smallest total
     * that would do, in words.
     *
     * @param array $config The configuration, within its limits.
     * @param int $count The people of the list.
     * @return string|null Null when the list can be filled in as the round asks.
     */
    public function list_needs(array $config, int $count): ?string {
        $gap = $this->least_gap($config, $count);
        if ($gap === null || $gap === max(1, (int)$config['mingap'])) {
            return null;
        }
        $total = $this->least_total($config, $count);
        return $total === null ? get_string('list_needs_none', 'contributionrank_points', self::MOST_POINTS)
            : get_string('list_needs', 'contributionrank_points', $total);
    }

    /**
     * The smallest total with which a list of so many people can keep "no ties" with the round's gap and its minimum
     * spread; null when no total a round can have would do.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list, at least 2.
     * @return int|null
     */
    public function least_total(array $config, int $count): ?int {
        $gap = max(1, (int)$config['mingap']);
        $total = max(2, $gap * intdiv($count * ($count - 1), 2));
        $others = $gap * intdiv(($count - 1) * ($count - 2), 2);
        if ($config['minspreadof'] === self::SPREAD_TOTAL && $others) {
            // The spread takes its share of any total: what is left must hold everyone but the highest.
            $left = 100 - (int)$config['minspread'];
            $total = $left > 0 ? max($total, (int)ceil(100 * $others / $left - 0.000001)) : PHP_INT_MAX;
        }
        return $total <= self::MOST_POINTS ? $total : null;
    }

    /**
     * The settings the page's script reads: the total, the rule, the gap, the spread, the threshold and the confirm
     * step.
     *
     * @param array $config The configuration.
     * @return array
     */
    public function export_for_page(array $config): array {
        return ['total' => (int)$config['total'], 'mingap' => (int)$config['mingap'],
            'equalrule' => (string)$config['equalrule'], 'minspread' => (int)$config['minspread'],
            'minspreadof' => (string)$config['minspreadof'],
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
     * Points can be moved: take one from the first person and give it to the second on one list, the other way round on
     * another, and no total has changed.
     *
     * @return bool
     */
    public function results_hide_ratings(): bool {
        return true;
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
     * Points are whole numbers from 0 to the total.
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
        $gap = $this->least_gap($config, count($points));
        $notall = $gap === 0 || $config['equalrule'] === self::EQUAL_NOTALL;
        if ($gap) {
            for ($i = 1; $i < count($points); $i++) {
                if ($points[$i] === $points[$i - 1]) {
                    $errors[] = get_string('err_points_tie', 'contributionrank_points');
                    break;
                }
                if ($points[$i] - $points[$i - 1] < $gap) {
                    $errors[] = get_string('err_points_gap', 'contributionrank_points', $gap);
                    break;
                }
            }
        } else if ($notall && count(array_unique($points)) === 1) {
            $errors[] = get_string('err_points_allequal', 'contributionrank_points');
        }
        $apart = $this->least_apart($config, count($points));
        $given = end($points) - reset($points);
        // A list refused because everyone is equal is not told so twice.
        if ($given < $apart && ($given > 0 || !$notall)) {
            $errors[] = get_string('err_points_spread', 'contributionrank_points', (object)['points' => $apart,
                'given' => $given]);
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
