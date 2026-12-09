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

use core\message\message;
use mod_contribution\local\recipient;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The notices of entries made on a student's behalf (SPEC 21.9, 21.10): the entry to the student at once (message
 * provider onbehalfentry); a dispute to the teachers who decide it, and the decision to the student (provider appeal, as
 * a dispute is the student's appeal against an entry). Each is written in its recipient's language and time zone
 * (local\recipient), links to the page "Entries on a student's behalf" and goes only to someone whose link opens. A
 * notice to the teachers names the student and the activity, never the dispute's text or file.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notices {
    /** @var string The provider of the student's notice of an entry. */
    const PROVIDER_ENTRY = 'onbehalfentry';
    /** @var string The provider of a dispute and its decision. */
    const PROVIDER_DISPUTE = 'appeal';

    /**
     * Tells the student that something was entered on their behalf: what, when, by whom (as the site shows the
     * operator's name to students), why, and until when and how they may dispute it.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The row.
     * @return bool Whether the student was told.
     */
    public static function entry_made(stdClass $contribution, stdClass $row): bool {
        $user = self::reachable_student($contribution, $row);
        if (!$user) {
            return false;
        }
        [$context, $cm] = self::where($contribution);
        $url = (new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id]))->out(false);
        $open = entries::window_open($contribution, $row);
        $values = function () use ($contribution, $context, $row, $user, $url, $open): stdClass {
            $operator = (int)$row->operatorid ? \core_user::get_user((int)$row->operatorid) : null;
            return (object)[
                'activity' => format_string($contribution->name, true, ['context' => $context]),
                'what' => entries::what_text($row, $context),
                'date' => recipient::date((int)$row->timecreated, $user, get_string('strftimedatetimeshort', 'langconfig')),
                'operator' => entries::name_shown_to_student() && $operator ? fullname($operator)
                    : get_string('onbehalf_operator_staff', 'mod_contribution'),
                'reason' => (string)$row->reason,
                'dispute' => get_string($open ? 'onbehalf_msg_dispute_open' : 'onbehalf_msg_dispute_closed', 'mod_contribution'),
                'url' => $url,
            ];
        };
        return self::send(
            $contribution,
            $user,
            self::PROVIDER_ENTRY,
            'onbehalf_msg_entry',
            $values,
            $url,
            'onbehalf_msg_link_student'
        );
    }

    /**
     * Tells the teachers who decide a new dispute: enrolled holders of mod/contribution:approveoverride who see
     * everyone's results and the student's team when limited to their groups.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The row, disputed.
     * @return int How many were told.
     */
    public static function disputed(stdClass $contribution, stdClass $row): int {
        [$context, $cm] = self::where($contribution);
        $student = \core_user::get_user((int)$row->userid);
        $url = (new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id]))->out(false);
        $values = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'student' => $student ? fullname($student) : '', 'what' => entries::what_text($row, $context), 'url' => $url];
        $sent = 0;
        foreach (get_enrolled_users($context, 'mod/contribution:approveoverride', 0, 'u.*', null, 0, 0, true) as $teacher) {
            if ((int)$teacher->id === (int)$row->userid || !empty($teacher->suspended) || !empty($teacher->deleted)) {
                continue;
            }
            $refusal = \mod_contribution\local\features::refusal(
                'onbehalf_decide',
                $contribution,
                $cm,
                $context,
                (int)$teacher->id,
                null,
                (int)$row->userid
            );
            $allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$teacher->id);
            if ($refusal !== null || !entries::in_groups($contribution, $row, $allowed)) {
                continue;
            }
            $sent += self::send(
                $contribution,
                $teacher,
                self::PROVIDER_DISPUTE,
                'onbehalf_msg_disputed',
                $values,
                $url,
                'onbehalf_msg_link_teachers'
            ) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * Tells the student the decision on their dispute: kept or voided, with the teacher's reason.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The row, kept or voided.
     * @return bool Whether the student was told.
     */
    public static function decided(stdClass $contribution, stdClass $row): bool {
        if (!in_array($row->disputestate, [entries::KEPT, entries::VOIDED], true)) {
            return false;
        }
        $user = self::reachable_student($contribution, $row);
        if (!$user) {
            return false;
        }
        [$context, $cm] = self::where($contribution);
        $url = (new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id]))->out(false);
        $values = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'what' => entries::what_text($row, $context), 'reason' => (string)$row->decisionreason, 'url' => $url];
        return self::send(
            $contribution,
            $user,
            self::PROVIDER_DISPUTE,
            'onbehalf_msg_' . $row->disputestate,
            $values,
            $url,
            'onbehalf_msg_link_student'
        );
    }

    /**
     * Tells the other teachers who decide that a void of an entry is proposed and waits for their approval (message
     * provider review, as every change proposed), linked to the page of entries.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $override The proposal (target voidentry).
     * @return int How many were told.
     */
    public static function void_proposed(stdClass $contribution, stdClass $override): int {
        $row = \mod_contribution\local\review\overrides::void_entry_of($contribution, $override);
        if (!$row) {
            return 0;
        }
        [$context, $cm] = self::where($contribution);
        $student = \core_user::get_user((int)$row->userid);
        $url = (new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id]))->out(false);
        $values = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'student' => $student ? fullname($student) : '', 'what' => entries::what_text($row, $context), 'url' => $url];
        $sent = 0;
        foreach (get_enrolled_users($context, 'mod/contribution:approveoverride', 0, 'u.*', null, 0, 0, true) as $teacher) {
            if ((int)$teacher->id === (int)$override->proposedby || !empty($teacher->suspended)) {
                continue;
            }
            if (!entries::may_decide($context, (int)$teacher->id)) {
                continue;
            }
            $allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$teacher->id);
            if (!entries::in_groups($contribution, $row, $allowed)) {
                continue;
            }
            $sent += self::send(
                $contribution,
                $teacher,
                'review',
                'onbehalf_msg_voidproposed',
                $values,
                $url,
                'onbehalf_msg_link_teachers'
            ) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * Tells the proposer of a void that another teacher approved it, or rejected it with a note (message provider
     * review).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $override The proposal, decided.
     * @return bool Whether the proposer was told.
     */
    public static function void_proposal_decided(stdClass $contribution, stdClass $override): bool {
        $proposer = \core_user::get_user((int)$override->proposedby);
        $row = \mod_contribution\local\review\overrides::void_entry_of($contribution, $override);
        if (!$row || !$proposer || !empty($proposer->deleted) || (int)$override->proposedby === (int)$override->decidedby) {
            return false;
        }
        [$context, $cm] = self::where($contribution);
        if (!entries::may_decide($context, (int)$proposer->id)) {
            return false;
        }
        $student = \core_user::get_user((int)$row->userid);
        $url = (new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id]))->out(false);
        $values = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'student' => $student ? fullname($student) : '', 'what' => entries::what_text($row, $context),
            'note' => (string)($override->decisionnote ?? ''), 'url' => $url];
        $key = $override->status === \mod_contribution\local\review\overrides::REJECTED ? 'onbehalf_msg_voidrejected'
            : 'onbehalf_msg_voidapproved';
        return self::send($contribution, $proposer, 'review', $key, $values, $url, 'onbehalf_msg_link_teachers');
    }

    /**
     * The student of a row when their link opens: an active user who reaches the page "Entries on a student's behalf".
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The row.
     * @return stdClass|null
     */
    protected static function reachable_student(stdClass $contribution, stdClass $row): ?stdClass {
        $user = \core_user::get_user((int)$row->userid);
        if (!$user || !empty($user->deleted) || !empty($user->suspended)) {
            return null;
        }
        [$context, $cm] = self::where($contribution);
        if (\mod_contribution\local\features::refusal('onbehalf', $contribution, $cm, $context, (int)$user->id) !== null) {
            return null;
        }
        return $user;
    }

    /**
     * The activity's context and course module.
     *
     * @param stdClass $contribution The activity.
     * @return array [context_module, cm_info]
     */
    protected static function where(stdClass $contribution): array {
        $context = round_manager::get_context($contribution);
        $cm = get_fast_modinfo((int)$contribution->course)->get_cm((int)$context->instanceid);
        return [$context, $cm];
    }

    /**
     * Sends one notification from the site's no-reply address, its text escaped in the HTML version, written in the
     * recipient's language.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $user The recipient.
     * @param string $provider The message provider.
     * @param string $key The strings: <key>_subject and <key>_body.
     * @param callable $values Gives their values, called in the recipient's language.
     * @param string $url The link.
     * @param string $linkname The string naming the link.
     * @return bool
     */
    protected static function send(
        stdClass $contribution,
        stdClass $user,
        string $provider,
        string $key,
        callable $values,
        string $url,
        string $linkname
    ): bool {
        $build = function () use ($contribution, $user, $provider, $key, $values, $url, $linkname): message {
            $a = $values();
            $message = new message();
            $message->component = 'mod_contribution';
            $message->name = $provider;
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string($key . '_subject', 'mod_contribution', $a);
            $message->fullmessage = get_string($key . '_body', 'mod_contribution', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = text_to_html(s($message->fullmessage), false, false, true);
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url;
            $message->contexturlname = get_string($linkname, 'mod_contribution');
            $message->courseid = (int)$contribution->course;
            return $message;
        };
        return (bool)message_send(recipient::compose($user, $build));
    }
}
