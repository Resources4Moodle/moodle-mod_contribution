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
 * Turns what the rating page, the web service and the command line send into the values, marks and
 * texts that ranking_validator and submission work with.
 *
 * The page sends an ordered list as the row keys in order (list[card][criterion] = "a12,a15,u7"), so a
 * tie cannot be expressed by the page; a hand-made list that repeats or leaves out a person is
 * refused. Numbers and steps come as value[allocation][criterion]; "couldn't observe" as
 * notobserved[allocation]; texts as justification[allocation] and feedback[allocation][prompt]. The
 * web service and the command line send rows {allocationid, criterionid, value, notobserved} with
 * explicit positions, which the method then checks like any other value.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class form_data {
    /**
     * Cleans a nested array as sent by the rating page's form: keys become letters, digits, dashes and
     * underscores only (anything else is dropped), values plain strings. Whether a key names a pair,
     * a criterion or a prompt of the rater is checked afterwards.
     *
     * @param array $raw The submitted array.
     * @param int $depth How deep it may go.
     * @return array
     */
    public static function clean_array(array $raw, int $depth = 3): array {
        $out = [];
        foreach ($raw as $key => $value) {
            if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)$key)) {
                continue;
            }
            if (is_array($value) || is_object($value)) {
                if ($depth > 1) {
                    $out[$key] = self::clean_array((array)$value, $depth - 1);
                }
                continue;
            }
            $out[$key] = clean_param((string)$value, PARAM_RAW);
        }
        return $out;
    }

    /**
     * Reads the rating page's form.
     *
     * @param task $task The rater's task.
     * @param array $post The submitted values: list, value, notobserved, justification, feedback.
     * @return array [values (criterionid => [row key => value]), notobserved (allocation ids), texts, errors]
     */
    public static function from_post(task $task, array $post): array {
        $errors = [];
        $notobserved = [];
        foreach ((array)($post['notobserved'] ?? []) as $allocationid => $on) {
            if (!empty($on)) {
                $notobserved[] = (int)$allocationid;
            }
        }
        $values = [];
        if ($task->method->get_widget() === method_base::WIDGET_LIST) {
            $lists = (array)($post['list'] ?? []);
            $skip = array_flip($notobserved);
            foreach ($task->cards as $card) {
                foreach ($task->criterion_ids() as $criterionid) {
                    $sent = $lists[$card->key][$criterionid] ?? null;
                    if ($sent === null || $sent === '') {
                        continue;
                    }
                    $order = self::read_list($card, (string)$sent);
                    if ($order === null) {
                        $errors[] = (object)['key' => 'card:' . $card->key,
                            'message' => get_string('err_rate_list', 'mod_contribution', $card->label)];
                        continue;
                    }
                    $position = 0;
                    $stored = method_base::stored_keys($card);
                    foreach ($order as $key) {
                        $row = self::row($card, $key);
                        if (isset($stored[$key]) && isset($skip[$row->allocationid])) {
                            continue;
                        }
                        $position++;
                        if (isset($stored[$key])) {
                            $values[$criterionid][$key] = $position;
                        }
                    }
                }
            }
        } else {
            foreach ((array)($post['value'] ?? []) as $allocationid => $bycriterion) {
                foreach ((array)$bycriterion as $criterionid => $value) {
                    if ($value === '' || $value === null) {
                        continue;
                    }
                    $values[(int)$criterionid]['a' . (int)$allocationid] = is_numeric($value) ? $value + 0 : (string)$value;
                }
            }
        }
        $texts = [];
        $justifications = (array)($post['justification'] ?? []);
        $feedback = (array)($post['feedback'] ?? []);
        foreach (array_unique(array_merge(array_keys($justifications), array_keys($feedback))) as $allocationid) {
            $text = (object)['justification' => trim((string)($justifications[$allocationid] ?? '')), 'feedback' => []];
            foreach ((array)($feedback[$allocationid] ?? []) as $prompt => $answer) {
                if (in_array((string)$prompt, $task->policy->prompts, true) && trim((string)$answer) !== '') {
                    $text->feedback[(string)$prompt] = trim((string)$answer);
                }
            }
            if ($text->justification !== '' || $text->feedback) {
                $texts[(int)$allocationid] = $text;
            }
        }
        // Evidence first and the moment of rating (SPEC 23.3 to 23.5): answer[pair][question], nominate[kind],
        // proposalreason[pair], flatreason[card].
        $extras = new extras(
            (array)($post['answer'] ?? []),
            (array)($post['nominate'] ?? []),
            (array)($post['proposalreason'] ?? []),
            (array)($post['flatreason'] ?? [])
        );
        return [$values, $notobserved, $texts, $errors, $extras];
    }

    /**
     * Reads the extras as the web service and the command line send them (SPEC 23.13).
     *
     * @param array $answers Items {allocationid, questionid, level}.
     * @param array $nominations Items {kind, userid} (0 for "I would rather not say").
     * @param array $reasons Items {allocationid, text}.
     * @param array $flatreasons Items {card, text}.
     * @return extras
     */
    public static function extras_from_rows(array $answers, array $nominations, array $reasons, array $flatreasons): extras {
        $byalloc = [];
        foreach ($answers as $answer) {
            $answer = (object)$answer;
            $byalloc[(int)($answer->allocationid ?? 0)][(int)($answer->questionid ?? 0)] = $answer->level ?? null;
        }
        $kinds = [];
        foreach ($nominations as $nomination) {
            $nomination = (object)$nomination;
            $kinds[(string)($nomination->kind ?? '')] = $nomination->userid ?? null;
        }
        $why = [];
        foreach ($reasons as $reason) {
            $reason = (object)$reason;
            $why[(int)($reason->allocationid ?? 0)] = (string)($reason->text ?? '');
        }
        $flat = [];
        foreach ($flatreasons as $line) {
            $line = (object)$line;
            $flat[(string)($line->card ?? '')] = (string)($line->text ?? '');
        }
        return new extras($byalloc, $kinds, $why, $flat);
    }

    /**
     * An order given by the labels people are shown with (names in one's own team, aliases elsewhere),
     * most first, for every list of an ordered method: what the command line's --order and the test
     * step "I rank ..." send. People not named come last, in the order shown.
     *
     * @param task $task The rater's task.
     * @param string[] $labels The labels, most first.
     * @return array The post for from_post(): list[card][criterion].
     */
    public static function post_from_order(task $task, array $labels): array {
        $labels = array_values(array_map('trim', $labels));
        $post = ['list' => []];
        foreach ($task->cards as $card) {
            $keys = [];
            foreach ($card->rows as $row) {
                $at = array_search($row->label, $labels, true);
                $keys[$row->key] = $at === false ? PHP_INT_MAX : $at;
            }
            asort($keys);
            foreach ($task->criterion_ids() as $criterionid) {
                $post['list'][$card->key][$criterionid] = implode(',', array_keys($keys));
            }
        }
        return $post;
    }

    /**
     * Reads rows as the web service and the command line send them.
     *
     * @param task $task The rater's task.
     * @param array $rows Items {allocationid, criterionid, value (null when none), notobserved}.
     * @param array $comments Items {allocationid, justification, feedback: [{prompt, text}] or [prompt => text]}.
     * @return array [values, notobserved, texts]
     */
    public static function from_rows(task $task, array $rows, array $comments): array {
        $values = [];
        $notobserved = [];
        foreach ($rows as $row) {
            $row = (object)$row;
            $allocationid = (int)($row->allocationid ?? 0);
            if (!empty($row->notobserved)) {
                $notobserved[$allocationid] = $allocationid;
            }
            if (isset($row->value) && $row->value !== '') {
                $values[(int)($row->criterionid ?? 0)]['a' . $allocationid] = $row->value;
            }
        }
        $texts = [];
        foreach ($comments as $comment) {
            $comment = (object)$comment;
            $text = (object)['justification' => trim((string)($comment->justification ?? '')), 'feedback' => []];
            foreach ((array)($comment->feedback ?? []) as $prompt => $answer) {
                if (is_array($answer) || is_object($answer)) {
                    $answer = (array)$answer;
                    [$prompt, $answer] = [(string)($answer['prompt'] ?? ''), (string)($answer['text'] ?? '')];
                }
                if (in_array((string)$prompt, $task->policy->prompts, true) && trim((string)$answer) !== '') {
                    $text->feedback[(string)$prompt] = trim((string)$answer);
                }
            }
            $texts[(int)($comment->allocationid ?? 0)] = $text;
        }
        return [$values, array_values($notobserved), $texts];
    }

    /**
     * The row keys of a sent list, or null when it does not name every row of the card exactly once.
     *
     * @param stdClass $card The card.
     * @param string $sent Row keys separated by commas.
     * @return string[]|null
     */
    protected static function read_list(stdClass $card, string $sent): ?array {
        $order = array_values(array_filter(array_map('trim', explode(',', $sent)), fn($k) => $k !== ''));
        $known = array_column($card->rows, 'key');
        sort($known);
        $sorted = $order;
        sort($sorted);
        return $sorted === $known ? $order : null;
    }

    /**
     * A row of a card by its key.
     *
     * @param stdClass $card The card.
     * @param string $key The key.
     * @return stdClass|null
     */
    protected static function row(stdClass $card, string $key): ?stdClass {
        foreach ($card->rows as $row) {
            if ($row->key === $key) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Moves one person up or down in a sent list, for the page's move buttons when the browser runs no
     * script; the result is saved as a draft and shown again.
     *
     * @param task $task The rater's task.
     * @param array $post The submitted values; list is changed.
     * @param string $move "card key|criterion id|row key|up" or "...|down".
     * @return array The submitted values with the list changed.
     */
    public static function apply_move(task $task, array $post, string $move): array {
        $parts = explode('|', $move);
        if (count($parts) !== 4) {
            return $post;
        }
        [$cardkey, $criterionid, $key, $direction] = $parts;
        $card = $task->get_card($cardkey);
        if (!$card) {
            return $post;
        }
        $order = self::read_list($card, (string)($post['list'][$cardkey][$criterionid] ?? ''));
        if ($order === null) {
            $order = array_column($card->rows, 'key');
        }
        $at = array_search($key, $order, true);
        $to = $direction === 'up' ? $at - 1 : $at + 1;
        if ($at !== false && $to >= 0 && $to < count($order)) {
            [$order[$at], $order[$to]] = [$order[$to], $order[$at]];
        }
        $post['list'][$cardkey][$criterionid] = implode(',', $order);
        return $post;
    }
}
