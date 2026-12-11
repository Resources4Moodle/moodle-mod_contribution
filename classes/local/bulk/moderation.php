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

namespace mod_contribution\local\bulk;

use mod_contribution\local\moderation\moderator;
use mod_contribution\local\moderation\queue;
use mod_contribution\local\round\round_manager;
use mod_contribution\output\moderation_page;
use moodle_url;
use stdClass;

/**
 * The moderation's bulk actions (SPEC 23.11): the comments of the list, with its filters (round, team, marked words,
 * state), approved or withheld several at a time with one note. Each is the page's own action: a withheld comment is
 * shown again only with a note, and a comment withheld takes the note.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderation extends provider {
    /** @var string[] The names of the page's filters: the list's. */
    const FILTERS = ['roundid', 'groupid', 'marked', 'state'];

    /** @var queue|null The list. */
    protected $queue = null;

    /**
     * The page's key.
     *
     * @return string
     */
    public function get_name(): string {
        return 'moderation';
    }

    /**
     * The feature of the page's actions.
     *
     * @return string
     */
    public function feature(): string {
        return 'moderate';
    }

    /**
     * The page.
     *
     * @return moodle_url
     */
    public function page_url(): moodle_url {
        return new moodle_url('/mod/contribution/moderation.php', ['id' => $this->cm->id]);
    }

    /**
     * The list.
     *
     * @return queue
     */
    protected function queue(): queue {
        if ($this->queue === null) {
            $state = in_array($this->filters['state'], queue::FILTERS, true) ? $this->filters['state'] : '';
            $this->queue = new queue(
                $this->contribution,
                $this->allowed,
                (int)$this->filters['roundid'],
                (int)$this->filters['groupid'],
                !empty($this->filters['marked']),
                $state
            );
        }
        return $this->queue;
    }

    /**
     * The filters' choices.
     *
     * @return array
     */
    public function filter_choices(): array {
        $rounds = [0 => get_string('bulk_allrounds', 'mod_contribution')];
        foreach ($this->queue()->rounds() as $round) {
            $rounds[(int)$round->id] = format_string($round->name, true, ['context' => $this->context]);
        }
        $teams = [0 => get_string('bulk_allteams', 'mod_contribution')];
        foreach ($this->queue()->teams() as $groupid => $name) {
            $teams[(int)$groupid] = format_string($name, true, ['context' => $this->context]);
        }
        $states = ['' => get_string('bulk_all', 'mod_contribution')];
        foreach (queue::FILTERS as $state) {
            $states[$state] = get_string($state === queue::TOLOOK ? 'moderation_filter_state_tolook'
                : 'moderation_state_' . $state, 'mod_contribution');
        }
        return ['roundid' => $rounds, 'groupid' => $teams, 'marked' => [0 => get_string(
            'moderation_filter_words_all',
            'mod_contribution'
        ), 1 => get_string('moderation_filter_words_marked', 'mod_contribution')], 'state' => $states];
    }

    /**
     * The comments that match the filters: ratingid => whom it is about, who wrote it, where, and its state.
     *
     * @return string[]
     */
    public function items(): array {
        global $DB;
        $comments = $this->queue()->comments();
        $ids = [];
        foreach ($comments as $comment) {
            $ids[] = (int)$comment->rateeid;
            $ids[] = (int)$comment->raterid;
        }
        $names = [];
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        foreach ($ids ? $DB->get_records_list('user', 'id', array_unique($ids), '', $fields) : [] as $user) {
            $names[(int)$user->id] = fullname($user);
        }
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        $teams = $this->queue()->teams();
        $out = [];
        foreach ($comments as $ratingid => $comment) {
            $round = $rounds[(int)$comment->roundid] ?? null;
            if (!$round) {
                continue;
            }
            $described = moderation_page::describe(
                $comment,
                $round,
                (string)($teams[(int)$comment->groupid] ?? '-'),
                $names,
                $this->context
            );
            $out[(string)$ratingid] = get_string('bulk_item_comment', 'mod_contribution', (object)[
                'title' => $described['title'], 'byline' => $described['byline'],
                'state' => get_string('moderation_state_' . queue::state_of($comment), 'mod_contribution')]);
        }
        return $out;
    }

    /**
     * Approve, withhold.
     *
     * @return stdClass[]
     */
    public function actions(): array {
        return ['approve' => (object)['label' => get_string('bulk_moderation_approve', 'mod_contribution'),
            'feature' => 'moderate'], 'withhold' => (object)['label' => get_string(
                'bulk_moderation_withhold',
                'mod_contribution'
            ), 'feature' => 'moderate']];
    }

    /**
     * Withholding needs a note.
     *
     * @param string $action The action.
     * @param array $params note.
     * @return string|null
     */
    public function check_params(string $action, array $params): ?string {
        return $action === 'withhold' && trim((string)($params['note'] ?? '')) === '' ? 'err_moderation_note' : null;
    }

    /**
     * The page's own checks are the action's (approved already, withheld without a note).
     *
     * @param string $id The rating.
     * @param string $action The action.
     * @return string|null
     */
    public function check(string $id, string $action): ?string {
        return null;
    }

    /**
     * The page's own action.
     *
     * @param string $id The rating.
     * @param string $action The action.
     * @param array $params note.
     * @return void
     */
    public function run(string $id, string $action, array $params): void {
        $note = trim((string)($params['note'] ?? ''));
        if ($action === 'approve') {
            moderator::approve($this->contribution, (int)$id, $this->viewer, $this->allowed, $note);
        } else {
            moderator::withhold($this->contribution, (int)$id, $note, $this->viewer, $this->allowed);
        }
    }
}
