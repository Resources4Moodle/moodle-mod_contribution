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
use mod_contribution\local\rules\allocation;
use mod_contribution\local\rules\membership;
use stdClass;

/**
 * The membership snapshot of a round (Section 6.3): taken when the round opens, compared with the
 * course's groups afterwards, and the teacher's three answers to changes.
 *
 * - Re-allocate affected users: newcomers join as late joiners (rated, not raters), people who left
 *   are withdrawn, people who moved change team; their pairs are made again from the rules.
 * - Keep snapshot: the changes are acknowledged and the banner goes until something else changes.
 * - Exclude user from round: the person neither rates nor is rated in this round.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class snapshot {
    /** @var string Taking part. */
    const ACTIVE = 'active';
    /** @var string Left the team or the course after opening; no grade from this round. */
    const WITHDRAWN = 'withdrawn';
    /** @var string Joined after opening; rated, not a rater. */
    const LATEJOIN = 'latejoin';
    /** @var string Excluded from the round by the teacher. */
    const EXCLUDED = 'excluded';

    /** @var string A change: in a team now, not in the snapshot. */
    const JOINED = 'joined';
    /** @var string A change: in the snapshot, in no team now (or no longer able to rate). */
    const LEFT = 'left';
    /** @var string A change: in another team now. */
    const MOVED = 'moved';

    /** @var string The person's team comes from the course's groups. */
    const SOURCE_GROUPS = 'groups';
    /** @var string A teacher moved the person to this team by hand (finding C14). */
    const SOURCE_MANUAL = 'manual';

    /**
     * Whether a person belongs to a round, so that a page about the round may name them (audit A1-03): they have a row in
     * its snapshot in any state (taking part, withdrawn, late joiner or excluded), or are a participant of its teams now.
     * A user id from a link that names nobody of the round is refused before the person's name is shown.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @return bool
     */
    public static function knows(stdClass $contribution, stdClass $round, context_module $context, int $userid): bool {
        global $DB;
        if ($userid <= 0) {
            return false;
        }
        if ($DB->record_exists('contribution_snapshot', ['roundid' => $round->id, 'userid' => $userid])) {
            return true;
        }
        return membership::current($contribution, $round, $context)->is_participant($userid);
    }

    /**
     * Writes the snapshot of a round that is opening.
     *
     * @param stdClass $round The round.
     * @param membership $membership Its membership now.
     * @param allocation $allocation Its pairs.
     * @param round_base $type Its type.
     * @return void
     */
    public static function take(stdClass $round, membership $membership, allocation $allocation, round_base $type): void {
        global $DB;
        $DB->delete_records('contribution_snapshot', ['roundid' => $round->id]);
        $raters = array_flip($allocation->get_raters());
        // The team order is frozen with the snapshot, so renaming a team later changes no pair (C9).
        $teamorder = array_flip(array_keys($membership->get_teams()));
        $records = [];
        foreach ($membership->get_participants() as $userid => $participant) {
            $records[] = [
                'roundid' => $round->id,
                'userid' => $userid,
                'groupid' => $participant->groupid,
                'teamorder' => $teamorder[$participant->groupid] ?? 0,
                'islead' => $participant->islead ? 1 : 0,
                'israter' => isset($raters[$userid]) ? 1 : 0,
                'isratee' => $type->is_expected_ratee($participant) ? 1 : 0,
                'state' => self::ACTIVE,
                'source' => self::SOURCE_GROUPS,
            ];
            unset($raters[$userid]);
        }
        foreach (array_keys($raters) as $userid) {
            // A rater from outside the teams, such as a review panel.
            $records[] = ['roundid' => $round->id, 'userid' => $userid, 'groupid' => 0, 'teamorder' => 0, 'islead' => 0,
                'israter' => 1, 'isratee' => 0, 'state' => self::ACTIVE, 'source' => self::SOURCE_GROUPS];
        }
        if ($records) {
            $DB->insert_records('contribution_snapshot', $records);
        }
    }

    /**
     * The membership changes since a round opened.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (open or later).
     * @param context_module $context The activity's context.
     * Only an open round has changes to answer (review pass 2, W6). Without teams (no team grouping, or
     * one that was deleted or emptied) there is nothing to compare with: no change is reported, so
     * nobody is withdrawn by mistake (W3).
     *
     * @return stdClass[] Items {userid, kind (joined, left, moved), fromgroup, togroup}, by user id.
     */
    public static function changes(stdClass $contribution, stdClass $round, context_module $context): array {
        global $DB;
        if ($round->status !== lifecycle::OPEN) {
            return [];
        }
        $current = membership::current($contribution, $round, $context);
        if (!$current->get_teams()) {
            return [];
        }
        $rows = [];
        foreach ($DB->get_records('contribution_snapshot', ['roundid' => $round->id], 'id') as $row) {
            if ((int)$row->groupid || !isset($rows[(int)$row->userid])) {
                $rows[(int)$row->userid] = $row;
            }
        }
        $multigroup = $current->get_multigroup();
        $changes = [];
        foreach ($current->get_participants() as $userid => $participant) {
            $row = $rows[$userid] ?? null;
            if (!$row || (!(int)$row->groupid && $row->state === self::ACTIVE)) {
                $changes[$userid] = (object)['userid' => $userid, 'kind' => self::JOINED, 'fromgroup' => 0,
                    'togroup' => $participant->groupid];
            } else if (
                self::is_in_round($row) && (int)$row->groupid !== $participant->groupid
                && $row->source !== self::SOURCE_MANUAL
            ) {
                // A person a teacher moved by hand keeps that team: not a change to answer (finding C14).
                $changes[$userid] = (object)['userid' => $userid, 'kind' => self::MOVED, 'fromgroup' => (int)$row->groupid,
                    'togroup' => $participant->groupid];
            }
        }
        foreach ($rows as $userid => $row) {
            if (!(int)$row->groupid || !in_array($row->state, [self::ACTIVE, self::LATEJOIN], true)) {
                continue;
            }
            if ($current->is_participant($userid)) {
                continue;
            }
            if (isset($multigroup[$userid]) && in_array((int)$row->groupid, $multigroup[$userid], true)) {
                // Now in a second team too, but still in their own: nothing to do for this round.
                continue;
            }
            $changes[$userid] = (object)['userid' => $userid, 'kind' => self::LEFT, 'fromgroup' => (int)$row->groupid,
                'togroup' => 0];
        }
        ksort($changes);
        return array_values($changes);
    }

    /**
     * Whether a snapshot row takes part in the round (active or late joiner).
     *
     * @param stdClass $row A contribution_snapshot record.
     * @return bool
     */
    protected static function is_in_round(stdClass $row): bool {
        return in_array($row->state, [self::ACTIVE, self::LATEJOIN], true);
    }

    /**
     * A fingerprint of a list of changes, to remember which ones the teacher chose to keep.
     *
     * @param stdClass[] $changes From changes().
     * @return string
     */
    public static function signature(array $changes): string {
        $items = array_map(fn($c) => [(int)$c->userid, $c->kind, (int)$c->fromgroup, (int)$c->togroup], $changes);
        return sha1(json_encode($items));
    }

    /**
     * Whether a round has changes the teacher has not answered yet.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $changes From changes().
     * @return bool
     */
    public static function needs_attention(stdClass $round, array $changes): bool {
        return $changes && self::signature($changes) !== (string)$round->snapshotack;
    }

    /**
     * Keeps the snapshot as it is: the current changes are acknowledged. It acts on every team, so a
     * caller limited to some groups is refused.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round; snapshotack is updated in place too.
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return int The number of changes kept.
     * @throws refused When the round is not open, or the caller is limited to some groups.
     */
    public static function keep(stdClass $contribution, stdClass $round, context_module $context, ?array $allowed = null): int {
        global $DB;
        group_access::require_whole($allowed);
        self::require_open($round);
        $changes = self::changes($contribution, $round, $context);
        $round->snapshotack = self::signature($changes);
        $DB->set_field('contribution_round', 'snapshotack', $round->snapshotack, ['id' => $round->id]);
        allocation_edited::create_from_round($round, $context, ['action' => 'keep', 'count' => count($changes)])->trigger();
        return count($changes);
    }

    /**
     * The teacher's three answers to membership changes are possible only while a round is open
     * (SPEC Section 6.3: changes "during an open round"; docs/DECISIONS.md, R1-11).
     *
     * @param stdClass $round The round.
     * @return void
     * @throws refused err_notopen otherwise.
     */
    public static function require_open(stdClass $round): void {
        if ($round->status !== lifecycle::OPEN) {
            throw new refused('err_notopen');
        }
    }

    /**
     * The position of a team in a round's frozen team order: the one already stored for it, or after
     * the last team for a team new to the round.
     *
     * @param stdClass $round The round.
     * @param int $groupid The team.
     * @return int
     */
    public static function team_position(stdClass $round, int $groupid): int {
        global $DB;
        $known = $DB->get_field(
            'contribution_snapshot',
            'teamorder',
            ['roundid' => $round->id, 'groupid' => $groupid],
            IGNORE_MULTIPLE
        );
        if ($known !== false) {
            return (int)$known;
        }
        return (int)$DB->get_field_sql(
            'SELECT COALESCE(MAX(teamorder), -1) + 1 FROM {contribution_snapshot} WHERE roundid = ?',
            [$round->id]
        );
    }

    /**
     * Applies the membership changes to the snapshot and makes the affected people's pairs again,
     * under the activity's lock (finding C8). The round and its changes are read again inside the
     * lock, so a second request answers what is left, not what it saw. It acts on every team, so a
     * caller limited to some groups is refused; a round without teams is refused too, so nobody is
     * withdrawn because the grouping went away (review pass 2, W3).
     *
     * When asked (the teacher's choice, or else the round's setting), every rater who gains people to
     * rate is told, once the change is saved (D23).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param bool|null $notify Whether to tell the raters who gain pairs; null for the round's setting.
     * @param int|null $notified Set to how many raters were told.
     * @return int The number of pairs added.
     * @throws refused When the round is not open or has no teams, the caller is limited, or another change holds the lock.
     */
    public static function reallocate(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        ?array $allowed = null,
        ?bool $notify = null,
        ?int &$notified = null
    ): int {
        group_access::require_whole($allowed);
        $notified = 0;
        [$added, $gains, $round] = activity_lock::run($contribution, function () use ($contribution, $round, $context): array {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            self::require_open($round);
            $current = membership::current($contribution, $round, $context);
            if (!$current->get_teams()) {
                throw new refused('err_noteams');
            }
            $changes = self::changes($contribution, $round, $context);
            if (!$changes) {
                return [0, [], $round];
            }
            $type = round_manager::get_type($round->roundtype);
            $gains = [];
            $transaction = $DB->start_delegated_transaction();
            try {
                $affected = [];
                foreach ($changes as $change) {
                    $userid = (int)$change->userid;
                    $affected[] = $userid;
                    $participant = $current->get_participants()[$userid] ?? null;
                    $params = [$round->id, $userid];
                    $DB->delete_records_select('contribution_snapshot', 'roundid = ? AND userid = ? AND groupid = 0', $params);
                    $row = $DB->get_record(
                        'contribution_snapshot',
                        ['roundid' => $round->id, 'userid' => $userid],
                        '*',
                        IGNORE_MULTIPLE
                    );
                    if ($change->kind === self::LEFT) {
                        if ($row) {
                            $DB->update_record('contribution_snapshot', (object)['id' => $row->id, 'state' => self::WITHDRAWN,
                                'israter' => 0, 'isratee' => 0]);
                        }
                        continue;
                    }
                    $values = [
                        'roundid' => $round->id,
                        'userid' => $userid,
                        'groupid' => (int)$change->togroup,
                        'teamorder' => self::team_position($round, (int)$change->togroup),
                        'islead' => !empty($participant->islead) ? 1 : 0,
                        'isratee' => $participant && $type->is_expected_ratee($participant) ? 1 : 0,
                        'source' => self::SOURCE_GROUPS,
                    ];
                    if ($row) {
                        $DB->update_record('contribution_snapshot', (object)(['id' => $row->id] + $values));
                    } else {
                        $DB->insert_record(
                            'contribution_snapshot',
                            (object)($values + ['israter' => 0, 'state' => self::LATEJOIN])
                        );
                    }
                }
                $added = allocation_store::regenerate_for(
                    $contribution,
                    $round,
                    $context,
                    $affected,
                    allocation_store::SOURCE_GENERATED,
                    $gains
                );
                $DB->set_field('contribution_round', 'snapshotack', null, ['id' => $round->id]);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }

            allocation_edited::create_from_round($round, $context, ['action' => 'reallocate', 'count' => count($affected)])
                ->trigger();
            return [$added, $gains, $round];
        });
        if ($gains && new_pairs_notice::wanted($round, $notify)) {
            $notified = new_pairs_notice::send($contribution, $round, $context, $gains);
        }
        return $added;
    }

    /**
     * Excludes a person from an open round: they neither rate nor are rated, and their pairs without
     * a rating are removed. Only someone in the round can be excluded: a person in its snapshot
     * (taking part or a late joiner) or a participant who joined a team since it opened (finding C7).
     * A caller limited to some groups may exclude only people of those groups. Runs under the
     * activity's lock, reading the round again.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return void
     * @throws refused When the round is not open, the person is not in it, or not in the caller's groups.
     */
    public static function exclude(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid,
        ?array $allowed = null
    ): void {
        activity_lock::run($contribution, function () use ($contribution, $round, $context, $userid, $allowed): void {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            self::require_open($round);
            $rows = $DB->get_records('contribution_snapshot', ['roundid' => $round->id, 'userid' => $userid]);
            $inround = array_filter($rows, fn($row) => self::is_in_round($row));
            $current = membership::current($contribution, $round, $context);
            if (!$inround && ($rows || !$current->is_participant($userid))) {
                // Never in the round, or already withdrawn or excluded.
                throw new refused('err_exclude_notinround');
            }
            $groupid = $inround ? (int)reset($inround)->groupid : $current->team_of($userid);
            group_access::require_groups($allowed, $groupid);
            $transaction = $DB->start_delegated_transaction();
            try {
                if ($rows) {
                    foreach ($rows as $row) {
                        $DB->update_record('contribution_snapshot', (object)['id' => $row->id, 'state' => self::EXCLUDED,
                            'israter' => 0, 'isratee' => 0]);
                    }
                } else {
                    $DB->insert_record('contribution_snapshot', (object)['roundid' => $round->id, 'userid' => $userid,
                        'groupid' => $groupid, 'teamorder' => self::team_position($round, $groupid), 'islead' => 0,
                        'israter' => 0, 'isratee' => 0, 'state' => self::EXCLUDED, 'source' => self::SOURCE_GROUPS]);
                }
                allocation_store::remove_unrated_pairs_of($round, [$userid]);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            allocation_edited::create_from_round($round, $context, ['action' => 'exclude', 'raterid' => $userid])->trigger();
        });
    }
}
