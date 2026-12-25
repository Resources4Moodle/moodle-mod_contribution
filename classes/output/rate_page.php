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

namespace mod_contribution\output;

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_contribution\local\participation\policy;
use mod_contribution\local\rating\anonymity;
use mod_contribution\local\rating\ranking_validator;
use mod_contribution\local\rating\split;
use mod_contribution\local\rating\submission;
use mod_contribution\local\rating\task;
use mod_contribution\local\status;
use mod_contribution\rank\method_base;
use moodle_url;
use stdClass;

/**
 * The rating page of a round, rendered with mod_contribution/rate_page.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rate_page implements renderable, templatable {
    /** @var task The rater's task. */
    protected $task;
    /** @var stdClass|null The submission. */
    protected $submission;
    /** @var array [values, notobserved, texts] shown: as stored, or as just posted. */
    protected $shown;
    /** @var stdClass[] Errors to show {key, message}. */
    protected $errors;
    /** @var bool Whether the rater asked to change submitted ratings. */
    protected $editing;
    /** @var bool Whether this is the rater's first visit. */
    protected $firstvisit;
    /** @var int The time. */
    protected $now;
    /** @var int Seconds of activity a refused save took along, still to be stored. */
    protected $unsaved;
    /** @var array The outcomes students see: criterionid (0 for the round) => labels. */
    protected $outcomes = [];

    /**
     * Sets up the page.
     *
     * @param task $task The rater's task.
     * @param stdClass|null $submission The submission.
     * @param array|null $shown [values, notobserved, texts] to show instead of the stored ones (after a failed save).
     * @param stdClass[] $errors Errors {key, message}.
     * @param bool $editing Whether the rater changes submitted ratings.
     * @param bool $firstvisit Whether it is the first visit.
     * @param int|null $now The time.
     * @param int $unsaved Seconds of activity a refused save took along: the page counts on from them.
     */
    public function __construct(
        task $task,
        ?stdClass $submission,
        ?array $shown = null,
        array $errors = [],
        bool $editing = false,
        bool $firstvisit = false,
        ?int $now = null,
        int $unsaved = 0
    ) {
        $this->task = $task;
        $this->submission = $submission;
        $this->shown = $shown ?? submission::load($task, $submission);
        $this->errors = $errors;
        $this->editing = $editing;
        $this->firstvisit = $firstvisit;
        $this->now = $now ?? time();
        $this->unsaved = $unsaved;
    }

    /**
     * The penalty warning, from the round's participation settings (and the lead policy for a lead), or null when the
     * round has no penalty.
     *
     * @param stdClass $round The round.
     * @param bool $islead Whether the rater is a lead.
     * @param int|null $due The rater's own due date (an extension), or null for the round's.
     * @param string|null $timezone The time zone of the date (a notice's recipient's), or null for the current user's.
     * @return string|null
     */
    public static function penalty_warning(stdClass $round, bool $islead, ?int $due = null, ?string $timezone = null): ?string {
        global $DB;
        $lead = policy::lead_policy($round->leadpolicy ?? null);
        $missed = (float)$round->missedvalue * ($islead ? (float)$lead['missedmultiplier'] : 1);
        $late = (float)$round->latevalue * ($islead ? (float)$lead['latemultiplier'] : 1);
        $latecap = (float)$round->latecap * ($islead ? (float)$lead['latemultiplier'] : 1);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $parts = [];
        $a = (object)['due' => userdate($due ?? (int)$round->timedue, $format, $timezone ?? 99),
            'value' => format_float($missed, -1)];
        if ($round->missedtype !== 'none' && $missed > 0) {
            $parts[] = get_string('penalty_missed_' . $round->missedtype, 'mod_contribution', $a);
        }
        $corelate = false;
        if ($round->latetype !== 'none' && $late > 0) {
            $contribution = !empty($round->contributionid)
                ? $DB->get_record('contribution', ['id' => $round->contributionid]) : null;
            $corelate = $contribution && \mod_contribution\local\participation\core_penalty::active($contribution);
            if (!$corelate) {
                $parts[] = get_string('penalty_late_' . $round->latetype, 'mod_contribution', (object)[
                    'value' => format_float($late, -1),
                    'cap' => format_float($latecap, -1)]);
            }
        }
        if ($corelate) {
            $parts[] = get_string('penalty_late_core', 'mod_contribution');
        }
        if ((float)($round->capfactor ?? 0) > 0) {
            $parts[] = get_string(
                'penalty_capfactor' . (!empty($round->capfactorlate) ? '_late' : ''),
                'mod_contribution',
                format_float((float)$round->capfactor, 2)
            );
        }
        return $parts ? implode(' ', $parts) : null;
    }

    /**
     * Why the rater's submission failed the quality check and until when they may submit again, or null: only for a
     * submission set to low quality (the mode "flag" tells the teacher only).
     *
     * @return array|null {reasons: [{text}], until}
     */
    protected function quality_notice(): ?array {
        if (!$this->submission || $this->submission->status !== \mod_contribution\local\participation\status::LOWQUALITY) {
            return null;
        }
        $codes = \mod_contribution\local\participation\quality::decode($this->submission->qualityflags ?? null);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $reasons = \mod_contribution\local\participation\quality::reasons($codes);
        return ['reasons' => array_map(fn($text) => ['text' => $text], $reasons),
            'until' => userdate((int)$this->task->dates->cutoff, $format)];
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/rate_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $task = $this->task;
        $round = $task->round;
        $context = $task->context;
        $cmid = (int)$context->instanceid;
        [$values, $notobserved, $texts] = $this->shown;
        // Evidence first and the moment of rating: as just posted, or as stored.
        $extras = $this->shown[3] ?? submission::load_extras($task, $this->submission);
        $refusal = submission::refusal($task, $this->submission, $this->now);
        $submitted = $this->submission && submission::is_submitted((string)$this->submission->status);
        $readonly = $refusal !== null || ($submitted && !$this->editing);
        $widget = $task->method->get_widget();
        $status = status::round($task->contribution, $round, $context, (int)$USER->id, $this->now);
        $needed = array_flip(ranking_validator::justification_needed($task, $values, $notobserved));
        $skip = array_flip(array_map('intval', $notobserved));
        // The outcomes of the round and its criteria, when the round shows them to students.
        $this->outcomes = \mod_contribution\local\curriculum\tags::for_students($round);
        $rowerrors = [];
        foreach ($this->errors as $error) {
            if (str_starts_with($error->key, 'row:')) {
                $rowerrors[(int)substr($error->key, 4)][] = ['message' => $error->message];
            }
        }

        $cards = [];
        $rated = 0;
        $people = 0;
        $justified = 0;
        foreach ($task->cards as $card) {
            $stored = method_base::stored_keys($card);
            $panels = [];
            foreach ($task->criteria as $criterion) {
                $panels[] = $this->panel($output, $card, $criterion, $values[$criterion->id] ?? [], $skip, $readonly);
            }
            $splitrows = split::rows($card, $skip);
            $proposal = split::proposal($task, $card, $extras->answers, $skip);
            $deviations = split::deviations($task, $card, $values, $extras->answers, $skip);
            $persons = [];
            foreach ($stored as $row) {
                $people++;
                $given = true;
                foreach ($task->criterion_ids() as $criterionid) {
                    $given = $given && isset($values[$criterionid][$row->key]);
                }
                $rated += ($given || isset($skip[$row->allocationid])) ? 1 : 0;
                $text = (object)($texts[$row->allocationid] ?? ['justification' => '', 'feedback' => []]);
                $required = isset($needed[$row->allocationid]);
                $min = max(1, $task->policy->justifymin);
                if ($required && ranking_validator::text_length((string)$text->justification) >= $min) {
                    $justified++;
                }
                $prompts = [];
                foreach ($task->policy->prompts as $prompt) {
                    // What each person did well is required for everyone but oneself.
                    $welldone = $prompt === \mod_contribution\local\rating\task::WELLDONE && !$row->isself;
                    if ($prompt === \mod_contribution\local\rating\task::WELLDONE && $row->isself) {
                        continue;
                    }
                    $prompts[] = ['prompt' => $prompt, 'label' => get_string('prompt_' . $prompt, 'mod_contribution'),
                        'person' => $row->label,
                        'name' => 'feedback[' . $row->allocationid . '][' . $prompt . ']',
                        'id' => 'mod_contribution-fb-' . $row->allocationid . '-' . $prompt,
                        'text' => (string)(((array)$text->feedback)[$prompt] ?? ''),
                        'required' => $welldone, 'min' => $welldone ? $task->policy->welldonemin : 0];
                }
                $persons[] = [
                    'allocationid' => $row->allocationid,
                    'label' => $row->label,
                    'isself' => $row->isself,
                    'statement' => $row->statement,
                    'notobserved' => isset($skip[$row->allocationid]),
                    'allownotobserved' => $task->policy->allownotobserved && !$row->isself,
                    'justify' => $task->policy->justify !== 'none',
                    'required' => $required,
                    'justification' => (string)$text->justification,
                    'prompts' => $prompts,
                    'hasprompts' => !empty($prompts),
                    'errors' => $rowerrors[$row->allocationid] ?? [],
                    'evidence' => $task->questions && empty($card->selfplacement) && !$row->isself
                        ? $this->evidence_fields($row, $extras->answers[(int)$row->allocationid] ?? [], $readonly) : [],
                    'proposal' => $proposal[(int)$row->allocationid] ?? null,
                    'reason' => isset($proposal[(int)$row->allocationid]) ? [
                        'name' => 'proposalreason[' . $row->allocationid . ']',
                        'id' => 'mod_contribution-pr-' . $row->allocationid,
                        'text' => $extras->reasons[(int)$row->allocationid] ?? '',
                        'required' => isset($deviations[(int)$row->allocationid]),
                    ] : null,
                ];
            }
            // The help says the round's rule on equal points (not everyone, no ties).
            $helpkey = 'rate_cardhelp_' . $widget . ($card->selfplacement ? '_self' : '');
            if ($widget === method_base::WIDGET_NUMBER && !$card->selfplacement) {
                $byrule = ['allowed' => 'rate_cardhelp_number_equal', 'notall' => 'rate_cardhelp_number_notall'];
                $helpkey = $byrule[(string)($task->config['equalrule'] ?? '')] ?? 'rate_cardhelp_number';
            } else if (count($splitrows) >= 2 && ($task->config['levelrule'] ?? '') === 'notall') {
                $helpkey = 'rate_cardhelp_scale_notall';
            }
            $points = $widget === method_base::WIDGET_NUMBER && !$card->selfplacement;
            $total = (int)($task->config['total'] ?? 0);
            $flatrule = $task->method->confirms_flat($task->config) && count($splitrows) >= 2;
            // How far apart the highest and the lowest of the list must be, everyone observed counted.
            $observed = count(array_filter($stored, fn($row) => !isset($skip[$row->allocationid])));
            $apart = $points ? $task->method->least_apart($task->config, $observed) : 0;
            $gaps = $task->gaps($card);
            $cards[] = [
                'key' => $card->key,
                'label' => $card->label,
                'own' => $card->own,
                'selfplacement' => $card->selfplacement,
                'help' => get_string($helpkey, 'mod_contribution'),
                // Under "no ties": the gap that applies to this list, and to a shorter one for the script.
                'gap' => $gaps ? ['text' => array_column($gaps, 'text', 'people')[$observed] ?? '',
                    'all' => json_encode($gaps)] : null,
                'hastabs' => count($panels) > 1,
                'panels' => $panels,
                'people' => $persons,
                'errors' => array_values(array_map(
                    fn($e) => ['message' => $e->message],
                    array_filter($this->errors, fn($e) => $e->key === 'card:' . $card->key || $e->key === 'flat:' . $card->key)
                )),
                // The split against the equal share, drawn by the script, with its text here.
                'chart' => $points ? $this->chart($card, $splitrows, $values[0] ?? [], $total)
                    + ['apart' => self::apart_text($apart, array_intersect_key($values[0] ?? [], $splitrows), count($splitrows))]
                    : null,
                // By how much a proposed split must be widened to meet the round's minimum spread.
                'widen' => $points ? self::widen_text($apart, split::complete($task, $card, $extras->answers, $skip)
                    ? $proposal : []) : '',
                'proposes' => !empty($proposal) || ($points && split::proposes($task, $card)),
                'total' => $total,
                'nearequal' => $flatrule ? split::near_equal($task) : 0,
                'tolerance' => $points ? format_float(\mod_contribution\local\rating\evidence::tolerance($total), 2, false) : 0,
                // The line confirming a level split, asked when the split is level or nearly so.
                'flat' => $flatrule ? [
                    'name' => 'flatreason[' . $card->key . ']',
                    'id' => 'mod_contribution-flat-' . $card->key,
                    'text' => $extras->flatreasons[$card->key] ?? '',
                    'required' => split::asks_confirmation($task, $card, $values, $skip),
                    'min' => \mod_contribution\local\rating\evidence::MINREASON,
                ] : null,
            ];
        }
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $calibration = trim(strip_tags((string)$round->calibration, '<img>')) !== ''
            ? format_text((string)$round->calibration, (int)$round->calibrationformat, ['context' => $context]) : null;
        $requiredcount = count($needed);
        // Changing a submission after the due date makes it late: said before it happens.
        $latechange = $submitted && $this->editing && $this->now > (int)$task->dates->due
            && (int)($this->submission->lateminutes ?? 0) === 0;
        // Someone who cannot rate in time is shown where to ask for an extension.
        $cm = get_coursemodule_from_id('contribution', $cmid, 0, false, MUST_EXIST);
        $requesturl = !$submitted && \mod_contribution\local\features::can(
            'excusal_request',
            $task->contribution,
            $cm,
            $context,
            (int)$USER->id
        ) ? (new moodle_url('/mod/contribution/excusals.php', ['id' => $cmid, 'do' => 'request', 'roundid' => $round->id]))
            ->out(false) : null;
        return [
            'latechange' => $latechange ? get_string('rate_latechange', 'mod_contribution', userdate(
                (int)$task->dates->due,
                $format
            )) : null,
            'requesturl' => $requesturl,
            'cmid' => $cmid,
            'roundid' => (int)$round->id,
            'unsavedseconds' => $this->unsaved,
            'sesskey' => sesskey(),
            'actionurl' => (new moodle_url('/mod/contribution/rate.php'))->out(false),
            'editurl' => (new moodle_url('/mod/contribution/rate.php', ['id' => $cmid, 'roundid' => $round->id, 'edit' => 1]))
                ->out(false),
            'chips' => status_export::chips($status->chips),
            'next' => status_export::next($status->next, $cmid),
            'due' => userdate((int)$task->dates->due, $format),
            'timeleft' => (int)$task->dates->due > $this->now ? format_time((int)$task->dates->due - $this->now) : null,
            'cutoff' => userdate((int)$task->dates->cutoff, $format),
            // The rater's own dates when an override moved them, earlier or later.
            'extended' => !empty($task->dates->overridden) || !empty($task->dates->granted)
                ? get_string('rate_extended', 'mod_contribution', (object)[
                    'due' => userdate((int)$task->dates->due, $format), 'cutoff' => userdate((int)$task->dates->cutoff, $format)])
                : null,
            'penalty' => self::penalty_warning($round, $task->islead, (int)$task->dates->due),
            'gatewarning' => \mod_contribution\local\participation\reminders::gate_warning($round, $task->islead),
            'quality' => $this->quality_notice(),
            'anonymity' => anonymity::sentence_for_task($task),
            // Who sees what, from the round's real settings.
            'whoseeswhat' => array_map(
                fn($text) => ['text' => $text],
                \mod_contribution\local\rating\visibility_text::for_task($task)
            ),
            // How ratings become marks, built from the activity's settings, with the way to the full page.
            'explainer' => \mod_contribution\local\rating\explainer::example(
                $task->contribution,
                $round,
                $widget,
                $task->config,
                (int)$USER->id
            ) + ['links' => help_panel::links((int)$context->instanceid)],
            'nominations' => $this->nominations($extras, $readonly),
            'selectclass' => theme_classes::select(),
            'calibration' => $calibration,
            'calibrationopen' => $this->firstvisit,
            'roundoutcomes' => self::outcome_line($this->outcomes[0] ?? []),
            'errors' => array_values(array_map(
                fn($e) => ['message' => $e->message],
                array_filter($this->errors, fn($e) => $e->key === 'general')
            )),
            'haserrors' => !empty($this->errors),
            'readonly' => $readonly,
            'reason' => $refusal ? get_string($refusal, 'mod_contribution') : null,
            'canchange' => $submitted && !$this->editing && $refusal === null,
            'editing' => $this->editing,
            'submitted' => $submitted,
            'autosave' => !$readonly && !$submitted,
            'widget' => $widget,
            'settings' => json_encode($task->method->export_for_page($task->config)),
            'justify' => $task->policy->justify,
            'justifymin' => max(1, $task->policy->justifymin),
            'notobservedcap' => $task->policy->notobservedcap,
            'cards' => $cards,
            'progress' => $requiredcount
                ? get_string('rate_progress', 'mod_contribution', (object)['rated' => $rated, 'people' => $people,
                    'justified' => $justified, 'required' => $requiredcount])
                : get_string('rate_progress_nojustify', 'mod_contribution', (object)['rated' => $rated, 'people' => $people]),
            'submitlabel' => get_string($submitted ? 'rate_submitchanges' : 'rate_submit', 'mod_contribution'),
        ];
    }

    /**
     * One criterion's part of a card: the method's widget, rendered with its template.
     *
     * @param renderer_base $output The renderer.
     * @param stdClass $card The card.
     * @param stdClass $criterion The criterion {id, name, description, weight}.
     * @param array $values Row key => value for this criterion.
     * @param array $skip Allocation id => true for rows marked "couldn't observe".
     * @param bool $readonly Whether the ratings can only be read.
     * @return array {criterionid, name, description, tabid, panelid, active, body}
     */
    protected function panel(
        renderer_base $output,
        stdClass $card,
        stdClass $criterion,
        array $values,
        array $skip,
        bool $readonly
    ): array {
        $task = $this->task;
        $widget = $task->method->get_widget();
        $base = 'mod_contribution-' . $card->key . '-' . $criterion->id;
        $data = ['cardkey' => $card->key, 'criterionid' => $criterion->id, 'readonly' => $readonly,
            'selfplacement' => $card->selfplacement, 'label' => $card->label . ($criterion->id ? ': ' . $criterion->name : '')];
        if ($widget === method_base::WIDGET_LIST) {
            // Rows in the order given (positions), the others after them in the order shown.
            $rows = $card->rows;
            $position = fn($row) => isset($values[$row->key]) ? (int)$values[$row->key] : PHP_INT_MAX;
            if ($card->selfplacement) {
                $self = array_values(array_filter($rows, fn($r) => $r->isself))[0] ?? null;
                if ($self && isset($values[$self->key])) {
                    $others = array_values(array_filter($rows, fn($r) => !$r->isself));
                    array_splice($others, max(0, min(count($others), (int)$values[$self->key] - 1)), 0, [$self]);
                    $rows = $others;
                }
            } else {
                usort($rows, fn($a, $b) => $position($a) <=> $position($b) ?: $a->displayorder <=> $b->displayorder);
            }
            $place = 0;
            $items = [];
            foreach ($rows as $row) {
                $out = isset($skip[$row->allocationid]) && $row->allocationid;
                $place += $out ? 0 : 1;
                $movable = !$readonly && (!$card->selfplacement || $row->isself);
                $items[] = ['key' => $row->key, 'label' => $row->label, 'isself' => $row->isself,
                    'position' => $out ? '-' : $place, 'notobserved' => $out, 'movable' => $movable,
                    'up' => $card->key . '|' . $criterion->id . '|' . $row->key . '|up',
                    'down' => $card->key . '|' . $criterion->id . '|' . $row->key . '|down'];
            }
            $data += ['listname' => 'list[' . $card->key . '][' . $criterion->id . ']',
                'listvalue' => implode(',', array_column($items, 'key')), 'rows' => $items];
        } else {
            $settings = $task->method->export_for_page($task->config);
            $items = [];
            foreach (method_base::stored_keys($card) as $row) {
                $value = $values[$row->key] ?? '';
                $item = ['allocationid' => $row->allocationid, 'label' => $row->label, 'isself' => $row->isself,
                    'name' => 'value[' . $row->allocationid . '][' . $criterion->id . ']', 'value' => $value,
                    'id' => $base . '-' . $row->allocationid, 'notobserved' => isset($skip[$row->allocationid])];
                if ($widget === method_base::WIDGET_SCALE) {
                    $item['options'] = array_map(fn($step) => ['step' => $step, 'checked' => (string)$value === (string)$step,
                        'id' => $base . '-' . $row->allocationid . '-' . $step], range(1, (int)($settings['steps'] ?? 5)));
                }
                $items[] = $item;
            }
            $sum = array_sum(array_map('floatval', array_intersect_key($values, method_base::stored_keys($card))));
            $data += ['rows' => $items, 'total' => (int)($settings['total'] ?? 0), 'steps' => (int)($settings['steps'] ?? 0),
                'weight' => format_float($criterion->weight ?? 1, 3, false),
                'totaltext' => isset($settings['total']) && !$card->selfplacement
                    ? get_string('pointsleft', 'contributionrank_points', (object)['sum' => format_float($sum, -1),
                        'total' => $settings['total']]) : null,
                'selfhelp' => $card->selfplacement && isset($settings['total'])
                    ? get_string('selfshare', 'contributionrank_points', (object)['total' => $settings['total'],
                        'size' => count($card->rows), 'equal' => format_float($settings['total'] / max(1, count($card->rows)), 1)])
                    : null,
                'low' => get_string('scalelow_step', 'mod_contribution'),
                'high' => get_string('scalehigh_step', 'mod_contribution', (int)($settings['steps'] ?? 0))];
        }
        return [
            'criterionid' => $criterion->id,
            'name' => $criterion->name,
            'description' => $criterion->description,
            'criterionoutcomes' => $criterion->id ? self::outcome_line($this->outcomes[(int)$criterion->id] ?? []) : null,
            'tabid' => $base . '-tab',
            'panelid' => $base . '-panel',
            'active' => $criterion->id === array_key_first($task->criteria),
            'body' => $output->render_from_template($task->method->get_card_template(), $data),
        ];
    }

    /**
     * The evidence questions about one person: each with its four anchored levels as radio buttons.
     *
     * @param stdClass $row The person's row.
     * @param array $given questionid => level, as stored or posted.
     * @param bool $readonly Whether the ratings can only be read.
     * @return array[] {questionid, text, weight, name, levels: [{level, label, anchor, id, checked}], readonly}
     */
    protected function evidence_fields(stdClass $row, array $given, bool $readonly): array {
        $out = [];
        foreach ($this->task->questions as $question) {
            $levels = [];
            foreach (\mod_contribution\local\rating\evidence::LEVELS as $level) {
                $levels[] = ['level' => $level, 'label' => \mod_contribution\local\rating\evidence::level_name($level),
                    'anchor' => format_string($question->anchors[$level], true, ['context' => $this->task->context]),
                    'id' => 'mod_contribution-ev-' . $row->allocationid . '-' . $question->id . '-' . $level,
                    'checked' => isset($given[$question->id]) && $given[$question->id] === $level];
            }
            $out[] = ['questionid' => $question->id,
                'text' => format_string($question->text, true, ['context' => $this->task->context]),
                'person' => $row->label, 'weight' => format_float($question->weight, 3, false),
                'name' => 'answer[' . $row->allocationid . '][' . $question->id . ']', 'levels' => $levels,
                'readonly' => $readonly];
        }
        return $out;
    }

    /**
     * The text version of the chart: each person's points against the equal share.
     *
     * @param stdClass $card The card.
     * @param stdClass[] $rows The rows of its split.
     * @param array $values Row key => points.
     * @param int $total The points to share.
     * @return array {equal, rows: [{key, allocationid, label, points, percent, text}]}
     */
    protected function chart(stdClass $card, array $rows, array $values, int $total): array {
        $equal = $rows ? $total / count($rows) : 0;
        $out = [];
        foreach ($rows as $key => $row) {
            $given = isset($values[$key]) && is_numeric($values[$key]) ? (float)$values[$key] : null;
            $a = (object)['name' => $row->label, 'points' => format_float((float)$given, -1),
                'diff' => format_float(abs((float)$given - $equal), 1), 'equal' => format_float($equal, 1)];
            if ($given === null) {
                $text = get_string('chart_none', 'mod_contribution', $a);
            } else if (abs($given - $equal) < 0.05) {
                $text = get_string('chart_equal', 'mod_contribution', $a);
            } else {
                $text = get_string($given > $equal ? 'chart_above' : 'chart_below', 'mod_contribution', $a);
            }
            $out[] = ['key' => $key, 'allocationid' => (int)$row->allocationid, 'label' => $row->label,
                'points' => $given === null ? '' : format_float($given, -1, false),
                'percent' => $total > 0 && $given !== null ? round(100 * $given / $total, 1) : 0, 'text' => $text];
        }
        return ['card' => $card->key, 'equal' => format_float($equal, 1),
            'equalpercent' => $total > 0 ? round(100 * $equal / $total, 1) : 0, 'rows' => $out];
    }

    /**
     * How far apart the highest and the lowest points of a card must be, and how far they are once everyone has some;
     * the page's script keeps it up to date with the same strings.
     *
     * @param int $apart The least difference, 0 for none.
     * @param array $values Row key => points given.
     * @param int $count The people of the split.
     * @return string Empty when the round asks for no difference.
     */
    protected static function apart_text(int $apart, array $values, int $count): string {
        if ($apart < 2) {
            return $apart ? get_string('rate_apart_one', 'mod_contribution') : '';
        }
        $given = array_filter($values, 'is_numeric');
        if ($count < 2 || count($given) < $count) {
            return get_string('rate_apart', 'mod_contribution', $apart);
        }
        return get_string('rate_apart_now', 'mod_contribution', (object)['points' => $apart,
            'given' => format_float(max($given) - min($given), -1)]);
    }

    /**
     * By how much the split the answers propose must be widened to meet the round's minimum spread.
     *
     * @param int $apart The least difference, 0 for none.
     * @param int[] $proposal The points proposed, once every question is answered.
     * @return string Empty when the proposal meets it, or there is none.
     */
    protected static function widen_text(int $apart, array $proposal): string {
        $given = count($proposal) < 2 ? $apart : max($proposal) - min($proposal);
        return $given >= $apart ? '' : get_string('proposal_widen', 'mod_contribution', (object)['points' => $apart,
            'given' => $given, 'more' => $apart - $given]);
    }

    /**
     * The two nominations, when the round asks for them: a choice of team-mate or "I would rather not say".
     *
     * @param \mod_contribution\local\rating\extras $extras What the rater gave.
     * @param bool $readonly Whether the ratings can only be read.
     * @return array|null {kinds: [{kind, label, help, name, id, options: [{value, label, selected}], readonly}]}
     */
    protected function nominations(\mod_contribution\local\rating\extras $extras, bool $readonly): ?array {
        $nominees = $this->task->nominations ? \mod_contribution\local\rating\evidence::nominees($this->task) : [];
        if (!$nominees) {
            return null;
        }
        $kinds = [];
        foreach (\mod_contribution\local\rating\evidence::NOMINATIONS as $kind) {
            $chosen = $extras->nominations[$kind] ?? null;
            $options = [['value' => '', 'label' => get_string('nominate_choose', 'mod_contribution'),
                'selected' => $chosen === null]];
            foreach ($nominees as $userid => $label) {
                $options[] = ['value' => (string)$userid, 'label' => $label, 'selected' => $chosen === (int)$userid];
            }
            $options[] = ['value' => '0', 'label' => get_string('nominate_rathernot', 'mod_contribution'),
                'selected' => $chosen === 0];
            $kinds[] = ['kind' => $kind, 'label' => get_string('nominate_' . $kind, 'mod_contribution'),
                'name' => 'nominate[' . $kind . ']', 'id' => 'mod_contribution-nominate-' . $kind, 'options' => $options,
                'readonly' => $readonly];
        }
        $errors = array_values(array_map(
            fn($e) => ['message' => $e->message],
            array_filter($this->errors, fn($e) => $e->key === 'nominations')
        ));
        return ['kinds' => $kinds, 'errors' => $errors];
    }

    /**
     * A line naming outcomes, or null when there are none.
     *
     * @param string[] $labels The outcomes' labels.
     * @return string|null
     */
    protected static function outcome_line(array $labels): ?string {
        return $labels ? get_string('rate_outcomes', 'mod_contribution', implode('; ', $labels)) : null;
    }
}
