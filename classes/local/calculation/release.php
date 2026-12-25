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

namespace mod_contribution\local\calculation;

use context_module;
use core\message\message;
use mod_contribution\event\round_released;
use mod_contribution\event\round_status_changed;
use mod_contribution\local\activity_settings;
use mod_contribution\local\gradebook;
use mod_contribution\local\recipient;
use mod_contribution\local\refused;
use mod_contribution\local\round\activity_lock;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * Releasing results: round by round (a Release button on each round, or the round's release date) or all at once (one
 * Release on the activity), as the activity's release mode says.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class release {
    /** @var string The state of an adjudicated result; such a result freezes its release. */
    const ADJUDICATED = 'adjudicated';

    /** @var int Above this many people the gradebook and the notices follow in a task. */
    const INLINE_PEOPLE = 200;

    /**
     * How many people a release handles at once, in the request; above it the grades and the notices follow in the
     * adhoc task release_followup.
     *
     * @return int
     */
    public static function inline_people(): int {
        $configured = (int)get_config('mod_contribution', 'releaseinline');
        return $configured > 0 ? $configured : self::INLINE_PEOPLE;
    }

    /**
     * Why a round's results cannot be released now, or null when they can.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @return string|null An error string identifier.
     */
    public static function round_refusal(stdClass $contribution, stdClass $round): ?string {
        if ($contribution->releasemode === activity_settings::RELEASE_FINAL) {
            return 'err_release_mode_final';
        }
        if ($round->status === lifecycle::RELEASED && !empty($round->enabled) && hold::ready($contribution, (int)$round->id)) {
            // Released already, but for teams held back whose flags are decided since.
            return null;
        }
        if (!in_array($round->status, [lifecycle::CLOSED, lifecycle::REVIEW], true) || empty($round->enabled)) {
            return 'err_release_notclosed';
        }
        return null;
    }

    /**
     * Why the activity's results cannot be released at once now, or null when they can: release must be the activity's
     * one final release, every enabled round finished (none planned or open), at least one finished, and some not
     * released yet.
     *
     * @param stdClass $contribution The activity.
     * @return string|null An error string identifier.
     */
    public static function final_refusal(stdClass $contribution): ?string {
        if ($contribution->releasemode !== activity_settings::RELEASE_FINAL) {
            return 'err_release_mode_perround';
        }
        $finished = 0;
        $unreleased = 0;
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (empty($round->enabled) || $round->status === lifecycle::DRAFT) {
                continue;
            }
            if (!engine::finished($round)) {
                return 'err_release_notfinished';
            }
            $finished++;
            $unreleased += $round->status === lifecycle::RELEASED ? 0 : 1;
        }
        if (!$finished) {
            return 'err_release_nothing';
        }
        return $unreleased || hold::ready($contribution) ? null : 'err_release_already';
    }

    /**
     * Whether any result of the activity (of some rounds, or the final ones) is adjudicated.
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    public static function has_adjudicated(stdClass $contribution): bool {
        global $DB;
        return $DB->record_exists('contribution_result', ['contributionid' => $contribution->id,
            'state' => self::ADJUDICATED]);
    }

    /**
     * Releases a round's results (results released round by round).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (closed or in review).
     * @param context_module $context The activity's context.
     * @param int $userid Who releases (0 for the scheduled task).
     * @return stdClass What change() gives.
     * @throws refused When the round cannot be released.
     */
    public static function release_round(stdClass $contribution, stdClass $round, context_module $context, int $userid): stdClass {
        hold::refresh_checks($contribution, [$round]);
        return activity_lock::run($contribution, function () use ($contribution, $round, $context, $userid): stdClass {
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if ($reason = self::round_refusal($contribution, $round)) {
                throw new refused($reason);
            }
            $first = $round->status !== lifecycle::RELEASED;
            return self::change(
                $contribution,
                $first ? [$round] : [],
                $context,
                $userid,
                true,
                $first ? [] : hold::ready($contribution, (int)$round->id)
            );
        }, engine::LOCKWAIT);
    }

    /**
     * Withdraws a round's release: the round is closed again and the grades pushed are cleared.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (released).
     * @param context_module $context The activity's context.
     * @param int $userid Who withdraws it.
     * @return stdClass {round, notified, gradebook}
     * @throws refused When the round is not released, or a result is adjudicated.
     */
    public static function unrelease_round(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid
    ): stdClass {
        return activity_lock::run($contribution, function () use ($contribution, $round, $context, $userid): stdClass {
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if ($contribution->releasemode === activity_settings::RELEASE_FINAL) {
                throw new refused('err_release_mode_final');
            }
            if ($round->status !== lifecycle::RELEASED) {
                throw new refused('err_unrelease_notreleased');
            }
            if (self::has_adjudicated($contribution)) {
                throw new refused('err_unrelease_adjudicated');
            }
            return self::change($contribution, [$round], $context, $userid, false);
        }, engine::LOCKWAIT);
    }

    /**
     * Releases every finished round at once (the activity's one final release).
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid Who releases.
     * @return stdClass What change() gives.
     * @throws refused When the activity cannot be released now.
     */
    public static function release_final(stdClass $contribution, context_module $context, int $userid): stdClass {
        hold::refresh_checks($contribution, round_manager::get_rounds((int)$contribution->id));
        return activity_lock::run($contribution, function () use ($contribution, $context, $userid): stdClass {
            if ($reason = self::final_refusal($contribution)) {
                throw new refused($reason);
            }
            $rounds = array_filter(
                round_manager::get_rounds((int)$contribution->id),
                fn($r) => engine::finished($r) && $r->status !== lifecycle::RELEASED
            );
            // Only a teacher's Release frees a team held back: the scheduled one leaves it to them.
            return self::change($contribution, $rounds, $context, $userid, true, $userid ? hold::ready($contribution) : []);
        }, engine::LOCKWAIT);
    }

    /**
     * Withdraws the activity's final release: every released round is closed again.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid Who withdraws it.
     * @return stdClass {rounds, notified, gradebook}
     * @throws refused When nothing is released, or a result is adjudicated.
     */
    public static function unrelease_final(stdClass $contribution, context_module $context, int $userid): stdClass {
        return activity_lock::run($contribution, function () use ($contribution, $context, $userid): stdClass {
            if ($contribution->releasemode !== activity_settings::RELEASE_FINAL) {
                throw new refused('err_release_mode_perround');
            }
            $rounds = array_filter(
                round_manager::get_rounds((int)$contribution->id),
                fn($r) => $r->status === lifecycle::RELEASED
            );
            if (!$rounds) {
                throw new refused('err_unrelease_notreleased');
            }
            if (self::has_adjudicated($contribution)) {
                throw new refused('err_unrelease_adjudicated');
            }
            return self::change($contribution, $rounds, $context, $userid, false);
        }, engine::LOCKWAIT);
    }

    /**
     * Releases or withdraws some rounds: their state and time, the results worked out again, the gradebook, the events
     * and, on release, the notices.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The rounds.
     * @param context_module $context The activity's context.
     * @param int $userid Who does it.
     * @param bool $released True to release, false to withdraw.
     * @param array $freed Holds the release removes: roundid => [groupid => groupid] (hold:ready()).
     * @return stdClass {rounds (ids released or withdrawn), notified, gradebook (null when deferred), deferred (bool),
     *     people, held (roundid => group ids held back), freed (roundid => group ids released now after a hold)}
     */
    protected static function change(
        stdClass $contribution,
        array $rounds,
        context_module $context,
        int $userid,
        bool $released,
        array $freed = []
    ): stdClass {
        global $DB;
        $now = time();
        $from = [];
        // Who is held before anything moves: the people a hold is lifted for are told of their results now.
        $before = $freed ? hold::people($contribution) : [];
        $held = [];
        $people = 0;
        $write = function () use (&$contribution, $rounds, $userid, $released, $freed, $now, &$from, &$held, &$people): void {
            global $DB;
            foreach ($rounds as $round) {
                $from[(int)$round->id] = (string)$round->status;
                $DB->update_record('contribution_round', (object)['id' => $round->id,
                    'status' => $released ? lifecycle::RELEASED : lifecycle::CLOSED,
                    'releasedtime' => $released ? $now : 0, 'timemodified' => $now,
                    // The order of the consolidated feedback, drawn once at the first release.
                    'feedbackseed' => $released && empty($round->feedbackseed) ? random_int(1, 2147483647)
                        : (int)($round->feedbackseed ?? 0)]);
                if ($released) {
                    \mod_contribution\local\moderation\visibility::keep_shown((int)$round->id);
                }
            }
            if ($released) {
                $held = hold::would_hold($contribution, $rounds, $freed);
                hold::free($freed);
                hold::place($contribution, $held, $now);
            } else {
                hold::clear(array_keys($from));
            }
            $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
            $people = count(engine::calculate($contribution, true, $userid)->people);
        };
        // An activity that holds teams, or still has some held, is released all or nothing and what was stored is
        // checked against the rule; any other as before.
        $careful = hold::on($contribution) || hold::rows((int)$contribution->id);
        $careful ? hold::checked((int)$contribution->id, $write) : $write();
        // A large class: the grades and the notices follow in a task, so the teacher's page returns at once (a thousand
        // teams took nearly two minutes in the request).
        $deferred = $people > self::inline_people();
        $pushed = $deferred ? null : gradebook::push($contribution);
        $notified = 0;
        // The people whose results are released after a hold, by the rounds that come out for them now: the ones they
        // were held in and the ones released with them.
        $lifted = [];
        $after = $before ? hold::people($contribution) : [];
        foreach ($before as $personid => $roundids) {
            if ($let = array_diff_key($roundids, $after[$personid] ?? [])) {
                $let += array_diff_key($from, $after[$personid] ?? []);
                ksort($let);
                $lifted[implode(',', array_keys($let))][] = (int)$personid;
            }
        }
        $apart = array_merge([], ...array_values($lifted));
        foreach ($rounds as $round) {
            $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
            $other = ['from' => $from[(int)$round->id], 'to' => $round->status];
            round_status_changed::create_from_round($round, $context, $other)->trigger();
            if ($released) {
                round_released::create_from_round($round, $context, ['final' => (int)($contribution->releasemode
                    === activity_settings::RELEASE_FINAL)] + (isset($held[(int)$round->id])
                    ? ['heldteams' => array_values($held[(int)$round->id])] : []))->trigger();
            }
        }
        foreach ($freed as $roundid => $groups) {
            // The round was released before; these teams' results follow now.
            $round = $DB->get_record('contribution_round', ['id' => $roundid], '*', MUST_EXIST);
            round_released::create_from_round($round, $context, ['final' => (int)($contribution->releasemode
                === activity_settings::RELEASE_FINAL), 'freedteams' => array_values($groups)])->trigger();
        }
        if ($deferred) {
            $queue = fn(array $roundids, array $only = [], array $except = []) => \mod_contribution\task\release_followup::queue(
                (int)$contribution->id,
                $roundids,
                $only,
                $except
            );
            if ($from || !$lifted) {
                $queue($released ? array_keys($from) : [], [], $apart);
            }
            foreach ($lifted as $roundids => $people) {
                $queue(array_map('intval', explode(',', $roundids)), $people);
            }
        } else if ($released) {
            $notified = self::notify($contribution, $context, array_keys($from), [], $apart);
            foreach ($lifted as $roundids => $people) {
                $notified += self::notify($contribution, $context, array_map('intval', explode(',', $roundids)), $people);
            }
        }
        // The completion states follow a release and its withdrawal.
        \mod_contribution\local\completion_rules::queue($contribution);
        return (object)['rounds' => array_keys($from), 'notified' => $notified, 'gradebook' => $pushed,
            'deferred' => $deferred, 'people' => $people,
            'held' => array_map('array_values', $held), 'freed' => array_map('array_values', $freed)];
    }

    /**
     * Tells the people whose results were released (message provider "released"): once each, with a link to their
     * results.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int[] $roundids The rounds released.
     * @param int[] $only Only these people, or none for everyone.
     * @param int[] $except People told apart, so not here.
     * @return int How many people were told.
     */
    public static function notify(
        stdClass $contribution,
        context_module $context,
        array $roundids,
        array $only = [],
        array $except = []
    ): int {
        global $DB;
        if (!$roundids) {
            return 0;
        }
        [$insql, $params] = $DB->get_in_or_equal($roundids, SQL_PARAMS_NAMED);
        $params['c'] = $contribution->id;
        $userids = $DB->get_fieldset_select(
            'contribution_result',
            'DISTINCT userid',
            "contributionid = :c AND criterionid = 0 AND roundid $insql AND state IN (:released, :adjudicated)",
            $params + ['released' => result_store::RELEASED, 'adjudicated' => result_store::ADJUDICATED]
        );
        $userids = array_diff($only ? array_intersect($userids, $only) : $userids, $except);
        if (!$userids) {
            return 0;
        }
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $users = $DB->get_records_select('user', "id $uin AND deleted = 0 AND suspended = 0", $uparams);
        $names = $DB->get_records_list('contribution_round', 'id', $roundids, 'sortorder, id', 'id, name');
        $url = (new moodle_url('/mod/contribution/results.php', ['id' => $context->instanceid]))->out(false);
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $sent = 0;
        foreach ($users as $user) {
            // Only people whose link opens their results: a suspended enrolment, a hidden activity or an unmet
            // restriction leaves them out.
            if (
                !has_capability('mod/contribution:viewownresults', $context, $user)
                    || !\mod_contribution\local\features::can('results', $contribution, $cm, $context, (int)$user->id)
            ) {
                continue;
            }
            // Written in the recipient's language, with the names as they read them.
            $message = recipient::compose($user, function () use ($contribution, $context, $names, $url, $user): message {
                $rounds = implode(', ', array_map(fn($r) => format_string($r->name, true, ['context' => $context]), $names));
                $a = (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
                    'rounds' => $rounds, 'url' => $url];
                $message = new message();
                $message->component = 'mod_contribution';
                $message->name = 'released';
                $message->userfrom = \core_user::get_noreply_user();
                $message->userto = $user;
                $message->subject = get_string('released_subject', 'mod_contribution', $a);
                $message->fullmessage = get_string('released_body', 'mod_contribution', $a);
                $message->fullmessageformat = FORMAT_PLAIN;
                $message->fullmessagehtml = get_string('released_html', 'mod_contribution', $a);
                $message->smallmessage = get_string('released_small', 'mod_contribution', $a);
                $message->notification = 1;
                $message->contexturl = $url;
                $message->contexturlname = get_string('released_link', 'mod_contribution');
                $message->courseid = (int)$contribution->course;
                return $message;
            });
            if (message_send($message)) {
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * Releases what the final release date asks, once it has passed (the scheduled task release_rounds): with one final
     * release, the activity's results when nothing refuses it (every enabled round finished), otherwise the teachers
     * who release are told once why it could not be done; round by round, every closed round.
     *
     * @param int|null $now The time.
     * @return stdClass {released: rounds released, refused: activities whose teachers were told why not, unreviewed:
     *     activities whose teachers were told of flagged results not reviewed, unmoderated: activities whose teachers were
     *     told of comments with marked words nobody looked at, failed: activities whose release failed and was written to
     *     the task's output}
     */
    public static function release_at_final_date(?int $now = null): stdClass {
        global $DB;
        $now = $now ?? time();
        $out = (object)['released' => 0, 'refused' => 0, 'unreviewed' => 0, 'unmoderated' => 0, 'failed' => 0];
        $outer = \mod_contribution\local\task_failure::outer();
        $activities = $DB->get_records_sql(
            "SELECT c.*
               FROM {contribution} c
              WHERE c.hardreleasedate > 0 AND c.hardreleasedate <= :now
                    AND EXISTS (SELECT 1 FROM {contribution_round} r
                                 WHERE r.contributionid = c.id AND r.enabled = 1 AND r.status IN ('closed', 'review'))",
            ['now' => $now]
        );
        foreach ($activities as $contribution) {
            $releasedids = [];
            $held = [];
            try {
                $context = round_manager::get_context($contribution);
                // The flagged results not reviewed, as they stand before the release.
                $unreviewed = \mod_contribution\local\review\flags::unreviewed($contribution);
                if ($contribution->releasemode === activity_settings::RELEASE_FINAL) {
                    $reason = self::final_refusal($contribution);
                    if ($reason === null) {
                        $done = self::release_final($contribution, $context, 0);
                        $releasedids = array_map('intval', $done->rounds);
                        $held = $done->held;
                    } else if ($reason === 'err_release_notfinished' && empty($contribution->releasenotice)) {
                        $out->refused += self::tell_refused($contribution, $context, $reason) ? 1 : 0;
                    }
                } else {
                    foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
                        // A round released already is a teacher's to release again (teams held back).
                        if (
                            $round->status !== lifecycle::RELEASED
                                && self::round_refusal($contribution, $round) === null
                        ) {
                            $done = self::release_round($contribution, $round, $context, 0);
                            $releasedids[] = (int)$round->id;
                            $held += $done->held;
                        }
                    }
                }
                $released = count($releasedids);
                $out->released += $released;
                if ($released && $unreviewed) {
                    $out->unreviewed += self::tell_unreviewed($contribution, $context, $unreviewed) ? 1 : 0;
                }
            } catch (refused $e) {
                // Another change holds the activity: the next run releases it.
                continue;
            } catch (\Throwable $e) {
                // One activity's failure never stops the others' release.
                \mod_contribution\local\task_failure::report($e, (int)$contribution->id, 0, $outer);
                $out->failed++;
                continue;
            }
            self::tell_held($contribution, $context, $held);
            if ($releasedids) {
                // The comments with marked words nobody looked at, of the rounds just released.
                $out->unmoderated += self::tell_unmoderated($contribution, $context, $releasedids) ? 1 : 0;
            }
        }
        return $out;
    }

    /**
     * Tells the teachers who release an activity's results (mod/contribution:release, seeing every group) that its
     * final release date has passed but the results could not be released, once (contribution.releasenotice; a new
     * final release date clears it).
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param string $reason Why (an error string identifier).
     * @return bool Whether anyone was told.
     */
    protected static function tell_refused(stdClass $contribution, context_module $context, string $reason): bool {
        global $DB;
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $url = (new moodle_url('/mod/contribution/results.php', ['id' => $cm->id]))->out(false);
        $a = fn(stdClass $to) => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'date' => recipient::date((int)$contribution->hardreleasedate, $to),
            'reason' => get_string($reason, 'mod_contribution'), 'url' => $url];
        $sent = self::tell_teachers($contribution, $context, $cm, 'releasewaiting', $a, 'results');
        $DB->set_field('contribution', 'releasenotice', time(), ['id' => $contribution->id]);
        return $sent > 0;
    }

    /**
     * Tells the teachers who release that a scheduled release held back the teams with an undecided high flag on level
     * ratings, naming the teams: nobody saw a confirmation, and nothing releases them until a teacher decides the flags
     * and releases again.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param array $held roundid => group ids held back.
     * @return bool Whether anyone was told.
     */
    protected static function tell_held(stdClass $contribution, context_module $context, array $held): bool {
        if (!$held) {
            return false;
        }
        try {
            $groups = array_unique(array_merge(...array_values($held)));
            $names = hold::waiting_names($groups, array_keys(hold::rows((int)$contribution->id)), $context);
            $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
            $url = (new moodle_url('/mod/contribution/flags.php', ['id' => $cm->id, 'status' => 'open']))->out(false);
            $a = fn(stdClass $to) => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
                'count' => count($groups), 'teams' => implode(', ', $names), 'url' => $url];
            $keys = ['subject' => 'held_notice_subject', 'link' => 'held_notice_link',
                'body' => 'held_notice_body' . (count($groups) === 1 ? '_one' : '')];
            return self::tell_teachers($contribution, $context, $cm, 'releasewaiting', $a, 'flags', $keys) > 0;
        } catch (\Throwable $e) {
            mtrace('Contribution ' . $contribution->id . ': the notice of the teams held back failed (the release itself is'
                . ' done): ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Tells the teachers who release that the final release date released results flagged for a review that nobody
     * reviewed, naming the people; they can still review and change them until they are adjudicated.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param stdClass[] $unreviewed userid => {userid}, from local\review\flags:unreviewed().
     * @return bool Whether anyone was told.
     */
    protected static function tell_unreviewed(stdClass $contribution, context_module $context, array $unreviewed): bool {
        global $DB;
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $users = $DB->get_records_list('user', 'id', array_keys($unreviewed), '', 'id, ' . implode(
            ', ',
            \core_user\fields::get_name_fields()
        ));
        $names = [];
        foreach (array_keys($unreviewed) as $userid) {
            if (isset($users[$userid])) {
                $names[] = fullname($users[$userid]);
            }
        }
        $url = (new moodle_url('/mod/contribution/review.php', ['id' => $cm->id]))->out(false);
        $a = fn(stdClass $to) => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
            'date' => recipient::date((int)$contribution->hardreleasedate, $to), 'count' => count($names),
            'names' => implode(', ', $names), 'url' => $url];
        return self::tell_teachers($contribution, $context, $cm, 'finalreleased', $a, 'review') > 0;
    }

    /**
     * Tells the teachers who release that the final release date showed comments with marked words that nobody approved
     * or withheld, with a link to those comments in the moderation queue; they can still withhold them.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int[] $roundids The rounds just released.
     * @return bool Whether anyone was told.
     */
    protected static function tell_unmoderated(stdClass $contribution, context_module $context, array $roundids): bool {
        try {
            $count = count(\mod_contribution\local\moderation\queue::marked_waiting($contribution, null, $roundids));
            if (!$count) {
                return false;
            }
            $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
            $url = new moodle_url('/mod/contribution/moderation.php', ['id' => $cm->id,
                'state' => \mod_contribution\local\moderation\queue::TOLOOK]);
            $a = fn(stdClass $to) => (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
                'date' => recipient::date((int)$contribution->hardreleasedate, $to), 'count' => $count,
                'url' => $url->out(false)];
            $keys = ['subject' => 'moderation_finalreleased_subject', 'link' => 'moderation_finalreleased_link',
                'body' => 'moderation_finalreleased_body' . ($count === 1 ? '_one' : '')];
            return self::tell_teachers($contribution, $context, $cm, 'finalreleased', $a, 'moderation', $keys) > 0;
        } catch (\Throwable $e) {
            mtrace('Contribution ' . $contribution->id . ': the notice of the comments nobody looked at failed (the release'
                . ' itself is done): ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Sends a notice about the final release date to the teachers who release an activity's results
     * (mod/contribution:release, seeing every group, reaching the activity and the page the notice links to).
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param \stdClass|\cm_info $cm The course module.
     * @param string $provider The message provider: releasewaiting or finalreleased.
     * @param callable $values Gives the strings' values, with url, for one teacher (called with the teacher).
     * @param string $feature The feature the link opens (local\features).
     * @param string[] $keys The strings of the notice: subject, body and link; each left out is the provider's own
     *     (<provider>_subject, _body, _link).
     * @return int How many were told.
     */
    protected static function tell_teachers(
        stdClass $contribution,
        context_module $context,
        $cm,
        string $provider,
        callable $values,
        string $feature,
        array $keys = []
    ): int {
        $keys += ['subject' => $provider . '_subject', 'body' => $provider . '_body', 'link' => $provider . '_link'];
        $sent = 0;
        foreach (get_enrolled_users($context, 'mod/contribution:release', 0, 'u.*', null, 0, 0, true) as $teacher) {
            if (
                !empty($teacher->suspended)
                    || !\mod_contribution\local\group_access::sees_all($cm, (int)$teacher->id)
                    || !\mod_contribution\local\features::can($feature, $contribution, $cm, $context, (int)$teacher->id)
            ) {
                continue;
            }
            $message = recipient::compose($teacher, function () use ($contribution, $provider, $values, $keys, $teacher): message {
                $a = $values($teacher);
                $message = new message();
                $message->component = 'mod_contribution';
                $message->name = $provider;
                $message->userfrom = \core_user::get_noreply_user();
                $message->userto = $teacher;
                $message->subject = get_string($keys['subject'], 'mod_contribution', $a);
                $message->fullmessage = get_string($keys['body'], 'mod_contribution', $a);
                $message->fullmessageformat = FORMAT_PLAIN;
                $message->fullmessagehtml = text_to_html($message->fullmessage, false, false, true);
                $message->smallmessage = $message->subject;
                $message->notification = 1;
                $message->contexturl = $a->url;
                $message->contexturlname = get_string($keys['link'], 'mod_contribution');
                $message->courseid = (int)$contribution->course;
                return $message;
            });
            $sent += message_send($message) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * Releases the rounds whose release date has come (results released round by round; the scheduled task
     * release_rounds).
     *
     * @param int|null $now The time.
     * @return stdClass {released: rounds released, failed: rounds whose release failed}
     */
    public static function release_due(?int $now = null): stdClass {
        global $DB;
        $now = $now ?? time();
        $sql = "SELECT r.*
                  FROM {contribution_round} r
                  JOIN {contribution} c ON c.id = r.contributionid
                 WHERE c.releasemode = :mode AND r.enabled = 1 AND r.timerelease > 0 AND r.timerelease <= :now
                       AND r.status IN ('closed', 'review')";
        $out = (object)['released' => 0, 'failed' => 0];
        $outer = \mod_contribution\local\task_failure::outer();
        foreach ($DB->get_records_sql($sql, ['mode' => activity_settings::RELEASE_PERROUND, 'now' => $now]) as $round) {
            try {
                $contribution = $DB->get_record('contribution', ['id' => $round->contributionid], '*', MUST_EXIST);
                $context = round_manager::get_context($contribution);
                $done = self::release_round($contribution, $round, $context, 0);
                $out->released++;
                self::tell_held($contribution, $context, $done->held);
            } catch (refused $e) {
                // Another change holds the activity: the next run releases it.
                continue;
            } catch (\Throwable $e) {
                \mod_contribution\local\task_failure::report($e, (int)$round->contributionid, (int)$round->id, $outer);
                $out->failed++;
            }
        }
        return $out;
    }
}
