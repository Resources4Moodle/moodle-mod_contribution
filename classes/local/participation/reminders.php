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
use mod_contribution\local\recipient;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * Reminders (Section 9.9) and the notice to teachers when a lead misses a round (Section 9.6).
 *
 * The scheduled task send_reminders (every 15 minutes) sends, for each open round, the reminders whose time
 * has come (before or after the opening, the due date or the cut-off) to their audience: raters who have
 * not submitted (not started or a draft), everyone who must rate, or leads who have not submitted; and the
 * lead policy's extra reminder to leads who have not submitted, the set number of hours before the due
 * date. Each message says the person's own due date, the penalty for missing or being late and what stays
 * hidden until they submit (message provider "reminder"). A person with an extension gets the reminders
 * before the due date with their own date in them, and none after the due date before their own date
 * has come. A reminder whose time had passed more than six hours before the task saw it (a round opened
 * late, a site whose tasks did not run) is marked sent without being sent, so nobody gets an old reminder.
 * Teachers also press "Remind pending now" on the allocation page.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reminders {
    /** @var int A reminder older than this when the task sees it is not sent. */
    const STALE = 6 * HOURSECS;

    /** @var string Raters who have not submitted. */
    const PENDING = 'pending';
    /** @var string Everyone who must rate. */
    const ALL = 'all';
    /** @var string Leads who have not submitted. */
    const LEADSPENDING = 'leadspending';

    /**
     * The time a reminder is due in a round: its reference date plus its offset.
     *
     * @param stdClass $round The round.
     * @param stdClass $reminder The reminder {relativeto, offsetsecs}.
     * @return int
     */
    public static function time_of(stdClass $round, stdClass $reminder): int {
        $reference = match ((string)$reminder->relativeto) {
            'open' => (int)$round->timeopen,
            'cutoff' => (int)$round->timecutoff,
            default => (int)$round->timedue,
        };
        return $reference + (int)$reminder->offsetsecs;
    }

    /**
     * Sends every reminder that is due now, in every open round of the site. Each round is handled on its own (QA-07):
     * a failure is written to the task's output and counted, the reminder that failed is not marked sent (the next run
     * tries it again while it is not stale), and the run goes on with the next round.
     *
     * @param int|null $now The time.
     * @return stdClass {sent: messages sent, reminders: reminders handled, skipped: stale reminders marked sent, failed:
     *     rounds whose reminders failed}
     */
    public static function send_due(?int $now = null): stdClass {
        global $DB;
        $now = $now ?? time();
        $out = (object)['sent' => 0, 'reminders' => 0, 'skipped' => 0, 'failed' => 0];
        $outer = \mod_contribution\local\task_failure::outer();
        // Open rounds, and rounds about to open, whose reminders before the opening come while they are planned
        // (DECISIONS M5.1-12: rounds open by themselves now, so such a reminder arrives before the opening).
        $rounds = $DB->get_records_select(
            'contribution_round',
            'enabled = 1 AND status IN (:open, :scheduled)',
            ['open' => lifecycle::OPEN, 'scheduled' => lifecycle::SCHEDULED]
        );
        foreach ($rounds as $round) {
            try {
                self::send_due_round($round, $now, $out);
            } catch (\Throwable $e) {
                \mod_contribution\local\task_failure::report($e, (int)$round->contributionid, (int)$round->id, $outer);
                $out->failed++;
            }
        }
        // A student whose own opening comes after the round has finished for the others (F-7) is told when it comes.
        $finished = $DB->get_fieldset_sql(
            "SELECT DISTINCT r.id
               FROM {contribution_round} r
               JOIN {contribution_dateoverride} o ON o.roundid = r.id
              WHERE r.enabled = 1 AND r.status IN (:closed, :review, :released) AND o.timeopen IS NOT NULL
                    AND o.opennotified = 0 AND o.timeopen <= :now",
            ['closed' => lifecycle::CLOSED, 'review' => lifecycle::REVIEW, 'released' => lifecycle::RELEASED, 'now' => $now]
        );
        foreach ($finished as $roundid) {
            $round = $DB->get_record('contribution_round', ['id' => $roundid]);
            try {
                $contribution = $round ? $DB->get_record('contribution', ['id' => $round->contributionid]) : null;
                if ($contribution) {
                    $out->sent += self::send_own_openings($contribution, $round, $now);
                }
            } catch (\Throwable $e) {
                \mod_contribution\local\task_failure::report($e, (int)$round->contributionid, (int)$round->id, $outer);
                $out->failed++;
            }
        }
        return $out;
    }

    /**
     * Sends the reminders of one round that are due now (send_due()): each is marked sent once it has gone.
     *
     * @param stdClass $round The round.
     * @param int $now The time.
     * @param stdClass $out The counts, added to.
     * @return void
     */
    protected static function send_due_round(stdClass $round, int $now, stdClass $out): void {
        global $DB;
        $contribution = $DB->get_record('contribution', ['id' => $round->contributionid]);
        if (!$contribution) {
            return;
        }
        $planned = $round->status === lifecycle::SCHEDULED;
        foreach ($DB->get_records('contribution_reminder', ['roundid' => $round->id, 'sent' => 0], 'id') as $reminder) {
            $time = self::time_of($round, $reminder);
            if ($time > $now) {
                continue;
            }
            $before = $reminder->relativeto === 'open' && (int)$reminder->offsetsecs < 0;
            if ($planned && !$before) {
                // Every other reminder waits until the round opens.
                continue;
            }
            $stale = $now - $time > self::STALE;
            if (!$stale) {
                if ($planned) {
                    $out->sent += self::send_before_opening($contribution, $round, $reminder);
                } else if ($before) {
                    // A round opened early by a student's or team's own opening (an override) is open already: its
                    // reminders before the opening still go to everyone whose own opening has not come (G-1).
                    $out->sent += self::send_before_opening($contribution, $round, $reminder, $now);
                } else {
                    $out->sent += self::send_reminder($contribution, $round, $reminder, $now);
                }
            } else {
                $out->skipped++;
            }
            $DB->update_record('contribution_reminder', (object)['id' => $reminder->id, 'sent' => 1, 'timesent' => $now]);
            $out->reminders++;
        }
        if ($planned) {
            return;
        }
        $out->sent += self::send_own_openings($contribution, $round, $now);
        $lead = policy::lead_policy($round->leadpolicy ?? null);
        $hours = (int)$lead['reminderhours'];
        if ($hours > 0 && empty($round->leadremindersent)) {
            $time = (int)$round->timedue - $hours * HOURSECS;
            if ($time <= $now) {
                if ($now - $time <= self::STALE) {
                    $out->sent += self::send_reminder($contribution, $round, (object)['relativeto' => 'due',
                        'offsetsecs' => -$hours * HOURSECS, 'audience' => self::LEADSPENDING], $now);
                } else {
                    $out->skipped++;
                }
                $DB->set_field('contribution_round', 'leadremindersent', $now, ['id' => $round->id]);
                $out->reminders++;
            }
        }
    }

    /**
     * The notice of the opening for the people whose own opening (an override's) comes after the round opened (SPEC 22.3,
     * DECISIONS R103-07): once their own opening has come, the round's reminder at the opening goes to them, once per
     * override (its opennotified). Only when the round has that reminder; a notice whose time passed more than six hours
     * before is not sent, as any reminder; a member of a team whose own override sets their opening is left to it.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (open, or finished for the others: an own opening after its cut-off, F-7).
     * @param int $now The time.
     * @return int How many messages were sent.
     */
    public static function send_own_openings(stdClass $contribution, stdClass $round, int $now): int {
        global $DB;
        $hasnotice = $DB->record_exists_select(
            'contribution_reminder',
            "roundid = :roundid AND relativeto = 'open' AND offsetsecs = 0",
            ['roundid' => $round->id]
        );
        $sent = 0;
        foreach (date_overrides::for_round($round) as $row) {
            if ((int)$row->opennotified || $row->timeopen === null || (int)$row->timeopen > $now) {
                continue;
            }
            // Later than the round's own notice (its opening, or when it was opened): an earlier own opening gets the round's
            // notice when it goes.
            $later = (int)$row->timeopen > max((int)$round->timeopen, (int)$round->snapshottime);
            if ($hasnotice && $later && $now - (int)$row->timeopen <= self::STALE) {
                $people = date_overrides::people_of($round, $row);
                $notice = (object)['relativeto' => 'open', 'offsetsecs' => 0, 'audience' => self::PENDING];
                $infos = self::audience($round, $notice, status::for_round($round, $people, $now), $now);
                foreach ($infos as $userid => $info) {
                    if ((int)$info->dates->open !== (int)$row->timeopen) {
                        // Another override decides this person's opening.
                        continue;
                    }
                    $sent += self::send_one($contribution, $round, (int)$userid, $info, $now, 'roundopen') ? 1 : 0;
                }
            }
            $DB->set_field('contribution_dateoverride', 'opennotified', $now, ['id' => $row->id]);
        }
        return $sent;
    }

    /**
     * The people a reminder goes to, from the round's raters.
     *
     * @param stdClass $round The round.
     * @param stdClass $reminder The reminder {relativeto, offsetsecs, audience}.
     * @param stdClass[] $infos The raters (status::for_round()).
     * @param int $now The time.
     * @return stdClass[] userid => info
     */
    public static function audience(stdClass $round, stdClass $reminder, array $infos, int $now): array {
        $out = [];
        foreach ($infos as $userid => $info) {
            if (!$info->required || in_array($info->status, [status::NOTREQUIRED, status::EXCUSED, status::MISSED], true)) {
                continue;
            }
            $pending = in_array($info->status, status::PENDING, true);
            if ($reminder->audience === self::LEADSPENDING && (!$pending || empty($info->islead))) {
                continue;
            }
            if ($reminder->audience === self::PENDING && !$pending) {
                continue;
            }
            if (dates::opens_later($round, $info->dates, $now)) {
                // Their own opening has not come (SPEC 22.3 (a)): nothing to rate yet; their notice comes at it.
                continue;
            }
            $own = $info->dates->extended || !empty($info->dates->overridden) || !empty($info->dates->granted);
            if ($own && $reminder->relativeto !== 'open' && (int)$reminder->offsetsecs >= 0) {
                // After the due date or cut-off: someone whose own date is later is not late yet (R103-07).
                $own = $reminder->relativeto === 'cutoff' ? (int)$info->dates->cutoff : (int)$info->dates->due;
                if ($own + (int)$reminder->offsetsecs > $now) {
                    continue;
                }
            }
            $out[$userid] = $info;
        }
        return $out;
    }

    /**
     * Sends one reminder of a round to its audience.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass $reminder The reminder {relativeto, offsetsecs, audience}.
     * @param int $now The time.
     * @return int How many messages were sent.
     */
    public static function send_reminder(stdClass $contribution, stdClass $round, stdClass $reminder, int $now): int {
        $infos = status::for_round($round, null, $now);
        $provider = self::provider_of($reminder);
        $sent = 0;
        foreach (self::audience($round, $reminder, $infos, $now) as $userid => $info) {
            $sent += self::send_one($contribution, $round, (int)$userid, $info, $now, $provider) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * The message provider of a reminder: the reminder at the opening (relative to the opening, no offset; one of the
     * default reminders of every new round) is the notice that the round opened (Section 15.4, provider "roundopen";
     * DECISIONS M7-06), so nobody gets a second notice at the opening and people can set the two apart; every other
     * reminder is "reminder".
     *
     * @param stdClass $reminder The reminder {relativeto, offsetsecs}.
     * @return string
     */
    public static function provider_of(stdClass $reminder): string {
        return (string)$reminder->relativeto === 'open' && (int)$reminder->offsetsecs === 0 ? 'roundopen' : 'reminder';
    }

    /**
     * "Remind pending now": a reminder to every rater of an open round who has not submitted, at once.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (open).
     * @param int[]|null $allowed The teacher's groups when limited to them (only their people), or null.
     * @param int|null $now The time.
     * @return int How many were reminded.
     * @throws \mod_contribution\local\refused When the round is not open.
     */
    public static function remind_pending(stdClass $contribution, stdClass $round, ?array $allowed = null, ?int $now = null): int {
        $now = $now ?? time();
        if ($round->status !== lifecycle::OPEN || empty($round->enabled)) {
            // A disabled round takes no ratings, so nobody is asked to rate in it (audit item #17).
            throw new \mod_contribution\local\refused('err_notopen');
        }
        $infos = status::for_round($round, null, $now);
        if ($allowed !== null) {
            $mine = array_flip(array_map('intval', $allowed));
            $infos = array_filter($infos, fn($info) => isset($mine[(int)$info->groupid]));
        }
        $sent = 0;
        $reminder = (object)['relativeto' => 'open', 'offsetsecs' => 0, 'audience' => self::PENDING];
        foreach (self::audience($round, $reminder, $infos, $now) as $userid => $info) {
            $sent += self::send_one($contribution, $round, (int)$userid, $info, $now) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * The reminder's text for one rater: their due date, the penalty and what stays hidden until they submit.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass $info The rater (status::for_round()).
     * @param context_module $context The activity's context.
     * @param stdClass|null $user The recipient, whose time zone the dates are in (QA-03); null for the current user's.
     * @return stdClass {subject, body, url}
     */
    public static function message_for(
        stdClass $contribution,
        stdClass $round,
        stdClass $info,
        context_module $context,
        ?stdClass $user = null
    ): stdClass {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $timezone = $user ? \core_date::get_user_timezone($user) : null;
        $url = (new moodle_url('/mod/contribution/rate.php', ['id' => $context->instanceid, 'roundid' => $round->id]))->out(false);
        $a = (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'round' => format_string($round->name, true, ['context' => $context]),
            'due' => userdate((int)$info->dates->due, $format, $timezone ?? 99),
            'cutoff' => userdate((int)$info->dates->cutoff, $format, $timezone ?? 99),
            'url' => $url];
        if (in_array($info->status, status::SUBMITTEDLIKE, true) && $info->status !== status::LOWQUALITY) {
            // A reminder to everyone in the round reaches raters who have submitted: they are not asked to rate
            // again (DECISIONS M5.1-12, audit item #44).
            $a->url = (new moodle_url('/mod/contribution/view.php', ['id' => $context->instanceid]))->out(false);
            return (object)['subject' => get_string('reminder_subject_submitted', 'mod_contribution', $a),
                'body' => get_string('reminder_body_submitted', 'mod_contribution', $a), 'url' => $a->url,
                'linkname' => get_string('reminder_link_submitted', 'mod_contribution')];
        }
        $parts = [get_string($info->status === status::DRAFT ? 'reminder_body_draft' : 'reminder_body', 'mod_contribution', $a)];
        $penalty = \mod_contribution\output\rate_page::penalty_warning(
            $round,
            !empty($info->islead),
            (int)$info->dates->due,
            $timezone
        );
        if ($penalty) {
            $parts[] = $penalty;
        }
        if ($gates = self::gate_warning($round, !empty($info->islead))) {
            $parts[] = $gates;
        }
        $parts[] = get_string('reminder_body_link', 'mod_contribution', $a);
        // Someone who cannot rate in time is shown where to ask for an extension (audit item #59).
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        if (\mod_contribution\local\features::can('excusal_request', $contribution, $cm, $context, (int)$info->userid)) {
            $parts[] = get_string('reminder_body_extension', 'mod_contribution', (new moodle_url(
                '/mod/contribution/excusals.php',
                ['id' => $cm->id, 'do' => 'request', 'roundid' => $round->id]
            ))->out(false));
        }
        return (object)['subject' => get_string('reminder_subject', 'mod_contribution', $a),
            'body' => implode("\n\n", $parts), 'url' => $url, 'linkname' => get_string('reminder_link', 'mod_contribution')];
    }

    /**
     * Sends a reminder before a round opens (DECISIONS M5.1-12): to the members of its teams as they are now (or
     * their leads), with the opening and due dates and a link to the activity; nobody has people to rate yet.
     *
     * A round already open (opened early by an override's opening, G-1) sends it only to the people whose own opening
     * has not come at $now.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (scheduled, or open early).
     * @param stdClass $reminder The reminder {relativeto, offsetsecs, audience}.
     * @param int|null $now The time, for a round already open; null for a scheduled one.
     * @return int How many messages were sent.
     */
    public static function send_before_opening(
        stdClass $contribution,
        stdClass $round,
        stdClass $reminder,
        ?int $now = null
    ): int {
        $context = round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $membership = \mod_contribution\local\rules\membership::current($contribution, $round, $context);
        $url = (new moodle_url('/mod/contribution/view.php', ['id' => $cm->id]))->out(false);
        $sent = 0;
        foreach ($membership->get_participants() as $userid => $participant) {
            if ($reminder->audience === self::LEADSPENDING && empty($participant->islead)) {
                continue;
            }
            $userid = (int)$userid;
            $user = \core_user::get_user($userid);
            if (
                !$user || !empty($user->deleted) || !empty($user->suspended)
                    || !has_capability('mod/contribution:rate', $context, $user)
                    || !\mod_contribution\local\features::can('view', $contribution, $cm, $context, $userid)
            ) {
                continue;
            }
            $dates = dates::for_user($round, $userid, (int)$participant->groupid);
            if ($now !== null && !dates::opens_later($round, $dates, $now)) {
                // The round is open for them already (their own opening came): nothing to announce.
                continue;
            }
            // Written in the member's language, the dates in their time zone (QA-03).
            $build = function () use ($contribution, $round, $context, $dates, $user, $url): message {
                $format = get_string('strftimedatetimeshort', 'langconfig');
                $a = (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
                    'round' => format_string($round->name, true, ['context' => $context]),
                    'open' => recipient::date((int)($dates->open ?: $round->timeopen), $user, $format),
                    'due' => recipient::date((int)$dates->due, $user, $format), 'url' => $url];
                $message = new message();
                $message->component = 'mod_contribution';
                $message->name = 'reminder';
                $message->userfrom = \core_user::get_noreply_user();
                $message->userto = $user;
                $message->subject = get_string('reminder_subject_opening', 'mod_contribution', $a);
                $message->fullmessage = get_string('reminder_body_opening', 'mod_contribution', $a);
                $message->fullmessageformat = FORMAT_PLAIN;
                $message->fullmessagehtml = text_to_html($message->fullmessage, false, false, true);
                $message->smallmessage = $message->subject;
                $message->notification = 1;
                $message->contexturl = $url;
                $message->contexturlname = get_string('reminder_link_submitted', 'mod_contribution');
                $message->courseid = (int)$contribution->course;
                return $message;
            };
            $sent += message_send(recipient::compose($user, $build)) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * What stays hidden until the rater submits, in one sentence, or null when the round hides nothing. The feedback
     * gate is not named: students see the comments they received with the full results page of M6 (open item
     * M5-OI-2), so nothing of it would show once they submit.
     *
     * @param stdClass $round The round.
     * @param bool $islead Whether the rater is a lead.
     * @return string|null
     */
    public static function gate_warning(stdClass $round, bool $islead): ?string {
        $used = gates::used($round, $islead);
        $hidden = [];
        foreach (gates::BITS as $gate => $bit) {
            if ($used & $bit && $gate !== gates::FEEDBACK) {
                $hidden[] = get_string('gatewarning_' . $gate, 'mod_contribution');
            }
        }
        if (!$hidden) {
            return null;
        }
        return get_string('gatewarning', 'mod_contribution', implode(', ', $hidden));
    }

    /**
     * Sends a reminder to one rater (message provider "reminder", or "roundopen" for the reminder at the opening).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int $userid The rater.
     * @param stdClass $info The rater (status::for_round()).
     * @param int $now The time.
     * @param string $provider reminder or roundopen.
     * @return bool
     */
    protected static function send_one(
        stdClass $contribution,
        stdClass $round,
        int $userid,
        stdClass $info,
        int $now,
        string $provider = 'reminder'
    ): bool {
        $user = \core_user::get_user($userid);
        if (!$user || !empty($user->deleted) || !empty($user->suspended)) {
            return false;
        }
        $context = round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        // Only someone whose link opens (audit item #42): the rating page, or for a rater who submitted the activity.
        $submitted = in_array($info->status, status::SUBMITTEDLIKE, true) && $info->status !== status::LOWQUALITY;
        $feature = $submitted ? 'view' : 'rate';
        $linkround = $submitted ? null : $round;
        if (
            !has_capability('mod/contribution:rate', $context, $user)
                || !\mod_contribution\local\features::can($feature, $contribution, $cm, $context, $userid, $linkround)
        ) {
            return false;
        }
        // Written in the rater's language, the dates in their time zone (QA-03).
        $build = function () use ($contribution, $round, $info, $context, $user, $provider, $submitted): message {
            $text = self::message_for($contribution, $round, $info, $context, $user);
            if ($provider === 'roundopen' && !$submitted) {
                // The notice of the opening says so in its subject; the text is the reminder's (due date, penalty, link).
                $text->subject = get_string('roundopen_subject', 'mod_contribution', (object)[
                    'round' => format_string($round->name, true, ['context' => $context]),
                    'activity' => format_string($contribution->name, true, ['context' => $context]),
                ]);
            }
            $message = new message();
            $message->component = 'mod_contribution';
            $message->name = $provider === 'roundopen' ? 'roundopen' : 'reminder';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $user;
            $message->subject = $text->subject;
            $message->fullmessage = $text->body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = text_to_html($text->body, false, false, true);
            $message->smallmessage = $text->subject;
            $message->notification = 1;
            $message->contexturl = $text->url;
            $message->contexturlname = $text->linkname;
            $message->courseid = (int)$contribution->course;
            return $message;
        };
        return (bool)message_send(recipient::compose($user, $build));
    }

    /**
     * Tells the teachers that leads missed a round (Section 9.6; message provider "lead_missed"), when the
     * round's lead policy says so: holders of mod/contribution:viewreports, in the lead's groups when the
     * activity separates groups.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int[] $leadids The leads who became missed.
     * @return int How many messages were sent.
     */
    public static function lead_missed(stdClass $contribution, stdClass $round, array $leadids): int {
        $lead = policy::lead_policy($round->leadpolicy ?? null);
        if (!$leadids || empty($lead['notifyteacher'])) {
            return 0;
        }
        $context = round_manager::get_context($contribution);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $teachers = get_enrolled_users($context, 'mod/contribution:viewreports', 0, 'u.*', null, 0, 0, true);
        $separate = groups_get_activity_groupmode($cm) == SEPARATEGROUPS;
        $url = (new moodle_url('/mod/contribution/allocation.php', ['id' => $cm->id, 'roundid' => $round->id]))->out(false);
        $sent = 0;
        foreach ($leadids as $leadid) {
            $leaduser = \core_user::get_user((int)$leadid);
            if (!$leaduser) {
                continue;
            }
            $groupid = dates::group_of($round, (int)$leadid) ?? 0;
            $teamname = $groupid ? groups_get_group_name($groupid) : '';
            foreach ($teachers as $teacher) {
                $limited = $separate && !has_capability('moodle/site:accessallgroups', $context, $teacher);
                if ($limited && (!$groupid || !groups_is_member($groupid, $teacher->id))) {
                    continue;
                }
                // Only a teacher whose link opens: the round's allocation page (audit item #42).
                if (!\mod_contribution\local\features::can('allocation', $contribution, $cm, $context, (int)$teacher->id, $round)) {
                    continue;
                }
                // Written in the teacher's language (QA-03).
                $build = function () use ($contribution, $round, $context, $leaduser, $teamname, $url, $teacher): message {
                    $a = (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
                        'round' => format_string($round->name, true, ['context' => $context]), 'lead' => fullname($leaduser),
                        'team' => $teamname !== '' ? format_string($teamname, true, ['context' => $context]) : '',
                        'url' => $url];
                    $message = new message();
                    $message->component = 'mod_contribution';
                    $message->name = 'lead_missed';
                    $message->userfrom = \core_user::get_noreply_user();
                    $message->userto = $teacher;
                    $message->subject = get_string('leadmissed_subject', 'mod_contribution', $a);
                    $message->fullmessage = get_string('leadmissed_body', 'mod_contribution', $a);
                    $message->fullmessageformat = FORMAT_PLAIN;
                    $message->fullmessagehtml = text_to_html($message->fullmessage, false, false, true);
                    $message->smallmessage = $message->subject;
                    $message->notification = 1;
                    $message->contexturl = $url;
                    $message->contexturlname = get_string('leadmissed_link', 'mod_contribution');
                    $message->courseid = (int)$contribution->course;
                    return $message;
                };
                $sent += message_send(recipient::compose($teacher, $build)) ? 1 : 0;
            }
        }
        return $sent;
    }
}
