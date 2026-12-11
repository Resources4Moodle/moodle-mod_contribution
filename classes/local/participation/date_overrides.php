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

use mod_contribution\local\calculation\engine;
use mod_contribution\local\refused;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Overrides of a round's dates (SPEC 22.1, order R103): other dates for one student or for one team, as mod_quiz's
 * overrides, made by teachers on the Overrides page or the command line (DECISIONS R103-01). The approved extensions and
 * requests for more time stay rows of contribution_excusal, read on top of the overrides (participation\dates, R103-22).
 *
 * An override sets any of the opening, the due date and the cut-off, earlier or later than the round's ("Full overrides,
 * any date"); a date left empty (null) follows the round. One override per student and round, one per team and round:
 * saving one for a student or team that has one replaces it. Precedence, date by date, as quiz's
 * get_effective_times(): the student's own override wins; for a date it leaves empty, the most lenient of the overrides
 * of their teams (the earliest opening, the latest due date, the latest cut-off); otherwise the round's (effective()).
 *
 * The checks are made on the effective dates of the student or team an override is for (validate(), DECISIONS R103-10):
 * the opening before the due date, the cut-off not before the due date, not after the final release date.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class date_overrides {
    /** @var string The table. */
    const TABLE = 'contribution_dateoverride';

    /** @var string[] The dates an override may set. */
    const FIELDS = ['timeopen', 'timedue', 'timecutoff'];

    /** @var int The longest note, in characters. */
    const MAXTEXT = 2000;

    /**
     * An override of the activity with its round.
     *
     * @param stdClass $contribution The activity.
     * @param int $id The override.
     * @return array [row, round]
     * @throws refused err_override_unknown when it is not one of the activity's.
     */
    public static function load(stdClass $contribution, int $id): array {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['id' => $id]);
        $round = $row ? $DB->get_record('contribution_round', ['id' => $row->roundid, 'contributionid' => $contribution->id])
            : null;
        if (!$row || !$round) {
            throw new refused('err_override_unknown');
        }
        return [$row, $round];
    }

    /**
     * The overrides of a round.
     *
     * @param stdClass $round The round.
     * @return stdClass[] id => row
     */
    public static function for_round(stdClass $round): array {
        global $DB;
        return $DB->get_records(self::TABLE, ['roundid' => $round->id], 'id ASC');
    }

    /**
     * The overrides of an activity, round by round in the rounds' order, students before teams; of one round when
     * given; of the students and teams of the viewer's groups when the viewer is limited to them.
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid One round, or 0 for all.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @return stdClass[] id => row with roundname and sortorder
     */
    public static function for_activity(stdClass $contribution, int $roundid = 0, ?array $allowed = null): array {
        global $DB;
        $params = ['contributionid' => $contribution->id];
        $where = 'r.contributionid = :contributionid';
        if ($roundid) {
            $where .= ' AND r.id = :roundid';
            $params['roundid'] = $roundid;
        }
        $rows = $DB->get_records_sql(
            "SELECT o.*, r.name AS roundname, r.sortorder
               FROM {" . self::TABLE . "} o
               JOIN {contribution_round} r ON r.id = o.roundid
              WHERE $where
           ORDER BY r.sortorder ASC, r.id ASC, o.groupid ASC, o.userid ASC, o.id ASC",
            $params
        );
        if ($allowed !== null) {
            $rows = array_filter($rows, fn($row) => self::in_groups($row, $allowed));
        }
        return $rows;
    }

    /**
     * How many overrides a round has, among those the viewer sees.
     *
     * @param stdClass $round The round.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @return int
     */
    public static function count_for_round(stdClass $round, ?array $allowed = null): int {
        global $DB;
        if ($allowed === null) {
            return $DB->count_records(self::TABLE, ['roundid' => $round->id]);
        }
        return count(array_filter(self::for_round($round), fn($row) => self::in_groups($row, $allowed)));
    }

    /**
     * The override of a student or a team in a round, or null.
     *
     * @param int $roundid The round.
     * @param int $userid The student (0 for a team).
     * @param int $groupid The team (0 for a student).
     * @return stdClass|null
     */
    public static function find(int $roundid, int $userid, int $groupid): ?stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['roundid' => $roundid, 'userid' => $userid, 'groupid' => $groupid]) ?: null;
    }

    /**
     * The dates the overrides of a round give a person, date by date, as quiz's get_effective_times(): their own
     * override's date when it sets it; else the most lenient of their teams' overrides that set it (the earliest
     * opening, the latest due date, the latest cut-off); else null (the round's).
     *
     * @param stdClass[] $overrides The round's overrides (for_round()).
     * @param int $userid The person (0 for a team's dates).
     * @param int[] $groupids The person's teams in the round.
     * @return stdClass {timeopen, timedue, timecutoff (int|null each), own (field => true for each date their own override
     *     sets), userid (their own override's id or 0), groupid (the id of the team override that gave a date, or 0),
     *     mine (their own override or null), teams (the overrides of their teams), for the network address (network)}
     */
    public static function effective(array $overrides, int $userid, array $groupids): stdClass {
        $groupids = array_map('intval', $groupids);
        $mine = null;
        $teams = [];
        foreach ($overrides as $row) {
            if ($userid && (int)$row->userid === $userid) {
                $mine = $row;
            } else if ((int)$row->groupid && in_array((int)$row->groupid, $groupids, true)) {
                $teams[] = $row;
            }
        }
        $out = (object)['timeopen' => null, 'timedue' => null, 'timecutoff' => null, 'own' => [],
            'userid' => $mine ? (int)$mine->id : 0, 'groupid' => 0, 'mine' => $mine, 'teams' => $teams];
        foreach (self::FIELDS as $field) {
            if ($mine && $mine->$field !== null) {
                $out->$field = (int)$mine->$field;
                $out->own[$field] = true;
                continue;
            }
            $best = null;
            foreach ($teams as $team) {
                if ($team->$field === null) {
                    continue;
                }
                $value = (int)$team->$field;
                $better = $best === null || ($field === 'timeopen' ? $value < $best[0] : $value > $best[0]);
                if ($better) {
                    $best = [$value, (int)$team->id];
                }
            }
            if ($best !== null) {
                $out->$field = $best[0];
                $out->groupid = $out->groupid ?: $best[1];
            }
        }
        return $out;
    }

    /**
     * The earliest opening an override of a round sets, or 0: a round that opens on a date opens as a whole at the
     * earliest of its own opening and this (SPEC 22.3 (a)).
     *
     * @param stdClass $round The round.
     * @return int
     */
    public static function earliest_open(stdClass $round): int {
        global $DB;
        return (int)$DB->get_field_select(self::TABLE, 'MIN(timeopen)', 'roundid = ? AND timeopen IS NOT NULL', [$round->id]);
    }

    /**
     * Brings submitted override data into shape: ids as integers, each date an integer or null (0, '' or null: as the
     * round), the network address's choice (follow the round when unknown) with its list (normalised, kept only for
     * "own"), the note trimmed.
     *
     * @param array $data userid, groupid, timeopen, timedue, timecutoff, subnetmode, subnet, reason (any may be missing).
     * @return array
     */
    public static function normalise(array $data): array {
        $mode = (string)($data['subnetmode'] ?? network::ROUND);
        $mode = in_array($mode, network::MODES, true) ? $mode : network::ROUND;
        $out = ['userid' => (int)($data['userid'] ?? 0), 'groupid' => (int)($data['groupid'] ?? 0),
            'subnetmode' => $mode, 'subnet' => $mode === network::OWN ? network::normalise((string)($data['subnet'] ?? ''))
                : null, 'reason' => trim((string)($data['reason'] ?? ''))];
        foreach (self::FIELDS as $field) {
            $value = $data[$field] ?? null;
            $out[$field] = empty($value) ? null : (int)$value;
        }
        return $out;
    }

    /**
     * Checks an override (SPEC 22.1): one student or one team of the round, in the viewer's groups when limited; at
     * least one date; a note of at most 2000 characters; and the effective dates of that student or team (their other
     * overrides and the round filling the dates it leaves empty): the opening before the due date, the cut-off not
     * before the due date and not after the final release date (DECISIONS R103-10). An edited override keeps its
     * student or team.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param array $data As normalise() gives it.
     * @param stdClass|null $existing The override being edited, or null for a new one.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return array Errors keyed by field: userid, groupid, timeopen, timedue, timecutoff, reason.
     */
    public static function validate(
        stdClass $contribution,
        stdClass $round,
        array $data,
        ?stdClass $existing = null,
        ?array $allowed = null
    ): array {
        $errors = [];
        $userid = (int)$data['userid'];
        $groupid = (int)$data['groupid'];
        if (($userid && $groupid) || (!$userid && !$groupid)) {
            $errors[$groupid ? 'groupid' : 'userid'] = get_string('err_override_target', 'mod_contribution');
            return $errors;
        }
        if ($existing && ((int)$existing->userid !== $userid || (int)$existing->groupid !== $groupid)) {
            $errors[$userid ? 'userid' : 'groupid'] = get_string('err_override_targetchange', 'mod_contribution');
            return $errors;
        }
        if ($userid) {
            $team = dates::group_of($round, $userid);
            if ($team === null) {
                $errors['userid'] = get_string('err_override_notmember', 'mod_contribution');
                return $errors;
            }
            if ($allowed !== null && !in_array($team, array_map('intval', $allowed), true)) {
                $errors['userid'] = get_string('err_groupslimited', 'mod_contribution');
                return $errors;
            }
        } else {
            if (!in_array($groupid, self::teams_of($contribution, $round), true)) {
                $errors['groupid'] = get_string('err_override_notteam', 'mod_contribution');
                return $errors;
            }
            if ($allowed !== null && !in_array($groupid, array_map('intval', $allowed), true)) {
                $errors['groupid'] = get_string('err_groupslimited', 'mod_contribution');
                return $errors;
            }
        }
        $mode = (string)($data['subnetmode'] ?? network::ROUND);
        if ($data['timeopen'] === null && $data['timedue'] === null && $data['timecutoff'] === null && $mode === network::ROUND) {
            $errors['timedue'] = get_string('err_override_nodates', 'mod_contribution');
            return $errors;
        }
        if ($mode === network::OWN) {
            if (!network::items((string)($data['subnet'] ?? ''))) {
                $errors['subnet'] = get_string('err_subnet_empty', 'mod_contribution');
            } else if ($error = network::refusal((string)$data['subnet'])) {
                $errors['subnet'] = get_string($error, 'mod_contribution');
            }
        }
        if (\core_text::strlen((string)$data['reason']) > self::MAXTEXT) {
            $errors['reason'] = get_string('err_excusal_toolong', 'mod_contribution', self::MAXTEXT);
        }
        // The effective dates of the student or team, with this override in place of the stored one.
        $others = array_filter(
            self::for_round($round),
            fn($row) => !((int)$row->userid === $userid && (int)$row->groupid === $groupid)
        );
        $self = (object)['id' => -1, 'userid' => $userid, 'groupid' => $groupid, 'timeopen' => $data['timeopen'],
            'timedue' => $data['timedue'], 'timecutoff' => $data['timecutoff']];
        if ($userid) {
            $eff = self::effective(array_merge($others, [$self]), $userid, dates::groups_for($round, $userid));
        } else {
            $eff = self::effective([$self], 0, [$groupid]);
        }
        $open = $eff->timeopen ?? ($round->opentrigger === 'date' ? (int)$round->timeopen : 0);
        $due = $eff->timedue ?? (int)$round->timedue;
        $cutoff = $eff->timecutoff ?? (int)$round->timecutoff;
        // The field of the error: the date this override sets, or else the one it must set to cure it.
        $at = fn(string $field, string $other) => $data[$field] !== null ? $field : $other;
        $minute = fn(int $time): int => intdiv($time, MINSECS);
        if ($open && $due && $minute($due) <= $minute($open)) {
            $errors[$at('timedue', 'timeopen')] = get_string('err_due_beforeopen', 'mod_contribution');
        }
        if ($due && $cutoff && $minute($cutoff) < $minute($due)) {
            $errors[$at('timecutoff', 'timedue')] = get_string('err_cutoff_beforedue', 'mod_contribution');
        } else if (!empty($contribution->hardreleasedate) && $cutoff > (int)$contribution->hardreleasedate) {
            $errors[$at('timecutoff', 'timedue')] = get_string(
                'err_cutoff_afterrelease',
                'mod_contribution',
                userdate((int)$contribution->hardreleasedate)
            );
        }
        return $errors;
    }

    /**
     * Saves an override: a new one, or the one the student or team has (replaced, as quiz does), or the one named by
     * id. Checked first (validate()); the event user_override_created/updated or group_override_created/updated; then
     * the calendar, the statuses, the rounds that depend on this one, the results of a finished round and the
     * completion follow (after_change()).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param array $data userid or groupid, timeopen, timedue, timecutoff, reason; id to edit one by its id.
     * @param int $actorid Who saves it.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass The override as stored.
     * @throws refused err_overrideinvalid with every problem found.
     */
    public static function save(
        stdClass $contribution,
        stdClass $round,
        array $data,
        int $actorid,
        ?array $allowed = null,
        ?int $now = null
    ): stdClass {
        global $DB;
        $now = $now ?? time();
        $existing = null;
        if (!empty($data['id'])) {
            [$existing, $stored] = self::load($contribution, (int)$data['id']);
            if ((int)$stored->id !== (int)$round->id) {
                throw new refused('err_override_unknown');
            }
            $data += ['userid' => (int)$existing->userid, 'groupid' => (int)$existing->groupid];
        }
        $clean = self::normalise($data);
        $existing = $existing ?? self::find((int)$round->id, $clean['userid'], $clean['groupid']);
        self::refuse_errors(self::validate($contribution, $round, $clean, $existing, $allowed));
        $row = (object)['roundid' => (int)$round->id, 'userid' => $clean['userid'], 'groupid' => $clean['groupid'],
            'timeopen' => $clean['timeopen'], 'timedue' => $clean['timedue'], 'timecutoff' => $clean['timecutoff'],
            'subnetmode' => $clean['subnetmode'], 'subnet' => $clean['subnet'],
            'reason' => $clean['reason'] === '' ? null : $clean['reason'], 'usermodified' => $actorid, 'timemodified' => $now];
        if ($existing) {
            $row->id = (int)$existing->id;
            if ((int)($existing->timeopen ?? 0) !== (int)($row->timeopen ?? 0)) {
                // A new own opening may need its notice again (SPEC 22.3, R103-07).
                $row->opennotified = 0;
            }
            $DB->update_record(self::TABLE, $row);
        } else {
            $row->opennotified = 0;
            $row->timecreated = $now;
            $row->id = $DB->insert_record(self::TABLE, $row);
        }
        $row = $DB->get_record(self::TABLE, ['id' => $row->id], '*', MUST_EXIST);
        $context = round_manager::get_context($contribution);
        $class = '\\mod_contribution\\event\\' . ($row->userid ? 'user' : 'group') . '_override_' . ($existing ? 'updated'
            : 'created');
        $class::create_from_row($row, $context)->trigger();
        self::after_change($contribution, $round, [$row, $existing]);
        return $row;
    }

    /**
     * Deletes an override, with its event (user_override_deleted or group_override_deleted); the person's or team's
     * dates follow the round and their other overrides again.
     *
     * @param stdClass $contribution The activity.
     * @param int $id The override.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass The override deleted.
     * @throws refused err_override_unknown, err_groupslimited.
     */
    public static function delete(stdClass $contribution, int $id, ?array $allowed = null): stdClass {
        global $DB;
        [$row, $round] = self::load($contribution, $id);
        if (!self::in_groups($row, $allowed)) {
            throw new refused('err_groupslimited');
        }
        $DB->delete_records(self::TABLE, ['id' => $row->id]);
        $class = '\\mod_contribution\\event\\' . ($row->userid ? 'user' : 'group') . '_override_deleted';
        $class::create_from_row($row, round_manager::get_context($contribution))->trigger();
        self::after_change($contribution, $round, [$row]);
        return $row;
    }

    /**
     * Deletes the overrides of some rounds (the deletion of a round), or of their students or teams only (course reset),
     * without events, as the other tables of a round go.
     *
     * @param int[] $roundids The rounds.
     * @param string|null $which 'user' for the student overrides, 'group' for the team overrides, null for both.
     * @return void
     */
    public static function delete_for_rounds(array $roundids, ?string $which = null): void {
        global $DB;
        if (!$roundids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $roundids), SQL_PARAMS_NAMED);
        $where = "roundid $in";
        if ($which === 'user') {
            $where .= ' AND userid > 0';
        } else if ($which === 'group') {
            $where .= ' AND groupid > 0';
        }
        $DB->delete_records_select(self::TABLE, $where, $params);
    }

    /**
     * Refuses when validate() found problems, naming them all ("field: message; ...").
     *
     * @param array $errors field => message
     * @return void
     * @throws refused err_overrideinvalid
     */
    public static function refuse_errors(array $errors): void {
        if ($errors) {
            $lines = [];
            foreach ($errors as $field => $message) {
                $lines[] = $field . ': ' . $message;
            }
            throw new refused('err_overrideinvalid', implode('; ', $lines));
        }
    }

    /**
     * Whether an override concerns a student or team of the given groups (null: every group).
     *
     * @param stdClass $row The override.
     * @param int[]|null $allowed The groups, or null.
     * @return bool
     */
    public static function in_groups(stdClass $row, ?array $allowed): bool {
        global $DB;
        if ($allowed === null) {
            return true;
        }
        $allowed = array_map('intval', $allowed);
        if ((int)$row->groupid) {
            return in_array((int)$row->groupid, $allowed, true);
        }
        $round = $DB->get_record('contribution_round', ['id' => $row->roundid]);
        $groupid = $round ? dates::group_of($round, (int)$row->userid) : null;
        return $groupid !== null && in_array($groupid, $allowed, true);
    }

    /**
     * The teams of a round: the groups of its grouping (or the activity's team grouping).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @return int[]
     */
    public static function teams_of(stdClass $contribution, stdClass $round): array {
        return array_map('intval', array_keys(groups_get_all_groups(
            (int)$contribution->course,
            0,
            (int)($round->groupingid ?: $contribution->teamgrouping),
            'g.id'
        )));
    }

    /**
     * The students a teacher may give an override in a round: the people of its teams (its snapshot once it has opened,
     * its grouping before), in the teacher's groups when limited to them, by name.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return string[] userid => full name
     */
    public static function people_choices(stdClass $contribution, stdClass $round, ?array $allowed = null): array {
        $mine = $allowed === null ? null : array_flip(array_map('intval', $allowed));
        $out = [];
        foreach (dates::groups_of($round) as $userid => $groupid) {
            if ($mine !== null && !isset($mine[(int)$groupid])) {
                continue;
            }
            $user = \core_user::get_user((int)$userid);
            if ($user && empty($user->deleted)) {
                $out[(int)$userid] = fullname($user);
            }
        }
        \core_collator::asort($out);
        return $out;
    }

    /**
     * The teams a teacher may give an override in a round: the groups of its grouping, in the teacher's groups when
     * limited to them, by name.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return string[] groupid => name
     */
    public static function team_choices(stdClass $contribution, stdClass $round, ?array $allowed = null): array {
        $out = [];
        foreach (self::teams_of($contribution, $round) as $groupid) {
            if ($allowed !== null && !in_array($groupid, array_map('intval', $allowed), true)) {
                continue;
            }
            $group = groups_get_group($groupid, 'id, name');
            if ($group) {
                $out[$groupid] = format_string($group->name);
            }
        }
        \core_collator::asort($out);
        return $out;
    }

    /**
     * Who an override is for, in words: the student's full name, or the team's name.
     *
     * @param stdClass $row The override.
     * @param \context|null $context The activity's context, for the team's name.
     * @return string
     */
    public static function target_name(stdClass $row, ?\context $context = null): string {
        if ((int)$row->userid) {
            $user = \core_user::get_user((int)$row->userid);
            return $user ? fullname($user) : '-';
        }
        $group = groups_get_group((int)$row->groupid, 'id, name');
        return $group ? format_string($group->name, true, $context ? ['context' => $context] : []) : '-';
    }

    /**
     * The people an override concerns: its student, or the members of its team in the round.
     *
     * @param stdClass $round The round.
     * @param stdClass $row The override.
     * @return int[]
     */
    public static function people_of(stdClass $round, stdClass $row): array {
        if ((int)$row->userid) {
            return [(int)$row->userid];
        }
        return array_map('intval', array_keys(array_filter(
            dates::groups_of($round),
            fn($groupid) => (int)$groupid === (int)$row->groupid
        )));
    }

    /**
     * After an override changed: its people's calendar, their stored statuses and the rounds that depend on this one,
     * a finished round worked out again for them (task recalculate_user), and the completion states (as an extension
     * did, M5-08).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param array $rows The overrides changed (null entries are skipped).
     * @return void
     */
    protected static function after_change(stdClass $contribution, stdClass $round, array $rows): void {
        \mod_contribution\local\calendar::refresh($contribution);
        $userids = [];
        foreach (array_filter($rows) as $row) {
            $userids = array_merge($userids, self::people_of($round, $row));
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
}
