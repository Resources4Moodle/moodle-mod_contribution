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
use mod_contribution\local\participation\status;
use mod_contribution\local\rating\anonymity;
use mod_contribution\local\review\details;
use mod_contribution\local\review\itemised;
use mod_contribution\local\review\moderation;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The comments of the finished rounds as the moderation reads them: each submitted rating's justification and prompt
 * answers about another person, with the marked words, the history of the teachers' steps, and whether the rater
 * submitted again after the latest step.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class comments {
    /** @var string The pattern of a comment's key: round, person rated, the rater's handle. */
    const KEY = '/^([1-9][0-9]*)-([1-9][0-9]*)-([0-9a-f]{16})$/';

    /**
     * The comments of some finished rounds.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for every team.
     * @param int[]|null $roundids Only these rounds (the finished ones among them), or null for every finished round.
     * @param int[] $only Narrower, each when not 0: groupid (the team of the person rated), rateeid, raterid, ratingid.
     * @param word_filter|null $words The word filter, or null for the site's.
     * @return stdClass[] The comments teachers may read now: ratingid => {ratingid, roundid, groupid, rateeid, raterid,
     *     apart (bool: no page may show it beside its writer's rating), justification, answers: [{prompt, label, text}],
     *     words: string[], action (the latest step's: null, approve or withhold), note (the latest step's), history: [{id,
     *     ratingid, action, note, usermodified, timecreated}] oldest first, timechanged (when the rater last submitted),
     *     changed (bool: submitted again after the latest step)}; by round, team and person rated, and each person's
     *     comments by their keys in a round anonymous to everyone.
     */
    public static function read(
        stdClass $contribution,
        ?array $allowed,
        ?array $roundids = null,
        array $only = [],
        ?word_filter $words = null
    ): array {
        global $DB;
        $rounds = [];
        $wanted = $roundids === null ? null : array_flip(array_map('intval', $roundids));
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (engine::finished($round) && ($wanted === null || isset($wanted[(int)$round->id]))) {
                $rounds[(int)$round->id] = $round;
            }
        }
        if (!$rounds || ($allowed !== null && !$allowed)) {
            return [];
        }
        [$where, $params] = self::where($rounds, $allowed, $only);
        [$sin, $sparams] = $DB->get_in_or_equal([status::SUBMITTED, status::LATE], SQL_PARAMS_NAMED, 'mst');
        // Where the review page lists the comment of a submission that failed the quality check, this list has it too.
        $failed = array_keys(array_filter(
            $rounds,
            fn($round) => in_array(status::LOWQUALITY, itemised::comment_statuses($round), true)
        ));
        $status = "s.status $sin";
        if ($failed) {
            [$fin, $fparams] = $DB->get_in_or_equal($failed, SQL_PARAMS_NAMED, 'mfr');
            $status = "($status OR (s.status = :mfailed AND a.roundid $fin))";
            $sparams += $fparams + ['mfailed' => status::LOWQUALITY];
        }
        $hastext = $DB->sql_isnotempty('contribution_rating', 'rt.justification', true, true);
        $rows = $DB->get_records_sql(
            "SELECT rt.id, a.roundid, a.rateegroupid AS groupid, a.rateeid, a.raterid, rt.justification, rt.feedback,
                    s.timemodified AS timechanged
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
               JOIN {contribution_submission} s ON s.id = rt.submissionid
              WHERE $where AND $status AND ($hastext OR rt.feedback IS NOT NULL)
           ORDER BY a.roundid, a.rateegroupid, a.rateeid, rt.id",
            $params + $sparams
        );
        if (!$rows) {
            return [];
        }
        $history = self::history($contribution, $where, $params, $rows);
        $words = $words ?? new word_filter();
        // In a round hidden from the teachers too, the comments about a person wait until the round has closed for
        // everyone and two of their raters have submitted: the writer would be known to whoever sees who has submitted.
        $waits = itemised::reader($rounds);
        $guarded = array_filter($rounds, [itemised::class, 'guards']);
        $out = [];
        foreach ($rows as $row) {
            if ($waits((int)$row->roundid, (int)$row->rateeid) !== null) {
                continue;
            }
            $answers = moderation::answers((string)$row->feedback);
            if (trim((string)$row->justification) === '' && !$answers) {
                continue;
            }
            $steps = $history[(int)$row->id] ?? [];
            $latest = $steps ? end($steps) : null;
            $text = $row->justification . "\n" . implode("\n", array_column($answers, 'text'));
            $out[(int)$row->id] = (object)[
                'ratingid' => (int)$row->id,
                'roundid' => (int)$row->roundid,
                'groupid' => (int)$row->groupid,
                'rateeid' => (int)$row->rateeid,
                'raterid' => (int)$row->raterid,
                'apart' => isset($guarded[(int)$row->roundid]),
                'justification' => (string)$row->justification,
                'answers' => $answers,
                'words' => $words->is_empty() ? [] : $words->matches($text),
                'action' => $latest ? (string)$latest->action : null,
                'note' => $latest ? (string)$latest->note : '',
                'history' => $steps,
                'timechanged' => (int)$row->timechanged,
                'changed' => $latest !== null && (int)$row->timechanged > (int)$latest->timecreated,
            ];
        }
        return self::in_order($out, $rounds);
    }

    /**
     * One comment, by its rating (for the server side only: pages name comments by key()).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for every team.
     * @param int $ratingid The rating.
     * @return stdClass|null The comment (read()), or null when it is not one of a finished round about a team the
     *     viewer sees.
     */
    public static function one(stdClass $contribution, ?array $allowed, int $ratingid): ?stdClass {
        if ($ratingid <= 0) {
            return null;
        }
        return self::read($contribution, $allowed, null, ['ratingid' => $ratingid])[$ratingid] ?? null;
    }

    /**
     * One comment, by its key from a page or a link.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for every team.
     * @param string $key The key (key()).
     * @return stdClass|null The comment (read()), or null when the key is not one of a comment the viewer may moderate.
     */
    public static function find(stdClass $contribution, ?array $allowed, string $key): ?stdClass {
        if (!preg_match(self::KEY, $key, $parts)) {
            return null;
        }
        foreach (self::read($contribution, $allowed, [(int)$parts[1]], ['rateeid' => (int)$parts[2]]) as $comment) {
            if (hash_equals(self::key($comment), $key)) {
                return $comment;
            }
        }
        return null;
    }

    /**
     * A comment's key, as pages, forms and links name it: the round, the person rated and the rater's handle, or in a
     * round that hides its raters from the teachers too the comment's own.
     *
     * @param stdClass $comment The comment (read()).
     * @return string
     */
    public static function key(stdClass $comment): string {
        if (!isset($comment->key)) {
            $handle = empty($comment->apart) ? 'handle' : 'comment_handle';
            $comment->key = (int)$comment->roundid . '-' . (int)$comment->rateeid . '-'
                . details::$handle((int)$comment->roundid, (int)$comment->rateeid, (int)$comment->raterid);
        }
        return $comment->key;
    }

    /**
     * The conditions on the ratings (rt) and their pairs (a) shared by the comments and their history.
     *
     * @param stdClass[] $rounds The finished rounds, id => round.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param int[] $only groupid, rateeid, raterid, ratingid (read()).
     * @return array [SQL, named parameters]
     */
    protected static function where(array $rounds, ?array $allowed, array $only): array {
        global $DB;
        [$rin, $params] = $DB->get_in_or_equal(array_keys($rounds), SQL_PARAMS_NAMED, 'mr');
        $where = "a.roundid $rin AND rt.criterionid = 0 AND a.raterid <> a.rateeid";
        if ($allowed !== null) {
            $groups = array_values(array_unique(array_map('intval', $allowed)));
            [$gin, $gparams] = $DB->get_in_or_equal($groups, SQL_PARAMS_NAMED, 'mg');
            $where .= " AND a.rateegroupid $gin";
            $params += $gparams;
        }
        $fields = ['groupid' => 'a.rateegroupid', 'rateeid' => 'a.rateeid', 'raterid' => 'a.raterid', 'ratingid' => 'rt.id'];
        foreach ($fields as $name => $field) {
            if (!empty($only[$name])) {
                $where .= " AND $field = :mo$name";
                $params['mo' . $name] = (int)$only[$name];
            }
        }
        return [$where, $params];
    }

    /**
     * The history of the comments read, oldest first: read through the comments' own conditions, never by a list of
     * their ids.
     *
     * @param stdClass $contribution The activity.
     * @param string $where The conditions (where()).
     * @param array $params Their parameters.
     * @param stdClass[] $rows The ratings read, id => row.
     * @return array[] ratingid => [{id, ratingid, action, note, usermodified, timecreated}]
     */
    protected static function history(stdClass $contribution, string $where, array $params, array $rows): array {
        global $DB;
        $out = [];
        $steps = $DB->get_recordset_sql(
            "SELECT m.id, m.ratingid, m.action, m.note, m.usermodified, m.timecreated
               FROM {contribution_moderation} m
               JOIN {contribution_rating} rt ON rt.id = m.ratingid
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
              WHERE m.contributionid = :mcontributionid AND $where
           ORDER BY m.timecreated, m.id",
            $params + ['mcontributionid' => $contribution->id]
        );
        foreach ($steps as $step) {
            if (isset($rows[(int)$step->ratingid])) {
                $out[(int)$step->ratingid][] = $step;
            }
        }
        $steps->close();
        return $out;
    }

    /**
     * The comments by round, team and person rated (as read), each person's comments in a round anonymous to everyone
     * by their keys, an order that tells nothing.
     *
     * @param stdClass[] $comments ratingid => comment, as read.
     * @param stdClass[] $rounds The rounds read, id => round.
     * @return stdClass[] ratingid => comment.
     */
    protected static function in_order(array $comments, array $rounds): array {
        $hidden = array_filter($rounds, fn($round) => ($round->anonymity ?? '') === anonymity::ANON_ALL);
        if (!$hidden) {
            return $comments;
        }
        $order = [];
        foreach ($comments as $ratingid => $comment) {
            // A stable sort: the comments of the other rounds keep the order they were read in.
            $order[$ratingid] = sprintf('%010d %010d %010d ', $comment->roundid, $comment->groupid, $comment->rateeid)
                . (isset($hidden[$comment->roundid]) ? self::key($comment) : '');
        }
        asort($order, SORT_STRING);
        $out = [];
        foreach (array_keys($order) as $ratingid) {
            $out[$ratingid] = $comments[$ratingid];
        }
        return $out;
    }
}
