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

namespace mod_contribution\local\rating;

use mod_contribution\event\submission_created;
use mod_contribution\event\submission_submitted;
use mod_contribution\event\submission_updated;
use mod_contribution\local\refused;
use mod_contribution\local\round\lifecycle;
use stdClass;

/**
 * A rater's submission in a round (Section 8.4): drafts, submitting, changing after submitting, and
 * what is stored with it. The one path every page, web service and command line goes through.
 *
 * - A draft keeps whatever the rater has given so far; it never counts. It is checked only for what
 *   can never be right (someone else's pair, a tie in an ordered list, a value out of range).
 * - Submitting checks everything (ranking_validator) and sets the status to submitted, or late after
 *   the rater's due date, with the minutes late. When submitting fails, the ratings are kept as a
 *   draft if they pass the draft check, so nothing typed is lost.
 * - After submitting, the round's "changes after submitting" rule decides: not at all, until the due
 *   date or until the cut-off. A change is a new submission, never a draft; a failed one leaves the
 *   earlier submission as it was. A re-submission keeps the first submission time for lateness, unless
 *   it is itself after the due date (docs/DECISIONS.md, M3-07).
 * - Each save stores whether the order shown was changed and adds the active seconds the page measured.
 *
 * The rater's due date and cut-off are their own (participation\dates: the round's, or an extension's); with
 * an extension they rate after the round has closed, until their own cut-off. A submission that failed the
 * quality check may be submitted again before the cut-off whatever "changes after submitting" says.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submission {
    /** @var string Pairs allocated, nothing saved yet. */
    const NOTSTARTED = 'notstarted';
    /** @var string Saved, not submitted. */
    const DRAFT = 'draft';
    /** @var string Submitted on or before the due date. */
    const SUBMITTED = 'submitted';
    /** @var string Submitted after the due date, before the cut-off. */
    const LATE = 'late';
    /** @var string Submitted, but the quality check failed and the round does more than flag it (M5). */
    const LOWQUALITY = 'lowquality';

    /** @var int The most active seconds one save can add. */
    const MAXACTIVE = 3600;

    /**
     * A rater's submission in a round, if any.
     *
     * @param int $roundid The round.
     * @param int $raterid The rater.
     * @return stdClass|null
     */
    public static function get(int $roundid, int $raterid): ?stdClass {
        global $DB;
        return $DB->get_record('contribution_submission', ['roundid' => $roundid, 'raterid' => $raterid]) ?: null;
    }

    /**
     * Whether a status counts as submitted.
     *
     * @param string $status The status.
     * @return bool
     */
    public static function is_submitted(string $status): bool {
        return in_array($status, [self::SUBMITTED, self::LATE, self::LOWQUALITY], true);
    }

    /**
     * Records that the rater opened their task in an open round: their submission row with the time of
     * the first view (the calibration panel is shown open on the first visit, Section 8.1).
     *
     * @param task $task The task.
     * @param int|null $now The time.
     * @return stdClass|null The submission, or null when the rater has nothing to rate or the round is not open.
     */
    public static function view(task $task, ?int $now = null): ?stdClass {
        global $DB;
        $now = $now ?? time();
        $submission = self::get((int)$task->round->id, $task->raterid);
        if ($submission || $task->is_empty() || $task->round->status !== lifecycle::OPEN) {
            return $submission;
        }
        $submission = (object)['roundid' => $task->round->id, 'raterid' => $task->raterid, 'status' => self::NOTSTARTED,
            'timefirstview' => $now, 'timemodified' => $now];
        $submission->id = $DB->insert_record('contribution_submission', $submission);
        return self::get((int)$task->round->id, $task->raterid);
    }

    /**
     * Why the rater cannot save now, or null when they can.
     *
     * @param task $task The task.
     * @param stdClass|null $submission The submission, if any.
     * @param int $now The time.
     * @return string|null An error string identifier.
     */
    public static function refusal(task $task, ?stdClass $submission, int $now): ?string {
        global $USER;
        $round = $task->round;
        $dates = $task->dates ?? \mod_contribution\local\participation\dates::for_user($round, $task->raterid);
        // A round still open whose cut-off has passed for the rater says so (rating_open() is false then too).
        if (
            $round->status === \mod_contribution\local\round\lifecycle::OPEN && !empty($round->enabled)
                && $now > (int)$dates->cutoff && !$task->is_empty()
        ) {
            return 'err_rate_cutoff';
        }
        // Open, or finished while the rater's own extended cut-off is still to come (Section 6.2).
        if (!\mod_contribution\local\participation\dates::rating_open($round, $dates, $now)) {
            return \mod_contribution\local\participation\dates::opens_later($round, $dates, $now) ? 'err_rate_opensown'
                : 'err_rate_notopen';
        }
        if ($task->is_empty()) {
            return 'err_rate_notrater';
        }
        // The round's required network address, for the rater saving from where they are (SPEC 22.9): the command line,
        // acting on a student's behalf under SPEC 21, is never restricted.
        if (
            $task->raterid === (int)($USER->id ?? 0)
                && !\mod_contribution\local\participation\network::allows_dates($dates)
        ) {
            return 'err_rate_network';
        }
        $stored = $submission ? (string)$submission->status : '';
        if ($stored === \mod_contribution\local\participation\status::LOWQUALITY) {
            // A submission that failed the quality check may be submitted again before the cut-off (Section 9.7).
            return null;
        }
        if (
            !self::is_submitted($stored) && $stored !== \mod_contribution\local\participation\status::EXCUSED
                && \mod_contribution\local\participation\dependencies::blocking_round($round, $task->raterid, $now)
        ) {
            return 'err_rate_blocked';
        }
        if ($submission && self::is_submitted($stored)) {
            if ($round->editafter === 'locked') {
                return 'err_rate_locked';
            }
            if ($round->editafter === 'untildue' && $now > (int)$dates->due) {
                return 'err_rate_lockeddue';
            }
        }
        return null;
    }

    /**
     * The values, marks and texts stored for a rater, in the shape ranking_validator takes.
     *
     * @param task $task The task.
     * @param stdClass|null $submission The submission.
     * @return array [values (criterionid => [row key => value]), notobserved (allocation ids), texts]
     */
    public static function load(task $task, ?stdClass $submission): array {
        global $DB;
        $values = [];
        $notobserved = [];
        $texts = [];
        if (!$submission) {
            return [$values, $notobserved, $texts];
        }
        $stored = $task->stored_rows();
        foreach ($DB->get_records('contribution_rating', ['submissionid' => $submission->id], 'id') as $rating) {
            $allocationid = (int)$rating->allocationid;
            if (!isset($stored[$allocationid])) {
                continue;
            }
            $key = $stored[$allocationid]->row->key;
            if ($rating->value !== null) {
                $values[(int)$rating->criterionid][$key] = (float)$rating->value == (int)$rating->value
                    ? (int)$rating->value : (float)$rating->value;
            }
            if ((int)$rating->criterionid === 0) {
                if (!empty($rating->notobserved)) {
                    $notobserved[] = $allocationid;
                }
                $feedback = json_decode((string)$rating->feedback, true);
                if ((string)$rating->justification !== '' || $feedback) {
                    $texts[$allocationid] = (object)['justification' => (string)$rating->justification,
                        'feedback' => is_array($feedback) ? $feedback : []];
                }
            }
        }
        return [$values, $notobserved, $texts];
    }

    /**
     * What a submission holds besides values, marks and texts (SPEC 23.3 to 23.5): the answers, the nominations, the
     * reasons for points that differ from the proposal and the lines confirming a level split.
     *
     * @param task $task The task.
     * @param stdClass|null $submission The submission.
     * @return extras
     */
    public static function load_extras(task $task, ?stdClass $submission): extras {
        global $DB;
        if (!$submission) {
            return new extras();
        }
        [$answers, $nominations] = evidence::load((int)$submission->id);
        $reasons = $DB->get_records_select_menu(
            'contribution_rating',
            'submissionid = :s AND criterionid = 0 AND proposalreason IS NOT NULL',
            ['s' => $submission->id],
            '',
            'allocationid, proposalreason'
        );
        $flat = json_decode((string)($submission->flatreason ?? ''), true);
        return new extras($answers, $nominations, $reasons, is_array($flat) ? $flat : []);
    }

    /**
     * Saves a rater's ratings as a draft, or submits them.
     *
     * @param task $task The rater's task.
     * @param array $values criterionid => [row key => value].
     * @param int[] $notobserved Allocation ids marked "couldn't observe".
     * @param array $texts allocationid => {justification, feedback: [prompt => text]}.
     * @param bool $submit True to submit.
     * @param int $activeseconds Seconds of activity on the page since its last save.
     * @param bool $auto True for the page's automatic draft saves (no event).
     * @param int|null $now The time.
     * @param extras|null $extras The evidence answers, nominations and reasons (SPEC 23.3 to 23.5); null keeps what is
     *     stored (a caller that does not send them).
     * @return stdClass {saved (bool), submitted (bool), status, errors (from ranking_validator), submission, quality (the
     *     quality check on a submission: {codes, failed, status}, or null)}
     * @throws refused When the rater cannot save now (round not open, cut-off passed, nothing to rate,
     *     changes not allowed after submitting, or a draft after submitting).
     */
    public static function save(
        task $task,
        array $values,
        array $notobserved,
        array $texts,
        bool $submit,
        int $activeseconds = 0,
        bool $auto = false,
        ?int $now = null,
        ?extras $extras = null
    ): stdClass {
        global $DB;
        $now = $now ?? time();
        $round = $task->round;
        $submission = self::get((int)$round->id, $task->raterid);
        if ($reason = self::refusal($task, $submission, $now)) {
            throw new refused($reason);
        }
        $wassubmitted = $submission && self::is_submitted((string)$submission->status);
        if ($wassubmitted && !$submit) {
            throw new refused('err_rate_resubmit');
        }
        $out = (object)['saved' => false, 'submitted' => false, 'status' => $submission->status ?? self::NOTSTARTED,
            'errors' => [], 'submission' => $submission, 'quality' => null];
        $extras = $extras ?? self::load_extras($task, $submission);

        $draftcheck = ranking_validator::check($task, $values, $notobserved, $texts, false, $extras);
        $errors = $submit ? ranking_validator::check($task, $values, $notobserved, $texts, true, $extras) : $draftcheck;
        if ($errors) {
            $out->errors = $errors;
            if (!$submit || $wassubmitted || $draftcheck) {
                return $out;
            }
            // Submitting failed: keep the ratings as a draft.
            $submit = false;
        }

        $transaction = $DB->start_delegated_transaction();
        $isnew = !$submission || $submission->status === self::NOTSTARTED;
        if (!$submission) {
            $submission = (object)['roundid' => $round->id, 'raterid' => $task->raterid, 'status' => self::NOTSTARTED,
                'timefirstview' => $now, 'timemodified' => $now];
            $submission->id = $DB->insert_record('contribution_submission', $submission);
            $submission = $DB->get_record('contribution_submission', ['id' => $submission->id]);
        }
        $skip = array_flip(array_map('intval', $notobserved));
        self::store_ratings($task, (int)$submission->id, $values, $skip, $texts, $extras);
        evidence::store((int)$submission->id, $task, $extras);

        $last = max((int)$submission->timemodified, (int)$submission->timefirstview);
        $allowed = max(0, min(self::MAXACTIVE, $now - $last + MINSECS));
        $update = (object)[
            'id' => $submission->id,
            'timemodified' => $now,
            'timestarted' => (int)$submission->timestarted ?: $now,
            'secondsactive' => (int)$submission->secondsactive + max(0, min($activeseconds, $allowed)),
            'orderchanged' => $task->method->order_changed($task->cards, self::without($values, $task, $skip)) ? 1 : 0,
            // The lines confirming a level split (SPEC 23.5, C3), for the cards that have one.
            'flatreason' => $extras->flatreasons ? json_encode($extras->flatreasons, JSON_UNESCAPED_UNICODE) : null,
        ];
        if ($submit) {
            // Lateness counts from the first submission, unless this one is itself after the due date; the due
            // date is the rater's own (an extension moves it, Section 9.1).
            $due = (int)($task->dates->due ?? $round->timedue);
            $first = $wassubmitted ? (int)$submission->timesubmitted : 0;
            $when = ($first && $now <= $due) ? $first : $now;
            $update->timesubmitted = $when;
            $update->lateminutes = $when > $due ? (int)ceil(($when - $due) / MINSECS) : 0;
            $update->status = $update->lateminutes ? self::LATE : self::SUBMITTED;
        } else {
            $update->status = self::DRAFT;
        }
        $DB->update_record('contribution_submission', $update);
        $transaction->allow_commit();
        $submission = $DB->get_record('contribution_submission', ['id' => $submission->id]);

        if ($isnew) {
            submission_created::create_from_submission($round, $task->context, $submission)->trigger();
        } else if (!$auto && (!$submit || $wassubmitted)) {
            submission_updated::create_from_submission($round, $task->context, $submission)->trigger();
        }
        if ($submit) {
            // The quality check runs on submit (Section 9.7): a failure may set the status to low quality.
            $quality = \mod_contribution\local\participation\quality::apply($round, $task->raterid);
            $submission = $DB->get_record('contribution_submission', ['id' => $submission->id]);
            $out->quality = $quality;
            submission_submitted::create_from_submission($round, $task->context, $submission)->trigger();
            if (\mod_contribution\local\calculation\engine::finished($round)) {
                // Rating with an extension after the round finished: the results and the checks follow (9.8, 11).
                \mod_contribution\task\calculate_activity::queue((int)$task->contribution->id);
                \mod_contribution\task\run_integrity_checks::queue((int)$round->id);
            }
            // The rule "submit every round" may now be met (Section 15.1).
            \mod_contribution\local\completion_rules::update_user($task->contribution, $task->raterid);
        }
        $out->saved = true;
        $out->submitted = $submit;
        $out->status = $submission->status;
        $out->submission = $submission;
        return $out;
    }

    /**
     * Values without the rows marked "couldn't observe".
     *
     * @param array $values criterionid => [row key => value].
     * @param task $task The task.
     * @param array $skip allocation id => true for the marked rows.
     * @return array
     */
    protected static function without(array $values, task $task, array $skip): array {
        $keys = [];
        foreach ($task->stored_rows() as $allocationid => $item) {
            if (isset($skip[$allocationid])) {
                $keys[$item->row->key] = true;
            }
        }
        foreach ($values as $criterionid => $list) {
            $values[$criterionid] = array_diff_key($list, $keys);
        }
        return $values;
    }

    /**
     * Writes the rating rows of a submission: per pair, the row of criterion 0 holds the "couldn't
     * observe" mark, the justification and the prompt answers (and the value of a method without
     * criteria); per pair and criterion, a row holds the value and the size of its list. Rows are
     * updated in place, so their ids stay; rows left with nothing are removed.
     *
     * @param task $task The task.
     * @param int $submissionid The submission.
     * @param array $values criterionid => [row key => value].
     * @param array $skip allocation id => true for the rows marked "couldn't observe".
     * @param array $texts allocationid => {justification, feedback}.
     * @param extras $extras The answers (for the proposal stored with each rating) and the reasons (SPEC 23.3).
     * @return void
     */
    protected static function store_ratings(
        task $task,
        int $submissionid,
        array $values,
        array $skip,
        array $texts,
        extras $extras
    ): void {
        global $DB;
        $values = self::without($values, $task, $skip);
        $wanted = [];
        foreach ($task->cards as $card) {
            $stored = \mod_contribution\rank\method_base::stored_keys($card);
            foreach ($task->criterion_ids() as $criterionid) {
                $list = array_intersect_key($values[$criterionid] ?? [], $stored);
                $outof = $task->method->outof($card, count($list));
                foreach ($list as $key => $value) {
                    $wanted[$stored[$key]->allocationid . ':' . $criterionid] = ['value' => $value, 'outof' => $outof];
                }
            }
            foreach ($stored as $row) {
                $text = (object)($texts[$row->allocationid] ?? []);
                $justification = trim((string)($text->justification ?? ''));
                // Only the prompts the round asks for are kept.
                $feedback = array_filter(
                    array_intersect_key((array)($text->feedback ?? []), array_flip($task->policy->prompts)),
                    fn($t) => trim((string)$t) !== ''
                );
                $hasall = isset($skip[$row->allocationid]) || $justification !== '' || $feedback;
                $key = $row->allocationid . ':0';
                if ($hasall || isset($wanted[$key])) {
                    $wanted[$key] = ($wanted[$key] ?? ['value' => null, 'outof' => 0]) + [
                        'notobserved' => isset($skip[$row->allocationid]) ? 1 : 0,
                        'justification' => $justification,
                        'feedback' => $feedback ? json_encode($feedback, JSON_UNESCAPED_UNICODE) : null,
                    ];
                }
            }
            // The split the answers propose, kept with each rating, and the rater's reason where they gave one (SPEC 23.3).
            foreach (split::proposal($task, $card, $extras->answers, $skip) as $allocationid => $points) {
                $key = $allocationid . ':0';
                $wanted[$key] = ['proposal' => $points, 'proposalreason' => $extras->reasons[$allocationid] ?? null]
                    + ($wanted[$key] ?? ['value' => null, 'outof' => 0]);
            }
        }
        $existing = [];
        foreach ($DB->get_records('contribution_rating', ['submissionid' => $submissionid]) as $rating) {
            $existing[$rating->allocationid . ':' . $rating->criterionid] = $rating;
        }
        foreach ($wanted as $key => $fields) {
            [$allocationid, $criterionid] = array_map('intval', explode(':', $key));
            $record = (object)($fields + [
                'submissionid' => $submissionid,
                'allocationid' => $allocationid,
                'criterionid' => $criterionid,
                'notobserved' => 0,
                'justification' => null,
                'justificationformat' => FORMAT_PLAIN,
                'feedback' => null,
                'proposal' => null,
                'proposalreason' => null,
            ]);
            if (isset($existing[$key])) {
                $record->id = $existing[$key]->id;
                $DB->update_record('contribution_rating', $record);
                unset($existing[$key]);
            } else {
                $DB->insert_record('contribution_rating', $record);
            }
        }
        foreach ($existing as $rating) {
            $DB->delete_records('contribution_rating', ['id' => $rating->id]);
        }
    }
}
