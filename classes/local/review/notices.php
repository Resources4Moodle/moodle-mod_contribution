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

namespace mod_contribution\local\review;

use core\message\message;
use moodle_url;
use stdClass;

/**
 * Tells a student that their released result changed (message provider "resultchanged"): a teacher's
 * override after the release, an adjudicated result reopened, or a calculation that worked a released result
 * out again to other values (DECISIONS M5.1-02). The notice names the activity and says what kind of change it
 * was, in plain words; it never names a rater or gives a reason, and links to the student's results, where the
 * lines of the result say what changed. It goes only to people who reach their results now (M5.1, audit item #42).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notices {
    /** @var string A teacher changed a released result. */
    const CHANGED = 'changed';
    /** @var string An adjudicated result was reopened. */
    const REOPENED = 'reopened';
    /** @var string A released result was worked out again and changed. */
    const RECALCULATED = 'recalculated';

    /**
     * Sends the notice to one person, when they may see their results.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string $kind CHANGED, REOPENED or RECALCULATED.
     * @return bool Whether a notice was sent.
     */
    public static function result_changed(stdClass $contribution, int $userid, string $kind): bool {
        $user = \core_user::get_user($userid);
        if (!$user || !empty($user->deleted) || !empty($user->suspended)) {
            return false;
        }
        $context = \mod_contribution\local\round\round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        // Only to someone who opens the link: the results page (audit item #42).
        if (!\mod_contribution\local\features::can('results', $contribution, $cm, $context, $userid)) {
            return false;
        }
        $url = (new moodle_url('/mod/contribution/results.php', ['id' => $context->instanceid]))->out(false);
        // Written in the student's language (QA-03).
        $build = function () use ($contribution, $context, $url, $user, $kind): message {
            $a = (object)['activity' => format_string($contribution->name, true, ['context' => $context]), 'url' => $url];
            $message = new message();
            $message->component = 'mod_contribution';
            $message->name = 'resultchanged';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string('resultchanged_subject_' . $kind, 'mod_contribution', $a);
            $message->fullmessage = get_string('resultchanged_body_' . $kind, 'mod_contribution', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = get_string('resultchanged_html_' . $kind, 'mod_contribution', $a);
            $message->smallmessage = get_string('resultchanged_subject_' . $kind, 'mod_contribution', $a);
            $message->notification = 1;
            $message->contexturl = $url;
            $message->contexturlname = get_string('released_link', 'mod_contribution');
            $message->courseid = (int)$contribution->course;
            return $message;
        };
        return (bool)message_send(\mod_contribution\local\recipient::compose($user, $build));
    }

    /**
     * Tells the teachers who approve changes, among those who see the person's team, that a change of the person's
     * result is proposed (Section 13.3; message provider "review"), linked to the person's review page.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The proposal.
     * @return int How many were told.
     */
    public static function proposal_made(stdClass $contribution, stdClass $row): int {
        return self::to_staff($contribution, (int)$row->userid, 'override_decide', 'review_proposed', [(int)$row->proposedby]);
    }

    /**
     * Tells the proposer that their proposal was approved, or rejected with the note (message provider "review").
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The proposal, decided.
     * @return bool Whether the proposer was told.
     */
    public static function proposal_decided(stdClass $contribution, stdClass $row): bool {
        $proposer = \core_user::get_user((int)$row->proposedby);
        if (!$proposer || (int)$row->proposedby === (int)$row->decidedby || !empty($proposer->deleted)) {
            return false;
        }
        [$context, $cm] = self::where($contribution);
        if (
            !\mod_contribution\local\features::can(
                'review_person',
                $contribution,
                $cm,
                $context,
                (int)$proposer->id,
                null,
                (int)$row->userid
            )
        ) {
            return false;
        }
        $key = $row->status === overrides::REJECTED ? 'review_rejected' : 'review_approved';
        $person = \core_user::get_user((int)$row->userid);
        $a = fn() => self::words($contribution, $context, $person, (string)($row->decisionnote ?? ''));
        return self::send($contribution, 'review', $proposer, $key, $a, self::review_url($context, (int)$row->userid));
    }

    /**
     * Sends a notice to the teachers who reach a feature for a person, but not to some people.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person concerned.
     * @param string $feature The feature the recipients reach for the person.
     * @param string $key The message's strings (_subject, _body).
     * @param int[] $skip People not told (who made the proposal).
     * @return int How many were told.
     */
    protected static function to_staff(stdClass $contribution, int $userid, string $feature, string $key, array $skip): int {
        [$context, $cm] = self::where($contribution);
        $person = \core_user::get_user($userid);
        $capability = $feature === 'override_decide' ? 'mod/contribution:approveoverride' : 'mod/contribution:proposeoverride';
        $candidates = get_users_by_capability($context, [$capability, 'mod/contribution:approveoverride'], 'u.*');
        $a = fn() => self::words($contribution, $context, $person, '');
        $url = self::review_url($context, $userid);
        $count = 0;
        foreach ($candidates as $user) {
            if (in_array((int)$user->id, $skip, true) || !empty($user->suspended)) {
                continue;
            }
            if (!\mod_contribution\local\features::can($feature, $contribution, $cm, $context, (int)$user->id, null, $userid)) {
                continue;
            }
            $count += (int)self::send($contribution, 'review', $user, $key, $a, $url);
        }
        return $count;
    }

    /**
     * The activity's context and course module.
     *
     * @param stdClass $contribution The activity.
     * @return array [context_module, cm]
     */
    protected static function where(stdClass $contribution): array {
        $context = \mod_contribution\local\round\round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        return [$context, $cm];
    }

    /**
     * The words of a notice: the activity, the person concerned and a note.
     *
     * @param stdClass $contribution The activity.
     * @param \context_module $context Its context.
     * @param stdClass|false $person The person concerned.
     * @param string $note The note or response.
     * @return stdClass
     */
    protected static function words(stdClass $contribution, \context_module $context, $person, string $note): stdClass {
        return (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'name' => $person ? fullname($person) : '-', 'note' => $note];
    }

    /**
     * The link to a person's review page.
     *
     * @param \context_module $context The activity's context.
     * @param int $userid The person.
     * @return string
     */
    protected static function review_url(\context_module $context, int $userid): string {
        return (new moodle_url('/mod/contribution/review.php', ['id' => $context->instanceid, 'userid' => $userid]))->out(false);
    }

    /**
     * Sends one notice.
     *
     * @param stdClass $contribution The activity.
     * @param string $provider The message provider.
     * @param stdClass $user The recipient.
     * @param string $key The strings: $key_subject and $key_body (with {$a->activity}, {$a->name}, {$a->note}).
     * @param callable $values Gives the words, called in the recipient's language (QA-03); a teacher's note is sent as
     *     written.
     * @param string $url The link.
     * @return bool
     */
    protected static function send(
        stdClass $contribution,
        string $provider,
        stdClass $user,
        string $key,
        callable $values,
        string $url
    ): bool {
        $build = function () use ($contribution, $provider, $user, $key, $values, $url): message {
            $a = $values();
            $message = new message();
            $message->component = 'mod_contribution';
            $message->name = $provider;
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = get_string($key . '_subject', 'mod_contribution', $a);
            $message->fullmessage = get_string($key . '_body', 'mod_contribution', $a) . "\n\n" . $url;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = text_to_html(s(get_string($key . '_body', 'mod_contribution', $a)), false, false, true)
                . \html_writer::tag('p', \html_writer::link($url, get_string($key . '_link', 'mod_contribution')));
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url;
            $message->contexturlname = get_string($key . '_link', 'mod_contribution');
            $message->courseid = (int)$contribution->course;
            return $message;
        };
        return (bool)message_send(\mod_contribution\local\recipient::compose($user, $build));
    }
}
