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

namespace mod_contribution\local;

use context_module;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\preview_store;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\snapshot;
use mod_contribution\local\rules\membership;
use mod_contribution\local\rules\warning;
use stdClass;

/**
 * Status chips and the next step, for a round and for the activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status {
    /** @var string Manages rounds (mod/contribution:managerounds). */
    const ROLE_MANAGER = 'manager';
    /** @var string Sees rounds and allocations (mod/contribution:viewreports). */
    const ROLE_VIEWER = 'viewer';
    /** @var string Takes part (mod/contribution:rate). */
    const ROLE_PARTICIPANT = 'participant';
    /** @var string None of these. */
    const ROLE_NONE = 'none';

    /** @var string[] Chip style of each round state. */
    const STATE_STYLES = [
        lifecycle::DRAFT => 'secondary',
        lifecycle::SCHEDULED => 'info',
        lifecycle::OPEN => 'success',
        lifecycle::CLOSED => 'dark',
        lifecycle::REVIEW => 'warning',
        lifecycle::RELEASED => 'primary',
    ];

    /**
     * How a user takes part in the activity.
     *
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return string One of the ROLE_ constants.
     */
    public static function role(context_module $context, int $userid): string {
        if (has_capability('mod/contribution:managerounds', $context, $userid)) {
            return self::ROLE_MANAGER;
        }
        if (has_capability('mod/contribution:viewreports', $context, $userid)) {
            return self::ROLE_VIEWER;
        }
        if (has_capability('mod/contribution:rate', $context, $userid)) {
            return self::ROLE_PARTICIPANT;
        }
        return self::ROLE_NONE;
    }

    /**
     * A chip.
     *
     * @param string $key What it shows: state, allocation, checks, rounds, open.
     * @param string $value The value, e.g. "open".
     * @param string $label The text.
     * @param string $style A Bootstrap colour name: success, info, warning, danger, secondary, dark, primary.
     * @return stdClass {key, value, label, style}
     */
    protected static function chip(string $key, string $value, string $label, string $style): stdClass {
        return (object)['key' => $key, 'value' => $value, 'label' => $label, 'style' => $style];
    }

    /**
     * A next step.
     *
     * @param string $key Which step.
     * @param string|null $action The action that takes it (settings, rounds, edit, preview, open, close, changes), or
     *     null when there is nothing to press.
     * @param mixed $a Values for the string next_<key>.
     * @param int $roundid The round, 0 for the activity.
     * @param string $roundname The round's name as plain text (templates escape it), '' for the activity.
     * @return stdClass {key, text, action, roundid, roundname}
     */
    protected static function next(string $key, ?string $action, $a = null, int $roundid = 0, string $roundname = ''): stdClass {
        return (object)['key' => $key, 'text' => get_string('next_' . $key, 'mod_contribution', $a), 'action' => $action,
            'roundid' => $roundid, 'roundname' => $roundname];
    }

    /**
     * A counted text, with its own string for one ("1 check to resolve", not "1 checks").
     *
     * @param string $key The string for more than one; $key.
     * @param int $count The count.
     * @return string
     */
    protected static function counted(string $key, int $count): string {
        return get_string($key . ($count === 1 ? '_one' : ''), 'mod_contribution', $count);
    }

    /** @var stdClass[] Statuses worked out in this request, by round, its state and change time, and user. */
    protected static $cache = [];

    /**
     * Forgets the statuses worked out in this request (after a change, and in tests).
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$cache = [];
    }

    /**
     * The chips and next step of a round, for a user.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $userid The user who looks.
     * @param int|null $now The time (now by default).
     * @param \cm_info|stdClass|null $cm The course module, when the caller has it.
     * @return stdClass {roundid, role, chips: stdClass[], next: stdClass|null, blocking, changes}
     */
    public static function round(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid,
        ?int $now = null,
        $cm = null
    ): stdClass {
        $now = $now ?? time();
        // The status is worked out once per request: pages show it in several places.
        $cachekey = implode(':', [$round->id, $round->status, $round->timemodified, $round->snapshotack, $userid,
            intdiv($now, MINSECS)]);
        if (isset(self::$cache[$cachekey])) {
            return self::$cache[$cachekey];
        }
        $out = self::work_out($contribution, $round, $context, $userid, $now, $cm);
        self::$cache[$cachekey] = $out;
        return $out;
    }

    /**
     * Works out the chips and next step of a round (see round()).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $userid The user who looks.
     * @param int $now The time.
     * @param \cm_info|stdClass|null $cm The course module, or null.
     * @return stdClass
     */
    protected static function work_out(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid,
        int $now,
        $cm
    ): stdClass {
        $role = self::role($context, $userid);
        $state = (string)$round->status;
        // Released to others while this student's team is held back: to them the round is still closed.
        $held = $state === lifecycle::RELEASED && in_array($role, [self::ROLE_PARTICIPANT, self::ROLE_NONE], true)
            && isset(calculation\hold::of($contribution, $userid)[(int)$round->id]);
        $state = $held ? lifecycle::CLOSED : $state;
        $out = (object)['roundid' => (int)$round->id, 'role' => $role, 'chips' => [], 'next' => null, 'blocking' => 0,
            'changes' => 0];
        $out->chips[] = self::chip(
            'state',
            $state,
            get_string('chip_state_' . $state, 'mod_contribution'),
            self::STATE_STYLES[$state] ?? 'secondary'
        );

        if ($role === self::ROLE_PARTICIPANT || $role === self::ROLE_NONE) {
            $submission = self::participant_submission($round, $userid);
            if ($submission !== null && lifecycle::is_locked($round)) {
                $out->chips[] = self::chip(
                    'submission',
                    $submission,
                    get_string('submission_' . $submission, 'mod_contribution'),
                    self::SUBMISSION_STYLES[$submission] ?? 'secondary'
                );
            }
            $out->next = self::participant_next($round, $userid, $now, $context, $submission);
            if ($held && $out->next && $out->next->action !== 'rate') {
                $out->next = self::next('heldresults', null, null, (int)$round->id, self::plain_name($round, $context));
            }
            return $out;
        }

        // Staff: the allocation and the checks.
        $locked = lifecycle::is_locked($round);
        $warnings = [];
        if ($locked) {
            $changes = snapshot::changes($contribution, $round, $context);
            $pending = snapshot::needs_attention($round, $changes);
            // A teacher limited to their own groups is asked to answer only the changes in their groups.
            $cmrecord = $cm ?? get_coursemodule_from_id('contribution', $context->instanceid, 0, false, MUST_EXIST);
            $allowed = group_access::allowed_groups($cmrecord, $userid);
            if ($allowed !== null) {
                $changes = array_filter($changes, fn($c) => in_array((int)$c->fromgroup, $allowed, true)
                    || in_array((int)$c->togroup, $allowed, true));
                $pending = $pending && $changes;
            }
            $out->changes = $pending ? count($changes) : 0;
            $out->chips[] = $pending
                ? self::chip(
                    'allocation',
                    'changes',
                    self::counted('chip_allocation_changes', count($changes)),
                    'warning'
                )
                : self::chip('allocation', 'allocated', get_string('chip_allocation_allocated', 'mod_contribution'), 'success');
            [$done, $raters, $excused] = self::submitted_counts($round);
            $out->chips[] = self::chip(
                'submitted',
                (string)$done,
                get_string('chip_submitted' . ($excused ? '_excused' : ''), 'mod_contribution', (object)['done' => $done,
                    'raters' => $raters, 'excused' => $excused]),
                $raters && $done + $excused >= $raters ? 'success' : 'secondary'
            );
        } else {
            // The stored preview: the allocator runs again only when the rules or the teams changed.
            $warnings = preview_store::get($contribution, $round, $context)->warnings;
            $out->blocking = count(array_filter($warnings, fn(warning $w) => $w->is_blocking()));
            $out->chips[] = self::chip('allocation', 'none', get_string('chip_allocation_none', 'mod_contribution'), 'secondary');
            $out->chips[] = $out->blocking
                ? self::chip(
                    'checks',
                    (string)$out->blocking,
                    self::counted('chip_checks', $out->blocking),
                    'danger'
                )
                : self::chip('checks', '0', get_string('chip_checks_none', 'mod_contribution'), 'success');
        }

        if ($role === self::ROLE_VIEWER) {
            // A finished round's flagged results to review, then its results; while it is open its progress, with
            // "Remind pending now"; before, its allocation.
            $finished = \mod_contribution\local\calculation\engine::finished($round);
            $name = self::plain_name($round, $context);
            $cmrecord = $cm ?? get_coursemodule_from_id('contribution', $context->instanceid, 0, false, MUST_EXIST);
            $review = $finished && $round->status !== lifecycle::RELEASED
                ? (self::review_step($contribution, $cmrecord, $context, $userid, (int)$round->id, $name)
                    ?? self::moderation_step($contribution, $cmrecord, $context, $userid, (int)$round->id, $name)
                    ?? self::flags_step($contribution, $cmrecord, $context, $userid, $round, $name)) : null;
            if ($review) {
                $out->next = $review;
            } else if ($round->status === lifecycle::OPEN) {
                $out->next = self::next('progress', 'progress', userdate(
                    (int)$round->timedue,
                    get_string('strftimedatetimeshort', 'langconfig')
                ), (int)$round->id, $name);
            } else {
                $out->next = self::next(
                    $finished ? 'viewresults' : ($locked ? 'viewallocation' : 'preview'),
                    $finished ? 'results' : 'preview',
                    null,
                    (int)$round->id,
                    $name
                );
            }
            return $out;
        }
        $out->next = self::manager_next($contribution, $round, $context, $userid, $warnings, $out, $now, $cm);
        return $out;
    }

    /**
     * The next step for someone who manages rounds.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @param warning[] $warnings The preview's findings (before opening).
     * @param stdClass $status The status so far (blocking, changes).
     * @param int $now The time.
     * @param \cm_info|stdClass|null $cm The course module, or null to look it up.
     * @return stdClass
     */
    protected static function manager_next(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        int $userid,
        array $warnings,
        stdClass $status,
        int $now,
        $cm = null
    ): stdClass {
        $id = (int)$round->id;
        $state = (string)$round->status;
        $cm = $cm ?? get_coursemodule_from_id('contribution', $context->instanceid, 0, false, MUST_EXIST);
        $seesall = group_access::sees_all($cm, $userid);
        $name = self::plain_name($round, $context);
        $next = fn(string $key, ?string $action, $a = null) => self::next($key, $action, $a, $id, $name);
        if (!lifecycle::is_locked($round) && !membership::grouping_of($contribution, $round)) {
            // Core's settings page only for someone who may edit the activity.
            return $next('choosegrouping', self::can_edit_settings($context, $userid) ? 'settings' : null);
        }
        if ($state === lifecycle::DRAFT) {
            if (empty($round->enabled)) {
                return $next('enable', 'edit');
            }
            $addspairs = array_filter(round_manager::get_rules($id), fn($rule) => $rule->adds_pairs());
            return $next($addspairs ? 'completedates' : 'addrules', 'edit');
        }
        if ($state === lifecycle::SCHEDULED) {
            if ($status->blocking) {
                return $next('resolvechecks' . ($status->blocking === 1 ? '_one' : ''), 'preview', $status->blocking);
            }
            if (!$seesall) {
                return $next('preview', 'preview');
            }
            if ((int)$round->timecutoff <= $now) {
                // A round cannot open after its cut-off: its dates come first.
                return $next('pastcutoff', 'edit');
            }
            if (lifecycle::hidden_from_students($contribution)) {
                // The task leaves the round planned while students cannot reach the activity; the activity's settings,
                // where it is shown, only for someone who may edit them (as choosegrouping).
                return $next('hiddenactivity', self::can_edit_settings($context, $userid) ? 'settings' : null);
            }
            // Warnings do not block: opening stays the next step, with their count.
            $count = count($warnings);
            return $count ? $next('openwarnings' . ($count === 1 ? '_one' : ''), 'open', $count) : $next('open', 'open');
        }
        if ($state === lifecycle::OPEN) {
            if ($status->changes) {
                return $next('answerchanges' . ($status->changes === 1 ? '_one' : ''), 'changes', $status->changes);
            }
            if ($now >= (int)$round->timedue) {
                // After the due date: a teacher limited to their own groups cannot close the round.
                return $seesall ? $next('close', 'close') : $next('pastdue', null);
            }
            // While rating runs: its progress, person by person, and "Remind pending now".
            return $next('progress', 'progress', userdate((int)$round->timedue, get_string('strftimedatetimeshort', 'langconfig')));
        }
        // Closed or released: release the results when it is this round's turn, else look at them.
        $canrelease = features::can_release($cm, $context, $userid);
        if ($state === lifecycle::RELEASED) {
            // Teams held back: the ones decided since are released next, the others wait for a decision.
            $teams = calculation\hold::teams($contribution, $id);
            $allowed = group_access::allowed_groups($cm, $userid);
            $teams->waiting = $allowed === null ? $teams->waiting
                : calculation\hold::decidable($contribution, $id, $teams->waiting, $allowed);
            if ($teams->ready && $canrelease) {
                $action = $contribution->releasemode === activity_settings::RELEASE_FINAL ? 'releasefinal' : 'release';
                return $next('releaseheld' . (count($teams->ready) === 1 ? '_one' : ''), $action, count($teams->ready));
            }
            if ($teams->waiting && features::can('flags', $contribution, $cm, $context, $userid)) {
                return $next('decideheld' . (count($teams->waiting) === 1 ? '_one' : ''), 'flags', count($teams->waiting));
            }
            return $next('released', 'results');
        }
        // Flagged results come first: reviewed, then released.
        if ($review = self::review_step($contribution, $cm, $context, $userid, $id, $name)) {
            return $review;
        }
        // Then the comments with marked words nobody looked at; release is never blocked by them either.
        if ($moderate = self::moderation_step($contribution, $cm, $context, $userid, $id, $name)) {
            return $moderate;
        }
        // Then the round's open integrity flags in the viewer's groups (integrity-flags-8); never blocking.
        if ($flags = self::flags_step($contribution, $cm, $context, $userid, $round, $name)) {
            return $flags;
        }
        // Then the team grades still to type, for who types them.
        if ($teamgrades = self::teamgrades_step($contribution, $cm, $context, $userid, $id, $name)) {
            return $teamgrades;
        }
        if ($canrelease && \mod_contribution\local\calculation\release::round_refusal($contribution, $round) === null) {
            return $next('release', 'release');
        }
        if ($canrelease && \mod_contribution\local\calculation\release::final_refusal($contribution) === null) {
            return $next('releasefinal', 'releasefinal');
        }
        return $next('viewresults', 'results');
    }

    /**
     * The step "Review N flagged results": for someone who reaches the review list, when results they may act on (their
     * own groups' people, when limited to them) are flagged and not reviewed yet; null when there are none.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The viewer.
     * @param int $roundid The round the step is shown for.
     * @param string $name The round's name.
     * @return stdClass|null
     */
    protected static function review_step(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        int $roundid,
        string $name
    ): ?stdClass {
        if (!features::can('review', $contribution, $cm, $context, $userid)) {
            return null;
        }
        $count = count(\mod_contribution\local\review\flags::unreviewed($contribution, group_access::allowed_groups($cm, $userid)));
        return $count ? self::next('reviewflagged' . ($count === 1 ? '_one' : ''), 'review', $count, $roundid, $name) : null;
    }

    /**
     * The step "Look at N comments with marked words": for someone who reaches the moderation, when comments about the
     * people they may see carry marked words and nobody approved or withheld them; null when there are none.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The viewer.
     * @param int $roundid The round the step is shown for.
     * @param string $name The round's name.
     * @return stdClass|null
     */
    protected static function moderation_step(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        int $roundid,
        string $name
    ): ?stdClass {
        if (!features::can('moderation', $contribution, $cm, $context, $userid)) {
            return null;
        }
        $count = count(\mod_contribution\local\moderation\queue::marked_waiting(
            $contribution,
            group_access::allowed_groups($cm, $userid)
        ));
        return $count ? self::next('moderation' . ($count === 1 ? '_one' : ''), 'moderation', $count, $roundid, $name) : null;
    }

    /**
     * The step "Look at N integrity flags" (integrity-flags-8): for someone who reaches the flags, when the round has
     * open flags about the teams they see; null when it has none.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The viewer.
     * @param stdClass $round The round the step is shown for.
     * @param string $name The round's name.
     * @return stdClass|null
     */
    protected static function flags_step(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        stdClass $round,
        string $name
    ): ?stdClass {
        if (!\mod_contribution\local\calculation\engine::finished($round)) {
            return null;
        }
        if (!features::can('flags', $contribution, $cm, $context, $userid)) {
            return null;
        }
        $count = \mod_contribution\local\integrity\flag_store::open_count(
            $contribution,
            group_access::allowed_groups($cm, $userid),
            (int)$round->id
        );
        return $count ? self::next('flags' . ($count === 1 ? '_one' : ''), 'flags', $count, (int)$round->id, $name) : null;
    }

    /**
     * The step "Enter the grades of N teams" (a route to enter marks): for someone who types the team grades of the
     * activity, when teams with a result have no grade yet; null otherwise.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The viewer.
     * @param int $roundid The round the step is shown for.
     * @param string $name The round's name.
     * @return stdClass|null
     */
    protected static function teamgrades_step(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $userid,
        int $roundid,
        string $name
    ): ?stdClass {
        global $DB;
        if (!features::can('teamgrades', $contribution, $cm, $context, $userid)) {
            return null;
        }
        $count = (int)$DB->count_records_sql(
            "SELECT COUNT(DISTINCT r.groupid)
               FROM {contribution_result} r
              WHERE r.contributionid = :c AND r.roundid = 0 AND r.criterionid = 0 AND r.groupid > 0
                    AND NOT EXISTS (SELECT 1 FROM {contribution_teamgrade} tg
                                     WHERE tg.contributionid = r.contributionid AND tg.groupid = r.groupid
                                           AND tg.grade IS NOT NULL)",
            ['c' => $contribution->id]
        );
        return $count ? self::next('teamgrades' . ($count === 1 ? '_one' : ''), 'teamgrades', $count, $roundid, $name) : null;
    }

    /**
     * Whether someone may open the activity's settings (core's activity editing page): moodle/course:manageactivities
     * in the activity.
     *
     * @param context_module $context The activity's context.
     * @param int $userid The user.
     * @return bool
     */
    public static function can_edit_settings(context_module $context, int $userid): bool {
        return has_capability('moodle/course:manageactivities', $context, $userid);
    }

    /**
     * A round's name as plain text for templates, which escape it themselves.
     *
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @return string
     */
    protected static function plain_name(stdClass $round, context_module $context): string {
        return format_string($round->name, true, ['context' => $context, 'escape' => false]);
    }

    /**
     * How many raters of an opened round have submitted, how many raters it has (those taking part from the start; late
     * joiners do not rate), and how many are excused without a submission: the one count of the round's chip and of the
     * rounds page.
     *
     * @param stdClass $round The round.
     * @return int[] [submitted, raters, excused]
     */
    public static function submitted_counts(stdClass $round): array {
        global $DB;
        $raters = $DB->count_records('contribution_snapshot', ['roundid' => $round->id, 'israter' => 1,
            'state' => round\snapshot::ACTIVE]);
        [$insql, $params] = $DB->get_in_or_equal(participation\status::SUBMITTEDLIKE);
        $done = $DB->count_records_select(
            'contribution_submission',
            "roundid = ? AND status $insql",
            array_merge([$round->id], $params)
        );
        $excused = $DB->count_records('contribution_submission', ['roundid' => $round->id,
            'status' => participation\status::EXCUSED]);
        return [$done, $raters, $excused];
    }

    /** @var string[] Chip style of each submission status of a rater. */
    const SUBMISSION_STYLES = [
        'notstarted' => 'secondary',
        'draft' => 'warning',
        'submitted' => 'success',
        'late' => 'info',
    ];

    /**
     * A participant's submission status in a round they rate in: notstarted, draft, submitted or late; null when they
     * rate nobody in it.
     *
     * @param stdClass $round The round.
     * @param int $userid The participant.
     * @return string|null
     */
    public static function participant_submission(stdClass $round, int $userid): ?string {
        global $DB;
        if (
            !lifecycle::is_locked($round)
                || !$DB->record_exists('contribution_allocation', ['roundid' => $round->id, 'raterid' => $userid])
        ) {
            return null;
        }
        $status = $DB->get_field('contribution_submission', 'status', ['roundid' => $round->id, 'raterid' => $userid]);
        return $status ?: rating\submission::NOTSTARTED;
    }

    /**
     * What a participant is expected to do in a round, or that nothing is: rate, finish a draft, or nothing more once
     * submitted (with the rating page to see or change the ratings while allowed).
     *
     * @param stdClass $round The round.
     * @param int $userid The participant.
     * @param int $now The time.
     * @param context_module $context The activity's context.
     * @param string|null $submission The participant's submission status, from participant_submission().
     * @return stdClass|null Null for a round participants do not see (a draft, or not in use).
     */
    protected static function participant_next(
        stdClass $round,
        int $userid,
        int $now,
        context_module $context,
        ?string $submission
    ): ?stdClass {
        global $DB, $USER;
        $id = (int)$round->id;
        $name = self::plain_name($round, $context);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        if (empty($round->enabled) || $round->status === lifecycle::DRAFT) {
            return null;
        }
        if ($round->status === lifecycle::SCHEDULED) {
            // The participant's own opening: an override may give them another one.
            $own = participation\dates::for_user($round, $userid);
            if ($round->opentrigger !== 'date' && !(int)$own->open) {
                return self::next('waitopen', null, get_string('opens_trigger', 'mod_contribution'), $id, $name);
            }
            $open = (int)$own->open ?: (int)$round->timeopen;
            // A date already passed: the round opens within minutes, or the teacher opens it.
            $key = $open <= $now ? 'waitopen_past' : 'waitopen';
            return self::next($key, null, userdate($open, $format), $id, $name);
        }
        // The participant's own dates and status: an override with a later cut-off keeps a closed round open for them;
        // one with a later opening keeps an open round closed until it comes.
        $info = $submission === null ? null : participation\status::for_user($round, $userid, $now);
        $dates = $info ? $info->dates : participation\dates::for_user($round, $userid);
        if ($submission !== null && participation\dates::opens_later($round, $dates, $now)) {
            return self::next('waitopen_own', null, userdate((int)$dates->open, $format), $id, $name);
        }
        $ratingopen = participation\dates::rating_open($round, $dates, $now);
        if (
            $ratingopen && $submission !== null && !rating\submission::is_submitted($submission)
                && $userid === (int)($USER->id ?? 0) && !participation\network::allows_dates($dates)
        ) {
            // The round's required network address: the person asking is outside it; no link.
            return self::next('networkonly', null, $name, $id, $name);
        }
        $stillrates = $ratingopen && $submission !== null && !rating\submission::is_submitted($submission);
        if (
            $round->status === lifecycle::RELEASED && !$stillrates
                && has_capability('mod/contribution:viewownresults', $context, $userid)
                && $DB->record_exists_select(
                    'contribution_result',
                    'roundid = :roundid AND userid = :userid AND criterionid = 0 AND state IN (:released, :adjudicated)',
                    ['roundid' => $id, 'userid' => $userid, 'released' => calculation\result_store::RELEASED,
                        'adjudicated' => calculation\result_store::ADJUDICATED]
                )
        ) {
            // The round's results are released (or adjudicated) and the participant has one; someone whose own extended
            // cut-off is still to come is first asked to rate.
            return self::next('seeresults', 'results', null, $id, $name);
        }
        if ($info && $info->status === participation\status::EXCUSED) {
            // An excused person is not asked, and may still rate while rating is open for them.
            return $ratingopen && $submission !== null ? self::next('excused_mayrate', 'rate', null, $id, $name)
                : self::next('excused', null, null, $id, $name);
        }
        if ($info && $info->blocked && !in_array($info->stored, participation\status::SUBMITTEDLIKE, true)) {
            $earlier = round_manager::get_rounds((int)$round->contributionid)[$info->blocked] ?? null;
            return self::next('blocked', null, $earlier ? self::plain_name($earlier, $context) : '', $id, $name);
        }
        if (!$ratingopen) {
            if ($info && $info->status === participation\status::MISSED) {
                return self::next('missed', null, null, $id, $name);
            }
            if ($submission !== null && rating\submission::is_submitted($submission)) {
                // Submitted, and the person's own cut-off has passed: nothing more to do, nothing to change.
                return self::next('submitted_done', null, null, $id, $name);
            }
            if ($round->status === lifecycle::OPEN && $submission !== null) {
                // The round is still open for others, but this person's own cut-off has passed.
                return self::next('cutoffpassed', null, null, $id, $name);
            }
            return self::next('roundclosed', null, null, $id, $name);
        }
        if ($submission === null) {
            return self::next('notrater', null, null, $id, $name);
        }
        $due = userdate((int)$dates->due, $format);
        if ($submission === participation\status::LOWQUALITY && $now <= (int)$dates->cutoff) {
            // The quality check failed: the participant may submit again before the cut-off.
            return self::next('lowquality', 'rate', userdate((int)$dates->cutoff, $format), $id, $name);
        }
        if (rating\submission::is_submitted($submission)) {
            $open = $round->editafter === 'untilcutoff' || ($round->editafter === 'untildue' && $now <= (int)$dates->due);
            return $open && $now <= (int)$dates->cutoff
                ? self::next('submitted_change', 'rate', null, $id, $name)
                : self::next('submitted', 'rate', null, $id, $name);
        }
        // Rating is open here, so the person's own cut-off is still to come (rating_open() is false after it).
        if ($submission === rating\submission::DRAFT) {
            return self::next('continue', 'rate', $due, $id, $name);
        }
        $count = $DB->count_records('contribution_allocation', ['roundid' => $id, 'raterid' => $userid]);
        // With an override the person's own due date is said to be theirs.
        $key = 'rate' . ((int)$dates->due !== (int)$round->timedue ? '_extended' : '') . ($count === 1 ? '_one' : '');
        return self::next($key, 'rate', (object)['count' => $count, 'due' => $due], $id, $name);
    }

    /**
     * The chips and next step of the whole activity, for a user: the rounds, how many are open, the checks to resolve,
     * and the first round whose next step needs an action (or the activity's own: add a round, choose a team grouping).
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid The user who looks.
     * @param int|null $now The time (now by default).
     * @param \cm_info|stdClass|null $cm The course module, when the caller has it.
     * @return stdClass {role, chips, next, rounds: stdClass[] (round statuses by round id)}
     */
    public static function activity(
        stdClass $contribution,
        context_module $context,
        int $userid,
        ?int $now = null,
        $cm = null
    ): stdClass {
        $role = self::role($context, $userid);
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $out = (object)['role' => $role, 'chips' => [], 'next' => null, 'rounds' => []];
        $open = 0;
        $blocking = 0;
        $changes = 0;
        foreach ($rounds as $round) {
            $status = self::round($contribution, $round, $context, $userid, $now, $cm);
            $out->rounds[(int)$round->id] = $status;
            $open += $round->status === lifecycle::OPEN ? 1 : 0;
            $blocking += $status->blocking;
            $changes += $status->changes;
        }

        if ($role === self::ROLE_MANAGER || $role === self::ROLE_VIEWER) {
            $out->chips[] = self::chip(
                'rounds',
                (string)count($rounds),
                self::counted('chip_rounds', count($rounds)),
                'secondary'
            );
            if ($open) {
                $out->chips[] = self::chip('open', (string)$open, get_string('chip_open', 'mod_contribution', $open), 'success');
            }
            if ($blocking) {
                $out->chips[] = self::chip(
                    'checks',
                    (string)$blocking,
                    self::counted('chip_checks', $blocking),
                    'danger'
                );
            }
            if ($changes) {
                $out->chips[] = self::chip(
                    'changes',
                    (string)$changes,
                    self::counted('chip_allocation_changes', $changes),
                    'warning'
                );
            }
        }

        if ($role === self::ROLE_MANAGER && !$rounds) {
            // Core's settings page only for someone who may edit the activity.
            $out->next = empty($contribution->teamgrouping)
                ? self::next('choosegrouping', self::can_edit_settings($context, $userid) ? 'settings' : null)
                : self::next('addround', 'rounds');
            return $out;
        }
        // Staff: the first round whose next step has an action.
        $priority = $role === self::ROLE_PARTICIPANT ? ['rate' => 0, 'rate_one' => 0, 'rate_extended' => 0,
            'rate_extended_one' => 0, 'continue' => 0, 'waitopen' => 2] : [];
        $best = null;
        if (
            $role === self::ROLE_PARTICIPANT && has_capability('mod/contribution:writestatement', $context, $userid)
            && rating\statement::refusal($contribution) === null && !rating\statement::get($contribution, $userid)
        ) {
            $best = [1, self::next('writestatement', 'statement')];
        }
        foreach ($rounds as $round) {
            $next = $out->rounds[(int)$round->id]->next;
            if (!$next || ($next->action === null && $role !== self::ROLE_PARTICIPANT)) {
                continue;
            }
            $rank = $priority[$next->key] ?? 3;
            if ($best === null || $rank < $best[0]) {
                $best = [$rank, $next];
            }
            if ($rank === 0 || $role !== self::ROLE_PARTICIPANT) {
                break;
            }
        }
        if ($best) {
            $out->next = clone $best[1];
            if ($best[1]->roundid) {
                $out->next->text = get_string('next_inround', 'mod_contribution', (object)['round' => $best[1]->roundname,
                    'next' => $best[1]->text]);
            }
            return $out;
        }
        if ($role !== self::ROLE_NONE) {
            $out->next = self::next($role === self::ROLE_PARTICIPANT ? 'nothing_participant' : 'nothing', null);
        }
        return $out;
    }

    /**
     * The chip of the team leads page: how many of the teams shown have no lead.
     *
     * @param int[] $teamids The teams shown.
     * @param array $leads Group id => user ids of its leads (as leads:get_leads() gives them).
     * @return stdClass A chip.
     */
    public static function leads(array $teamids, array $leads): stdClass {
        $without = count(array_filter($teamids, fn($id) => empty($leads[(int)$id])));
        if (!$without) {
            return self::chip('leads', '0', get_string('chip_leads_all', 'mod_contribution'), 'success');
        }
        return self::chip('leads', (string)$without, self::counted('chip_leads_missing', $without), 'warning');
    }
}
