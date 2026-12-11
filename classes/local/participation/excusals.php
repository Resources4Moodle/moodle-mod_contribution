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

namespace mod_contribution\local\participation;

use context_module;
use core\message\message;
use mod_contribution\event\excusal_decided;
use mod_contribution\event\excusal_requested;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\recipient;
use mod_contribution\local\refused;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * Extensions and excusals (Section 9.8 as SPEC 22.2 changed it): the one path for the page, the command line and the
 * tests.
 *
 * A teacher (mod/contribution:manageexcusals) grants an excusal to people or to whole teams, several at once, with a
 * reason; other dates are overrides since 1.0.3 (date_overrides, DECISIONS R103-04), so a grant of the kind "extension"
 * is refused. A student (mod/contribution:requestexcusal) asks for more time (an extension: a new due date, never
 * earlier than the round's and never after the final release date) or to be excused, with a reason and an optional
 * file; the request waits in the teachers' list until it is approved or rejected. An approved request for more time
 * gives the student "at least" its dates on top of their overrides (participation\dates, R103-22; approving it needs
 * mod/contribution:manageoverrides too, R103-03): never earlier than what the student has, never touching an override,
 * refused when it would move nothing (R103-23); revoking it gives back exactly what the student had. Every change is a
 * row's status (requested, approved, rejected, revoked), logged with an event
 * and told to the student (message provider "excusal"); a new request is told to the teachers. A change in a round that
 * has finished queues the recalculation of the people concerned (task recalculate_user), so penalties and gates follow.
 *
 * A teacher limited to their own groups (separate groups, without moodle/site:accessallgroups) grants and
 * decides for the people and teams of their groups only.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusals {
    /** @var string An extension: new dates. */
    const EXTENSION = 'extension';
    /** @var string An excusal: no rating needed, no penalty. */
    const EXCUSED = 'excused';
    /** @var string[] The kinds. */
    const KINDS = [self::EXTENSION, self::EXCUSED];

    /** @var string Asked for by the student, waiting. */
    const REQUESTED = 'requested';
    /** @var string In effect. */
    const APPROVED = 'approved';
    /** @var string Refused. */
    const REJECTED = 'rejected';
    /** @var string Approved, then taken back. */
    const REVOKED = 'revoked';
    /** @var string[] The statuses. */
    const STATUSES = [self::REQUESTED, self::APPROVED, self::REJECTED, self::REVOKED];

    /** @var int The longest reason or note, in characters. */
    const MAXTEXT = 2000;

    /** @var string The file area of a request's file (item id: the excusal). */
    const FILEAREA = 'excusal';

    /** @var int The largest file of a request unless the site chose another size: 10 MB (audit item #13). */
    const MAXBYTES = 10485760;

    /**
     * @var string[] The kinds of file a request may carry (audit item #13): documents (a plain text note among them, which
     *     core's group "document" leaves out) and images.
     */
    const ACCEPTED_TYPES = ['document', 'image', '.txt'];

    /**
     * Checks the kind and dates of an extension or excusal for a round.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param string $kind One of KINDS.
     * @param int $newdue The new due date, or 0 to keep the round's.
     * @param int $newcutoff The new cut-off, or 0 to keep the round's (or the new due date, when later).
     * @return array [due, cutoff] as stored (0 where the round's date is kept).
     * @throws refused When something is wrong.
     */
    public static function check_dates(stdClass $contribution, stdClass $round, string $kind, int $newdue, int $newcutoff): array {
        if (!in_array($kind, self::KINDS, true)) {
            throw new refused('err_excusal_kind');
        }
        if (empty($round->enabled) || $round->status === lifecycle::DRAFT) {
            throw new refused('err_excusal_round');
        }
        if ($kind === self::EXCUSED) {
            return [0, 0];
        }
        $due = $newdue ?: (int)$round->timedue;
        $cutoff = $newcutoff ?: max((int)$round->timecutoff, $due);
        // Dates are compared to the minute, as the date selectors give them.
        $minute = fn(int $time): int => $time - $time % MINSECS;
        [$rounddue, $roundcutoff] = [$minute((int)$round->timedue), $minute((int)$round->timecutoff)];
        if ($minute($due) <= $rounddue && $minute($cutoff) <= $roundcutoff) {
            throw new refused('err_excusal_notlater');
        }
        if ($minute($due) < $rounddue || $minute($cutoff) < $roundcutoff) {
            throw new refused('err_excusal_earlier');
        }
        // A date within the round's minute is the round's.
        $due = max($due, (int)$round->timedue);
        $cutoff = max($cutoff, (int)$round->timecutoff);
        if ($cutoff < $due) {
            throw new refused('err_cutoff_beforedue');
        }
        if (!empty($contribution->hardreleasedate) && $cutoff > (int)$contribution->hardreleasedate) {
            throw new refused('err_excusal_afterrelease', userdate((int)$contribution->hardreleasedate));
        }
        return [$newdue ? $due : 0, $cutoff];
    }

    /**
     * A reason or note, trimmed and checked.
     *
     * @param string $text The text.
     * @param bool $required Whether it must be given.
     * @return string
     * @throws refused When it is missing or too long.
     */
    public static function check_text(string $text, bool $required = true): string {
        $text = trim($text);
        if ($required && $text === '') {
            throw new refused('err_excusal_reason');
        }
        if (\core_text::strlen($text) > self::MAXTEXT) {
            throw new refused('err_excusal_toolong', self::MAXTEXT);
        }
        return $text;
    }

    /**
     * A teacher grants an extension or an excusal to people and teams of a round.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param string $kind One of KINDS.
     * @param int[] $userids People.
     * @param int[] $groupids Teams.
     * @param int $newdue New due date (extension), 0 for the round's.
     * @param int $newcutoff New cut-off (extension), 0 for the round's.
     * @param string $reason Why (required).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass[] The rows written.
     * @throws refused When nothing is named, a person or team is outside the teacher's groups, or a check fails.
     */
    public static function grant(
        stdClass $contribution,
        stdClass $round,
        string $kind,
        array $userids,
        array $groupids,
        int $newdue,
        int $newcutoff,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        ?int $now = null
    ): array {
        global $DB;
        $now = $now ?? time();
        if ($kind === self::EXTENSION) {
            // Extensions are overrides from 1.0.3 (SPEC 22.2, DECISIONS R103-04): one store of dates, one way in.
            throw new refused('err_excusal_extension_override');
        }
        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        $groupids = array_values(array_unique(array_filter(array_map('intval', $groupids))));
        if (!$userids && !$groupids) {
            throw new refused('err_excusal_noone');
        }
        [$due, $cutoff] = self::check_dates($contribution, $round, $kind, $newdue, $newcutoff);
        $reason = self::check_text($reason);
        self::check_targets($contribution, $round, $userids, $groupids, $allowed);
        $rows = [];
        $transaction = $DB->start_delegated_transaction();
        $targets = array_merge(array_map(fn($u) => ['userid' => $u], $userids), array_map(fn($g) => ['groupid' => $g], $groupids));
        foreach ($targets as $target) {
            $row = (object)($target + ['roundid' => $round->id, 'userid' => null, 'groupid' => null, 'kind' => $kind,
                'newdue' => $due ?: null, 'newcutoff' => $cutoff ?: null, 'reason' => $reason, 'requestedby' => $actorid,
                'status' => self::APPROVED, 'decidedby' => $actorid, 'decisionnote' => null, 'timecreated' => $now,
                'timedecided' => $now, 'timemodified' => $now]);
            $row->id = $DB->insert_record('contribution_excusal', $row);
            $rows[] = $DB->get_record('contribution_excusal', ['id' => $row->id], '*', MUST_EXIST);
        }
        $transaction->allow_commit();
        $context = round_manager::get_context($contribution);
        foreach ($rows as $row) {
            excusal_decided::create_from_row($row, $context, true)->trigger();
            self::notify_decision($contribution, $round, $row);
        }
        self::after_change($contribution, $round, $rows);
        return $rows;
    }

    /**
     * A student asks for an extension or to be excused.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int $userid The student.
     * @param string $kind One of KINDS.
     * @param int $newdue The due date asked for (extension), 0 for none.
     * @param string $reason Why (required).
     * @param int $draftitemid A draft file area with the optional file, or 0.
     * @param int|null $now The time.
     * @return stdClass The request.
     * @throws refused When the student does not rate in the round, has a request waiting, or a check fails.
     */
    public static function request(
        stdClass $contribution,
        stdClass $round,
        int $userid,
        string $kind,
        int $newdue,
        string $reason,
        int $draftitemid = 0,
        ?int $now = null
    ): stdClass {
        global $DB;
        $now = $now ?? time();
        if ($error = self::request_refusal($round, $userid)) {
            throw new refused($error);
        }
        [$due, $cutoff] = self::check_dates($contribution, $round, $kind, $newdue, $kind === self::EXTENSION
            ? max((int)$round->timecutoff, $newdue) : 0);
        $reason = self::check_text($reason);
        if ($draftitemid) {
            // One document or image, within the site's limit for requests (audit item #13).
            self::check_draft($draftitemid, round_manager::get_context($contribution));
        }
        $row = (object)['roundid' => $round->id, 'userid' => $userid, 'groupid' => null, 'kind' => $kind,
            'newdue' => $due ?: null, 'newcutoff' => $cutoff ?: null, 'reason' => $reason, 'requestedby' => $userid,
            'status' => self::REQUESTED, 'decidedby' => 0, 'decisionnote' => null, 'timecreated' => $now,
            'timedecided' => 0, 'timemodified' => $now];
        $row->id = $DB->insert_record('contribution_excusal', $row);
        $context = round_manager::get_context($contribution);
        if ($draftitemid) {
            file_save_draft_area_files(
                $draftitemid,
                $context->id,
                'mod_contribution',
                self::FILEAREA,
                $row->id,
                self::file_options()
            );
        }
        $row = $DB->get_record('contribution_excusal', ['id' => $row->id], '*', MUST_EXIST);
        excusal_requested::create_from_row($row, $context)->trigger();
        self::notify_teachers($contribution, $round, $row);
        return $row;
    }

    /**
     * Why someone cannot ask for an extension or excusal in a round, or null: they must rate in it, it must
     * not be past their own cut-off, and they must have no request waiting.
     *
     * @param stdClass $round The round.
     * @param int $userid The student.
     * @param int|null $now The time.
     * @return string|null An error string identifier.
     */
    public static function request_refusal(stdClass $round, int $userid, ?int $now = null): ?string {
        global $DB;
        $now = $now ?? time();
        if (empty($round->enabled) || !in_array($round->status, [lifecycle::SCHEDULED, lifecycle::OPEN], true)) {
            return 'err_excusal_request_state';
        }
        if ($round->status === lifecycle::OPEN) {
            $info = status::for_user($round, $userid, $now);
            if (!$info || !$info->required) {
                return 'err_excusal_request_notrater';
            }
            if ($info->status === status::EXCUSED) {
                return 'err_excusal_request_excused';
            }
            if ($now > (int)$info->dates->cutoff) {
                return 'err_rate_cutoff';
            }
        }
        $waiting = ['roundid' => $round->id, 'userid' => $userid, 'status' => self::REQUESTED];
        if ($DB->record_exists('contribution_excusal', $waiting)) {
            return 'err_excusal_request_waiting';
        }
        return null;
    }

    /**
     * A teacher approves or rejects a request, with an optional note to the student. On approval the dates
     * may be changed (an extension).
     *
     * @param stdClass $contribution The activity.
     * @param int $excusalid The request.
     * @param bool $approve True to approve, false to reject.
     * @param string $note A note to the student (required to reject).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int|null $newdue Dates to approve instead of those asked for (null: as asked).
     * @param int|null $newcutoff The cut-off to approve (null: as asked).
     * @param int|null $now The time.
     * @return stdClass The row.
     * @throws refused When it is not a request of the activity, or outside the teacher's groups.
     */
    public static function decide(
        stdClass $contribution,
        int $excusalid,
        bool $approve,
        string $note,
        int $actorid,
        ?array $allowed = null,
        ?int $newdue = null,
        ?int $newcutoff = null,
        ?int $now = null
    ): stdClass {
        global $DB;
        $now = $now ?? time();
        [$row, $round] = self::load($contribution, $excusalid);
        if ($row->status !== self::REQUESTED) {
            throw new refused('err_excusal_notrequested');
        }
        self::check_row_targets($contribution, $round, $row, $allowed);
        $note = self::check_text($note, !$approve);
        $context = round_manager::get_context($contribution);
        if ($approve && $row->kind === self::EXTENSION && !has_capability('mod/contribution:manageoverrides', $context, $actorid)) {
            // Approving a request for more time gives other dates, as an override does (SPEC 22.2, DECISIONS R103-03).
            throw new refused('err_excusal_needsoverrides');
        }
        $update = (object)['id' => $row->id, 'status' => $approve ? self::APPROVED : self::REJECTED, 'decidedby' => $actorid,
            'decisionnote' => $note === '' ? null : $note, 'timedecided' => $now, 'timemodified' => $now];
        $before = null;
        if ($approve && $row->kind === self::EXTENSION) {
            // A date not given stays as asked; a cut-off asked for before the new due date moves with it.
            $newdue = $newdue ?? (int)$row->newdue;
            $newcutoff = $newcutoff ?? max((int)$row->newcutoff, (int)$newdue);
            [$due, $cutoff] = self::check_dates($contribution, $round, $row->kind, (int)$newdue, (int)$newcutoff);
            // Never earlier than the extension that decides for the student now (F-1, DECISIONS R103-23): the approval
            // decides from now on (the one decided last), so it keeps what that one gave and only adds to it.
            $before = dates::for_user($round, (int)$row->userid);
            $previous = self::deciding_extension($round, (int)$row->userid);
            if ($previous) {
                $due = max((int)$due, (int)$previous->newdue);
                $cutoff = max((int)$cutoff, (int)$previous->newcutoff, (int)$due);
            }
            $update->newdue = $due ?: null;
            $update->newcutoff = $cutoff ?: null;
            // An approval that would move none of the student's dates is refused, never made silently (F-1): worked out
            // before anything is written, with this row deciding as it would once approved.
            $after = dates::with_decision($round, (int)$row->userid, (object)(['newdue' => $update->newdue,
                'newcutoff' => $update->newcutoff] + (array)$row));
            if ((int)$after->due <= (int)$before->due && (int)$after->cutoff <= (int)$before->cutoff) {
                throw new refused('err_excusal_nochange', (object)['due' => userdate((int)$before->due),
                    'cutoff' => userdate((int)$before->cutoff)]);
            }
        }
        $DB->update_record('contribution_excusal', $update);
        $row = $DB->get_record('contribution_excusal', ['id' => $row->id], '*', MUST_EXIST);
        excusal_decided::create_from_row($row, round_manager::get_context($contribution), false)->trigger();
        self::notify_decision($contribution, $round, $row);
        if ($approve) {
            self::after_change($contribution, $round, [$row]);
        }
        return $row;
    }

    /**
     * The approved extension that decides a student's dates now (dates: the latest approved row naming them, else their
     * team's), or null when none does (none, or an excusal decides).
     *
     * @param stdClass $round The round.
     * @param int $userid The student.
     * @return stdClass|null
     */
    protected static function deciding_extension(stdClass $round, int $userid): ?stdClass {
        global $DB;
        $id = (int)dates::for_user($round, $userid)->excusalid;
        $row = $id ? $DB->get_record('contribution_excusal', ['id' => $id]) : null;
        return $row && $row->kind === self::EXTENSION ? $row : null;
    }

    /**
     * A teacher takes an approved extension or excusal back, with a reason.
     *
     * @param stdClass $contribution The activity.
     * @param int $excusalid The excusal.
     * @param string $note Why (required).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass The row.
     * @throws refused When it is not an approved excusal of the activity, or outside the teacher's groups.
     */
    public static function revoke(
        stdClass $contribution,
        int $excusalid,
        string $note,
        int $actorid,
        ?array $allowed = null,
        ?int $now = null
    ): stdClass {
        global $DB;
        $now = $now ?? time();
        [$row, $round] = self::load($contribution, $excusalid);
        if ($row->status !== self::APPROVED) {
            throw new refused('err_excusal_notapproved');
        }
        self::check_row_targets($contribution, $round, $row, $allowed);
        if ($row->kind === self::EXTENSION && !empty($row->userid)) {
            // A later extension of the student took this one's dates in when it was approved (F-1, R103-23): revoking
            // this one alone would leave its time with the student. The later one is revoked first (G-3, R103-B-17).
            // A later one whose own dates are both later took nothing in, and does not hold the revocation back.
            $later = $DB->record_exists_select(
                'contribution_excusal',
                'roundid = :roundid AND userid = :userid AND kind = :kind AND status = :status AND id <> :id
                    AND (timedecided > :decided OR (timedecided = :decided2 AND id > :id2))
                    AND (COALESCE(newdue, 0) <= :due OR COALESCE(newcutoff, 0) <= :cutoff)',
                ['roundid' => $round->id, 'userid' => $row->userid, 'kind' => self::EXTENSION, 'status' => self::APPROVED,
                    'id' => $row->id, 'decided' => (int)$row->timedecided, 'decided2' => (int)$row->timedecided,
                    'id2' => $row->id, 'due' => (int)$row->newdue, 'cutoff' => (int)$row->newcutoff]
            );
            if ($later) {
                throw new refused('err_excusal_revoke_folded');
            }
        }
        $note = self::check_text($note);
        $DB->update_record('contribution_excusal', (object)['id' => $row->id, 'status' => self::REVOKED,
            'decidedby' => $actorid, 'decisionnote' => $note, 'timedecided' => $now, 'timemodified' => $now]);
        $row = $DB->get_record('contribution_excusal', ['id' => $row->id], '*', MUST_EXIST);
        // The student's dates are again exactly what they were before the approval: the row no longer decides, and no
        // override was touched by it (F-1, DECISIONS R103-22).
        excusal_decided::create_from_row($row, round_manager::get_context($contribution), false)->trigger();
        self::notify_decision($contribution, $round, $row);
        self::after_change($contribution, $round, [$row]);
        return $row;
    }

    /**
     * An excusal of the activity with its round.
     *
     * @param stdClass $contribution The activity.
     * @param int $excusalid The excusal.
     * @return array [row, round]
     * @throws refused When it does not belong to the activity.
     */
    public static function load(stdClass $contribution, int $excusalid): array {
        global $DB;
        $row = $DB->get_record('contribution_excusal', ['id' => $excusalid]);
        $round = $row ? $DB->get_record('contribution_round', ['id' => $row->roundid, 'contributionid' => $contribution->id])
            : null;
        if (!$row || !$round) {
            throw new refused('err_excusal_unknown');
        }
        return [$row, $round];
    }

    /**
     * The excusals of an activity, newest first, optionally of some statuses, rounds or people.
     *
     * @param stdClass $contribution The activity.
     * @param string[]|null $statuses Only these statuses.
     * @param int[]|null $allowed The viewer's groups when limited to them (people and teams of those groups), or null.
     * @return stdClass[] id => row with roundname
     */
    public static function for_activity(stdClass $contribution, ?array $statuses = null, ?array $allowed = null): array {
        global $DB;
        $params = ['contributionid' => $contribution->id];
        $where = 'r.contributionid = :contributionid';
        if ($statuses) {
            [$in, $sparams] = $DB->get_in_or_equal($statuses, SQL_PARAMS_NAMED, 'st');
            $where .= " AND e.status $in";
            $params += $sparams;
        }
        $rows = $DB->get_records_sql(
            "SELECT e.*, r.name AS roundname, r.sortorder
               FROM {contribution_excusal} e
               JOIN {contribution_round} r ON r.id = e.roundid
              WHERE $where
           ORDER BY e.timecreated DESC, e.id DESC",
            $params
        );
        if ($allowed !== null) {
            $rows = array_filter($rows, fn($row) => self::in_groups($row, $allowed, $contribution));
        }
        return $rows;
    }

    /**
     * How many requests wait for a decision, among those the viewer may decide.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @return int
     */
    public static function pending_count(stdClass $contribution, ?array $allowed = null): int {
        return count(self::for_activity($contribution, [self::REQUESTED], $allowed));
    }

    /**
     * Whether an excusal concerns someone or a team in the given groups.
     *
     * @param stdClass $row The excusal.
     * @param int[] $allowed The groups.
     * @param stdClass $contribution The activity.
     * @return bool
     */
    protected static function in_groups(stdClass $row, array $allowed, stdClass $contribution): bool {
        global $DB;
        $allowed = array_map('intval', $allowed);
        if ($row->groupid) {
            return in_array((int)$row->groupid, $allowed, true);
        }
        $round = $DB->get_record('contribution_round', ['id' => $row->roundid]);
        $groupid = $round ? dates::group_of($round, (int)$row->userid) : null;
        return $groupid !== null && in_array($groupid, $allowed, true);
    }

    /**
     * Checks that the people and teams belong to the round's teams and to the teacher's groups.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int[] $userids People.
     * @param int[] $groupids Teams.
     * @param int[]|null $allowed The teacher's groups when limited, or null.
     * @return void
     * @throws refused When one does not.
     */
    protected static function check_targets(
        stdClass $contribution,
        stdClass $round,
        array $userids,
        array $groupids,
        ?array $allowed
    ): void {
        $teams = array_map('intval', array_keys(groups_get_all_groups(
            (int)$contribution->course,
            0,
            (int)($round->groupingid ?: $contribution->teamgrouping),
            'g.id'
        )));
        foreach ($groupids as $groupid) {
            if (!in_array($groupid, $teams, true)) {
                throw new refused('err_excusal_notteam');
            }
            if ($allowed !== null && !in_array($groupid, array_map('intval', $allowed), true)) {
                throw new refused('err_groupslimited');
            }
        }
        foreach ($userids as $userid) {
            $groupid = dates::group_of($round, $userid);
            if ($groupid === null) {
                throw new refused('err_excusal_notmember');
            }
            if ($allowed !== null && !in_array($groupid, array_map('intval', $allowed), true)) {
                throw new refused('err_groupslimited');
            }
        }
    }

    /**
     * Checks that the person or team an excusal names belongs to the round's teams and the teacher's groups.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass $row The excusal.
     * @param int[]|null $allowed The teacher's groups when limited, or null.
     * @return void
     * @throws refused When it does not.
     */
    protected static function check_row_targets(stdClass $contribution, stdClass $round, stdClass $row, ?array $allowed): void {
        $userids = $row->userid ? [(int)$row->userid] : [];
        $groupids = $row->groupid ? [(int)$row->groupid] : [];
        self::check_targets($contribution, $round, $userids, $groupids, $allowed);
    }

    /**
     * After an approval, a grant or a revocation: the stored statuses of the people concerned follow, the
     * rounds that depend on this one too, and a round that has finished is worked out again for them
     * (task recalculate_user), so penalties and gates follow.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass[] $rows The excusals changed.
     * @return void
     */
    protected static function after_change(stdClass $contribution, stdClass $round, array $rows): void {
        // The person's or the team's own due date and cut-off in the calendar (Section 15.3).
        \mod_contribution\local\calendar::refresh($contribution);
        $userids = [];
        $groupof = null;
        foreach ($rows as $row) {
            if ($row->userid) {
                $userids[] = (int)$row->userid;
                continue;
            }
            $groupof = $groupof ?? dates::groups_of($round);
            foreach ($groupof as $userid => $groupid) {
                if ($groupid === (int)$row->groupid) {
                    $userids[] = (int)$userid;
                }
            }
        }
        $userids = array_values(array_unique($userids));
        if (!$userids) {
            return;
        }
        if (lifecycle::is_locked($round)) {
            status::refresh($round, $userids);
            dependencies::refresh_dependants($round, $userids);
        }
        if (engine::finished($round)) {
            \mod_contribution\task\recalculate_user::queue((int)$contribution->id, $userids);
        }
        \mod_contribution\local\completion_rules::queue($contribution);
    }

    /**
     * Options of a request's file area: one document or image, at most the size the site allows for requests
     * (audit item #13). A maxbytes of 0 ("Site upload limit") sets no size of the activity's own, as in core's
     * activities: the file manager then applies the site's and the course's limits (DECISIONS R102-03).
     *
     * @return array
     */
    public static function file_options(): array {
        return ['subdirs' => 0, 'maxfiles' => 1, 'maxbytes' => self::max_bytes(), 'accepted_types' => self::ACCEPTED_TYPES];
    }

    /**
     * The activity's own size for a request's file: the site setting "excusalmaxbytes"; 0 when an administrator
     * chose "Site upload limit" (no size of the activity's own: the site's and the course's limits decide); 10 MB when
     * nothing is stored (DECISIONS R102-03).
     *
     * @return int Bytes, or 0 for no size of the activity's own.
     */
    public static function max_bytes(): int {
        $configured = get_config('mod_contribution', 'excusalmaxbytes');
        if ($configured === false || $configured === null || trim((string)$configured) === '') {
            return self::MAXBYTES;
        }
        return max(0, (int)$configured);
    }

    /**
     * The largest file a person may add to a request or an appeal in an activity, as core's file manager works it
     * out: the activity's own size (max_bytes(), 0 for none), the site's ($CFG->maxbytes) and the course's limits and
     * the server's, by core's get_user_max_upload_file_size(); USER_CAN_IGNORE_FILE_SIZE_LIMITS (-1) for someone
     * with moodle/course:ignorefilesizelimits there (DECISIONS R102-03).
     *
     * @param \context $context The activity's context.
     * @param int|stdClass|null $user The person; null for the current user.
     * @return int Bytes, or USER_CAN_IGNORE_FILE_SIZE_LIMITS.
     */
    public static function effective_max_bytes(\context $context, $user = null): int {
        global $CFG;
        $coursecontext = $context->get_course_context(false);
        $coursebytes = $coursecontext ? (int)get_course($coursecontext->instanceid)->maxbytes : 0;
        return (int)get_user_max_upload_file_size($context, $CFG->maxbytes ?? 0, $coursebytes, self::max_bytes(), $user);
    }

    /**
     * Refuses a draft area that holds more than one file, a file of another type than a document or an image, or
     * a file larger than the effective limit of the current user in the activity (effective_max_bytes()): the file
     * manager's own checks run in the browser, this one on the server.
     *
     * @param int $draftitemid The draft area of the current user.
     * @param \context $context The activity's context.
     * @return void
     * @throws refused err_excusal_file
     */
    public static function check_draft(int $draftitemid, \context $context): void {
        global $CFG, $USER;
        require_once($CFG->libdir . '/filelib.php');
        $limit = self::effective_max_bytes($context);
        $files = get_file_storage()->get_area_files(
            \context_user::instance((int)$USER->id)->id,
            'user',
            'draft',
            $draftitemid,
            'id',
            false
        );
        if (count($files) > 1) {
            throw new refused('err_excusal_file');
        }
        foreach ($files as $file) {
            // The content's type and the name's both: core reads a file of an unknown name by its content, and a short
            // text named "x.exe" would pass as a text note.
            if (
                ($limit > 0 && $file->get_filesize() > $limit)
                    || !file_mimetype_in_typegroup($file->get_mimetype(), self::ACCEPTED_TYPES)
                    || !file_mimetype_in_typegroup(mimeinfo('type', $file->get_filename()), self::ACCEPTED_TYPES)
            ) {
                throw new refused('err_excusal_file');
            }
        }
    }

    /**
     * Whether someone may open the file of a request: the student who asked, or a teacher with
     * mod/contribution:manageexcusals whose groups hold the person or team it names (audit item #12).
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param stdClass $row The request.
     * @param int $userid Who asks.
     * @return bool
     */
    public static function can_read_file(stdClass $contribution, $cm, context_module $context, stdClass $row, int $userid): bool {
        if ((int)$row->userid === $userid && (int)$row->requestedby === $userid) {
            return true;
        }
        if (!has_capability('mod/contribution:manageexcusals', $context, $userid)) {
            return false;
        }
        $allowed = \mod_contribution\local\group_access::allowed_groups($cm, $userid);
        return $allowed === null || self::in_groups($row, $allowed, $contribution);
    }

    /**
     * What a decision is about, in lines for the decision page (audit item #37): the person or team, the round,
     * the kind, the dates asked for, the reason and the request's file.
     *
     * @param context_module $context The activity's context.
     * @param stdClass $row The excusal.
     * @param stdClass $round Its round.
     * @return array[] Lines {label, html}, the html escaped.
     */
    public static function decision_summary(context_module $context, stdClass $row, stdClass $round): array {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $lines = [];
        if ($row->userid) {
            $user = \core_user::get_user((int)$row->userid);
            $lines[] = ['label' => get_string('excusal_who', 'mod_contribution'), 'html' => s($user ? fullname($user) : '-')];
        } else {
            $name = groups_get_group_name((int)$row->groupid);
            $lines[] = ['label' => get_string('excusal_who', 'mod_contribution'), 'html' => s(get_string(
                'excusal_team',
                'mod_contribution',
                $name !== false ? format_string($name, true, ['context' => $context]) : '-'
            ))];
        }
        $lines[] = ['label' => get_string('excusal_round', 'mod_contribution'),
            'html' => format_string($round->name, true, ['context' => $context])];
        $lines[] = ['label' => get_string('excusal_kindasked', 'mod_contribution'),
            'html' => s(get_string('excusal_kind_' . $row->kind, 'mod_contribution'))];
        if ($row->kind === self::EXTENSION && ($row->newdue || $row->newcutoff)) {
            $lines[] = ['label' => get_string('excusal_askeddates', 'mod_contribution'), 'html' => s(get_string(
                'excusal_dates',
                'mod_contribution',
                (object)['due' => $row->newdue ? userdate((int)$row->newdue, $format) : '-',
                    'cutoff' => $row->newcutoff ? userdate((int)$row->newcutoff, $format) : '-']
            ))];
        }
        $lines[] = ['label' => get_string('excusal_reasongiven', 'mod_contribution'),
            'html' => nl2br(s((string)$row->reason))];
        $files = get_file_storage()->get_area_files($context->id, 'mod_contribution', self::FILEAREA, (int)$row->id, 'id', false);
        foreach ($files as $file) {
            $url = moodle_url::make_pluginfile_url(
                $context->id,
                'mod_contribution',
                self::FILEAREA,
                (int)$row->id,
                $file->get_filepath(),
                $file->get_filename(),
                true
            );
            $lines[] = ['label' => get_string('excusal_filegiven', 'mod_contribution'),
                'html' => \html_writer::link($url, s($file->get_filename()))];
        }
        return $lines;
    }

    /**
     * Whether a teacher limited to some groups may see a request: it names someone or a team of their groups.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The request.
     * @param int[]|null $allowed The teacher's groups when limited, or null.
     * @return bool
     */
    public static function visible_to(stdClass $contribution, stdClass $row, ?array $allowed): bool {
        return $allowed === null || self::in_groups($row, $allowed, $contribution);
    }

    /**
     * Tells the teachers who may decide (mod/contribution:manageexcusals, in the student's groups) of a new
     * request (message provider "excusal").
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass $row The request.
     * @return int How many were told.
     */
    protected static function notify_teachers(stdClass $contribution, stdClass $round, stdClass $row): int {
        $context = round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $groupid = dates::group_of($round, (int)$row->userid) ?? 0;
        $teachers = get_enrolled_users($context, 'mod/contribution:manageexcusals', 0, 'u.*', null, 0, 0, true);
        $student = \core_user::get_user((int)$row->userid);
        $url = (new moodle_url('/mod/contribution/excusals.php', ['id' => $cm->id]))->out(false);
        $a = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'round' => format_string($round->name, true, ['context' => $context]), 'url' => $url,
            'student' => $student ? fullname($student) : ''];
        $sent = 0;
        foreach ($teachers as $teacher) {
            // Only teachers whose link opens the requests and who decide for the student's team (audit item #42).
            $allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$teacher->id);
            if (
                !\mod_contribution\local\features::can('excusal_decide', $contribution, $cm, $context, (int)$teacher->id)
                    || !self::visible_to($contribution, $row, $allowed)
            ) {
                continue;
            }
            $sent += self::send($contribution, $teacher, 'excusal_new_' . $row->kind, $a, $url, 'excusal_link_requests') ? 1 : 0;
        }
        return $sent;
    }

    /**
     * Tells the student (or every member of a team) of a decision: approved, rejected, revoked, or granted.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass $row The excusal.
     * @return int How many were told.
     */
    protected static function notify_decision(stdClass $contribution, stdClass $round, stdClass $row): int {
        $context = round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $userids = $row->userid ? [(int)$row->userid] : array_keys(array_filter(
            dates::groups_of($round),
            fn($g) => $g === (int)$row->groupid
        ));
        $url = (new moodle_url('/mod/contribution/view.php', ['id' => $cm->id]))->out(false);
        $sent = 0;
        foreach ($userids as $userid) {
            $user = \core_user::get_user((int)$userid);
            if (!$user || !empty($user->deleted) || !empty($user->suspended)) {
                continue;
            }
            // Only someone whose link opens: the activity page (audit item #42; a suspended enrolment is left out).
            if (!\mod_contribution\local\features::can('view', $contribution, $cm, $context, (int)$userid)) {
                continue;
            }
            $dates = dates::for_user($round, (int)$userid);
            // The dates in the student's time zone; the teacher's note as written (QA-03).
            $a = function () use ($contribution, $round, $context, $url, $dates, $user, $row): stdClass {
                $format = get_string('strftimedatetimeshort', 'langconfig');
                return (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
                    'round' => format_string($round->name, true, ['context' => $context]), 'url' => $url,
                    'due' => recipient::date((int)$dates->due, $user, $format),
                    'cutoff' => recipient::date((int)$dates->cutoff, $user, $format),
                    'note' => (string)($row->decisionnote ?? '')];
            };
            $key = 'excusal_' . $row->status . '_' . $row->kind;
            $sent += self::send($contribution, $user, $key, $a, $url) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * Sends one "excusal" notification, written in the recipient's language (QA-03).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $user The recipient.
     * @param string $key The strings: <key>_subject and <key>_body.
     * @param callable $values Gives their values, called in the recipient's language.
     * @param string $url The link.
     * @param string $linkname The string naming the link: the activity for students, the requests for teachers
     *     (audit item #43).
     * @return bool
     */
    protected static function send(
        stdClass $contribution,
        stdClass $user,
        string $key,
        callable $values,
        string $url,
        string $linkname = 'excusal_link'
    ): bool {
        $message = recipient::compose($user, function () use ($contribution, $user, $key, $values, $url, $linkname): message {
            $a = $values();
            $message = new message();
            $message->component = 'mod_contribution';
            $message->name = 'excusal';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string($key . '_subject', 'mod_contribution', $a);
            $message->fullmessage = get_string($key . '_body', 'mod_contribution', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = text_to_html($message->fullmessage, false, false, true);
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url;
            $message->contexturlname = get_string($linkname, 'mod_contribution');
            $message->courseid = (int)$contribution->course;
            return $message;
        });
        return (bool)message_send($message);
    }

    /**
     * Deletes the excusals of some rounds (round deletion, course reset), with their files.
     *
     * @param context_module $context The activity's context.
     * @param int[] $roundids The rounds.
     * @return void
     */
    public static function delete_for_rounds(context_module $context, array $roundids): void {
        global $DB;
        if (!$roundids) {
            return;
        }
        $fs = get_file_storage();
        foreach ($DB->get_records_list('contribution_excusal', 'roundid', $roundids, '', 'id') as $row) {
            $fs->delete_area_files($context->id, 'mod_contribution', self::FILEAREA, $row->id);
        }
        $DB->delete_records_list('contribution_excusal', 'roundid', $roundids);
    }
}
