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

namespace mod_contribution\local\onbehalf;

use context_module;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * Entries made on a student's behalf from the command line (SPEC 21): the provenance table contribution_onbehalf, the
 * evidence, the mark people read, and the student's dispute with the teacher's decision.
 *
 * An entry is a rating submission (cli/rating.php) or a contribution statement (cli/statement.php) written as the
 * student by an operator who holds mod/contribution:enteronbehalf, while the site allows it (setting onbehalfenabled),
 * with a reason and, unless the site makes it optional, the evidence (file area onbehalfevidence, item: the row). Each
 * such entry has one row here, written once and never deleted except by privacy deletion, course reset and the deletion
 * of the activity. The row keeps a hash of the entry as written, so a later change is visible.
 *
 * The entry counts at once (21.7). The student may dispute it while they could still rate in its round (a statement:
 * while raters still read it); a teacher who decides appeals keeps it or voids it, the void going through the proposal
 * path of appeals (local\appeals\proposal::void_entry(), the review's overrides with target voidentry and their
 * four-eyes rule). A voided entry stays, and is left out of the results (voided_raters(), voided_statement_users()).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class entries {
    /** @var string A rating submission entered on the student's behalf. */
    const RATING = 'rating';
    /** @var string A contribution statement entered on the student's behalf. */
    const STATEMENT = 'statement';
    /** @var string[] The kinds of entries. */
    const KINDS = [self::RATING, self::STATEMENT];

    /** @var string Not disputed. */
    const NONE = 'none';
    /** @var string Disputed by the student, waiting for a decision (or for a void proposed to be approved). */
    const DISPUTED = 'disputed';
    /** @var string Kept by a teacher after a dispute. */
    const KEPT = 'kept';
    /** @var string Voided: stored, left out of the results. */
    const VOIDED = 'voided';
    /** @var string[] The states of a dispute. */
    const STATES = [self::NONE, self::DISPUTED, self::KEPT, self::VOIDED];

    /** @var string The file area of the evidence (item id: the row). */
    const FILEAREA_EVIDENCE = 'onbehalfevidence';
    /** @var string The file area of a dispute's file (item id: the row). */
    const FILEAREA_DISPUTE = 'onbehalfdispute';

    /** @var string Setting onbehalfevidence: the evidence file is required. */
    const EVIDENCE_REQUIRED = 'required';
    /** @var string Setting onbehalfevidence: the evidence file is optional. */
    const EVIDENCE_OPTIONAL = 'optional';
    /** @var string Setting onbehalfshowname: the operator's name is shown to the student and to staff. */
    const SHOWNAME_ALL = 'all';
    /** @var string Setting onbehalfshowname: the operator's name is shown to staff only. */
    const SHOWNAME_STAFF = 'staff';

    /** @var int The shortest reason, in characters once trimmed. */
    const MINREASON = 10;
    /** @var int The longest reason. */
    const MAXREASON = 1000;
    /** @var int The shortest dispute or decision reason. */
    const MINTEXT = 10;
    /** @var int The longest dispute or decision reason. */
    const MAXTEXT = 4000;

    /**
     * Whether the site allows entries on a student's behalf from the command line (off by default).
     *
     * @return bool
     */
    public static function enabled(): bool {
        return !empty(get_config('mod_contribution', 'onbehalfenabled'));
    }

    /**
     * Whether the evidence file is required (the default) rather than optional.
     *
     * @return bool
     */
    public static function evidence_required(): bool {
        return get_config('mod_contribution', 'onbehalfevidence') !== self::EVIDENCE_OPTIONAL;
    }

    /**
     * Whether the operator's name is shown to the student (the default), not to staff only.
     *
     * @return bool
     */
    public static function name_shown_to_student(): bool {
        return get_config('mod_contribution', 'onbehalfshowname') !== self::SHOWNAME_STAFF;
    }

    /**
     * A reason of an entry, trimmed and checked.
     *
     * @param string $reason The reason.
     * @return string
     * @throws refused err_onbehalf_reason
     */
    public static function check_reason(string $reason): string {
        $reason = trim($reason);
        $length = \core_text::strlen($reason);
        if ($length < self::MINREASON || $length > self::MAXREASON) {
            throw new refused('err_onbehalf_reason', (object)['min' => self::MINREASON, 'max' => self::MAXREASON]);
        }
        return $reason;
    }

    /**
     * A text of a dispute or a decision, trimmed and checked.
     *
     * @param string $text The text.
     * @param string $error The refusal.
     * @return string
     * @throws refused When it is shorter than MINTEXT or longer than MAXTEXT.
     */
    public static function check_text(string $text, string $error): string {
        $text = trim($text);
        $length = \core_text::strlen($text);
        if ($length < self::MINTEXT || $length > self::MAXTEXT) {
            throw new refused($error, (object)['min' => self::MINTEXT, 'max' => self::MAXTEXT]);
        }
        return $text;
    }

    /**
     * Checks the evidence file given on the command line: required unless the site makes it optional; when given, a
     * readable file, a document or an image (by its content and its name, as a request's file), within the size of a
     * request's file in the activity.
     *
     * @param string|null $path The path, or null or '' when none was given.
     * @param context_module $context The activity's context.
     * @return string|null The path, or null when none was given and none is required.
     * @throws refused err_onbehalf_noevidence, err_onbehalf_evidence
     */
    public static function check_evidence(?string $path, context_module $context): ?string {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $path = trim((string)$path);
        if ($path === '') {
            if (self::evidence_required()) {
                throw new refused('err_onbehalf_noevidence');
            }
            return null;
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new refused('err_onbehalf_evidence', s(basename($path)));
        }
        $types = \mod_contribution\local\participation\excusals::ACCEPTED_TYPES;
        $limit = \mod_contribution\local\participation\excusals::effective_max_bytes($context);
        $size = (int)filesize($path);
        // The content's type and the name's both, as for a request's file: a short text named "x.pdf" does not pass.
        $content = (string)(new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (
            $size <= 0 || ($limit > 0 && $size > $limit)
                || !file_mimetype_in_typegroup($content, $types)
                || !file_mimetype_in_typegroup(mimeinfo('type', basename($path)), $types)
        ) {
            throw new refused('err_onbehalf_evidence', s(basename($path)));
        }
        return $path;
    }

    /**
     * Why a new entry cannot be made for a student, or null: the student's own entry is never overwritten, so a draft,
     * submission or statement of theirs that was not entered on their behalf, or that they changed after it was, refuses
     * it.
     *
     * @param string $kind RATING or STATEMENT.
     * @param stdClass $contribution The activity.
     * @param int $roundid The round (a rating), or 0.
     * @param int $userid The student.
     * @return string|null An error string identifier.
     */
    public static function own_entry_refusal(string $kind, stdClass $contribution, int $roundid, int $userid): ?string {
        global $DB;
        if ($kind === self::RATING) {
            // A draft or a submission is an entry; a row the plugin keeps for a status (not started, missed, excused) is not.
            $submission = $DB->get_record('contribution_submission', ['roundid' => $roundid, 'raterid' => $userid]);
            $status = $submission ? (string)$submission->status : '';
            if (
                $status !== \mod_contribution\local\rating\submission::DRAFT
                    && !\mod_contribution\local\rating\submission::is_submitted($status)
            ) {
                return null;
            }
            $entryid = (int)$submission->id;
        } else {
            $statement = \mod_contribution\local\rating\statement::get($contribution, $userid);
            if (!$statement) {
                return null;
            }
            $entryid = (int)$statement->id;
        }
        // Entered on their behalf and unchanged since: it may be replaced by a new entry on their behalf. Changed since, the
        // student made it their own.
        $row = self::for_entry($kind, $entryid);
        return $row && !self::changed($row) ? null : 'err_onbehalf_ownentry';
    }

    /**
     * The hash of an entry as it is stored now: SHA-256 over its content in a fixed order. A rating: every rating row of
     * the submission with its pair (its place in the rater's list and its aliases), criterion (its place and name), value,
     * size of list, "could not observe" mark, justification and answers, without ids, so that a restored entry keeps its
     * hash (not the submission's status, which the plugin's own checks may set later). A statement: its text and format.
     * '' when the entry is gone.
     *
     * @param string $kind RATING or STATEMENT.
     * @param int $entryid The submission or the statement.
     * @return string
     */
    public static function hash(string $kind, int $entryid): string {
        global $DB;
        if ($kind === self::RATING) {
            $submission = $DB->get_record('contribution_submission', ['id' => $entryid]);
            if (!$submission) {
                return '';
            }
            // Each pair and criterion by what a backup brings back unchanged (the person rated by username, the pair's place
            // in the rater's list and its aliases, the criterion's place and name), never by ids, so a restored entry keeps
            // its hash.
            $rows = [];
            $records = $DB->get_records_sql(
                "SELECT rt.id, u.username, a.displayorder, a.alias, a.teamalias, c.sortorder AS csort, c.name AS cname,
                        rt.value, rt.outof, rt.notobserved, rt.justification, rt.feedback
                   FROM {contribution_rating} rt
                   JOIN {contribution_allocation} a ON a.id = rt.allocationid
              LEFT JOIN {user} u ON u.id = a.rateeid
              LEFT JOIN {contribution_criteria} c ON c.id = rt.criterionid
                  WHERE rt.submissionid = :s",
                ['s' => $entryid]
            );
            foreach ($records as $r) {
                $rows[] = [(string)$r->username, (int)$r->displayorder, (string)$r->alias, (string)$r->teamalias,
                    (int)$r->csort, (string)$r->cname, $r->value === null ? null : round((float)$r->value, 5), (int)$r->outof,
                    (int)$r->notobserved, (string)$r->justification, (string)$r->feedback];
            }
            sort($rows);
            $content = ['rating', $rows];
        } else {
            $statement = $DB->get_record('contribution_statement', ['id' => $entryid]);
            if (!$statement) {
                return '';
            }
            $content = ['statement', (string)$statement->text, (int)$statement->textformat];
        }
        return hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Whether an entry changed after it was recorded: its hash differs, or it is gone.
     *
     * @param stdClass $row The row.
     * @return bool
     */
    public static function changed(stdClass $row): bool {
        return !hash_equals((string)$row->entryhash, self::hash((string)$row->kind, (int)$row->entryid));
    }

    /**
     * Records an entry made on a student's behalf: the row with its hash, the evidence file, the event and the student's
     * notice (an ad hoc task, SPEC 21.9).
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context Its context.
     * @param string $kind RATING or STATEMENT.
     * @param int $roundid The round (a rating), or 0.
     * @param int $entryid The submission or the statement.
     * @param int $userid The student.
     * @param int $operatorid The operator.
     * @param string $sysuser The system account the script ran under.
     * @param string $host The host.
     * @param string $reason The reason (checked).
     * @param string|null $evidence The evidence file's path (checked), or null.
     * @param int|null $now The time.
     * @return stdClass The row.
     */
    public static function record(
        stdClass $contribution,
        context_module $context,
        string $kind,
        int $roundid,
        int $entryid,
        int $userid,
        int $operatorid,
        string $sysuser,
        string $host,
        string $reason,
        ?string $evidence,
        ?int $now = null
    ): stdClass {
        global $DB;
        if (!in_array($kind, self::KINDS, true)) {
            throw new \coding_exception('Unknown kind of entry ' . $kind);
        }
        $now = $now ?? time();
        $row = (object)['contributionid' => (int)$contribution->id, 'roundid' => $roundid, 'kind' => $kind,
            'entryid' => $entryid, 'userid' => $userid, 'operatorid' => $operatorid,
            'sysuser' => \core_text::substr($sysuser, 0, 100), 'host' => \core_text::substr($host, 0, 255),
            'reason' => self::check_reason($reason), 'timecreated' => $now, 'entryhash' => self::hash($kind, $entryid),
            'disputestate' => self::NONE, 'disputetext' => null, 'timedisputed' => 0, 'decidedby' => 0,
            'decisionreason' => null, 'timedecided' => 0, 'overrideid' => 0];
        $row->id = (int)$DB->insert_record('contribution_onbehalf', $row);
        if ($evidence !== null) {
            get_file_storage()->create_file_from_pathname([
                'contextid' => $context->id,
                'component' => 'mod_contribution',
                'filearea' => self::FILEAREA_EVIDENCE,
                'itemid' => $row->id,
                'filepath' => '/',
                'filename' => clean_param(basename($evidence), PARAM_FILE) ?: 'evidence',
                'userid' => $operatorid,
            ], $evidence);
        }
        \mod_contribution\event\onbehalf_recorded::create_from_row($row, $context)->trigger();
        \mod_contribution\task\send_onbehalf_notice::queue($row->id);
        return $row;
    }

    /**
     * A row of the activity.
     *
     * @param stdClass $contribution The activity.
     * @param int $id The row.
     * @return stdClass
     * @throws refused err_onbehalf_unknown
     */
    public static function get(stdClass $contribution, int $id): stdClass {
        global $DB;
        $row = $DB->get_record('contribution_onbehalf', ['id' => $id, 'contributionid' => $contribution->id]);
        if (!$row) {
            throw new refused('err_onbehalf_unknown');
        }
        return $row;
    }

    /**
     * The latest row of an entry, or null when it was never entered on a student's behalf.
     *
     * @param string $kind RATING or STATEMENT.
     * @param int $entryid The submission or the statement.
     * @return stdClass|null
     */
    public static function for_entry(string $kind, int $entryid): ?stdClass {
        global $DB;
        $rows = $DB->get_records(
            'contribution_onbehalf',
            ['kind' => $kind, 'entryid' => $entryid],
            'timecreated DESC, id DESC',
            '*',
            0,
            1
        );
        return $rows ? reset($rows) : null;
    }

    /**
     * The rows of a student, the newest first.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student.
     * @return stdClass[] By id.
     */
    public static function for_student(stdClass $contribution, int $userid): array {
        global $DB;
        return $DB->get_records(
            'contribution_onbehalf',
            ['contributionid' => $contribution->id, 'userid' => $userid],
            'timecreated DESC, id DESC'
        );
    }

    /**
     * The rows of an activity among the students a teacher sees (their groups when limited to them), the newest first.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param string[]|null $states Only these dispute states, or null.
     * @return stdClass[] By id.
     */
    public static function for_activity(stdClass $contribution, ?array $allowed = null, ?array $states = null): array {
        global $DB;
        $where = 'contributionid = :c';
        $params = ['c' => $contribution->id];
        if ($states) {
            [$in, $sparams] = $DB->get_in_or_equal($states, SQL_PARAMS_NAMED, 'st');
            $where .= " AND disputestate $in";
            $params += $sparams;
        }
        $rows = $DB->get_records_select('contribution_onbehalf', $where, $params, 'timecreated DESC, id DESC');
        if ($allowed === null) {
            return $rows;
        }
        return array_filter($rows, fn($row) => self::in_groups($contribution, $row, $allowed));
    }

    /**
     * How many entries are disputed and wait for a decision among the students a teacher sees.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int
     */
    public static function disputed_count(stdClass $contribution, ?array $allowed = null): int {
        return count(self::for_activity($contribution, $allowed, [self::DISPUTED]));
    }

    /**
     * Whether a row's student is in one of some groups: the student's teams in the activity's team grouping.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The row.
     * @param int[]|null $allowed The groups, or null for every group.
     * @return bool
     */
    public static function in_groups(stdClass $contribution, stdClass $row, ?array $allowed): bool {
        if ($allowed === null) {
            return true;
        }
        $teams = self::teams_of($contribution, (int)$row->userid);
        return (bool)array_intersect($teams, array_map('intval', $allowed));
    }

    /**
     * A student's teams in the activity: their groups in the team grouping (every group of theirs without one).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student.
     * @return int[]
     */
    public static function teams_of(stdClass $contribution, int $userid): array {
        $groups = groups_get_all_groups((int)$contribution->course, $userid, (int)($contribution->teamgrouping ?? 0), 'g.id');
        return array_map('intval', array_keys($groups));
    }

    /**
     * The first team of a student, or 0 (for the list of changes proposed).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student.
     * @return int
     */
    public static function team_of(stdClass $contribution, int $userid): int {
        $teams = self::teams_of($contribution, $userid);
        sort($teams);
        return $teams ? (int)reset($teams) : 0;
    }

    /**
     * Until when an entry may be disputed, as a test: a rating while the student could still rate in its round
     * themselves (the round open, or their own extended cut-off to come); a statement while some enabled cross-team
     * round of the activity has not finished, as raters still read it. Never once decided or disputed.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The row.
     * @param int|null $now The time.
     * @return bool
     */
    public static function window_open(stdClass $contribution, stdClass $row, ?int $now = null): bool {
        global $DB;
        $now = $now ?? time();
        if ($row->disputestate !== self::NONE) {
            return false;
        }
        if ($row->kind === self::RATING) {
            $round = $DB->get_record('contribution_round', ['id' => $row->roundid, 'contributionid' => $contribution->id]);
            if (!$round) {
                return false;
            }
            $dates = \mod_contribution\local\participation\dates::for_user($round, (int)$row->userid);
            return \mod_contribution\local\participation\dates::rating_open($round, $dates, $now);
        }
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if ($round->roundtype === 'crossteam' && !empty($round->enabled) && !engine::finished($round)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The student disputes an entry made on their behalf, with a text and an optional file: the row becomes disputed,
     * the event is logged and the teachers who decide are told.
     *
     * @param stdClass $contribution The activity.
     * @param int $id The row.
     * @param int $userid The student (the current user, whose draft area holds the file).
     * @param string $text Why.
     * @param int $draftitemid A draft area with the optional file, or 0.
     * @param int|null $now The time.
     * @return stdClass The row.
     * @throws refused When it is not the student's entry, the dispute's time is over, or the text or file is refused.
     */
    public static function dispute(
        stdClass $contribution,
        int $id,
        int $userid,
        string $text,
        int $draftitemid = 0,
        ?int $now = null
    ): stdClass {
        global $DB;
        $now = $now ?? time();
        $text = self::check_text($text, 'err_onbehalf_disputetext');
        $context = round_manager::get_context($contribution);
        if ($draftitemid) {
            \mod_contribution\local\participation\excusals::check_draft($draftitemid, $context);
        }
        $row = self::locked('contribution_onbehalf_' . $id, function () use (
            $contribution,
            $id,
            $userid,
            $text,
            $draftitemid,
            $now,
            $context
        ): stdClass {
            global $DB;
            $row = self::get($contribution, $id);
            if ((int)$row->userid !== $userid) {
                throw new refused('err_onbehalf_notyours');
            }
            if (!self::window_open($contribution, $row, $now)) {
                throw new refused('err_onbehalf_disputeclosed');
            }
            $DB->update_record('contribution_onbehalf', (object)['id' => $row->id, 'disputestate' => self::DISPUTED,
                'disputetext' => $text, 'timedisputed' => $now]);
            if ($draftitemid) {
                file_save_draft_area_files(
                    $draftitemid,
                    $context->id,
                    'mod_contribution',
                    self::FILEAREA_DISPUTE,
                    $row->id,
                    \mod_contribution\local\participation\excusals::file_options()
                );
            }
            return $DB->get_record('contribution_onbehalf', ['id' => $row->id], '*', MUST_EXIST);
        });
        \mod_contribution\event\onbehalf_disputed::create_from_row($row, $context)->trigger();
        notices::disputed($contribution, $row);
        return $row;
    }

    /**
     * Whether someone decides disputes: as for appeals (local\appeals\access::may_decide()), approveoverride and
     * everyone's results; limited to their groups when they are.
     *
     * @param context_module $context The activity's context.
     * @param int $userid The person.
     * @return bool
     */
    public static function may_decide(context_module $context, int $userid): bool {
        return \mod_contribution\local\appeals\access::may_decide($context, $userid);
    }

    /**
     * A disputed row a teacher may decide.
     *
     * @param stdClass $contribution The activity.
     * @param int $id The row.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass
     * @throws refused When it is not disputed, a void of it waits for approval, or the student is outside the groups.
     */
    protected static function decidable(stdClass $contribution, int $id, ?array $allowed): stdClass {
        $row = self::get($contribution, $id);
        if ($row->disputestate !== self::DISPUTED) {
            throw new refused('err_onbehalf_notdisputed');
        }
        if ((int)$row->overrideid) {
            throw new refused('err_onbehalf_voidwaiting');
        }
        if (!self::in_groups($contribution, $row, $allowed)) {
            throw new refused('err_groupslimited');
        }
        return $row;
    }

    /**
     * A teacher keeps a disputed entry, with a reason the student is told; the results do not change.
     *
     * @param stdClass $contribution The activity.
     * @param int $id The row.
     * @param string $reason Why.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass The row.
     */
    public static function keep(
        stdClass $contribution,
        int $id,
        string $reason,
        int $actorid,
        ?array $allowed = null,
        ?int $now = null
    ): stdClass {
        global $DB;
        $reason = self::check_text($reason, 'err_onbehalf_decisionreason');
        $now = $now ?? time();
        $row = self::locked('contribution_onbehalf_' . $id, function () use (
            $contribution,
            $id,
            $reason,
            $actorid,
            $allowed,
            $now
        ): stdClass {
            global $DB;
            $row = self::decidable($contribution, $id, $allowed);
            $DB->update_record('contribution_onbehalf', (object)['id' => $row->id, 'disputestate' => self::KEPT,
                'decidedby' => $actorid, 'decisionreason' => $reason, 'timedecided' => $now]);
            return $DB->get_record('contribution_onbehalf', ['id' => $row->id], '*', MUST_EXIST);
        });
        \mod_contribution\event\onbehalf_decided::create_from_row($row, round_manager::get_context($contribution))->trigger();
        notices::decided($contribution, $row);
        return $row;
    }

    /**
     * A teacher voids a disputed entry, with a reason: through the proposal path of appeals (local\appeals\proposal), so
     * under the four-eyes rule, or for a teacher who may only propose, the void waits for another teacher's approval;
     * otherwise it takes effect at once (apply_void()).
     *
     * @param stdClass $contribution The activity.
     * @param int $id The row.
     * @param string $reason Why (at least the review's 20 characters, as any change of results).
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass The row, voided or with the waiting proposal's id.
     */
    public static function void(stdClass $contribution, int $id, string $reason, int $actorid, ?array $allowed = null): stdClass {
        global $DB;
        self::check_text($reason, 'err_onbehalf_decisionreason');
        $row = self::locked('contribution_onbehalf_' . $id, function () use (
            $contribution,
            $id,
            $reason,
            $actorid,
            $allowed
        ): stdClass {
            global $DB;
            $row = self::decidable($contribution, $id, $allowed);
            // The override names this row through the row's overrideid, set by the review's overrides.
            \mod_contribution\local\appeals\proposal::void_entry($contribution, $row, $reason, $actorid, $allowed);
            return $DB->get_record('contribution_onbehalf', ['id' => $row->id], '*', MUST_EXIST);
        });
        return $row;
    }

    /**
     * Makes a void take effect, called by the review's overrides inside the activity's lock when the change is made (at
     * once, or when its proposal is approved): the row becomes voided with who decided and why, a rating's round is
     * worked out again for the teams the student rated and, after a release, the gradebook follows and the people whose
     * results changed are told; the student is told of the decision.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $override The change (target voidentry; the row names it in its overrideid), applied.
     * @param int $actorid Who made it take effect.
     * @return stdClass|null The row, or null when it is gone.
     */
    public static function apply_void(stdClass $contribution, stdClass $override, int $actorid): ?stdClass {
        global $DB;
        $row = \mod_contribution\local\review\overrides::void_entry_of($contribution, $override);
        if (!$row) {
            return null;
        }
        $now = (int)$override->timedecided ?: time();
        $DB->update_record('contribution_onbehalf', (object)['id' => $row->id, 'disputestate' => self::VOIDED,
            'decidedby' => (int)$override->proposedby, 'decisionreason' => (string)$override->reason, 'timedecided' => $now,
            'overrideid' => (int)$override->id]);
        $row = $DB->get_record('contribution_onbehalf', ['id' => $row->id], '*', MUST_EXIST);
        if ($row->kind === self::RATING) {
            $round = $DB->get_record('contribution_round', ['id' => $row->roundid]);
            if ($round && engine::finished($round)) {
                $teams = array_map('intval', $DB->get_fieldset_select(
                    'contribution_allocation',
                    'DISTINCT rateegroupid',
                    'roundid = ? AND raterid = ?',
                    [$row->roundid, $row->userid]
                ));
                // A cross-team round compared across the class moves every team's review marks, as an exclusion does
                // (A-8, R103-B-46): every team is worked out again.
                $everyone = \mod_contribution\local\calculation\review_mark::reaches_other_teams($contribution, $round);
                if ($teams) {
                    $done = engine::calculate($contribution, true, $actorid, $everyone ? null : $teams);
                    $released = $DB->get_fieldset_select(
                        'contribution_result',
                        'userid',
                        "contributionid = :c AND roundid = 0 AND criterionid = 0 AND state IN ('released', 'adjudicated')",
                        ['c' => $contribution->id]
                    );
                    $affected = array_values(array_intersect(array_map('intval', $released), array_map(
                        'intval',
                        array_keys($done->people)
                    )));
                    if ($affected) {
                        \mod_contribution\local\gradebook::push($contribution, $affected);
                    }
                    engine::notify_changed($contribution, $done->changed);
                }
            }
        }
        \mod_contribution\event\onbehalf_decided::create_from_row($row, round_manager::get_context($contribution))->trigger();
        notices::decided($contribution, $row);
        return $row;
    }

    /**
     * A void proposed and then rejected or withdrawn: the row stays disputed, without the proposal, for a new decision.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $override The proposal, rejected or withdrawn.
     * @return void
     */
    public static function void_not_made(stdClass $contribution, stdClass $override): void {
        global $DB;
        $DB->set_field_select(
            'contribution_onbehalf',
            'overrideid',
            0,
            'contributionid = :c AND overrideid = :o AND disputestate = :s',
            ['c' => $contribution->id, 'o' => (int)$override->id, 's' => self::DISPUTED]
        );
    }

    /**
     * The raters whose entry made on their behalf was voided, by round: their ratings are left out of every score of
     * that round (SPEC 21.10), as ratings left out by the review. Only while the entry is as it was recorded: ratings
     * the student changed themselves afterwards are theirs and count.
     *
     * @param stdClass $contribution The activity.
     * @return array roundid => [raterid => true]
     */
    public static function voided_raters(stdClass $contribution): array {
        global $DB;
        $out = [];
        $rows = $DB->get_records(
            'contribution_onbehalf',
            ['contributionid' => $contribution->id, 'kind' => self::RATING, 'disputestate' => self::VOIDED]
        );
        foreach ($rows as $row) {
            if (!self::changed($row)) {
                $out[(int)$row->roundid][(int)$row->userid] = true;
            }
        }
        return $out;
    }

    /**
     * Ratings left out for some people rated in a round: the review's (overrides::excluded_in()) and the voided entries'.
     *
     * @param array $excluded rateeid => [raterid => true], the review's.
     * @param array $voided raterid => true, the voided raters of the round (voided_raters()[$roundid]).
     * @param int[] $userids The people rated.
     * @return array rateeid => [raterid => true]
     */
    public static function with_voided(array $excluded, array $voided, array $userids): array {
        if (!$voided) {
            return $excluded;
        }
        foreach ($userids as $userid) {
            $excluded[(int)$userid] = ($excluded[(int)$userid] ?? []) + $voided;
        }
        return $excluded;
    }

    /**
     * The people whose statement entered on their behalf was voided: no rater reads it any more, while it is as it was
     * recorded (a statement the student wrote again themselves is theirs).
     *
     * @param stdClass $contribution The activity.
     * @return array userid => true
     */
    public static function voided_statement_users(stdClass $contribution): array {
        global $DB;
        $out = [];
        $rows = $DB->get_records(
            'contribution_onbehalf',
            ['contributionid' => $contribution->id, 'kind' => self::STATEMENT, 'disputestate' => self::VOIDED]
        );
        foreach ($rows as $row) {
            if (!self::changed($row)) {
                $out[(int)$row->userid] = true;
            }
        }
        return $out;
    }

    /**
     * The file of a row in an area, or null.
     *
     * @param context_module $context The activity's context.
     * @param string $area FILEAREA_EVIDENCE or FILEAREA_DISPUTE.
     * @param int $id The row.
     * @return \stored_file|null
     */
    public static function file(context_module $context, string $area, int $id): ?\stored_file {
        $files = get_file_storage()->get_area_files($context->id, 'mod_contribution', $area, $id, 'id', false);
        return $files ? reset($files) : null;
    }

    /**
     * The link to a row's file in an area (always downloaded), or null.
     *
     * @param context_module $context The activity's context.
     * @param string $area FILEAREA_EVIDENCE or FILEAREA_DISPUTE.
     * @param int $id The row.
     * @return array|null {name, url}
     */
    public static function file_link(context_module $context, string $area, int $id): ?array {
        $file = self::file($context, $area, $id);
        if (!$file) {
            return null;
        }
        $url = moodle_url::make_pluginfile_url(
            $context->id,
            'mod_contribution',
            $area,
            $id,
            $file->get_filepath(),
            $file->get_filename(),
            true
        );
        return ['name' => $file->get_filename(), 'url' => $url->out(false)];
    }

    /**
     * Whether someone sees a row as staff: everyone's results (viewreports or managerounds), and the student in their
     * groups when they are limited to them.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param stdClass $row The row.
     * @param int $userid The person.
     * @return bool
     */
    public static function staff_sees(stdClass $contribution, $cm, context_module $context, stdClass $row, int $userid): bool {
        return \mod_contribution\local\features::can_see_all_results($context, $userid)
            && self::in_groups($contribution, $row, \mod_contribution\local\group_access::allowed_groups($cm, $userid));
    }

    /**
     * Whether someone may open a row's evidence or dispute file: the student, or staff who see the row. lib.php serves it
     * always as a download.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $id The row (the file's item id).
     * @param int $userid Who asks.
     * @return bool
     */
    public static function can_read_file(stdClass $contribution, $cm, context_module $context, int $id, int $userid): bool {
        global $DB;
        $row = $DB->get_record('contribution_onbehalf', ['id' => $id, 'contributionid' => $contribution->id]);
        if (!$row || !$userid) {
            return false;
        }
        return (int)$row->userid === $userid || self::staff_sees($contribution, $cm, $context, $row, $userid);
    }

    /**
     * The words of a row for a reader (SPEC 21.8): "Entered on (student)'s behalf by (operator), (date): (reason)". The
     * student reads "your behalf", and the operator's name only when the site shows it to students; in a round anonymous
     * to everyone, staff read the rater's label for the student's name when it is given.
     *
     * @param stdClass $row The row.
     * @param bool $forstudent True for the student's own pages.
     * @param string|null $label The student's label instead of their name (a round anonymous to everyone), or null.
     * @return string Plain text.
     */
    public static function mark_text(stdClass $row, bool $forstudent, ?string $label = null): string {
        $operator = (int)$row->operatorid ? \core_user::get_user((int)$row->operatorid) : null;
        $student = \core_user::get_user((int)$row->userid);
        $a = (object)[
            'student' => $label ?? ($student ? fullname($student) : get_string('unknownuser', 'mod_contribution', $row->userid)),
            'operator' => $operator ? fullname($operator) : get_string('onbehalf_operatorgone', 'mod_contribution'),
            'date' => userdate((int)$row->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
            'reason' => (string)$row->reason,
        ];
        if (!$forstudent) {
            return get_string('onbehalf_mark_staff', 'mod_contribution', $a);
        }
        return get_string(
            self::name_shown_to_student() ? 'onbehalf_mark_student' : 'onbehalf_mark_student_noname',
            'mod_contribution',
            $a
        );
    }

    /**
     * The dispute's state of a row in words.
     *
     * @param stdClass $row The row.
     * @return string
     */
    public static function state_text(stdClass $row): string {
        if ($row->disputestate === self::DISPUTED && (int)$row->overrideid) {
            return get_string('onbehalf_state_voidwaiting', 'mod_contribution');
        }
        return get_string('onbehalf_state_' . $row->disputestate, 'mod_contribution');
    }

    /**
     * What was entered, in words: a rating in a round, or the contribution statement.
     *
     * @param stdClass $row The row.
     * @param context_module $context The activity's context.
     * @return string
     */
    public static function what_text(stdClass $row, context_module $context): string {
        global $DB;
        if ($row->kind === self::STATEMENT) {
            return get_string('onbehalf_what_statement', 'mod_contribution');
        }
        $name = $DB->get_field('contribution_round', 'name', ['id' => $row->roundid]);
        return get_string('onbehalf_what_rating', 'mod_contribution', $name !== false
            ? format_string((string)$name, true, ['context' => $context]) : '-');
    }

    /**
     * Deletes the rows of an activity with their files: of some kinds and some people, or all (privacy, course reset).
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context Its context.
     * @param string[]|null $kinds Only these kinds, or null for every kind.
     * @param int[]|null $userids Only these students, or null for everyone.
     * @return void
     */
    public static function delete(
        stdClass $contribution,
        context_module $context,
        ?array $kinds = null,
        ?array $userids = null
    ): void {
        global $DB;
        if ($userids !== null && !$userids) {
            return;
        }
        $where = 'contributionid = :c';
        $params = ['c' => $contribution->id];
        if ($kinds !== null) {
            [$in, $kparams] = $DB->get_in_or_equal($kinds, SQL_PARAMS_NAMED, 'k');
            $where .= " AND kind $in";
            $params += $kparams;
        }
        if ($userids !== null) {
            [$in, $uparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'u');
            $where .= " AND userid $in";
            $params += $uparams;
        }
        $fs = get_file_storage();
        foreach ($DB->get_fieldset_select('contribution_onbehalf', 'id', $where, $params) as $id) {
            $fs->delete_area_files($context->id, 'mod_contribution', self::FILEAREA_EVIDENCE, (int)$id);
            $fs->delete_area_files($context->id, 'mod_contribution', self::FILEAREA_DISPUTE, (int)$id);
        }
        $DB->delete_records_select('contribution_onbehalf', $where, $params);
    }

    /**
     * Runs a change of a row under a lock of core's lock factory, so one dispute is never decided twice at once.
     *
     * @param string $key The resource.
     * @param callable $change The change.
     * @return mixed What the change returns.
     * @throws refused err_onbehalf_busy when another change holds the lock.
     */
    protected static function locked(string $key, callable $change) {
        // The activity locks' factory, kept for the request: a change of the same entry made meanwhile is refused.
        $lock = \mod_contribution\local\round\activity_lock::factory()->get_lock($key, 5);
        if (!$lock) {
            throw new refused('err_onbehalf_busy');
        }
        try {
            return $change();
        } finally {
            $lock->release();
        }
    }
}
