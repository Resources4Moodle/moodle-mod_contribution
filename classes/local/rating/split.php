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

namespace mod_contribution\local\rating;

use mod_contribution\local\integrity\checks;
use mod_contribution\rank\method_base;
use stdClass;

/**
 * One card's split as a rater gives it: the people of the card who are rated, their values, whether the split is level
 * or nearly so (the confirm step), the split the evidence answers propose and the people whose points differ from it
 * beyond the tolerance.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class split {
    /**
     * The rows of a card that take part in its split, in the order shown.
     *
     * @param stdClass $card The card.
     * @param array $skip allocationid => true for the rows marked "couldn't observe".
     * @return stdClass[] Row key => row.
     */
    public static function rows(stdClass $card, array $skip): array {
        if (!empty($card->selfplacement)) {
            return [];
        }
        $rows = array_filter(
            method_base::stored_keys($card),
            fn($row) => !$row->isself && !isset($skip[$row->allocationid])
        );
        uasort($rows, fn($a, $b) => $a->displayorder <=> $b->displayorder ?: $a->allocationid <=> $b->allocationid);
        return $rows;
    }

    /**
     * The threshold at or below which a card of a round counts as nearly level, in points per 100: the method's own, or
     * the site's for a method without one (a scale), as the integrity check "Equal and near-equal shares" takes it.
     *
     * @param task $task The task.
     * @return float
     */
    public static function near_equal(task $task): float {
        return $task->method->near_equal($task->config) ?? checks::setting('integrity_flatshares_spread');
    }

    /**
     * Whether a card is level or nearly so and the round asks the rater to confirm it: at least two people, every one
     * of them given a value on every criterion, and a spread (over the criteria, by their weights) at or below the
     * round's near-equal threshold.
     *
     * @param task $task The task.
     * @param stdClass $card The card.
     * @param array $values criterionid => [row key => value].
     * @param array $skip allocationid => true for the rows marked "couldn't observe".
     * @return bool
     */
    public static function asks_confirmation(task $task, stdClass $card, array $values, array $skip): bool {
        $rows = self::rows($card, $skip);
        if (!$task->method->confirms_flat($task->config) || count($rows) < 2) {
            return false;
        }
        $lists = [];
        $weights = [];
        foreach ($task->criteria as $criterionid => $criterion) {
            $lists[$criterionid] = array_intersect_key($values[$criterionid] ?? [], $rows);
            $weights[$criterionid] = (float)($criterion->weight ?? 1);
            if (count($lists[$criterionid]) < count($rows)) {
                return false;
            }
        }
        $outof = $task->method->outof($card, count($rows));
        $spread = $task->method->card_spread($task->config, $lists, $weights, $outof);
        return $spread !== null && $spread <= self::near_equal($task) + 0.000001;
    }

    /**
     * Whether a card's points can be proposed from the evidence answers: a method of shares of a total, a round with
     * questions, a card with someone to rate.
     *
     * @param task $task The task.
     * @param stdClass $card The card.
     * @return bool
     */
    public static function proposes(task $task, stdClass $card): bool {
        return $task->method->proposes() && $task->questions && empty($card->selfplacement);
    }

    /**
     * The split the answers propose for a card: allocationid => points, adding up to the total (none when the card
     * proposes nothing).
     *
     * @param task $task The task.
     * @param stdClass $card The card.
     * @param array $answers allocationid => [questionid => level].
     * @param array $skip allocationid => true for the rows marked "couldn't observe".
     * @return int[]
     */
    public static function proposal(task $task, stdClass $card, array $answers, array $skip): array {
        if (!self::proposes($task, $card)) {
            return [];
        }
        $ids = array_values(array_map(fn($row) => (int)$row->allocationid, self::rows($card, $skip)));
        return evidence::proposal($task->questions, $answers, $ids, (int)($task->config['total'] ?? 100));
    }

    /**
     * Whether every evidence question is answered about everyone of a card's split: only then is the proposal the
     * rater's.
     *
     * @param task $task The task.
     * @param stdClass $card The card.
     * @param array $answers allocationid => [questionid => level].
     * @param array $skip allocationid => true for the rows marked "couldn't observe".
     * @return bool
     */
    public static function complete(task $task, stdClass $card, array $answers, array $skip): bool {
        foreach (self::rows($card, $skip) as $row) {
            if (array_diff_key($task->questions, $answers[(int)$row->allocationid] ?? [])) {
                return false;
            }
        }
        return true;
    }

    /**
     * The people of a card whose points differ from the proposal by more than the tolerance.
     *
     * @param task $task The task.
     * @param stdClass $card The card.
     * @param array $values criterionid => [row key => value].
     * @param array $answers allocationid => [questionid => level].
     * @param array $skip allocationid => true for the rows marked "couldn't observe".
     * @return array allocationid => {points, proposal}
     */
    public static function deviations(task $task, stdClass $card, array $values, array $answers, array $skip): array {
        $proposal = self::proposal($task, $card, $answers, $skip);
        // Until every question is answered about everyone, the proposal is not the rater's: no reason is asked yet.
        if (!$proposal || !self::complete($task, $card, $answers, $skip)) {
            return [];
        }
        $tolerance = evidence::tolerance((int)($task->config['total'] ?? 100));
        $out = [];
        foreach (self::rows($card, $skip) as $key => $row) {
            $given = $values[0][$key] ?? null;
            if ($given === null || $given === '' || !is_numeric($given)) {
                continue;
            }
            $proposed = $proposal[(int)$row->allocationid];
            if (abs((float)$given - $proposed) > $tolerance + 0.000001) {
                $out[(int)$row->allocationid] = (object)['points' => (float)$given, 'proposal' => $proposed];
            }
        }
        return $out;
    }
}
