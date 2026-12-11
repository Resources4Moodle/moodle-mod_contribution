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

namespace mod_contribution\local\round;

use context_module;
use mod_contribution\event\allocation_edited;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;
use mod_contribution\local\rating\alias_manager;
use mod_contribution\local\rules\allocation;
use mod_contribution\local\rules\allocator;
use mod_contribution\local\rules\membership;
use mod_contribution\local\rules\seeded_random;
use moodle_exception;
use stdClass;

/**
 * The stored allocation of an open round: saving it with aliases and display order, reading it back,
 * and the teacher's single-pair edits (Sections 7.2 and 7.4).
 *
 * Edits are possible once the round is open: add a pair, remove a pair that has no rating yet, or
 * move a rater to another team (their pairs are made again from the rules). Every edit marks the
 * pairs it adds as manual and is logged (event allocation_edited).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allocation_store {
    /** @var string Pair made by the allocator. */
    const SOURCE_GENERATED = 'generated';
    /** @var string Pair added or changed by a teacher. */
    const SOURCE_MANUAL = 'manual';
    /** @var string Pair added by "Add backup raters" (Section 9.5). */
    const SOURCE_BACKUP = 'backup';

    /** @var string|null The failure a unit test asks the next change of pairs to raise, or null. */
    protected static $failure = null;

    /**
     * Makes the next change of a round's pairs (saving them as a round opens, making them again, taking a person's
     * away) fail with the message given, for a unit test of the rollback around it; null for none.
     *
     * @param string|null $message The failure's message, or null.
     * @return void
     */
    public static function fail_for_testing(?string $message): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            // @codeCoverageIgnoreStart
            // Refuses outside unit tests; PHPUnit cannot reach it.
            throw new \coding_exception('Only for unit tests');
            // @codeCoverageIgnoreEnd
        }
        self::$failure = $message;
    }

    /**
     * Raises the failure a unit test asked for, once; nothing otherwise.
     *
     * @return void
     * @throws \moodle_exception The failure asked for.
     */
    protected static function failure_asked(): void {
        if (self::$failure !== null) {
            $message = self::$failure;
            self::$failure = null;
            throw new \moodle_exception('generalexceptionmessage', 'error', '', $message);
        }
    }

    /**
     * Adds the pairs of backup raters to an open round (Section 9.5, participation\backup_raters): each pair
     * gets the person's alias in the round and goes last in its rater's order; the raters take part as
     * raters in the snapshot. The caller checks the pairs (teams, mutual grading) and holds the activity's lock.
     *
     * @param stdClass $round The round (open).
     * @param array $pairs Items [raterid, rateeid, groupid (of the person rated)].
     * @param context_module $context The activity's context.
     * @return int The number of pairs added.
     */
    public static function add_backup_pairs(stdClass $round, array $pairs, context_module $context): int {
        global $DB;
        self::require_editable($round);
        $new = [];
        foreach ($pairs as [$raterid, $rateeid, $groupid]) {
            if (
                !$DB->record_exists('contribution_allocation', ['roundid' => $round->id, 'raterid' => $raterid,
                    'rateeid' => $rateeid])
            ) {
                $new[] = [(int)$raterid, (int)$rateeid, (int)$groupid, false];
            }
        }
        if (!$new) {
            return 0;
        }
        self::insert_pairs($round, $new, self::SOURCE_BACKUP);
        $raterids = array_values(array_unique(array_map(fn($p) => $p[0], $new)));
        [$insql, $params] = $DB->get_in_or_equal($raterids, SQL_PARAMS_NAMED);
        $DB->set_field_select(
            'contribution_snapshot',
            'israter',
            1,
            "roundid = :roundid AND userid $insql",
            ['roundid' => $round->id] + $params
        );
        foreach ($new as [$raterid, $rateeid]) {
            allocation_edited::create_from_round($round, $context, [
                'action' => 'backup', 'raterid' => $raterid, 'rateeid' => $rateeid,
            ])->trigger();
        }
        return count($new);
    }

    /**
     * Saves an allocation for a round that is opening: aliases per person rated, team aliases, and a
     * display order shuffled per rater (Section 7.2, steps 5 to 7).
     *
     * @param stdClass $round The round.
     * @param allocation $allocation The pairs.
     * @return void
     */
    public static function save(stdClass $round, allocation $allocation): void {
        global $DB;
        self::failure_asked();

        $pairs = $allocation->get_pairs();
        $rateeids = [];
        $teamids = [];
        foreach ($pairs as $ratees) {
            foreach ($ratees as $rateeid => $pair) {
                $rateeids[$rateeid] = $rateeid;
                $teamids[$pair->groupid] = $pair->groupid;
            }
        }
        $aliases = alias_manager::assign((int)$round->id, (string)$round->aliasstyle, $rateeids, self::previous_aliases($round));
        $teamaliases = alias_manager::assign_teams((int)$round->id, array_filter($teamids));

        $records = [];
        foreach ($pairs as $raterid => $ratees) {
            $order = (new seeded_random((int)$round->id * 31 + $raterid))->shuffle(array_keys($ratees));
            foreach ($order as $position => $rateeid) {
                $pair = $ratees[$rateeid];
                $records[] = [
                    'roundid' => $round->id,
                    'raterid' => $raterid,
                    'rateeid' => $rateeid,
                    'rateegroupid' => $pair->groupid,
                    'alias' => $aliases[$rateeid] ?? null,
                    'teamalias' => $teamaliases[$pair->groupid] ?? null,
                    'displayorder' => $position,
                    'optional' => $pair->optional ? 1 : 0,
                    'source' => self::SOURCE_GENERATED,
                ];
            }
        }
        $DB->delete_records('contribution_allocation', ['roundid' => $round->id]);
        if ($records) {
            $DB->insert_records('contribution_allocation', $records);
        }
    }

    /**
     * The aliases each person had in the activity's other rounds.
     *
     * @param stdClass $round The round.
     * @return array userid => alias[]
     */
    protected static function previous_aliases(stdClass $round): array {
        global $DB;
        $sql = 'SELECT DISTINCT a.rateeid, a.alias
                  FROM {contribution_allocation} a
                  JOIN {contribution_round} r ON r.id = a.roundid
                 WHERE r.contributionid = :contributionid AND a.roundid <> :roundid AND a.alias IS NOT NULL';
        $out = [];
        $rows = $DB->get_recordset_sql($sql, ['contributionid' => $round->contributionid, 'roundid' => $round->id]);
        foreach ($rows as $row) {
            $out[(int)$row->rateeid][] = (string)$row->alias;
        }
        $rows->close();
        return $out;
    }

    /**
     * The stored pairs of a round.
     *
     * @param int $roundid The round.
     * @return stdClass[] id => allocation record, ordered by rater and display order
     */
    public static function get_records(int $roundid): array {
        global $DB;
        return $DB->get_records('contribution_allocation', ['roundid' => $roundid], 'raterid, displayorder, id');
    }

    /**
     * The stored pairs of a round as an allocation, with the snapshot's membership.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @return allocation
     */
    public static function load(stdClass $contribution, stdClass $round, context_module $context): allocation {
        $allocation = new allocation($round, membership::from_snapshot($contribution, $round, $context));
        foreach (self::get_records((int)$round->id) as $record) {
            $allocation->add((int)$record->raterid, (int)$record->rateeid, (int)$record->rateegroupid, !empty($record->optional));
        }
        return $allocation;
    }

    /**
     * Some of an open round's stored pairs as an allocation: those of some raters, or all of them, with
     * one query (Section 18.6).
     *
     * @param stdClass $round The round.
     * @param membership $membership The snapshot's membership.
     * @param int[]|null $raterids The raters, or null for every pair.
     * @return allocation
     */
    public static function load_some(stdClass $round, membership $membership, ?array $raterids = null): allocation {
        global $DB;
        $allocation = new allocation($round, $membership);
        $select = 'roundid = :roundid';
        $params = ['roundid' => $round->id];
        if ($raterids !== null) {
            if (!$raterids) {
                return $allocation;
            }
            [$in, $inparams] = $DB->get_in_or_equal(array_map('intval', $raterids), SQL_PARAMS_NAMED);
            $select .= " AND raterid $in";
            $params += $inparams;
        }
        $rows = $DB->get_recordset_select(
            'contribution_allocation',
            $select,
            $params,
            'raterid, displayorder, id',
            'id, raterid, rateeid, rateegroupid, optional'
        );
        foreach ($rows as $row) {
            $allocation->add((int)$row->raterid, (int)$row->rateeid, (int)$row->rateegroupid, !empty($row->optional));
        }
        $rows->close();
        return $allocation;
    }

    /**
     * The aliases of some people rated in an open round.
     *
     * @param stdClass $round The round.
     * @param int[] $rateeids The people rated.
     * @return array rateeid => alias
     */
    public static function aliases(stdClass $round, array $rateeids): array {
        global $DB;
        if (!$rateeids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $rateeids), SQL_PARAMS_NAMED);
        $params['roundid'] = $round->id;
        $sql = "SELECT DISTINCT rateeid, alias FROM {contribution_allocation} WHERE roundid = :roundid AND rateeid $in";
        return array_map('strval', $DB->get_records_sql_menu($sql, $params));
    }

    /**
     * The summary of an open round's pairs (Section 7.4) worked out with three queries, so a round of
     * thousands of people does not load every pair: totals, people rated per rater, raters per person.
     *
     * @param stdClass $round The round.
     * @param membership $membership The snapshot's membership (people with no rater count as 0).
     * @return stdClass As allocation::summary().
     */
    public static function summary(stdClass $round, membership $membership): stdClass {
        global $DB;
        $params = ['roundid' => $round->id];
        $perrater = $DB->get_records_sql_menu(
            'SELECT raterid, COUNT(1) FROM {contribution_allocation} WHERE roundid = :roundid GROUP BY raterid',
            $params
        );
        $perratee = $DB->get_records_sql_menu(
            'SELECT rateeid, COUNT(1) FROM {contribution_allocation} WHERE roundid = :roundid AND optional = 0 GROUP BY rateeid',
            $params
        );
        $optional = $DB->count_records('contribution_allocation', ['roundid' => $round->id, 'optional' => 1]);
        foreach (array_keys($membership->get_participants()) as $userid) {
            $perratee[$userid] = $perratee[$userid] ?? 0;
        }
        $all = (int)array_sum($perrater);
        return (object)[
            'pairs' => $all,
            'required' => $all - $optional,
            'optional' => $optional,
            'perrater' => allocation::spread(array_map('intval', array_values($perrater))),
            'perratee' => allocation::spread(array_map('intval', array_values($perratee))),
        ];
    }

    /**
     * The allocation of a round as it stands: a preview against the course's groups before it opens,
     * the stored pairs with the snapshot's membership after.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @return array [allocation, warning[] (before opening only), membership, aliases (rateeid => alias, once open)]
     */
    public static function current(stdClass $contribution, stdClass $round, context_module $context): array {
        if (lifecycle::is_locked($round)) {
            $allocation = self::load($contribution, $round, $context);
            $aliases = [];
            foreach (self::get_records((int)$round->id) as $record) {
                $aliases[(int)$record->rateeid] = (string)$record->alias;
            }
            return [$allocation, [], $allocation->get_membership(), $aliases];
        }
        [$allocation, $warnings, $membership] = lifecycle::preview($contribution, $round, $context);
        return [$allocation, $warnings, $membership, []];
    }

    /**
     * The people and teams a caller may choose from when editing single pairs: the people taking part
     * in the round (as frozen) and the round's teams, limited to the caller's groups when they are.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (open or closed).
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return array [people (userid => name, by name), teams (groupid => name)]
     */
    public static function edit_options(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        ?array $allowed = null
    ): array {
        global $DB;
        $membership = membership::from_snapshot($contribution, $round, $context);
        [$insql, $params] = $DB->get_in_or_equal([snapshot::ACTIVE, snapshot::LATEJOIN], SQL_PARAMS_NAMED);
        $params['roundid'] = $round->id;
        $mine = $allowed === null ? null : array_flip(array_map('intval', $allowed));
        $userids = [];
        foreach (
            $DB->get_records_select(
                'contribution_snapshot',
                "roundid = :roundid AND state $insql",
                $params,
                '',
                'id, userid, groupid'
            ) as $row
        ) {
            if ($mine === null || isset($mine[(int)$row->groupid])) {
                $userids[(int)$row->userid] = (int)$row->userid;
            }
        }
        $people = $membership->get_names(array_values($userids));
        \core_collator::asort($people);
        $teams = [];
        $grouping = membership::grouping_of($contribution, $round);
        foreach (membership::teams_of_grouping((int)$contribution->course, $grouping) as $group) {
            if ($mine === null || isset($mine[(int)$group->id])) {
                $teams[(int)$group->id] = format_string($group->name, true, ['context' => $context]);
            }
        }
        return [$people, $teams];
    }

    /**
     * Adds one pair to an open round. When asked (the teacher's choice, or else the round's setting), the
     * rater is told they have a new person to rate, once the pair is saved (D23).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $raterid The rater (in the snapshot).
     * @param int $rateeid The person rated (a team member in the snapshot).
     * @param int[]|null $allowed The caller's groups when limited to them (both people must be in them), or null.
     * @param bool|null $notify Whether to tell the rater; null for the round's setting.
     * @return int How many raters were told (0 or 1).
     * @throws moodle_exception When the pair cannot be added.
     */
    public static function add_pair(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $raterid,
        int $rateeid,
        ?array $allowed = null,
        ?bool $notify = null
    ): int {
        global $DB;
        self::require_editable($round);
        $rater = $DB->get_record('contribution_snapshot', ['roundid' => $round->id, 'userid' => $raterid], '*', IGNORE_MULTIPLE);
        $ratee = $DB->get_record('contribution_snapshot', ['roundid' => $round->id, 'userid' => $rateeid], '*', IGNORE_MULTIPLE);
        $usable = fn($row) => $row && in_array($row->state, [snapshot::ACTIVE, snapshot::LATEJOIN], true);
        if (!$usable($rater) || !$usable($ratee) || !(int)$ratee->groupid) {
            throw new refused('err_pair_notinround');
        }
        group_access::require_groups($allowed, (int)$rater->groupid, (int)$ratee->groupid);
        if ($raterid === $rateeid && !round_manager::get_type($round->roundtype)->allows_self()) {
            throw new refused('err_pair_self');
        }
        $key = ['roundid' => $round->id, 'raterid' => $raterid, 'rateeid' => $rateeid];
        if ($DB->record_exists('contribution_allocation', $key)) {
            throw new refused('err_pair_exists');
        }
        // Without mutual grading (D24), a pair may not make two teams rate each other both ways.
        $from = (int)$rater->groupid;
        $to = (int)$ratee->groupid;
        if (!(int)($round->allowmutual ?? 1) && $from && $to && $from !== $to) {
            $sql = 'SELECT 1
                      FROM {contribution_allocation} al
                      JOIN {contribution_snapshot} s ON s.roundid = al.roundid AND s.userid = al.raterid AND s.groupid = :to
                     WHERE al.roundid = :roundid AND al.rateegroupid = :from';
            if ($DB->record_exists_sql($sql, ['to' => $to, 'roundid' => $round->id, 'from' => $from])) {
                throw new refused('err_pair_mutual', self::team_names($from, $to));
            }
        }
        self::insert_pairs($round, [[$raterid, $rateeid, (int)$ratee->groupid, false]], self::SOURCE_MANUAL);
        if (empty($rater->israter)) {
            $DB->set_field('contribution_snapshot', 'israter', 1, ['id' => $rater->id]);
        }
        allocation_edited::create_from_round($round, $context, [
            'action' => 'add', 'raterid' => $raterid, 'rateeid' => $rateeid,
        ])->trigger();
        return new_pairs_notice::wanted($round, $notify)
            ? new_pairs_notice::send($contribution, $round, $context, [$raterid => 1]) : 0;
    }

    /**
     * Removes one pair from an open round, if it has no rating yet.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $raterid The rater.
     * @param int $rateeid The person rated.
     * @param int[]|null $allowed The caller's groups when limited to them (both people must be in them), or null.
     * @return void
     * @throws moodle_exception When the pair does not exist or has a rating.
     */
    public static function remove_pair(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $raterid,
        int $rateeid,
        ?array $allowed = null
    ): void {
        global $DB;
        self::require_editable($round);
        $pair = $DB->get_record('contribution_allocation', ['roundid' => $round->id, 'raterid' => $raterid, 'rateeid' => $rateeid]);
        if (!$pair) {
            throw new refused('err_pair_missing');
        }
        if ($allowed !== null) {
            $ratergroup = (int)$DB->get_field(
                'contribution_snapshot',
                'groupid',
                ['roundid' => $round->id, 'userid' => $raterid],
                IGNORE_MULTIPLE
            );
            group_access::require_groups($allowed, $ratergroup, (int)$pair->rateegroupid);
        }
        if ($DB->record_exists('contribution_rating', ['allocationid' => $pair->id])) {
            throw new refused('err_pair_rated');
        }
        // Evidence answers a draft gave about the person before any points (SPEC 23.3) go with the pair.
        $DB->delete_records('contribution_answer', ['allocationid' => $pair->id]);
        $DB->delete_records('contribution_allocation', ['id' => $pair->id]);
        allocation_edited::create_from_round($round, $context, [
            'action' => 'remove', 'raterid' => $raterid, 'rateeid' => $rateeid,
        ])->trigger();
    }

    /**
     * Moves a person to another team of an open round: the snapshot changes, their pairs without a
     * rating are removed, and their pairs are made again from the rules. When asked (the teacher's
     * choice, or else the round's setting), every rater who gains people to rate is told, once the
     * change is saved (D23).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $userid The person (in the snapshot).
     * @param int $groupid The new team: a team of the round.
     * @param int[]|null $allowed The caller's groups when limited to them (both teams must be in them), or null.
     * @param bool|null $notify Whether to tell the raters who gain pairs; null for the round's setting.
     * @param int|null $notified Set to how many raters were told.
     * @return int The number of pairs added.
     * @throws moodle_exception When the person or the team is not in the round.
     */
    public static function move_rater(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid,
        int $groupid,
        ?array $allowed = null,
        ?bool $notify = null,
        ?int &$notified = null
    ): int {
        // Moving makes pairs again from the rules, like re-allocating: under the activity's lock.
        [$added, $gains, $round] = activity_lock::run($contribution, function () use (
            $contribution,
            $round,
            $context,
            $userid,
            $groupid,
            $allowed
): array {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            self::require_editable($round);
            $row = $DB->get_record('contribution_snapshot', ['roundid' => $round->id, 'userid' => $userid], '*', IGNORE_MULTIPLE);
            $teams = membership::teams_of_grouping((int)$contribution->course, membership::grouping_of($contribution, $round));
            if (!$row || !in_array($row->state, [snapshot::ACTIVE, snapshot::LATEJOIN], true)) {
                throw new refused('err_pair_notinround');
            }
            if (!isset($teams[$groupid])) {
                throw new refused('err_move_team');
            }
            group_access::require_groups($allowed, (int)$row->groupid, $groupid);
            $gains = [];
            $guard = !(int)($round->allowmutual ?? 1);
            $before = $guard ? self::mutual_team_pairs($round) : [];
            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->update_record('contribution_snapshot', (object)['id' => $row->id, 'groupid' => $groupid, 'islead' => 0,
                    'teamorder' => snapshot::team_position($round, $groupid), 'source' => snapshot::SOURCE_MANUAL]);
                $added = self::regenerate_for($contribution, $round, $context, [$userid], self::SOURCE_MANUAL, $gains);
                // Without mutual grading (D24), the move may not make two teams rate each other both ways.
                $new = $guard ? array_diff_key(self::mutual_team_pairs($round), $before) : [];
                if ($new) {
                    [$a, $b] = reset($new);
                    throw new refused('err_move_mutual', self::team_names($a, $b));
                }
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            allocation_edited::create_from_round($round, $context, [
                'action' => 'move', 'raterid' => $userid, 'groupid' => $groupid,
            ])->trigger();
            return [$added, $gains, $round];
        });
        $notified = new_pairs_notice::wanted($round, $notify) ? new_pairs_notice::send($contribution, $round, $context, $gains) : 0;
        return $added;
    }

    /**
     * The pairs of teams that rate each other both ways in an open round's stored pairs (D24): the
     * rater's team in the snapshot, the team stored with the person rated.
     *
     * @param stdClass $round The round.
     * @return array "a:b" (a < b) => [a, b]
     */
    public static function mutual_team_pairs(stdClass $round): array {
        global $DB;
        $sql = 'SELECT DISTINCT s.groupid AS fromteam, al.rateegroupid AS toteam
                  FROM {contribution_allocation} al
                  JOIN {contribution_snapshot} s ON s.roundid = al.roundid AND s.userid = al.raterid AND s.groupid > 0
                 WHERE al.roundid = :roundid AND al.rateegroupid > 0 AND al.rateegroupid <> s.groupid';
        $edges = [];
        $rows = $DB->get_recordset_sql($sql, ['roundid' => $round->id]);
        foreach ($rows as $row) {
            $edges[(int)$row->fromteam][(int)$row->toteam] = true;
        }
        $rows->close();
        $out = [];
        foreach ($edges as $from => $tos) {
            foreach (array_keys($tos) as $to) {
                if ($from < $to && isset($edges[$to][$from])) {
                    $out[$from . ':' . $to] = [$from, $to];
                }
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Two teams' names, for a refusal that names them.
     *
     * @param int $a A team.
     * @param int $b Another team.
     * @return stdClass {a, b}
     */
    protected static function team_names(int $a, int $b): stdClass {
        $name = function (int $groupid): string {
            $group = groups_get_group($groupid, 'id, name');
            return $group ? format_string($group->name) : get_string('noteam', 'mod_contribution');
        };
        return (object)['a' => $name($a), 'b' => $name($b)];
    }

    /**
     * Makes the pairs of some people again from the rules, against the snapshot: their pairs without
     * a rating are removed first. Late joiners are rated but do not rate (Section 6.3).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int[] $userids The people.
     * @param string $source How to mark the new pairs.
     * @param array|null $gains Set to raterid => how many people they rate now and did not before (D23).
     * @return int The number of pairs added.
     */
    public static function regenerate_for(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        array $userids,
        string $source = self::SOURCE_MANUAL,
        ?array &$gains = null
    ): int {
        global $DB;
        $gains = [];
        self::failure_asked();
        if (!$userids) {
            return 0;
        }
        // The pairs before the change, so that a pair removed and made again is no news to its rater.
        $before = [];
        foreach (self::get_records((int)$round->id) as $record) {
            $before[$record->raterid . ':' . $record->rateeid] = true;
        }
        self::remove_unrated_pairs_of($round, $userids);

        $membership = membership::from_snapshot($contribution, $round, $context);
        $type = round_manager::get_type($round->roundtype);
        $fresh = (new allocator($membership, $type))->allocate(round_manager::get_rules((int)$round->id));
        $raters = $DB->get_records_menu('contribution_snapshot', ['roundid' => $round->id], '', 'userid, israter');
        $latejoin = $DB->get_records_menu(
            'contribution_snapshot',
            ['roundid' => $round->id, 'state' => snapshot::LATEJOIN],
            '',
            'userid, id'
        );
        $existing = [];
        foreach (self::get_records((int)$round->id) as $record) {
            $existing[$record->raterid . ':' . $record->rateeid] = true;
        }
        $wanted = array_flip(array_map('intval', $userids));
        $new = [];
        foreach ($fresh->get_pairs() as $raterid => $ratees) {
            if (isset($latejoin[$raterid])) {
                continue;
            }
            foreach ($ratees as $rateeid => $pair) {
                if (!isset($wanted[$raterid]) && !isset($wanted[$rateeid])) {
                    continue;
                }
                if (!isset($wanted[$raterid]) && empty($raters[$raterid])) {
                    continue;
                }
                if (!isset($existing[$raterid . ':' . $rateeid])) {
                    $new[] = [(int)$raterid, (int)$rateeid, (int)$pair->groupid, (bool)$pair->optional];
                }
            }
        }
        self::insert_pairs($round, $new, $source);
        foreach (array_unique(array_column($new, 0)) as $raterid) {
            $DB->set_field('contribution_snapshot', 'israter', 1, ['roundid' => $round->id, 'userid' => $raterid]);
        }
        foreach ($new as [$raterid, $rateeid]) {
            if (!isset($before[$raterid . ':' . $rateeid])) {
                $gains[$raterid] = ($gains[$raterid] ?? 0) + 1;
            }
        }
        return count($new);
    }

    /**
     * Removes the pairs without a rating where any of some people rates or is rated.
     *
     * @param stdClass $round The round.
     * @param int[] $userids The people.
     * @return void
     */
    public static function remove_unrated_pairs_of(stdClass $round, array $userids): void {
        global $DB;
        self::failure_asked();
        if (!$userids) {
            return;
        }
        [$in1, $p1] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'ra');
        [$in2, $p2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 're');
        // Evidence answers about the pairs that go (a draft's, before any points; SPEC 23.3) go with them.
        $DB->delete_records_select(
            'contribution_answer',
            "allocationid IN (SELECT a.id FROM {contribution_allocation} a
                               WHERE a.roundid = :roundid AND (a.raterid $in1 OR a.rateeid $in2)
                                     AND NOT EXISTS (SELECT 1 FROM {contribution_rating} rt WHERE rt.allocationid = a.id))",
            ['roundid' => $round->id] + $p1 + $p2
        );
        $DB->delete_records_select(
            'contribution_allocation',
            "roundid = :roundid AND (raterid $in1 OR rateeid $in2)
             AND NOT EXISTS (SELECT 1 FROM {contribution_rating} rt WHERE rt.allocationid = {contribution_allocation}.id)",
            ['roundid' => $round->id] + $p1 + $p2
        );
    }

    /**
     * Inserts pairs into a round's stored allocation, reusing each person's alias in the round or
     * giving the next free one, and placing each pair last in its rater's order.
     *
     * @param stdClass $round The round.
     * @param array $pairs Items [raterid, rateeid, groupid, optional].
     * @param string $source generated or manual.
     * @return void
     */
    protected static function insert_pairs(stdClass $round, array $pairs, string $source): void {
        global $DB;
        if (!$pairs) {
            return;
        }
        $records = self::get_records((int)$round->id);
        $aliases = [];
        $teamaliases = [];
        $nextorder = [];
        foreach ($records as $record) {
            if ($record->alias !== null) {
                $aliases[(int)$record->rateeid] = $record->alias;
            }
            if ($record->teamalias !== null) {
                $teamaliases[(int)$record->rateegroupid] = $record->teamalias;
            }
            $nextorder[(int)$record->raterid] = max($nextorder[(int)$record->raterid] ?? 0, (int)$record->displayorder + 1);
        }
        $used = array_flip($aliases);
        $pool = alias_manager::generate((string)$round->aliasstyle, count($aliases) + count($pairs) + 1);
        $usedteams = array_flip($teamaliases);
        $teampool = array_values(alias_manager::assign_teams((int)$round->id, range(1, count($teamaliases) + count($pairs) + 1)));
        foreach ($pairs as [$raterid, $rateeid, $groupid, $optional]) {
            if (!isset($aliases[$rateeid])) {
                foreach ($pool as $candidate) {
                    if (!isset($used[$candidate])) {
                        $aliases[$rateeid] = $candidate;
                        $used[$candidate] = true;
                        break;
                    }
                }
            }
            if ($groupid && !isset($teamaliases[$groupid])) {
                foreach ($teampool as $candidate) {
                    if (!isset($usedteams[$candidate])) {
                        $teamaliases[$groupid] = $candidate;
                        $usedteams[$candidate] = true;
                        break;
                    }
                }
            }
            $DB->insert_record('contribution_allocation', (object)[
                'roundid' => $round->id,
                'raterid' => $raterid,
                'rateeid' => $rateeid,
                'rateegroupid' => $groupid,
                'alias' => $aliases[$rateeid] ?? null,
                'teamalias' => $teamaliases[$groupid] ?? null,
                'displayorder' => $nextorder[$raterid] ?? 0,
                'optional' => $optional ? 1 : 0,
                'source' => $source,
            ]);
            $nextorder[$raterid] = ($nextorder[$raterid] ?? 0) + 1;
        }
    }

    /**
     * Pairs can be edited only while a round is open or closed (not yet in review or released).
     *
     * @param stdClass $round The round.
     * @return void
     * @throws moodle_exception Otherwise.
     */
    protected static function require_editable(stdClass $round): void {
        if (!in_array($round->status, [lifecycle::OPEN, lifecycle::CLOSED], true)) {
            throw new refused('err_pair_notopen');
        }
    }
}
