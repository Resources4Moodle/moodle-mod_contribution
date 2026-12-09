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

use stdClass;

/**
 * The server's check of a rater's ratings (Section 8.3; the server decides, D5). Whatever the path,
 * page, web service or command line, ratings come here as values, "couldn't observe" marks and texts.
 *
 * Always checked: every value, mark and text belongs to a pair of this rater in this round and to a
 * criterion of the round; "couldn't observe" is allowed and within its cap; the method's own rules for
 * values that can never be right (a tie in an ordered list, a value out of range). On submission also:
 * everyone not marked has a value for every criterion; the method's complete rules (permutation, totals,
 * gaps); justifications where the rater's policy asks for them, long enough after trimming and removing
 * tags; and, when the round asks what each person did well, that text for everyone rated but the rater.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class ranking_validator {
    /** @var int The longest text kept for one justification or prompt answer, in characters. */
    const MAXTEXT = 5000;

    /**
     * Checks a rater's ratings.
     *
     * @param task $task The rater's task.
     * @param array $values criterionid => [row key => value]; only the rows that have a value.
     * @param int[] $notobserved Allocation ids marked "couldn't observe".
     * @param array $texts allocationid => {justification, feedback: [prompt => text]}.
     * @param bool $complete True on submission, false for a draft.
     * @return stdClass[] Errors {key ("general", "card:<card key>" or "row:<allocation id>"), message}; none when right.
     */
    public static function check(task $task, array $values, array $notobserved, array $texts, bool $complete): array {
        $errors = [];
        $add = function (string $key, string $message) use (&$errors): void {
            $errors[] = (object)['key' => $key, 'message' => $message];
        };
        $stored = $task->stored_rows();
        $rowkeys = [];
        foreach ($stored as $allocationid => $item) {
            $rowkeys[$item->row->key] = $allocationid;
        }

        // Everything named must be this rater's, in this round.
        $foreign = array_diff(array_map('intval', $notobserved), array_keys($stored))
            || array_diff(array_map('intval', array_keys($texts)), array_keys($stored))
            || array_diff(array_map('intval', array_keys($values)), $task->criterion_ids());
        foreach ($values as $list) {
            $foreign = $foreign || array_diff(array_keys($list), array_keys($rowkeys));
        }
        if ($foreign) {
            $add('general', get_string('err_rate_notyours', 'mod_contribution'));
            return $errors;
        }

        $notobserved = array_values(array_unique(array_map('intval', $notobserved)));
        if ($notobserved && !$task->policy->allownotobserved) {
            $add('general', get_string('err_rate_notallowed', 'mod_contribution'));
        } else if (count($notobserved) > $task->policy->notobservedcap) {
            $add('general', get_string('err_rate_notobservedcap', 'mod_contribution', $task->policy->notobservedcap));
        }
        foreach ($texts as $allocationid => $text) {
            $text = (object)$text;
            $all = array_merge([(string)($text->justification ?? '')], array_map('strval', (array)($text->feedback ?? [])));
            foreach ($all as $piece) {
                if (\core_text::strlen($piece) > self::MAXTEXT) {
                    $add('row:' . (int)$allocationid, get_string(
                        'err_rate_toolong',
                        'mod_contribution',
                        $stored[(int)$allocationid]->row->label
                    ));
                    break;
                }
            }
        }

        // A person marked "couldn't observe" has no value.
        $skip = [];
        foreach ($notobserved as $allocationid) {
            $skip[$stored[$allocationid]->row->key] = true;
        }
        foreach ($values as $criterionid => $list) {
            $values[$criterionid] = array_diff_key($list, $skip);
        }

        foreach ($task->method->validate_values($task->config, $task->cards, $task->criterion_ids(), $values, $complete) as $e) {
            $add('card:' . $e->card, $e->message);
        }
        if (!$complete) {
            return $errors;
        }

        // On submission: complete lists and the justifications the policy asks for.
        $needjustify = [];
        foreach ($task->cards as $card) {
            $keys = array_diff_key(\mod_contribution\rank\method_base::stored_keys($card), $skip);
            foreach ($task->criteria as $criterion) {
                $given = array_intersect_key($values[$criterion->id] ?? [], $keys);
                if (count($given) < count($keys)) {
                    $add('card:' . $card->key, $criterion->id
                        ? get_string('err_rate_missingcriterion', 'mod_contribution', (object)['card' => $card->label,
                            'criterion' => $criterion->name])
                        : get_string('err_rate_missing', 'mod_contribution', $card->label));
                }
                if ($task->policy->justify === 'all') {
                    $needjustify += $keys;
                } else if ($task->policy->justify === 'extremes') {
                    foreach ($task->method->extreme_keys($task->config, $card, $given) as $key) {
                        $needjustify[$key] = $keys[$key];
                    }
                }
            }
        }
        foreach ($needjustify as $key => $row) {
            $text = (object)($texts[$rowkeys[$key]] ?? []);
            if (self::text_length((string)($text->justification ?? '')) < max(1, $task->policy->justifymin)) {
                $add('row:' . $rowkeys[$key], get_string('err_rate_justify', 'mod_contribution', (object)[
                    'name' => $row->label, 'min' => max(1, $task->policy->justifymin)]));
            }
        }
        // What each person did well, when the round asks (P7): everyone rated but oneself and those marked
        // "couldn't observe".
        if (!empty($task->policy->welldone)) {
            foreach ($stored as $allocationid => $item) {
                if ($item->row->isself || isset($skip[$item->row->key])) {
                    continue;
                }
                $text = (object)($texts[$allocationid] ?? []);
                $answer = (string)(((array)($text->feedback ?? []))[task::WELLDONE] ?? '');
                if (self::text_length($answer) < $task->policy->welldonemin) {
                    $add('row:' . $allocationid, get_string('err_rate_welldone', 'mod_contribution', (object)[
                        'name' => $item->row->label, 'min' => $task->policy->welldonemin]));
                }
            }
        }
        return $errors;
    }

    /**
     * The length of a text as the justification rule counts it: tags removed, spaces trimmed.
     *
     * @param string $text The text.
     * @return int Characters.
     */
    public static function text_length(string $text): int {
        return \core_text::strlen(trim(strip_tags($text)));
    }

    /**
     * The rows of a task that need a justification for given values, by the rater's policy (for the
     * page's "required" marks and progress line).
     *
     * @param task $task The task.
     * @param array $values criterionid => [row key => value].
     * @param int[] $notobserved Allocation ids marked "couldn't observe".
     * @return int[] Allocation ids.
     */
    public static function justification_needed(task $task, array $values, array $notobserved): array {
        $out = [];
        if ($task->policy->justify === 'none') {
            return $out;
        }
        $notobserved = array_flip(array_map('intval', $notobserved));
        foreach ($task->cards as $card) {
            $keys = \mod_contribution\rank\method_base::stored_keys($card);
            foreach ($keys as $key => $row) {
                if (isset($notobserved[$row->allocationid])) {
                    unset($keys[$key]);
                }
            }
            foreach ($task->criteria as $criterion) {
                $given = array_intersect_key($values[$criterion->id] ?? [], $keys);
                $chosen = $task->policy->justify === 'all' ? array_keys($keys)
                    : $task->method->extreme_keys($task->config, $card, $given);
                foreach ($chosen as $key) {
                    $out[$keys[$key]->allocationid] = $keys[$key]->allocationid;
                }
            }
        }
        sort($out);
        return array_values($out);
    }
}
