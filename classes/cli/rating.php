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

namespace mod_contribution\cli;

use mod_contribution\local\onbehalf\entries;
use mod_contribution\local\rating\form_data;
use mod_contribution\local\rating\submission;
use mod_contribution\local\rating\task;
use mod_contribution\local\refused;

/**
 * Rating on a student's behalf from the command line (cli/rating.php, SPEC 21): the operator (--operator, who holds
 * mod/contribution:enteronbehalf) shows the task of the student named by --asuser, or submits ratings for them, through
 * the same classes and checks as the rating page, while the site allows entries on a student's behalf (setting
 * onbehalfenabled). A submission needs --reason and, unless the site makes it optional, --evidence (a file on the
 * server); it is recorded with who, why and the evidence (local\onbehalf\entries), counts at once and the student is
 * told. A draft is refused: an entry made for a student is submitted, and a draft is the student's own. A student's own
 * draft or submission is never overwritten.
 *
 * Values come as --order (the people's labels, most first, for the ordered methods) or as --ratings, a
 * JSON list of {allocationid, criterionid, value, notobserved} as the web service takes them; texts as
 * --comments, a JSON list of {allocationid, justification, feedback: {prompt: text}}.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rating extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'rating';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'task' => ['cmid!', 'roundid!'],
            'draft' => ['cmid!', 'roundid!', 'order', 'ratings', 'comments', 'extras'],
            'submit' => ['cmid!', 'roundid!', 'reason!', 'evidence', 'order', 'ratings', 'comments', 'extras'],
        ];
    }

    /**
     * Every action acts as the student named by --asuser: an entry on their behalf (SPEC 21.1).
     *
     * @return bool
     */
    public function on_behalf(): bool {
        return true;
    }

    /**
     * The operator holds mod/contribution:enteronbehalf (SPEC 21.2).
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return ['mod/contribution:enteronbehalf'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return array
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context] = $this->load_activity($options);
        $this->require_any($context, ['mod/contribution:rate']);
        $round = $this->load_round($contribution, $options);
        $studentid = (int)$this->user->id;
        if ($action === 'draft') {
            throw new refused('err_onbehalf_draft');
        }
        $task = task::for_rater($contribution, $round, $context, $studentid);
        if ($action === 'task') {
            // Showing writes nothing: not even the first view the rating page records.
            $stored = submission::get((int)$round->id, $studentid);
            $out = $task->export($stored);
            $row = $stored ? entries::for_entry(entries::RATING, (int)$stored->id) : null;
            $out['onbehalf'] = $row ? entries::mark_text($row, false) : '';
            return $out;
        }
        // Everything the entry needs, before anything is written (SPEC 21.5).
        $reason = entries::check_reason((string)$options['reason']);
        $this->runreason = $reason;
        $evidence = entries::check_evidence($options['evidence'] ?? null, $context);
        if ($refusal = entries::own_entry_refusal(entries::RATING, $contribution, (int)$round->id, $studentid)) {
            throw new refused($refusal);
        }
        if (($options['order'] ?? null) !== null) {
            if ($task->method->get_widget() !== \mod_contribution\rank\method_base::WIDGET_LIST) {
                throw new refused('err_cli_order');
            }
            [$values, $notobserved, $texts, $errors] = form_data::from_post(
                $task,
                form_data::post_from_order($task, explode(',', (string)$options['order']))
            );
        } else {
            [$values, $notobserved, $texts] = form_data::from_rows($task, self::json_option($options, 'ratings'), []);
            $errors = [];
        }
        [, , $comments] = form_data::from_rows($task, [], self::json_option($options, 'comments'));
        $texts = $comments + $texts;
        // The evidence answers, nominations, reasons and confirmations (SPEC 23.3 to 23.5), as the web service takes them:
        // --extras='{"answers": [...], "nominations": [...], "reasons": [...], "flatreasons": [...]}'.
        $extras = null;
        if (($options['extras'] ?? null) !== null) {
            $given = self::json_option($options, 'extras');
            $extras = form_data::extras_from_rows(
                (array)($given['answers'] ?? []),
                (array)($given['nominations'] ?? []),
                (array)($given['reasons'] ?? []),
                (array)($given['flatreasons'] ?? [])
            );
        }
        $result = $errors ? (object)['saved' => false, 'submitted' => false, 'errors' => $errors,
            'status' => submission::get((int)$round->id, $studentid)->status ?? submission::NOTSTARTED]
            : submission::save($task, $values, $notobserved, $texts, true, 0, false, null, $extras);
        $row = null;
        if ($result->saved && $result->submitted) {
            $row = entries::record(
                $contribution,
                $context,
                entries::RATING,
                (int)$round->id,
                (int)$result->submission->id,
                $studentid,
                (int)$this->operator->id,
                $this->sysuser,
                $this->host,
                $reason,
                $evidence
            );
        }
        return [
            'saved' => $result->saved,
            'submitted' => $result->submitted,
            'status' => $result->status,
            'errors' => array_map(fn($e) => $e->message, $result->errors),
            'onbehalfid' => $row ? (int)$row->id : 0,
        ];
    }
}
