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

use core\message\message;
use mod_contribution\local\recipient;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The notices of appeals (message provider "appeal", Section 15.4): a new appeal to the teachers who decide it (in the
 * student's groups), and the decision with its response to the student. Each links to the appeals page and goes only
 * to people whose link opens (DECISIONS M5.1-18): the teachers who may decide the appeal (class access), the student
 * while they reach their appeals. A notice to the teachers names the student and the activity, never the appeal's
 * text or file, which stay on the page.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notices {
    /** @var string The message provider. */
    const PROVIDER = 'appeal';

    /**
     * Tells the teachers who decide a new appeal: enrolled (active) holders of mod/contribution:approveoverride who
     * may decide it now (in the student's groups when limited to theirs).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $appeal The appeal.
     * @return int How many were told.
     */
    public static function appeal_made(stdClass $contribution, stdClass $appeal): int {
        [$context, $cm] = self::where($contribution);
        $student = \core_user::get_user((int)$appeal->userid);
        $url = (new moodle_url('/mod/contribution/appeals.php', ['id' => $cm->id]))->out(false);
        $a = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'student' => $student ? fullname($student) : '', 'url' => $url];
        $teachers = get_enrolled_users($context, 'mod/contribution:approveoverride', 0, 'u.*', null, 0, 0, true);
        $sent = 0;
        foreach ($teachers as $teacher) {
            if ((int)$teacher->id === (int)$appeal->userid || !empty($teacher->suspended) || !empty($teacher->deleted)) {
                continue;
            }
            if (access::decide_refusal($contribution, $cm, $context, (int)$teacher->id, (int)$appeal->userid) !== null) {
                continue;
            }
            $sent += self::send($contribution, $teacher, 'appeals_msg_new', $a, $url, 'appeals_msg_link_teachers') ? 1 : 0;
        }
        return $sent;
    }

    /**
     * Tells the student that their appeal was upheld or rejected, with the response.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $appeal The appeal, decided.
     * @return bool Whether the student was told.
     */
    public static function appeal_decided(stdClass $contribution, stdClass $appeal): bool {
        if (!in_array($appeal->status, appeals::DECIDED, true)) {
            return false;
        }
        $user = \core_user::get_user((int)$appeal->userid);
        if (!$user || !empty($user->deleted) || !empty($user->suspended)) {
            return false;
        }
        [$context, $cm] = self::where($contribution);
        // Only someone whose link opens: their appeals on the appeals page (audit item #42).
        if (access::page_refusal($contribution, $cm, $context, (int)$user->id) !== null) {
            return false;
        }
        $url = (new moodle_url('/mod/contribution/appeals.php', ['id' => $cm->id]))->out(false);
        $a = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'response' => (string)$appeal->response, 'url' => $url];
        return self::send($contribution, $user, 'appeals_msg_' . $appeal->status, $a, $url, 'appeals_msg_link_student');
    }

    /**
     * Tells the student that the change their upheld appeal started was not made: the proposal was rejected or
     * withdrawn (Section 13.3; the review's finding 2), so their result stays as it was. Nothing when the proposal is
     * not an appeal's, or the student no longer reaches their appeals.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $proposal The proposal, rejected or withdrawn.
     * @return bool Whether the student was told.
     */
    public static function change_not_made(stdClass $contribution, stdClass $proposal): bool {
        global $DB;
        if (
            !in_array($proposal->status, [\mod_contribution\local\review\overrides::REJECTED,
            \mod_contribution\local\review\overrides::WITHDRAWN], true)
        ) {
            return false;
        }
        $appeal = $DB->get_record('contribution_appeal', ['contributionid' => $contribution->id,
            'overrideid' => $proposal->id, 'status' => appeals::UPHELD], '*', IGNORE_MULTIPLE);
        if (!$appeal) {
            return false;
        }
        $user = \core_user::get_user((int)$appeal->userid);
        if (!$user || !empty($user->deleted) || !empty($user->suspended)) {
            return false;
        }
        [$context, $cm] = self::where($contribution);
        if (access::page_refusal($contribution, $cm, $context, (int)$user->id) !== null) {
            return false;
        }
        $url = (new moodle_url('/mod/contribution/appeals.php', ['id' => $cm->id]))->out(false);
        $a = fn() => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'url' => $url];
        return self::send($contribution, $user, 'appeals_msg_notmade', $a, $url, 'appeals_msg_link_student');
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
     * Sends one "appeal" notification, from the site's no-reply address, its text escaped in the HTML version, written
     * in the recipient's language (QA-03); the teacher's response is sent as written.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $user The recipient.
     * @param string $key The strings: <key>_subject and <key>_body.
     * @param callable $values Gives their values, called in the recipient's language.
     * @param string $url The link.
     * @param string $linkname The string naming the link.
     * @return bool
     */
    protected static function send(
        stdClass $contribution,
        stdClass $user,
        string $key,
        callable $values,
        string $url,
        string $linkname
    ): bool {
        $build = function () use ($contribution, $user, $key, $values, $url, $linkname): message {
            $a = $values();
            $message = new message();
            $message->component = 'mod_contribution';
            $message->name = self::PROVIDER;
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
