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

namespace mod_contribution\local\moderation;

use mod_contribution\local\calculation\engine;
use mod_contribution\local\review\moderation;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The moderation queue (Section 12.2): every justification and prompt answer of the finished rounds that a teacher may
 * moderate (the people of their own groups when limited to them, M51-D4 and M6-D3), filtered by round, team, marked
 * words and state. The comments come from local\moderation\comments.
 *
 * A comment's state comes from the latest step of its history: waiting (nobody acted yet, or the rater submitted again
 * after an approval), approved or withheld. A comment nobody acted on is shown as written once the results are
 * released, as its round shows comments, approval being the default. "To look at" are the comments with marked words
 * that wait and that a release shows to the person rated: a round whose comments are seen by the teachers only shows
 * nothing, so its comments never wait for a look. The review list's button, the next step, the release's confirmation
 * and the final release date's notice count exactly those, and the list filtered "To look at" shows them.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class queue {
    /** @var string Nobody acted on the comment yet, or the rater submitted again after an approval. */
    const WAITING = 'waiting';
    /** @var string The latest step approved it, and the rater did not submit again since. */
    const APPROVED = 'approved';
    /** @var string The latest step withheld it. */
    const WITHHELD = 'withheld';
    /** @var string[] The states of a comment. */
    const STATES = [self::WAITING, self::APPROVED, self::WITHHELD];
    /** @var string The filter of the comments to look at: marked words, waiting, shown by a release. */
    const TOLOOK = 'tolook';
    /** @var string[] What the list's state filter takes: a state, or the comments to look at. */
    const FILTERS = [self::WAITING, self::APPROVED, self::WITHHELD, self::TOLOOK];
    /** @var int Comments on a page of the list. */
    const PERPAGE = 50;

    /** @var stdClass The activity. */
    protected $contribution;
    /** @var int[]|null The viewer's groups when limited to them, or null. */
    protected $allowed;
    /** @var int Only this round, or 0. */
    protected $roundid;
    /** @var int Only this team, or 0. */
    protected $groupid;
    /** @var bool Only comments with marked words. */
    protected $marked;
    /** @var string Only comments in this state, or to look at (FILTERS), or '' for any. */
    protected $state;
    /** @var stdClass[]|null Every comment the viewer may moderate, once read. */
    protected $all = null;
    /** @var stdClass[]|null The activity's rounds, once read. */
    protected $rounds = null;

    /**
     * Sets the list up.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for every team.
     * @param int $roundid Only this round, or 0.
     * @param int $groupid Only this team, or 0.
     * @param bool $marked Only comments with marked words.
     * @param string $state Only comments in this state, or to look at (FILTERS), or '' for any; anything else counts as ''.
     */
    public function __construct(
        stdClass $contribution,
        ?array $allowed,
        int $roundid = 0,
        int $groupid = 0,
        bool $marked = false,
        string $state = ''
    ) {
        $this->contribution = $contribution;
        $this->allowed = $allowed === null ? null : array_map('intval', $allowed);
        $this->roundid = max(0, $roundid);
        $this->groupid = max(0, $groupid);
        $this->marked = $marked;
        $this->state = in_array($state, self::FILTERS, true) ? $state : '';
    }

    /**
     * The list's filters, as the page's parameters take them.
     *
     * @return array {roundid, groupid, marked (0 or 1), state}
     */
    public function filters(): array {
        return ['roundid' => $this->roundid, 'groupid' => $this->groupid, 'marked' => (int)$this->marked,
            'state' => $this->state];
    }

    /**
     * A comment's state. The latest step decides, except that an approval no longer covers a comment the rater
     * submitted again after it (local\moderation\comments): that comment waits again. A withholding still holds.
     *
     * @param stdClass $comment A comment of local\moderation\comments::read().
     * @return string WAITING, APPROVED or WITHHELD.
     */
    public static function state_of(stdClass $comment): string {
        if ($comment->action === null) {
            return self::WAITING;
        }
        if ($comment->action === moderation::WITHHOLD) {
            return self::WITHHELD;
        }
        return empty($comment->changed) ? self::APPROVED : self::WAITING;
    }

    /**
     * Every comment the viewer may moderate, whatever the filters.
     *
     * @return stdClass[] ratingid => comment (local\moderation\comments::read()), by round, team and person rated.
     */
    public function all(): array {
        if ($this->all === null) {
            $this->all = comments::read($this->contribution, $this->allowed);
        }
        return $this->all;
    }

    /**
     * The comments of the list: the filters applied.
     *
     * @return stdClass[] ratingid => comment.
     */
    public function comments(): array {
        return array_filter($this->all(), fn(stdClass $comment) => $this->keeps($comment));
    }

    /**
     * One page of the list.
     *
     * @param int $page The page, from 0.
     * @param int $perpage Comments on a page.
     * @return stdClass[] ratingid => comment.
     */
    public function page(int $page, int $perpage = self::PERPAGE): array {
        return array_slice($this->comments(), max(0, $page) * max(1, $perpage), max(1, $perpage), true);
    }

    /**
     * The comments of the list that wait: what the bulk approve approves (a withheld comment stays withheld).
     *
     * @return stdClass[] ratingid => comment.
     */
    public function waiting(): array {
        return array_filter($this->comments(), fn(stdClass $comment) => self::state_of($comment) === self::WAITING);
    }

    /**
     * The rounds a comment can come from: the activity's finished rounds, in order.
     *
     * @return stdClass[] id => round.
     */
    public function rounds(): array {
        return array_filter($this->all_rounds(), [engine::class, 'finished']);
    }

    /**
     * The teams of the comments the viewer may moderate, by name.
     *
     * @return string[] groupid => the team's name (not formatted).
     */
    public function teams(): array {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map(fn($c) => (int)$c->groupid, $this->all()))));
        $out = [];
        if ($ids) {
            foreach ($DB->get_records_list('groups', 'id', $ids, 'name, id', 'id, name') as $group) {
                $out[(int)$group->id] = (string)$group->name;
            }
        }
        return $out;
    }

    /**
     * The counts of every comment the viewer may moderate.
     *
     * @return stdClass {total, waiting, approved, withheld, markedwaiting: the comments to look at (TOLOOK)}
     */
    public function summary(): stdClass {
        $out = (object)['total' => 0, 'waiting' => 0, 'approved' => 0, 'withheld' => 0, 'markedwaiting' => 0];
        $rounds = $this->all_rounds();
        foreach ($this->all() as $comment) {
            $out->total++;
            $out->{self::state_of($comment)}++;
            if (self::waits_for_a_look($comment, $rounds)) {
                $out->markedwaiting++;
            }
        }
        return $out;
    }

    /**
     * Whether a comment is one to look at: it has marked words, it waits, and its round shows the comments to the
     * person rated.
     *
     * @param stdClass $comment The comment.
     * @param stdClass[] $rounds The activity's rounds, id => round.
     * @return bool
     */
    public static function waits_for_a_look(stdClass $comment, array $rounds): bool {
        $round = $rounds[(int)$comment->roundid] ?? null;
        return $round && !empty($comment->words) && self::state_of($comment) === self::WAITING
            && visibility::of($round) !== visibility::HIDDEN;
    }

    /**
     * The comments to look at (TOLOOK) that a release shows to the people rated as written (M6-D3): of some rounds, or
     * of every finished round.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for every team.
     * @param int[]|null $roundids Only these rounds, or null for every finished round.
     * @return stdClass[] ratingid => comment, by round, team and person rated.
     */
    public static function marked_waiting(stdClass $contribution, ?array $allowed = null, ?array $roundids = null): array {
        $words = new word_filter();
        if (($roundids !== null && !$roundids) || $words->is_empty()) {
            // No round, or no word to mark a comment with.
            return [];
        }
        $rounds = round_manager::get_rounds((int)$contribution->id);
        return array_filter(
            comments::read($contribution, $allowed, $roundids, [], $words),
            fn(stdClass $comment) => self::waits_for_a_look($comment, $rounds)
        );
    }

    /**
     * The rounds a release would release: the round given, or with one final release every finished round not
     * released yet.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round of a round's release, or null for the activity's release.
     * @return int[] Round ids.
     */
    public static function release_rounds(stdClass $contribution, ?stdClass $round): array {
        if ($round) {
            return [(int)$round->id];
        }
        $out = [];
        foreach (round_manager::get_rounds((int)$contribution->id) as $candidate) {
            if (engine::finished($candidate) && $candidate->status !== lifecycle::RELEASED) {
                $out[] = (int)$candidate->id;
            }
        }
        return $out;
    }

    /**
     * The activity's rounds, read once.
     *
     * @return stdClass[] id => round.
     */
    protected function all_rounds(): array {
        if ($this->rounds === null) {
            $this->rounds = round_manager::get_rounds((int)$this->contribution->id);
        }
        return $this->rounds;
    }

    /**
     * Whether a comment passes the list's filters.
     *
     * @param stdClass $comment The comment.
     * @return bool
     */
    protected function keeps(stdClass $comment): bool {
        if ($this->state === self::TOLOOK) {
            $state = self::waits_for_a_look($comment, $this->all_rounds());
        } else {
            $state = $this->state === '' || self::state_of($comment) === $this->state;
        }
        return $state && (!$this->roundid || (int)$comment->roundid === $this->roundid)
            && (!$this->groupid || (int)$comment->groupid === $this->groupid)
            && (!$this->marked || !empty($comment->words));
    }
}
