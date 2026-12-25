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

namespace mod_contribution\local\integrity;

use context_module;
use core\message\message;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\features;
use mod_contribution\local\refused;
use mod_contribution\local\review\itemised;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\activity_lock;
use moodle_url;
use stdClass;

/**
 * The integrity flags for teachers: the flags of the activity's finished rounds about the teams a teacher has access
 * to, what each says in plain words, and the teacher's actions on a flag, each kept in the flag's history with who,
 * when and why (contribution_flag.actions):
 * - dismiss it with a note;
 * - leave a rater out of the calculation: every rating the rater gave the flag's team in the round is left out
 *   through the review's overrides (overrides:exclude_rating()), so it is a proposal waiting for approval when the
 *   teacher may only propose or the site's four-eyes rule is on, and a change at once otherwise;
 * - write to the people the flag concerns (message provider flagmessage): the teacher's own words, never a rating.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flag_store {
    /** @var int Flags per page on the flags page. */
    const PERPAGE = 50;

    /** @var int The shortest message to the people of a flag, in characters. */
    const MINMESSAGE = 10;

    /** @var string A teacher dismissed the flag. */
    const ACTION_DISMISS = 'dismiss';
    /** @var string A teacher left a rater's ratings out. */
    const ACTION_EXCLUDE = 'exclude';
    /** @var string A teacher proposed leaving a rater's ratings out (it waits for approval). */
    const ACTION_PROPOSE = 'propose';
    /** @var string A teacher wrote to the people of the flag. */
    const ACTION_MESSAGE = 'message';

    /**
     * @var string The flags that ask for no decision: the notes of the check "Turns at the top" (check\turns), of which
     *     an honest class of small teams has many.
     */
    const NOTES = "(f.checktype = 'turns' AND f.severity = 'info')";

    /** @var string[] The states in which a teacher may still write to the people of a flag. */
    const MESSAGEABLE = [runner::OPEN, runner::ACTIONED];

    /**
     * The WHERE clause of the flags a viewer sees: of the activity's finished rounds, in the viewer's groups, with the
     * filters.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param array $filters roundid, status, checktype, groupid, unreleased (only rounds not released), flagid, notes
     *     (true: only the flags that ask for no decision, false: only the others).
     * @return array|null [sql, params], or null when the viewer sees none.
     */
    protected static function where(stdClass $contribution, ?array $allowed, array $filters): ?array {
        global $DB;
        if ($allowed !== null && !$allowed) {
            return null;
        }
        [$infinished, $params] = $DB->get_in_or_equal(engine::FINISHED, SQL_PARAMS_NAMED, 'fst');
        $params['contributionid'] = $contribution->id;
        $where = "r.contributionid = :contributionid AND r.enabled = 1 AND r.status $infinished";
        foreach (['roundid' => 'f.roundid', 'groupid' => 'f.groupid', 'flagid' => 'f.id'] as $name => $column) {
            if (!empty($filters[$name])) {
                $where .= " AND $column = :$name";
                $params[$name] = (int)$filters[$name];
            }
        }
        foreach (['status' => 'f.status', 'checktype' => 'f.checktype'] as $name => $column) {
            if (!empty($filters[$name])) {
                $where .= " AND $column = :$name";
                $params[$name] = (string)$filters[$name];
            }
        }
        if (!empty($filters['unreleased'])) {
            $where .= ' AND r.status <> :released';
            $params['released'] = \mod_contribution\local\round\lifecycle::RELEASED;
        }
        if (isset($filters['notes'])) {
            $where .= ' AND ' . ($filters['notes'] ? '' : 'NOT ') . self::NOTES;
        }
        if ($allowed !== null) {
            [$in, $gparams] = $DB->get_in_or_equal(array_map('intval', $allowed), SQL_PARAMS_NAMED, 'fg');
            $where .= " AND f.groupid $in";
            $params += $gparams;
        }
        // Not those of a round hidden from the teachers too that would tell what one list says.
        [$shown, $sparams] = itemised::where_shown((int)$contribution->id);
        return [$where . $shown, $params + $sparams];
    }

    /**
     * A page of the flags the viewer sees, the open ones first, then by round, team and age.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param array $filters See where().
     * @param int $page The page, from 0.
     * @param int $perpage Flags per page, 0 for all.
     * @return stdClass[] The flags (records), by id.
     */
    public static function page(stdClass $contribution, ?array $allowed, array $filters, int $page = 0, int $perpage = 0): array {
        global $DB;
        $where = self::where($contribution, $allowed, $filters);
        if (!$where) {
            return [];
        }
        [$sql, $params] = $where;
        return $DB->get_records_sql(
            "SELECT f.*
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE $sql
           ORDER BY CASE WHEN f.status = 'open' THEN 0 ELSE 1 END, r.sortorder, f.groupid, f.id",
            $params,
            $perpage ? $page * $perpage : 0,
            $perpage
        );
    }

    /**
     * How many flags the viewer sees, with the filters.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param array $filters See where().
     * @return int
     */
    public static function count(stdClass $contribution, ?array $allowed, array $filters = []): int {
        global $DB;
        $where = self::where($contribution, $allowed, $filters);
        if (!$where) {
            return 0;
        }
        [$sql, $params] = $where;
        return (int)$DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE $sql",
            $params
        );
    }

    /**
     * The flags of the activity's finished rounds about the teams the viewer sees, the open ones first, then by round.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param int $roundid Only this round, or 0.
     * @param bool $openonly Only the open flags.
     * @return stdClass[] The flags (records), by id.
     */
    public static function flags(stdClass $contribution, ?array $allowed, int $roundid = 0, bool $openonly = false): array {
        return self::page($contribution, $allowed, ['roundid' => $roundid, 'status' => $openonly ? runner::OPEN : '']);
    }

    /**
     * One flag the viewer sees, or null.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param int $flagid The flag.
     * @return stdClass|null
     */
    public static function get(stdClass $contribution, ?array $allowed, int $flagid): ?stdClass {
        if ($flagid <= 0) {
            return null;
        }
        return self::page($contribution, $allowed, ['flagid' => $flagid])[$flagid] ?? null;
    }

    /**
     * How many open flags the viewer has to look at (a COUNT, integrity-flags-4); the notes that ask for no decision
     * (NOTES) are not among them.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param int $roundid Only this round, or 0.
     * @return int
     */
    public static function open_count(stdClass $contribution, ?array $allowed, int $roundid = 0): int {
        return self::count($contribution, $allowed, ['roundid' => $roundid, 'status' => runner::OPEN, 'notes' => false]);
    }

    /**
     * How many open notes the viewer sees that ask for no decision (NOTES).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @return int
     */
    public static function note_count(stdClass $contribution, ?array $allowed): int {
        return self::count($contribution, $allowed, ['status' => runner::OPEN, 'notes' => true]);
    }

    /**
     * Whether a flag asks for a decision: every one but the notes (NOTES).
     *
     * @param stdClass $flag The flag (checktype, severity).
     * @return bool
     */
    public static function asks(stdClass $flag): bool {
        return ($flag->checktype ?? '') !== 'turns' || $flag->severity !== check_base::INFO;
    }

    /**
     * How many flags are open in what a release would release (integrity-flags-11): the round's own flags for a round's
     * release; for the activity's release, those of the finished rounds not released yet.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round released, or null for the activity's release.
     * @return int
     */
    public static function release_count(stdClass $contribution, ?stdClass $round): int {
        if ($round) {
            return self::open_count($contribution, null, (int)$round->id);
        }
        return self::count($contribution, null, ['status' => runner::OPEN, 'unreleased' => 1, 'notes' => false]);
    }

    /**
     * The teams that have flags the viewer sees, for the page's team filter: group id => name, by name.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @return string[]
     */
    public static function teams(stdClass $contribution, ?array $allowed): array {
        global $DB;
        $where = self::where($contribution, $allowed, []);
        if (!$where) {
            return [];
        }
        [$sql, $params] = $where;
        $ids = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT f.groupid
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE $sql AND f.groupid > 0",
            $params
        ));
        $names = self::group_names($ids);
        \core_collator::asort($names);
        return $names;
    }

    /**
     * The names of some groups, in one query.
     *
     * @param int[] $ids The groups.
     * @return string[] id => name (raw).
     */
    public static function group_names(array $ids): array {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->get_records_list('groups', 'id', $chunk, '', 'id, name') as $group) {
                $out[(int)$group->id] = (string)$group->name;
            }
        }
        return $out;
    }

    /**
     * The full names of some users, in one query.
     *
     * @param int[] $ids The users.
     * @return string[] id => full name.
     */
    public static function user_names(array $ids): array {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->get_records_list('user', 'id', $chunk, '', $fields) as $user) {
                $out[(int)$user->id] = fullname($user);
            }
        }
        return $out;
    }

    /**
     * The teachers' actions on a flag, oldest first: {action, userid, time, note, rater, count}.
     *
     * @param stdClass $flag The flag.
     * @return array[]
     */
    public static function history(stdClass $flag): array {
        $actions = json_decode((string)($flag->actions ?? ''), true);
        return is_array($actions) ? array_values(array_filter($actions, 'is_array')) : [];
    }

    /**
     * Adds an action to a flag's history and changes some of its fields.
     *
     * @param stdClass $flag The flag, as read under the lock.
     * @param array $entry The action.
     * @param array $fields Other fields to change.
     * @return void
     */
    protected static function record(stdClass $flag, array $entry, array $fields = []): void {
        global $DB;
        $history = self::history($flag);
        $history[] = $entry;
        $DB->update_record('contribution_flag', (object)(['id' => $flag->id, 'actions' => json_encode($history)] + $fields));
        // The teacher's action is logged, without the people the flag is about.
        $contribution = $DB->get_record_sql(
            'SELECT c.id, c.course FROM {contribution} c JOIN {contribution_round} r ON r.contributionid = c.id WHERE r.id = ?',
            [$flag->roundid]
        );
        if ($contribution) {
            $context = \mod_contribution\local\round\round_manager::get_context($contribution);
            $other = ['action' => (string)($entry['action'] ?? '')];
            \mod_contribution\event\flag_reviewed::create_from_flag($flag, $context, $other)->trigger();
        }
    }

    /**
     * Records an action of a decision on a flag: its history and, when given, its state.
     *
     * @param stdClass $flag The flag, as read under the lock.
     * @param array $entry The action.
     * @param array $fields Other fields to change.
     * @return void
     */
    public static function record_action(stdClass $flag, array $entry, array $fields = []): void {
        self::record($flag, $entry, $fields);
    }

    /**
     * Sends one teacher's message about flags (a decision's).
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param stdClass $from The teacher.
     * @param stdClass $to The person.
     * @param string $text The teacher's words.
     * @return bool
     */
    public static function send_message(stdClass $contribution, $cm, stdClass $from, stdClass $to, string $text): bool {
        return self::send($contribution, $cm, $from, $to, $text);
    }

    /**
     * Dismisses an open flag with the teacher's note, under the activity's lock (the flag read again inside it, so a
     * run of the checks storing at the same moment cannot lose the dismissal, integrity-flags-12).
     *
     * @param stdClass $contribution The activity.
     * @param int $flagid The flag.
     * @param string $note The note (required).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return void
     * @throws refused When the flag is not an open one the teacher sees, or the note is empty.
     */
    public static function dismiss(stdClass $contribution, int $flagid, string $note, int $actorid, ?array $allowed): void {
        $note = trim($note);
        if ($note === '') {
            throw new refused('err_flag_note');
        }
        activity_lock::run($contribution, function () use ($contribution, $flagid, $note, $actorid, $allowed): void {
            $flag = self::get($contribution, $allowed, $flagid);
            if (!$flag || $flag->status !== runner::OPEN) {
                throw new refused('err_flag_notopen');
            }
            $now = time();
            self::record(
                $flag,
                ['action' => self::ACTION_DISMISS, 'userid' => $actorid, 'time' => $now, 'note' => $note],
                ['status' => runner::DISMISSED, 'note' => $note, 'reviewedby' => $actorid, 'timereviewed' => $now]
            );
            // A dismissed flag no longer links its students.
            clusters::rebuild($contribution);
        });
    }

    /**
     * The raters a flag names, whose ratings a teacher may leave out: the rater who disagreed, the two who put each
     * other first, the raters who gave identical orders, submitted at one moment or wrote the same justification.
     *
     * @param stdClass $flag The flag.
     * @return int[]
     */
    public static function raters(stdClass $flag): array {
        $details = json_decode((string)$flag->details, true) ?: [];
        if (isset($details['rater'])) {
            return [(int)$details['rater']];
        }
        foreach (['raters', 'pair'] as $field) {
            if (!empty($details[$field]) && is_array($details[$field])) {
                return array_values(array_unique(array_map('intval', $details[$field])));
            }
        }
        return [];
    }

    /**
     * The team rated a flag is about: its card (the team rated) when the flag is filed under the raters' own team, else
     * its team; 0 for submissions at one moment in a round rated across teams (all the raters' cards).
     *
     * @param stdClass $flag The flag.
     * @param stdClass|null $round Its round, when known.
     * @return int
     */
    public static function card(stdClass $flag, ?stdClass $round = null): int {
        $details = json_decode((string)$flag->details, true) ?: [];
        if (isset($details['card'])) {
            return (int)$details['card'];
        }
        if ($flag->checktype === 'timing' && $round && $round->roundtype === 'crossteam') {
            return 0;
        }
        return (int)$flag->groupid;
    }

    /**
     * The people a rater rated in a round, on one card or on every card, with a submitted rating (on time or late).
     *
     * @param stdClass $round The round.
     * @param int $raterid The rater.
     * @param int $card The team rated, or 0 for every card.
     * @return int[]
     */
    public static function rated_by(stdClass $round, int $raterid, int $card): array {
        global $DB;
        $params = ['roundid' => $round->id, 'raterid' => $raterid, 'self' => $raterid, 'submitted' => 'submitted',
            'late' => 'late'];
        $where = 'a.roundid = :roundid AND a.raterid = :raterid AND a.rateeid <> :self
                  AND s.status IN (:submitted, :late)';
        if ($card) {
            $where .= ' AND a.rateegroupid = :card';
            $params['card'] = $card;
        }
        $ids = $DB->get_fieldset_sql(
            "SELECT DISTINCT a.rateeid
               FROM {contribution_allocation} a
               JOIN {contribution_submission} s ON s.roundid = a.roundid AND s.raterid = a.raterid
              WHERE $where",
            $params
        );
        $ids = array_map('intval', $ids);
        sort($ids);
        return $ids;
    }

    /**
     * Whether a teacher may leave a rater of the flag out (the button's condition; the action checks each person again
     * through the feature override): an open flag naming raters, in a round that names raters to teachers, the teacher
     * able to change or propose changes of results, and the team rated in the teacher's groups.
     *
     * @param stdClass $flag The flag.
     * @param stdClass $round Its round.
     * @param context_module $context The activity's context.
     * @param int $userid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return bool
     */
    public static function can_exclude(
        stdClass $flag,
        stdClass $round,
        context_module $context,
        int $userid,
        ?array $allowed
    ): bool {
        if ($flag->status !== runner::OPEN || $round->anonymity === 'anon_all' || !self::raters($flag)) {
            return false;
        }
        $changes = has_any_capability(['mod/contribution:approveoverride', 'mod/contribution:proposeoverride'], $context, $userid);
        if (!$changes || !features::can_see_all_results($context, $userid)) {
            return false;
        }
        $card = self::card($flag, $round) ?: (int)$flag->groupid;
        return $allowed === null || in_array($card, array_map('intval', $allowed), true);
    }

    /**
     * Leaves a rater of a flag out of the calculation: each rating the rater gave the flag's team in the round (every
     * card for submissions at one moment across teams), through the review's overrides with the teacher's reason: a
     * proposal when the teacher must propose, a change at once otherwise.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $flagid The flag.
     * @param int $raterid The rater, one the flag names.
     * @param string $reason Why (at least overrides:MINREASON characters).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass {applied, proposed, refused, already, people}
     * @throws refused When the flag is not open, the round hides raters, the rater is not the flag's, the reason is too
     *     short, or no rating could be left out.
     */
    public static function exclude_rater(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $flagid,
        int $raterid,
        string $reason,
        int $actorid,
        ?array $allowed
    ): stdClass {
        global $DB;
        $reason = overrides::check_reason($reason);
        $flag = self::get($contribution, $allowed, $flagid);
        if (!$flag || $flag->status !== runner::OPEN) {
            throw new refused('err_flag_notopen');
        }
        $round = $DB->get_record('contribution_round', ['id' => $flag->roundid], '*', MUST_EXIST);
        if ($round->anonymity === 'anon_all') {
            throw new refused('err_flag_exclude_anonymous');
        }
        if (!in_array($raterid, self::raters($flag), true)) {
            throw new refused('err_flag_exclude_rater');
        }
        $people = self::rated_by($round, $raterid, self::card($flag, $round));
        $effective = $people ? overrides::effective($contribution, $people) : [];
        $propose = overrides::must_propose($context, $actorid);
        $done = (object)['applied' => 0, 'proposed' => 0, 'refused' => 0, 'already' => 0, 'people' => []];
        foreach ($people as $userid) {
            if (!empty($effective[$userid]->excluded[(int)$round->id][$raterid])) {
                $done->already++;
                continue;
            }
            if (features::refusal('override', $contribution, $cm, $context, $actorid, null, $userid) !== null) {
                $done->refused++;
                continue;
            }
            try {
                overrides::exclude_rating(
                    $contribution,
                    $userid,
                    (int)$round->id,
                    $raterid,
                    true,
                    $reason,
                    $actorid,
                    $allowed,
                    $propose
                );
            } catch (refused $e) {
                $done->refused++;
                continue;
            }
            $done->people[] = $userid;
            if ($propose) {
                $done->proposed++;
            } else {
                $done->applied++;
            }
        }
        if (!$done->applied && !$done->proposed) {
            throw new refused('err_flag_exclude_none');
        }
        $entry = ['action' => $propose ? self::ACTION_PROPOSE : self::ACTION_EXCLUDE, 'userid' => $actorid, 'time' => time(),
            'note' => $reason, 'rater' => $raterid, 'count' => $propose ? $done->proposed : $done->applied,
            'people' => $done->people];
        activity_lock::run(
            $contribution,
            fn() => self::record_exclusion($contribution, $allowed, $flagid, $entry),
            engine::LOCKWAIT
        );
        return $done;
    }

    /**
     * Writes a rater's exclusion into the flag's record, under the activity's lock: the flag read again (another
     * request may have deleted it meanwhile, and then there is nothing to write), acted on when it was still open.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param int $flagid The flag.
     * @param array $entry The record's entry.
     * @return void
     */
    protected static function record_exclusion(stdClass $contribution, ?array $allowed, int $flagid, array $entry): void {
        $flag = self::get($contribution, $allowed, $flagid);
        if (!$flag) {
            return;
        }
        $fields = $flag->status === runner::OPEN ? ['status' => runner::ACTIONED, 'note' => $entry['note'],
            'reviewedby' => $entry['userid'], 'timereviewed' => $entry['time']] : [];
        self::record($flag, $entry, $fields);
    }

    /**
     * The people a teacher may write to about a flag: the people it concerns, or in a round that hides its raters from
     * the teachers too every rater of the team it is filed under, who are in the teacher's groups in the flag's round
     * (when limited to them) and who reach the activity.
     *
     * @param \cm_info|stdClass $cm The course module.
     * @param stdClass $flag The flag.
     * @param stdClass $round Its round.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int[]
     */
    public static function recipients($cm, stdClass $flag, stdClass $round, ?array $allowed): array {
        global $DB;
        $people = array_values(array_unique(array_map('intval', json_decode((string)$flag->subjects, true) ?: [])));
        if (itemised::guards($round)) {
            // Whom the flag is about would show in who hears of it: the whole team it is filed under is written to.
            $people = array_values(array_unique(array_map('intval', $DB->get_fieldset_select(
                'contribution_snapshot',
                'userid',
                'roundid = ? AND groupid = ? AND israter = 1',
                [$round->id, $flag->groupid]
            ))));
        }
        if (!$people) {
            return [];
        }
        if ($allowed !== null) {
            [$in, $params] = $DB->get_in_or_equal($people, SQL_PARAMS_NAMED, 'p');
            [$gin, $gparams] = $DB->get_in_or_equal(array_map('intval', $allowed ?: [0]), SQL_PARAMS_NAMED, 'g');
            $people = array_values(array_unique(array_map('intval', $DB->get_fieldset_select(
                'contribution_snapshot',
                'userid',
                "roundid = :roundid AND userid $in AND groupid $gin",
                $params + $gparams + ['roundid' => $round->id]
            ))));
        }
        $out = array_values(array_filter($people, fn($userid) => features::reaches_activity($cm, $userid)));
        sort($out);
        return $out;
    }

    /**
     * Writes to the people of a flag ("message the users involved"): the teacher's own words, from the teacher, through
     * the message provider flagmessage, to the people recipients() gives; nothing of the ratings is added.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param int $flagid The flag.
     * @param string $text The message (at least MINMESSAGE characters).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int How many were written to.
     * @throws refused When the flag cannot be written about, the text is too short, or nobody can be reached.
     */
    public static function message(stdClass $contribution, $cm, int $flagid, string $text, int $actorid, ?array $allowed): int {
        global $DB;
        $text = trim($text);
        if (\core_text::strlen($text) < self::MINMESSAGE) {
            throw new refused('err_flag_message', self::MINMESSAGE);
        }
        $flag = self::get($contribution, $allowed, $flagid);
        if (!$flag || !in_array($flag->status, self::MESSAGEABLE, true)) {
            throw new refused('err_flag_notopen');
        }
        $round = $DB->get_record('contribution_round', ['id' => $flag->roundid], '*', MUST_EXIST);
        $recipients = self::recipients($cm, $flag, $round, $allowed);
        if (!$recipients) {
            throw new refused('err_flag_message_nobody');
        }
        $from = \core_user::get_user($actorid, '*', MUST_EXIST);
        $sent = 0;
        foreach ($recipients as $userid) {
            $user = \core_user::get_user($userid);
            if ($user && self::send($contribution, $cm, $from, $user, $text)) {
                $sent++;
            }
        }
        $entry = ['action' => self::ACTION_MESSAGE, 'userid' => $actorid, 'time' => time(), 'note' => $text, 'count' => $sent];
        activity_lock::run($contribution, function () use ($contribution, $allowed, $flagid, $entry): void {
            $flag = self::get($contribution, $allowed, $flagid);
            if ($flag) {
                self::record($flag, $entry);
            }
        }, engine::LOCKWAIT);
        return $sent;
    }

    /**
     * Sends one teacher's message about a flag.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param stdClass $from The teacher.
     * @param stdClass $to The person.
     * @param string $text The teacher's words.
     * @return bool
     */
    protected static function send(stdClass $contribution, $cm, stdClass $from, stdClass $to, string $text): bool {
        $context = context_module::instance((int)$cm->id);
        $url = (new moodle_url('/mod/contribution/view.php', ['id' => $cm->id]))->out(false);
        // The frame in the person's language; the teacher's own words as written.
        $build = function () use ($contribution, $context, $url, $from, $to, $text): message {
            $a = (object)['activity' => format_string($contribution->name, true, ['context' => $context]), 'url' => $url,
                'teacher' => fullname($from)];
            $message = new message();
            $message->component = 'mod_contribution';
            $message->name = 'flagmessage';
            $message->userfrom = $from;
            $message->userto = $to;
            $message->subject = get_string('flagmessage_subject', 'mod_contribution', $a);
            $message->fullmessage = $text . "\n\n" . get_string('flagmessage_footer', 'mod_contribution', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = \html_writer::tag('p', nl2br(s($text)))
                . \html_writer::tag('p', \html_writer::link($url, get_string('flagmessage_link', 'mod_contribution')));
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url;
            $message->contexturlname = get_string('flagmessage_link', 'mod_contribution');
            $message->courseid = (int)$contribution->course;
            return $message;
        };
        return (bool)message_send(\mod_contribution\local\recipient::compose($to, $build));
    }

    /**
     * One action of a flag's history in plain words (the rater unnamed in a round anonymous to everyone).
     *
     * @param array $entry The action.
     * @param stdClass $round The flag's round.
     * @param string[] $names id => full name (the page's people); others are looked up.
     * @return string
     */
    public static function describe_action(array $entry, stdClass $round, array $names = []): string {
        $name = function (int $id) use ($names): string {
            if (isset($names[$id])) {
                return $names[$id];
            }
            $user = $id ? \core_user::get_user($id) : null;
            return $user ? fullname($user) : '-';
        };
        $action = (string)($entry['action'] ?? '');
        $a = (object)['name' => $name((int)($entry['userid'] ?? 0)), 'time' => userdate((int)($entry['time'] ?? 0)),
            'note' => (string)($entry['note'] ?? ''), 'count' => (int)($entry['count'] ?? 0)];
        if (in_array($action, [self::ACTION_EXCLUDE, self::ACTION_PROPOSE], true)) {
            if ($round->anonymity === 'anon_all') {
                return get_string('flags_history_' . $action, 'mod_contribution', $a);
            }
            $a->rater = $name((int)($entry['rater'] ?? 0));
            return get_string('flags_history_' . $action . '_named', 'mod_contribution', $a);
        }
        if (in_array($action, [self::ACTION_DISMISS, self::ACTION_MESSAGE], true)) {
            return get_string('flags_history_' . $action, 'mod_contribution', $a);
        }
        if ($action === decisions::ACTION || $action === 'undo') {
            // A decision on a cluster or a selection, or its undoing.
            $a->kind = in_array($entry['kind'] ?? '', decisions::KINDS, true)
                ? get_string('decision_kind_' . $entry['kind'], 'mod_contribution') : '';
            $a->decision = (int)($entry['decision'] ?? 0);
            return get_string('flags_history_' . $action, 'mod_contribution', $a);
        }
        return s($action);
    }

    /**
     * What a flag's check is called.
     *
     * @param stdClass $flag The flag.
     * @return string
     */
    public static function check_name(stdClass $flag): string {
        return get_string($flag->checktype === card_findings::CARD ? 'flags_check_card' : 'settings_integrity_'
            . $flag->checktype, 'mod_contribution');
    }

    /**
     * What a flag says, in plain words for the teacher.
     *
     * @param stdClass $flag The flag.
     * @param stdClass $round Its round.
     * @param string[]|null $names id => full name, read for a page at once; null to look each up.
     * @param string[]|null $teams id => team name (raw), read for a page at once; null to look each up.
     * @return string
     */
    public static function describe(stdClass $flag, stdClass $round, ?array $names = null, ?array $teams = null): string {
        $waits = itemised::flags_waiting($round, [$flag]);
        if ($waits) {
            // Hidden from the teachers too, and only one rater behind the flag: what it says would be theirs.
            return reset($waits);
        }
        $details = json_decode((string)$flag->details, true) ?: [];
        $named = $round->anonymity !== 'anon_all';
        $team = function (int $id) use ($teams): string {
            if (!$id) {
                return '-';
            }
            return $teams !== null && isset($teams[$id]) ? $teams[$id] : (string)groups_get_group_name($id);
        };
        $card = isset($details['card']) ? (int)$details['card'] : (int)$flag->groupid;
        if ($flag->checktype === card_findings::CARD) {
            // Hidden from the teachers too: that something was found, not what.
            return get_string('flag_card', 'mod_contribution', $team($card));
        }
        $a = (object)['team' => $team((int)$flag->groupid), 'raterteam' => $team((int)$flag->groupid)];
        $nameof = function (array $ids) use ($names): string {
            $people = [];
            foreach ($ids as $id) {
                if ($names !== null && isset($names[(int)$id])) {
                    $people[] = $names[(int)$id];
                    continue;
                }
                $user = \core_user::get_user((int)$id);
                $people[] = $user ? fullname($user) : '-';
            }
            return implode(', ', $people);
        };
        $key = 'flag_' . $flag->checktype;
        switch ($flag->checktype) {
            case 'reciprocity':
                $a->rounds = (int)($details['rounds'] ?? 1);
                $a->names = $nameof($details['pair'] ?? []);
                $key .= $named ? '_named' : '';
                break;
            case 'identical':
                $a->count = count($details['raters'] ?? []);
                if ($card && $card !== (int)$flag->groupid) {
                    $a->team = $team($card);
                    $key .= '_cross';
                }
                break;
            case 'consensus':
                if (isset($details['rater'])) {
                    $a->value = format_float((float)$details['tau'], 2);
                    $a->names = $nameof([$details['rater']]);
                    if ($card && $card !== (int)$flag->groupid) {
                        $a->team = $team($card);
                        $key .= '_rater_cross' . ($named ? '_named' : '');
                    } else {
                        $key .= '_rater' . ($named ? '_named' : '');
                    }
                } else {
                    $a->team = $team($card);
                    $a->value = format_float((float)($details['w'] ?? 0), 2);
                    $key .= '_team';
                }
                break;
            case 'insideoutside':
                if (isset($details['person'])) {
                    $a->names = $nameof([$details['person']]);
                    $a->inteam = format_float((float)$details['inteam'], 2);
                    $a->crossteam = format_float((float)$details['crossteam'], 2);
                    $key .= '_person';
                } else if (!empty($details['flatinside'])) {
                    $a->value = format_float((float)($details['outside'] ?? 0), 2);
                    $key .= '_flat';
                } else {
                    $a->value = format_float((float)($details['rho'] ?? 0), 2);
                    $key .= '_team';
                }
                break;
            case 'timing':
                $a->count = count($details['raters'] ?? []);
                $a->seconds = (int)($details['seconds'] ?? 0);
                $a->names = $nameof($details['raters'] ?? []);
                $key .= $named ? '_named' : '';
                break;
            case 'textsimilarity':
                // The person rated's team: the card.
                $a->team = $team($card);
                $a->person = $nameof([$details['person'] ?? 0]);
                $a->value = format_float((float)($details['similarity'] ?? 0), 2);
                $a->names = $nameof($details['raters'] ?? []);
                $key .= $named ? '_named' : '';
                break;
            default:
                $a->kind = agreement::kind($round);
                return self::describe_new($flag, $details, $a, $named, $nameof, $team($card));
        }
        return get_string($key, 'mod_contribution', $a);
    }

    /**
     * What a flag of the checks of release 1.0.3 part B says: flat shares, favour, blocs, scapegoats, evidence against
     * points, patterns across rounds; a rater unnamed in a round anonymous to everyone.
     *
     * @param stdClass $flag The flag.
     * @param array $details Its details.
     * @param stdClass $a The words so far: team.
     * @param bool $named Whether raters may be named.
     * @param callable $nameof Names of people: fn(int[]): string.
     * @param string $card The team rated's name.
     * @return string
     */
    protected static function describe_new(
        stdClass $flag,
        array $details,
        stdClass $a,
        bool $named,
        callable $nameof,
        string $card
    ): string {
        $a->card = $card;
        $a->names = $named ? $nameof(self::raters($flag)) : get_string(
            'flag_unnamed',
            'mod_contribution',
            count(self::raters($flag))
        );
        $a->person = isset($details['person']) ? $nameof([$details['person']]) : '';
        if (!empty($details['cannottell']) && in_array($flag->checktype, ['favour', 'blocs', 'scapegoat', 'turns'], true)) {
            // A note that the ratings cannot tell who is out of line: it names nobody.
            return get_string('flag_' . $flag->checktype . '_cannottell' . ($named ? '' : '_anon'), 'mod_contribution', $a);
        }
        switch ($flag->checktype) {
            case 'flatshares':
                $key = isset($details['rater']) ? 'flag_flatshares_rater' : 'flag_flatshares_team';
                if (!empty($details['lead'])) {
                    $key = 'flag_flatshares_lead';
                } else if (!empty($details['silent'])) {
                    $a->silent = (int)$details['silent'];
                    $key = 'flag_flatshares_silent';
                }
                $a->value = format_float((float)($details['spread'] ?? 0), 1);
                $a->count = (int)($details['count'] ?? 0);
                $a->of = (int)($details['of'] ?? 0);
                break;
            case 'turns':
                $key = 'flag_turns';
                $a->count = count($details['raters'] ?? []);
                break;
            case 'favour':
                $key = !empty($details['mutual']) ? 'flag_favour_mutual' : 'flag_favour';
                // In the unit the round's lists are compared in: equal shares, steps or places.
                $a->value = get_string(
                    'flag_favour_by_' . $a->kind,
                    'mod_contribution',
                    format_float((float)($details['residual'] ?? 0), $a->kind === agreement::VALUES ? 2 : 1)
                );
                break;
            case 'blocs':
                $key = 'flag_blocs';
                $a->count = count($details['raters'] ?? []);
                break;
            case 'scapegoat':
                $key = 'flag_scapegoat';
                $a->count = count($details['raters'] ?? []);
                break;
            case 'evidence':
                $key = 'flag_evidence_' . ($details['kind'] ?? 'proposal');
                $a->count = (int)($details['count'] ?? count($details['deviations'] ?? []));
                break;
            case 'patterns':
                $key = 'flag_patterns_' . ($details['kind'] ?? 'flat');
                $a->count = count($details['rounds'] ?? []);
                break;
            default:
                return s($flag->checktype);
        }
        return get_string($key . ($named ? '' : '_anon'), 'mod_contribution', $a);
    }

    /**
     * The students of some flags a teacher may read by name: everyone the flags name, but in a round hidden from the
     * teachers too only the people rated, never a rater.
     *
     * @param stdClass[] $flags The flags.
     * @param stdClass[] $rounds The activity's rounds, by id.
     * @return int[]
     */
    public static function named(array $flags, array $rounds): array {
        $out = [];
        foreach ($flags as $flag) {
            $round = $rounds[(int)$flag->roundid] ?? null;
            $people = clusters::members([$flag]);
            if ($round && itemised::hidden($round)) {
                $details = json_decode((string)$flag->details, true) ?: [];
                $rated = isset($details['person']) || isset($details['people']);
                $people = $rated && !itemised::flag_waits($flag, $round) ? self::people($flag) : [];
            }
            foreach ($people as $userid) {
                $out[(int)$userid] = (int)$userid;
            }
        }
        sort($out);
        return array_values($out);
    }

    /**
     * The people a flag concerns whose results the teacher can review (persons rated in the round's team), so the
     * flag's row can link to them.
     *
     * @param stdClass $flag The flag.
     * @return int[]
     */
    public static function people(stdClass $flag): array {
        $details = json_decode((string)$flag->details, true) ?: [];
        if (isset($details['person'])) {
            return [(int)$details['person']];
        }
        if (isset($details['people'])) {
            return array_map('intval', $details['people']);
        }
        return array_map('intval', json_decode((string)$flag->subjects, true) ?: []);
    }
}
