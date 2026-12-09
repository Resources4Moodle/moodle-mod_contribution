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

use mod_contribution\local\refused;
use mod_contribution\local\review\moderation;
use stdClass;

/**
 * A teacher's actions on the comments raters wrote (Section 12.2 as the owner changed it, M5-OI-2 and M6-D2).
 *
 * A comment is approved (the default), or withheld with a note for the person rated and the rater. Its text is never
 * edited: no action here changes a rating. Every action is a new step of the comment's history, a row of
 * contribution_moderation as local\review\moderation defines it, which keeps who acted, when, and the note; nothing is
 * removed from it. Showing a withheld comment again needs a note too, so no withholding is undone silently; withholding
 * a withheld comment again gives it a new note. The bulk approve approves the comments of a list that wait, exactly
 * those the teacher saw, including a comment the rater submitted again after an approval. A teacher limited to their own
 * groups acts on the comments about their teams' people only (M51-D4, M6-D3).
 *
 * The comments are read through local\moderation\comments, narrowed to the one comment acted on, so an action costs
 * the same in a course of six as in a course of six hundred.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderator {
    /**
     * One comment the teacher may moderate, by its rating (the server side).
     *
     * @param stdClass $contribution The activity.
     * @param int $ratingid The rating whose comment it is.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass The comment (local\moderation\comments::read()).
     * @throws refused err_moderation_comment when it is not a comment of a finished round about a team the teacher sees.
     */
    public static function comment(stdClass $contribution, int $ratingid, ?array $allowed): stdClass {
        $comment = comments::one($contribution, $allowed, $ratingid);
        if (!$comment) {
            throw new refused('err_moderation_comment');
        }
        return $comment;
    }

    /**
     * One comment the teacher may moderate, by the key a page or a link gives (local\moderation\comments::key()).
     *
     * @param stdClass $contribution The activity.
     * @param string $key The comment's key.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass The comment (local\moderation\comments::read()).
     * @throws refused err_moderation_comment when the key is not one of a comment the teacher may moderate.
     */
    public static function find(stdClass $contribution, string $key, ?array $allowed): stdClass {
        $comment = comments::find($contribution, $allowed, $key);
        if (!$comment) {
            throw new refused('err_moderation_comment');
        }
        return $comment;
    }

    /**
     * Approves a comment: it is shown as written once the results are released, as its round shows comments. A
     * withheld comment is shown again only with a note saying why.
     *
     * @param stdClass $contribution The activity.
     * @param int $ratingid The rating whose comment it is.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param string $note The note (required to show a withheld comment again).
     * @return void
     * @throws refused When the teacher may not moderate it, it is approved already, or a withheld one has no note.
     */
    public static function approve(stdClass $contribution, int $ratingid, int $actorid, ?array $allowed, string $note = ''): void {
        $comment = self::comment($contribution, $ratingid, $allowed);
        $state = queue::state_of($comment);
        if ($state === queue::APPROVED) {
            throw new refused('moderation_err_approved');
        }
        if ($state === queue::WITHHELD && trim($note) === '') {
            throw new refused('moderation_err_shownote');
        }
        self::record($contribution, $comment, moderation::APPROVE, $note, $actorid, time());
    }

    /**
     * Withholds a comment with a note: it is never shown; the person rated and the rater see that it was withheld, with
     * the note. A withheld comment withheld again takes the new note.
     *
     * @param stdClass $contribution The activity.
     * @param int $ratingid The rating whose comment it is.
     * @param string $note The note for the person rated and the rater (required).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return void
     * @throws refused When there is no note, or the teacher may not moderate the comment.
     */
    public static function withhold(stdClass $contribution, int $ratingid, string $note, int $actorid, ?array $allowed): void {
        if (trim($note) === '') {
            throw new refused('err_moderation_note');
        }
        $comment = self::comment($contribution, $ratingid, $allowed);
        self::record($contribution, $comment, moderation::WITHHOLD, $note, $actorid, time());
    }

    /**
     * A fingerprint of a list of comments, so an action on the list acts on exactly the comments the teacher saw: their
     * ratings, and when each rater last submitted, so a comment changed since is not approved unseen.
     *
     * @param array $comments ratingid => comment (local\moderation\comments::read()).
     * @return string
     */
    public static function digest(array $comments): string {
        $parts = [];
        foreach ($comments as $ratingid => $comment) {
            $parts[(int)$ratingid] = (int)$ratingid . ':' . (int)($comment->timechanged ?? 0);
        }
        ksort($parts);
        return sha1(implode(',', $parts));
    }

    /**
     * Approves the comments of a list that wait (the bulk approve): a withheld or approved comment keeps its state.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int $actorid The teacher.
     * @param int $roundid The list's round, or 0.
     * @param int $groupid The list's team, or 0.
     * @param bool $marked Whether the list holds only comments with marked words.
     * @param string $state The list's state filter (queue::FILTERS), or '' for any.
     * @param string|null $digest The digest() of the comments the teacher saw waiting, or null to take the list as it is.
     * @return int How many were approved.
     * @throws refused moderation_err_changed when the comments waiting are not the ones the teacher saw.
     */
    public static function approve_waiting(
        stdClass $contribution,
        ?array $allowed,
        int $actorid,
        int $roundid = 0,
        int $groupid = 0,
        bool $marked = false,
        string $state = '',
        ?string $digest = null
    ): int {
        global $DB;
        $waiting = (new queue($contribution, $allowed, $roundid, $groupid, $marked, $state))->waiting();
        if ($digest !== null && !hash_equals(self::digest($waiting), $digest)) {
            throw new refused('moderation_err_changed');
        }
        if (!$waiting) {
            return 0;
        }
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        foreach ($waiting as $comment) {
            self::record($contribution, $comment, moderation::APPROVE, '', $actorid, $now);
        }
        $transaction->allow_commit();
        return count($waiting);
    }

    /**
     * The history of a comment: who acted, when, and the note, oldest first.
     *
     * @param stdClass $contribution The activity.
     * @param int $ratingid The rating whose comment it is.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass[] [{action (approve or withhold), note, userid, who (full name), timecreated}]
     * @throws refused When the teacher may not moderate the comment.
     */
    public static function history(stdClass $contribution, int $ratingid, ?array $allowed): array {
        return self::steps(self::comment($contribution, $ratingid, $allowed)->history);
    }

    /**
     * Steps of a history with the names of who acted.
     *
     * @param stdClass[] $steps [{action, note, usermodified, timecreated}] (local\moderation\comments::read()).
     * @param string[]|null $names userid => full name, when the caller read them for many comments; read here otherwise.
     * @return stdClass[] [{action, note, userid, who, timecreated}]
     */
    public static function steps(array $steps, ?array $names = null): array {
        global $DB;
        if ($names === null) {
            $names = [];
            $ids = array_values(array_unique(array_filter(array_map(fn($s) => (int)$s->usermodified, $steps))));
            if ($ids) {
                $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
                foreach ($DB->get_records_list('user', 'id', $ids, '', $fields) as $user) {
                    $names[(int)$user->id] = fullname($user);
                }
            }
        }
        return array_values(array_map(fn($step) => (object)['action' => (string)$step->action,
            'note' => (string)($step->note ?? ''), 'userid' => (int)$step->usermodified,
            'who' => $names[(int)$step->usermodified] ?? '-', 'timecreated' => (int)$step->timecreated], $steps));
    }

    /**
     * Records a step of a comment's history (the row local\review\moderation::act() writes, without reading every
     * comment of the activity again: the caller read and checked the comment).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $comment The comment (local\moderation\comments::read()), one the teacher may moderate.
     * @param string $action moderation::APPROVE or moderation::WITHHOLD.
     * @param string $note The note ('' for none; required to withhold).
     * @param int $actorid The teacher.
     * @param int $now The time.
     * @return void
     * @throws refused err_moderation_note when a withholding has no note.
     */
    protected static function record(
        stdClass $contribution,
        stdClass $comment,
        string $action,
        string $note,
        int $actorid,
        int $now
    ): void {
        global $DB;
        if (!in_array($action, [moderation::APPROVE, moderation::WITHHOLD], true)) {
            throw new \coding_exception('Unknown moderation action ' . $action);
        }
        $note = trim($note);
        if ($action === moderation::WITHHOLD && $note === '') {
            throw new refused('err_moderation_note');
        }
        $step = (object)['contributionid' => $contribution->id,
            'roundid' => $comment->roundid, 'ratingid' => $comment->ratingid, 'field' => moderation::FIELD,
            'action' => $action, 'note' => $note === '' ? null : $note, 'noteformat' => FORMAT_PLAIN,
            'usermodified' => $actorid, 'timecreated' => $now];
        $step->id = $DB->insert_record('contribution_moderation', $step);
        // Logged without the rater or the person rated (Section 18.2).
        \mod_contribution\event\comment_moderated::create_from_step(
            $step,
            \mod_contribution\local\round\round_manager::get_context($contribution)
        )->trigger();
    }
}
