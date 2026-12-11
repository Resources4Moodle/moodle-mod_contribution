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

use mod_contribution\rank\method_base;
use stdClass;

/**
 * One card's split as a rater gives it (SPEC 23.3, 23.5): the people of the card who are rated, their values, whether the
 * split is level or nearly so (the confirm step, C3), the split the evidence answers propose and the people whose points
 * differ from it beyond the tolerance. The rating page, the validator and the submission read it the same way.
 *
 * Only the people the card stores who are not marked "couldn't observe", never the rater's own row; a self-placement
 * card has no split.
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
     * The values of a card's split (criterion 0: the methods that propose and confirm have no criteria).
     *
     * @param stdClass $card The card.
     * @param array $values criterionid => [row key => value].
     * @param array $skip allocationid => true for the rows marked "couldn't observe".
     * @return array Row key => value, the rows given a value only.
     */
    public static function values(stdClass $card, array $values, array $skip): array {
        return array_intersect_key($values[0] ?? [], self::rows($card, $skip));
    }

    /**
     * Whether a card's split is level or nearly so and the round asks the rater to confirm it: at least two people,
     * every one of them given a value, and a spread at or below the round's near-equal threshold.
     *
     * @param task $task The task.
     * @param stdClass $card The card.
     * @param array $values criterionid => [row key => value].
     * @param array $skip allocationid => true for the rows marked "couldn't observe".
     * @return bool
     */
    public static function asks_confirmation(task $task, stdClass $card, array $values, array $skip): bool {
        $threshold = $task->method->near_equal($task->config);
        if (!$task->method->confirms_flat($task->config) || $threshold === null) {
            return false;
        }
        $rows = self::rows($card, $skip);
        $given = self::values($card, $values, $skip);
        if (count($rows) < 2 || count($given) < count($rows)) {
            return false;
        }
        $spread = $task->method->spread($task->config, $given, $task->method->outof($card, count($given)));
        return $spread !== null && $spread <= $threshold + 0.000001;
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
        if (!$proposal) {
            return [];
        }
        // Until every question is answered about everyone, the proposal is not the rater's: no reason is asked yet.
        foreach (array_keys($proposal) as $allocationid) {
            if (array_diff_key($task->questions, $answers[$allocationid] ?? [])) {
                return [];
            }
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
