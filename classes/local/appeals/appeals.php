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

namespace mod_contribution\local\appeals;

use context_module;
use core_privacy\local\request\transform;
use mod_contribution\local\participation\excusals;
use mod_contribution\local\refused;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * Appeals (Section 13.4): the one path for the page, the tests and a later command line.
 *
 * A student (mod/contribution:appeal) appeals against their released result within the activity's days after the
 * release (class window), with a text and an optional file. The appeal waits in the review queue's Appeals tab
 * (13.5): open, then in review once a teacher takes it, then upheld or rejected, always with a response the student
 * reads. Upholding fills in a change of the result for the teacher (class proposal), made through the review's
 * overrides (M4.1), never by writing a grade here; the appeal keeps the change it made. One appeal of a person waits
 * at a time; every row stays, so the history is kept.
 *
 * The teachers who decide (class access: mod/contribution:approveoverride and everyone's results) act on the appeals
 * of their own groups' people when limited to their groups. The file follows the rules of a request's file (Section
 * 9.8, DECISIONS M5.1-19): one document or image, at most the site's size for requests, opened only by the student and
 * the teachers who decide in their groups, always downloaded.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeals {
    /** @var string Made by the student, waiting for a teacher. */
    const OPEN = 'open';
    /** @var string A teacher took it into review. */
    const INREVIEW = 'inreview';
    /** @var string Upheld, with a response (and the change it made, if any). */
    const UPHELD = 'upheld';
    /** @var string Rejected, with a response. */
    const REJECTED = 'rejected';
    /** @var string[] Every status, in the order of an appeal's life. */
    const STATUSES = [self::OPEN, self::INREVIEW, self::UPHELD, self::REJECTED];
    /** @var string[] The statuses of an appeal waiting for its decision. */
    const WAITING = [self::OPEN, self::INREVIEW];
    /** @var string[] The statuses of a decided appeal. */
    const DECIDED = [self::UPHELD, self::REJECTED];

    /** @var string The file area of an appeal's file (item id: the appeal). */
    const FILEAREA = 'appeal';

    /** @var int The shortest appeal, in characters once trimmed. */
    const MINTEXT = 20;
    /** @var int The longest appeal or response, in characters. */
    const MAXTEXT = 4000;

    /**
     * A student appeals against their released result.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student (the current user, whose draft area holds the file).
     * @param string $text Why (at least MINTEXT characters).
     * @param int $draftitemid A draft file area with the optional file, or 0.
     * @param int|null $now The time.
     * @return stdClass The appeal.
     * @throws refused When the student cannot appeal now, the text is too short or too long, or the file is refused.
     */
    public static function make(
        stdClass $contribution,
        int $userid,
        string $text,
        int $draftitemid = 0,
        ?int $now = null
    ): stdClass {
        global $DB;
        $text = self::check_text($text, self::MINTEXT, 'appeals_err_text');
        $context = round_manager::get_context($contribution);
        if ($draftitemid) {
            // One document or image within the site's size for requests (DECISIONS M5.1-19), checked on the server.
            excusals::check_draft($draftitemid, $context);
        }
        $appeal = self::locked('contribution_appeals_' . (int)$contribution->id . '_' . $userid, function () use (
            $contribution,
            $context,
            $userid,
            $text,
            $draftitemid,
            $now
        ): stdClass {
            global $DB;
            $now = $now ?? time();
            if ($error = window::refusal($contribution, $userid, $now)) {
                throw new refused($error);
            }
            $final = overrides::final_result($contribution, $userid);
            $row = (object)['contributionid' => (int)$contribution->id, 'roundid' => 0, 'userid' => $userid, 'text' => $text,
                'textformat' => FORMAT_PLAIN, 'status' => self::OPEN, 'response' => null, 'respondedby' => 0,
                'timecreated' => $now, 'timeresolved' => 0, 'groupid' => (int)$final->groupid, 'overrideid' => 0,
                'timemodified' => $now, 'takenby' => 0, 'timetaken' => 0];
            $row->id = $DB->insert_record('contribution_appeal', $row);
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
            return $row;
        });
        $appeal = $DB->get_record('contribution_appeal', ['id' => $appeal->id], '*', MUST_EXIST);
        notices::appeal_made($contribution, $appeal);
        \mod_contribution\event\appeal_created::create_from_appeal($appeal, $context)->trigger();
        return $appeal;
    }

    /**
     * A teacher takes an open appeal into review: the student and the other teachers see that someone is on it.
     *
     * @param stdClass $contribution The activity.
     * @param int $appealid The appeal.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass The appeal.
     * @throws refused When the appeal is not open, or the student is outside the teacher's groups.
     */
    public static function take(
        stdClass $contribution,
        int $appealid,
        int $actorid,
        ?array $allowed = null,
        ?int $now = null
    ): stdClass {
        $now = $now ?? time();
        return self::locked('contribution_appeal_' . $appealid, function () use (
            $contribution,
            $appealid,
            $actorid,
            $allowed,
            $now
        ): stdClass {
            global $DB;
            $appeal = self::decidable($contribution, $appealid, $allowed);
            if ($appeal->status !== self::OPEN) {
                throw new refused('appeals_err_notopen');
            }
            // Who took it and when stay in their own fields; the decision names who decided (the review's finding 11).
            $DB->update_record('contribution_appeal', (object)['id' => $appeal->id, 'status' => self::INREVIEW,
                'takenby' => $actorid, 'timetaken' => $now, 'timemodified' => $now]);
            return $DB->get_record('contribution_appeal', ['id' => $appeal->id], '*', MUST_EXIST);
        });
    }

    /**
     * A teacher upholds a waiting appeal with a response (required) and, unless they choose none, the change to the
     * result filled in for them (class proposal), made through the review's overrides: the change takes effect as any
     * change the teacher makes on the review page, the appeal keeps it, and the student is told.
     *
     * @param stdClass $contribution The activity.
     * @param int $appealid The appeal.
     * @param string $response The response the student reads.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param stdClass|null $change {target (proposal::TARGETS), value, reason}, or null for no change here.
     * @param int|null $now The time.
     * @return stdClass The appeal.
     * @throws refused When the response is missing, the appeal is not waiting or outside the teacher's groups, or the
     *     change is refused (nothing changes then).
     */
    public static function uphold(
        stdClass $contribution,
        int $appealid,
        string $response,
        int $actorid,
        ?array $allowed = null,
        ?stdClass $change = null,
        ?int $now = null
    ): stdClass {
        return self::decide($contribution, $appealid, self::UPHELD, $response, $actorid, $allowed, $change, $now);
    }

    /**
     * A teacher rejects a waiting appeal with a response (required); the result stays and the student is told.
     *
     * @param stdClass $contribution The activity.
     * @param int $appealid The appeal.
     * @param string $response The response the student reads.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param int|null $now The time.
     * @return stdClass The appeal.
     * @throws refused When the response is missing, or the appeal is not waiting or outside the teacher's groups.
     */
    public static function reject(
        stdClass $contribution,
        int $appealid,
        string $response,
        int $actorid,
        ?array $allowed = null,
        ?int $now = null
    ): stdClass {
        return self::decide($contribution, $appealid, self::REJECTED, $response, $actorid, $allowed, null, $now);
    }

    /**
     * Decides a waiting appeal: upheld (with the change, if any, made first) or rejected.
     *
     * @param stdClass $contribution The activity.
     * @param int $appealid The appeal.
     * @param string $status UPHELD or REJECTED.
     * @param string $response The response.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param stdClass|null $change The change to the result (upheld only), or null.
     * @param int|null $now The time.
     * @return stdClass The appeal.
     */
    protected static function decide(
        stdClass $contribution,
        int $appealid,
        string $status,
        string $response,
        int $actorid,
        ?array $allowed,
        ?stdClass $change,
        ?int $now
    ): stdClass {
        global $DB;
        $response = self::check_text($response, 1, 'appeals_err_response');
        $now = $now ?? time();
        $id = self::locked('contribution_appeal_' . $appealid, function () use (
            $contribution,
            $appealid,
            $status,
            $response,
            $actorid,
            $allowed,
            $change,
            $now
        ): int {
            global $DB;
            $appeal = self::decidable($contribution, $appealid, $allowed);
            // The change comes first: when the overrides refuse it (a value out of range, a short reason, an
            // adjudicated result), nothing is written and the appeal keeps waiting.
            $row = null;
            if ($status === self::UPHELD && $change) {
                $row = proposal::apply($contribution, $appeal, $change, $actorid, $allowed);
            }
            $DB->update_record('contribution_appeal', (object)['id' => $appeal->id, 'status' => $status,
                'response' => $response, 'respondedby' => $actorid, 'overrideid' => $row ? (int)$row->id : 0,
                'timeresolved' => $now, 'timemodified' => $now]);
            return (int)$appeal->id;
        });
        $appeal = $DB->get_record('contribution_appeal', ['id' => $id], '*', MUST_EXIST);
        notices::appeal_decided($contribution, $appeal);
        \mod_contribution\event\appeal_resolved::create_from_appeal($appeal, round_manager::get_context($contribution))
            ->trigger();
        return $appeal;
    }

    /**
     * A waiting appeal of the activity that a teacher may decide.
     *
     * @param stdClass $contribution The activity.
     * @param int $appealid The appeal.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass The appeal.
     * @throws refused When it is not an appeal of the activity, not waiting, or outside the teacher's groups.
     */
    protected static function decidable(stdClass $contribution, int $appealid, ?array $allowed): stdClass {
        $appeal = self::load($contribution, $appealid);
        if (!in_array($appeal->status, self::WAITING, true)) {
            throw new refused('appeals_err_notwaiting');
        }
        if (!self::in_groups($appeal, $allowed)) {
            throw new refused('appeals_err_groups');
        }
        return $appeal;
    }

    /**
     * An appeal of the activity.
     *
     * @param stdClass $contribution The activity.
     * @param int $appealid The appeal.
     * @return stdClass
     * @throws refused When there is no such appeal in the activity.
     */
    public static function load(stdClass $contribution, int $appealid): stdClass {
        global $DB;
        $appeal = $DB->get_record('contribution_appeal', ['id' => $appealid, 'contributionid' => $contribution->id]);
        if (!$appeal) {
            throw new refused('appeals_err_unknown');
        }
        return $appeal;
    }

    /**
     * The appeal of a person still waiting for its decision, or null.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass|null
     */
    public static function waiting(stdClass $contribution, int $userid): ?stdClass {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal(self::WAITING, SQL_PARAMS_NAMED);
        $params += ['c' => $contribution->id, 'u' => $userid];
        $rows = $DB->get_records_select(
            'contribution_appeal',
            "contributionid = :c AND userid = :u AND status $in",
            $params,
            'timecreated, id',
            '*',
            0,
            1
        );
        return $rows ? reset($rows) : null;
    }

    /**
     * Every appeal of a person, the newest first.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass[] By id.
     */
    public static function of_person(stdClass $contribution, int $userid): array {
        global $DB;
        return $DB->get_records(
            'contribution_appeal',
            ['contributionid' => $contribution->id, 'userid' => $userid],
            'timecreated DESC, id DESC'
        );
    }

    /**
     * The appeals of an activity in some statuses, among the people a teacher sees.
     *
     * @param stdClass $contribution The activity.
     * @param string[]|null $statuses Only these statuses, or null for every one.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param bool $newestfirst True for the newest first (the decided list), false for the oldest first (the queue).
     * @return stdClass[] By id.
     */
    public static function for_activity(
        stdClass $contribution,
        ?array $statuses = null,
        ?array $allowed = null,
        bool $newestfirst = false
    ): array {
        global $DB;
        if ($allowed !== null && !$allowed) {
            return [];
        }
        $where = 'contributionid = :c';
        $params = ['c' => $contribution->id];
        if ($statuses) {
            [$in, $sparams] = $DB->get_in_or_equal($statuses, SQL_PARAMS_NAMED, 'st');
            $where .= " AND status $in";
            $params += $sparams;
        }
        if ($allowed !== null) {
            $groupids = array_values(array_unique(array_map('intval', $allowed)));
            [$in, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
            $where .= " AND groupid $in";
            $params += $gparams;
        }
        $order = $newestfirst ? 'timecreated DESC, id DESC' : 'timecreated, id';
        return $DB->get_records_select('contribution_appeal', $where, $params, $order);
    }

    /**
     * How many appeals wait for a decision among the people a teacher sees: the count badge (Section 13.5).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int
     */
    public static function waiting_count(stdClass $contribution, ?array $allowed = null): int {
        return count(self::for_activity($contribution, self::WAITING, $allowed));
    }

    /**
     * Whether an appeal is from a person of some groups: their team when they appealed.
     *
     * @param stdClass $appeal The appeal.
     * @param int[]|null $allowed The groups, or null for every group.
     * @return bool
     */
    public static function in_groups(stdClass $appeal, ?array $allowed): bool {
        return $allowed === null || in_array((int)$appeal->groupid, array_map('intval', $allowed), true);
    }

    /**
     * A text of an appeal or a response, trimmed and checked.
     *
     * @param string $text The text.
     * @param int $min The fewest characters.
     * @param string $error The refusal when it is shorter.
     * @return string
     * @throws refused When it is too short or longer than MAXTEXT.
     */
    public static function check_text(string $text, int $min, string $error): string {
        $text = trim($text);
        $length = \core_text::strlen($text);
        if ($length < max(1, $min)) {
            throw new refused($error, $min);
        }
        if ($length > self::MAXTEXT) {
            throw new refused('appeals_err_toolong', self::MAXTEXT);
        }
        return $text;
    }

    /**
     * Options of an appeal's file area: as a request's file (DECISIONS M5.1-19), one document or image, at most the
     * size the site allows for requests (setting "excusalmaxbytes").
     *
     * @return array
     */
    public static function file_options(): array {
        return excusals::file_options();
    }

    /**
     * The file of an appeal, or null.
     *
     * @param context_module $context The activity's context.
     * @param stdClass $appeal The appeal.
     * @return \stored_file|null
     */
    public static function file(context_module $context, stdClass $appeal): ?\stored_file {
        $files = get_file_storage()->get_area_files(
            $context->id,
            'mod_contribution',
            self::FILEAREA,
            (int)$appeal->id,
            'id',
            false
        );
        return $files ? reset($files) : null;
    }

    /**
     * The link to an appeal's file (always downloaded), or null.
     *
     * @param context_module $context The activity's context.
     * @param stdClass $appeal The appeal.
     * @return array|null {name, url}
     */
    public static function file_link(context_module $context, stdClass $appeal): ?array {
        $file = self::file($context, $appeal);
        if (!$file) {
            return null;
        }
        $url = moodle_url::make_pluginfile_url(
            $context->id,
            'mod_contribution',
            self::FILEAREA,
            (int)$appeal->id,
            $file->get_filepath(),
            $file->get_filename(),
            true
        );
        return ['name' => $file->get_filename(), 'url' => $url->out(false)];
    }

    /**
     * Whether someone may open an appeal's file: the student who appealed, or a teacher who decides appeals (class
     * access) and sees the student's team. lib.php serves it always as a download.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $appealid The appeal (the file's item id).
     * @param int $userid Who asks.
     * @return bool
     */
    public static function can_read_file(stdClass $contribution, $cm, context_module $context, int $appealid, int $userid): bool {
        global $DB;
        $appeal = $DB->get_record('contribution_appeal', ['id' => $appealid, 'contributionid' => $contribution->id]);
        if (!$appeal || !$userid) {
            return false;
        }
        if ((int)$appeal->userid === $userid) {
            return true;
        }
        return access::may_decide($context, $userid)
            && self::in_groups($appeal, \mod_contribution\local\group_access::allowed_groups($cm, $userid));
    }

    /**
     * What a decision is about, in lines for the decision and review-taking pages: the student, their team, when they
     * appealed, the appeal and its file, the result as it stands, and the link to the student's review page.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param stdClass $appeal The appeal.
     * @return array[] Lines {label, html}, the html escaped.
     */
    public static function summary(stdClass $contribution, $cm, context_module $context, stdClass $appeal): array {
        global $DB;
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $student = \core_user::get_user((int)$appeal->userid);
        $team = $appeal->groupid ? $DB->get_field('groups', 'name', ['id' => $appeal->groupid]) : false;
        $lines = [
            ['label' => get_string('appeals_who', 'mod_contribution'), 'html' => s($student ? fullname($student) : '-')],
            ['label' => get_string('appeals_team', 'mod_contribution'), 'html' => $team !== false
                ? format_string($team, true, ['context' => $context]) : s(get_string('noteam', 'mod_contribution'))],
            ['label' => get_string('appeals_when', 'mod_contribution'), 'html' => s(userdate((int)$appeal->timecreated, $format))],
            ['label' => get_string('appeals_status', 'mod_contribution'),
                'html' => s(get_string('appeals_status_' . $appeal->status, 'mod_contribution'))],
            ['label' => get_string('appeals_text', 'mod_contribution'), 'html' => nl2br(s((string)$appeal->text))],
        ];
        if ($file = self::file_link($context, $appeal)) {
            $lines[] = ['label' => get_string('appeals_file', 'mod_contribution'),
                'html' => \html_writer::link($file['url'], s($file['name']))];
        }
        $final = overrides::final_result($contribution, (int)$appeal->userid);
        if ($final) {
            $entity = (new \mod_contribution\reportbuilder\local\entities\result())->configure(
                ['result' => 'r', 'team' => 'g'],
                $context,
                $contribution
            );
            $lines[] = ['label' => get_string('appeals_result', 'mod_contribution'), 'html' => s(get_string(
                'appeals_result_now',
                'mod_contribution',
                (object)['factor' => \mod_contribution\reportbuilder\local\entities\result::number($final->factor),
                    'grade' => $entity->grade($final->grade),
                    'state' => get_string('resultstate_' . $final->state, 'mod_contribution')]
            ))];
            $review = new moodle_url('/mod/contribution/review.php', ['id' => $cm->id, 'userid' => $appeal->userid]);
            $lines[] = ['label' => get_string('appeals_reviewlink', 'mod_contribution'),
                'html' => \html_writer::link($review, s(get_string('appeals_reviewopen', 'mod_contribution')))];
        }
        return $lines;
    }

    /**
     * What a student reads above their appeal form: until when they may appeal. Nothing of the result itself, which
     * their results page shows as its gates allow.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student.
     * @return array[] Lines {label, html}, the html escaped.
     */
    public static function student_summary(stdClass $contribution, int $userid): array {
        $until = window::open_until($contribution, $userid);
        if (!$until) {
            return [];
        }
        return [['label' => get_string('appeals_until', 'mod_contribution'),
            'html' => s(userdate($until, get_string('strftimedatetimeshort', 'langconfig')))]];
    }

    /**
     * A person's appeals for their privacy export (classes/privacy): each of their own appeals with its status, text,
     * response, times and what became of the change it started, as the student reads it (waiting for a second teacher,
     * made, or not made: the review's finding 2; the teacher is not named); and how many appeals of others they took
     * into review or decided (never whose).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return array Entries: appeals (a list), appealsdecided (a count); only those that hold something.
     */
    public static function export_for_user(stdClass $contribution, int $userid): array {
        global $DB;
        $out = [];
        foreach (array_reverse(self::of_person($contribution, $userid)) as $appeal) {
            $change = proposal::student_text($contribution, $appeal);
            $out['appeals'][] = [
                'status' => get_string('appeals_status_' . $appeal->status, 'mod_contribution'),
                'text' => (string)$appeal->text,
                'response' => (string)($appeal->response ?? ''),
                'change' => $change === '' ? '-' : $change,
                'timecreated' => transform::datetime($appeal->timecreated),
                'timeresolved' => (int)$appeal->timeresolved ? transform::datetime($appeal->timeresolved) : '-',
            ];
        }
        $decided = $DB->count_records_select(
            'contribution_appeal',
            'contributionid = :c AND userid <> :u AND (respondedby = :r OR takenby = :t)',
            ['c' => $contribution->id, 'u' => $userid, 'r' => $userid, 't' => $userid]
        );
        if ($decided) {
            $out['appealsdecided'] = $decided;
        }
        return $out;
    }

    /**
     * Takes some people's names off the appeals of others they took into review or decided (privacy): the appeals
     * stay, taken and answered by nobody named.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people.
     * @return void
     */
    public static function forget_responders(stdClass $contribution, array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED);
        $params['c'] = $contribution->id;
        $DB->set_field_select('contribution_appeal', 'respondedby', 0, "contributionid = :c AND respondedby $in", $params);
        $DB->set_field_select('contribution_appeal', 'takenby', 0, "contributionid = :c AND takenby $in", $params);
    }

    /**
     * Deletes the appeals of an activity, with their files: of some people, or of everyone (privacy, course reset).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $userids The people, or null for everyone.
     * @return void
     */
    public static function delete(stdClass $contribution, ?array $userids = null): void {
        global $DB;
        $context = round_manager::get_context($contribution);
        $fs = get_file_storage();
        if ($userids === null) {
            $fs->delete_area_files($context->id, 'mod_contribution', self::FILEAREA);
            $DB->delete_records('contribution_appeal', ['contributionid' => $contribution->id]);
            return;
        }
        if (!$userids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED);
        $params['c'] = $contribution->id;
        foreach ($DB->get_fieldset_select('contribution_appeal', 'id', "contributionid = :c AND userid $in", $params) as $id) {
            $fs->delete_area_files($context->id, 'mod_contribution', self::FILEAREA, (int)$id);
        }
        $DB->delete_records_select('contribution_appeal', "contributionid = :c AND userid $in", $params);
    }

    /**
     * Runs a change of appeals under a lock of core's lock factory (across web servers and the command line), so one
     * appeal is never decided twice at once and a student's double send makes one appeal. The key is not the
     * activity's (local\round\activity_lock), which the review's overrides take inside.
     *
     * @param string $key The resource.
     * @param callable $change The change.
     * @return mixed What the change returns.
     * @throws refused appeals_err_busy when another change holds the lock.
     */
    protected static function locked(string $key, callable $change) {
        // The activity locks' factory, kept for the request: a change of the same appeal made meanwhile is refused.
        $lock = \mod_contribution\local\round\activity_lock::factory()->get_lock($key, 5);
        if (!$lock) {
            throw new refused('appeals_err_busy');
        }
        try {
            return $change();
        } finally {
            $lock->release();
        }
    }
}
