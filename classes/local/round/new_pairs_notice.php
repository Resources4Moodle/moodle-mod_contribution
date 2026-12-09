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
use core\message\message;
use moodle_url;
use stdClass;

/**
 * The notice "new people to rate" (owner's decision D23, message provider newpairs).
 *
 * When a teacher's change (adding a pair, moving a person, re-allocating after membership changes)
 * gives raters new people to rate in an open round, and the teacher chose to tell them, each such
 * rater gets one notice for the change: the round, the activity, how many new people, the due date
 * and a link to the rating page. It never names the people to rate, so anonymous rounds stay
 * anonymous. Only active participants of the round who can still rate are told. The callers send it
 * after the change is saved, so a change that fails sends nothing.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class new_pairs_notice {
    /**
     * Whether a change tells the raters: the caller's choice, or the round's setting when none is given.
     *
     * @param stdClass $round The round.
     * @param bool|null $notify The caller's choice, or null.
     * @return bool
     */
    public static function wanted(stdClass $round, ?bool $notify): bool {
        return $notify ?? !empty($round->notifynewpairs);
    }

    /**
     * What a page adds to its confirmation when raters were told: " 3 raters were told ...", or nothing.
     *
     * @param int $sent How many raters were told.
     * @return string
     */
    public static function sent_message(int $sent): string {
        if ($sent < 1) {
            return '';
        }
        return ' ' . get_string('notices_sent' . ($sent === 1 ? '_one' : ''), 'mod_contribution', $sent);
    }

    /**
     * Sends the notices of one change.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (read again by the caller after the change).
     * @param context_module $context The activity's context.
     * @param array $gains raterid => how many people the change gave them to rate.
     * @return int How many raters were told.
     */
    public static function send(stdClass $contribution, stdClass $round, context_module $context, array $gains): int {
        global $DB;
        $gains = array_filter(array_map('intval', $gains), fn($n) => $n > 0);
        if ($round->status !== lifecycle::OPEN || empty($round->enabled) || !$gains) {
            // A disabled round sends nothing: its rating page would refuse (audit item #17).
            return 0;
        }
        // Active participants of the round who can still rate: active in the snapshot, enrolled with
        // mod/contribution:rate, account in use.
        [$in, $params] = $DB->get_in_or_equal(array_keys($gains), SQL_PARAMS_NAMED, 'u');
        [$enrolled, $eparams] = get_enrolled_sql($context, 'mod/contribution:rate', 0, true);
        $params += $eparams + ['roundid' => $round->id, 'active' => snapshot::ACTIVE];
        $sql = "SELECT u.*
                  FROM {user} u
                  JOIN ($enrolled) e ON e.id = u.id
                 WHERE u.id $in AND u.deleted = 0 AND u.suspended = 0
                       AND EXISTS (SELECT 1 FROM {contribution_snapshot} s
                                    WHERE s.roundid = :roundid AND s.userid = u.id AND s.state = :active)";
        $recipients = $DB->get_records_sql($sql, $params);
        if (!$recipients) {
            return 0;
        }
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $url = new moodle_url('/mod/contribution/rate.php', ['id' => $cm->id, 'roundid' => $round->id]);
        $sent = 0;
        foreach ($recipients as $user) {
            // Only to someone whose link opens: the rating page (audit item #42).
            if (!\mod_contribution\local\features::can('rate', $contribution, $cm, $context, (int)$user->id, $round)) {
                continue;
            }
            // The person's own due date, an extension included (audit item #45).
            $due = (int)\mod_contribution\local\participation\dates::for_user($round, (int)$user->id)->due;
            // Written in the person's language, the date in their time zone (QA-03).
            $build = function () use ($contribution, $round, $context, $gains, $due, $url, $user): message {
                $a = (object)[
                    'count' => $gains[(int)$user->id],
                    'round' => format_string($round->name, true, ['context' => $context]),
                    'activity' => format_string($contribution->name, true, ['context' => $context]),
                    'due' => \mod_contribution\local\recipient::date($due, $user),
                    'url' => $url->out(false),
                ];
                $one = $a->count === 1 ? '_one' : '';
                $message = new message();
                $message->component = 'mod_contribution';
                $message->name = 'newpairs';
                $message->userfrom = \core_user::get_noreply_user();
                $message->userto = $user;
                $message->subject = get_string('newpairs_subject', 'mod_contribution', $a);
                $message->fullmessage = get_string('newpairs_body' . $one, 'mod_contribution', $a);
                $message->fullmessageformat = FORMAT_PLAIN;
                $message->fullmessagehtml = get_string('newpairs_html' . $one, 'mod_contribution', $a);
                $message->smallmessage = get_string('newpairs_small' . $one, 'mod_contribution', $a);
                $message->notification = 1;
                $message->contexturl = $a->url;
                $message->contexturlname = get_string('newpairs_link', 'mod_contribution');
                $message->courseid = (int)$contribution->course;
                return $message;
            };
            if (message_send(\mod_contribution\local\recipient::compose($user, $build))) {
                $sent++;
            }
        }
        return $sent;
    }
}
