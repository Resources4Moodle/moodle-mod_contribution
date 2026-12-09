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

use context_module;
use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\result_store;
use mod_contribution\local\features;
use mod_contribution\local\gradebook;
use mod_contribution\local\participation\gates;
use mod_contribution\local\results\breakdown;
use mod_contribution\local\results\comparison;
use mod_contribution\local\results\position;
use mod_contribution\local\results\sections;
use mod_contribution\local\review\adjudication;
use mod_contribution\local\review\flags;
use mod_contribution\local\round\round_manager;
use mod_contribution\reportbuilder\local\entities\result;
use moodle_url;
use stdClass;

/**
 * The results page (results.php; Section 12.4), rendered with the mod_contribution/results_page template.
 *
 * Staff see one tab for the activity and one for each finished round, the buttons that apply to them
 * (recalculate, release or withdraw, type team grades) and notices; the table itself is the report
 * builder system report "results", rendered by the page under this part. A student sees their own
 * released results only: their factor and grade, and their factor in each released round; never who
 * rated them or how. With them come the sections of Section 12.4 (M6), each only when its gate is open and
 * the teacher turned it on (local\results\sections): how the grade was worked out, line by line
 * (output\results_breakdown); their place in each round, as a band or the exact place
 * (output\results_position); and the 360 degree comparison of their own view with the others'
 * (output\results_comparison). Two hooks wait for the other parts of M6: export_comments() and
 * export_appeal(), placed by the template's blocks "commentssection" and "appealsection".
 *
 * Round names reach the template as plain text, which the template escapes (round_name()), so a name such as "R&D"
 * reads as typed.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class results_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var int The round shown, 0 for the activity. */
    protected $roundid;

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param \cm_info|stdClass $cm The course module.
     * @param int $roundid The round shown to staff, 0 for the activity.
     */
    public function __construct(stdClass $contribution, context_module $context, $cm, int $roundid = 0) {
        $this->contribution = $contribution;
        $this->context = $context;
        $this->cm = $cm;
        $this->roundid = $roundid;
    }

    /**
     * The notice of a release's confirmation (the owner's answer to M51-D15): release is never blocked, but the
     * teacher reads first which flagged results nobody reviewed, each linked to its review page; null when none.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @return string|null HTML.
     */
    public static function unreviewed_notice(stdClass $contribution, $cm): ?string {
        global $DB;
        $unreviewed = flags::unreviewed($contribution);
        if (!$unreviewed) {
            return null;
        }
        $people = $DB->get_records_list('user', 'id', array_keys($unreviewed), '', 'id, ' . implode(
            ', ',
            \core_user\fields::get_name_fields()
        ));
        $links = [];
        foreach (array_keys($unreviewed) as $userid) {
            if (isset($people[$userid])) {
                $links[] = \html_writer::link(new moodle_url('/mod/contribution/review.php', ['id' => $cm->id,
                    'userid' => $userid]), fullname($people[$userid]));
            }
        }
        $key = count($links) === 1 ? 'release_unreviewed_one' : 'release_unreviewed';
        return get_string($key, 'mod_contribution', count($links)) . \html_writer::alist($links);
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/results_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $userid = (int)$USER->id;
        if (features::can_see_all_results($this->context, $userid)) {
            return ['staff' => true, 'own' => null] + $this->export_staff($userid);
        }
        return ['staff' => false, 'own' => $this->export_own($userid, $output)];
    }

    /**
     * What staff see above the table.
     *
     * @param int $userid The user.
     * @return array
     */
    protected function export_staff(int $userid): array {
        global $DB;
        $cmid = (int)$this->cm->id;
        $base = new moodle_url('/mod/contribution/results.php', ['id' => $cmid]);
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        $finished = array_filter($rounds, [engine::class, 'finished']);
        $tabs = [['name' => get_string('results_final', 'mod_contribution'), 'url' => $base->out(false),
            'active' => $this->roundid === 0]];
        foreach ($finished as $round) {
            $tabs[] = ['name' => $this->round_name($round),
                'url' => (new moodle_url($base, ['roundid' => $round->id]))->out(false),
                'active' => $this->roundid === (int)$round->id];
        }
        // Each button shows exactly when its action is allowed for the viewer now (local\features).
        $round = $this->roundid ? ($rounds[$this->roundid] ?? null) : null;
        $can = fn(string $feature) => features::can(
            $feature,
            $this->contribution,
            $this->cm,
            $this->context,
            $userid,
            $round
        );
        $buttons = [];
        $action = fn(string $do, string $label, bool $primary = false) => ['label' => $label, 'primary' => $primary,
            'url' => (new moodle_url($base, ['do' => $do, 'roundid' => $this->roundid]))->out(false)];
        if ($can('recalculate')) {
            $buttons[] = $action('recalculate', get_string('results_recalculate', 'mod_contribution'));
        }
        if ($round && $can('release')) {
            $buttons[] = $action('release', get_string('results_release_round', 'mod_contribution'), true);
        }
        if ($round && $can('unrelease')) {
            $buttons[] = $action('unrelease', get_string('results_unrelease_round', 'mod_contribution'));
        }
        if (!$round && $can('release_final')) {
            $buttons[] = $action('release', get_string('results_release_final', 'mod_contribution'), true);
        }
        if (!$round && $can('unrelease_final')) {
            $buttons[] = $action('unrelease', get_string('results_unrelease_final', 'mod_contribution'));
        }
        if ($can('teamgrades')) {
            $buttons[] = ['label' => get_string('teamgrades', 'mod_contribution'), 'primary' => false,
                'url' => (new moodle_url($base, ['do' => 'teamgrades']))->out(false)];
        }
        if (!$round && $can('review')) {
            $buttons[] = ['label' => get_string('results_review', 'mod_contribution'), 'primary' => false,
                'url' => (new moodle_url('/mod/contribution/review.php', ['id' => $cmid]))->out(false)];
        }

        $notices = [];
        $last = (int)$DB->get_field('contribution_result', 'MAX(timecalculated)', ['contributionid' => $this->contribution->id]);
        $notices[] = $last ? get_string('results_lastcalculated', 'mod_contribution', userdate($last))
            : get_string('results_notcalculated', 'mod_contribution');
        foreach (\core\task\manager::get_adhoc_tasks(\mod_contribution\task\calculate_activity::class) as $task) {
            if ((int)($task->get_custom_data()->contributionid ?? 0) === (int)$this->contribution->id) {
                $notices[] = get_string('results_queued', 'mod_contribution');
                break;
            }
        }
        if ((int)$this->contribution->grade === 0) {
            $notices[] = get_string('results_nogradeitem', 'mod_contribution');
        } else if (($item = gradebook::item($this->contribution)) && $item->is_locked()) {
            $notices[] = get_string('results_itemlocked', 'mod_contribution');
        }
        $overridden = $DB->count_records_select(
            'contribution_result',
            "contributionid = ? AND roundid = 0 AND flags LIKE ?",
            [$this->contribution->id, '%' . gradebook::FLAG_OVERRIDDEN . '%']
        );
        if ($overridden) {
            $notices[] = get_string('results_overridden', 'mod_contribution', $overridden);
        }
        if (!$round) {
            // The review (M4.1): how many results ask for a look, are adjudicated, or differ from a calculation.
            $finals = $DB->get_records('contribution_result', ['contributionid' => $this->contribution->id, 'roundid' => 0,
                'criterionid' => 0], '', 'id, userid, flags, state, pending');
            $flagged = count(array_filter($finals, fn($r) => (bool)flags::review_flags($r->flags)));
            $adjudicated = array_filter($finals, fn($r) => $r->state === result_store::ADJUDICATED);
            $pending = count(array_filter($adjudicated, fn($r) => $r->pending !== null));
            if ($flagged) {
                $notices[] = get_string('results_flagged', 'mod_contribution', $flagged);
            }
            if ($adjudicated) {
                $notices[] = get_string('results_adjudicated', 'mod_contribution', count($adjudicated));
            }
            if ($pending) {
                $notices[] = get_string('results_pending', 'mod_contribution', $pending);
            }
        }
        if (!$round) {
            $ingrade = engine::rounds_in_grade($this->contribution, $rounds);
            $counting = array_filter($ingrade, fn($r) => !empty($r->countsforgrade));
            $names = array_map(fn($r) => $this->round_name($r), $counting);
            $notices[] = $names ? get_string('results_included', 'mod_contribution', implode(', ', $names))
                : get_string('results_includednone', 'mod_contribution');
            // One final release: rounds finished after it wait for the next Release (audit item #1 of M5.1).
            $waiting = engine::rounds_waiting_release($this->contribution, $rounds);
            if ($waiting) {
                $notices[] = get_string('results_waitingrelease', 'mod_contribution', implode(', ', array_map(
                    fn($r) => $this->round_name($r),
                    $waiting
                )));
            }
        }
        return ['tabs' => $tabs, 'buttons' => $buttons, 'hasbuttons' => !empty($buttons),
            'notices' => array_map(fn($n) => ['text' => $n], $notices)];
    }

    /**
     * A person's own released results, with the sections of Section 12.4 their gates and the teacher's settings let
     * them see.
     *
     * @param int $userid The person.
     * @param renderer_base $output The renderer.
     * @return array {hasfinal, factor, grade, factorhidden, gradehidden, lines (the breakdown's words), status,
     *     rounds: [{name, factor, raters, outcomes}], hasrounds, hasoutcomes, gates: [{text, rateurl}], hasgates,
     *     breakdown, position, comparison (each the context of its template, or null), comments, appeal (the
     *     placeholders' data, or null)}
     */
    protected function export_own(int $userid, renderer_base $output): array {
        global $DB;
        $entity = (new result())->configure(['result' => 'r', 'team' => 'g'], $this->context, $this->contribution);
        // Released and adjudicated results (the life of a mark, D31).
        [$in, $params] = $DB->get_in_or_equal(result_store::VISIBLE, SQL_PARAMS_NAMED);
        $params += ['c' => $this->contribution->id, 'u' => $userid];
        $rows = $DB->get_records_select(
            'contribution_result',
            "contributionid = :c AND userid = :u AND criterionid = 0 AND state $in",
            $params
        );
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        // Give-to-get (Section 9.3): what the closed gates hide, and why, with what to do.
        $gates = gates::closed_for($this->contribution, $userid);
        $hideresults = !empty($gates->activity[gates::RESULTS]);
        $hidegrade = !empty($gates->activity[gates::GRADE]);
        $out = ['hasfinal' => false, 'factor' => null, 'grade' => null, 'lines' => [], 'rounds' => [], 'status' => null,
            'gates' => array_map(fn($r) => ['text' => $r->text, 'rateurl' => $r->canrate ? (new moodle_url(
                '/mod/contribution/rate.php',
                ['id' => $this->cm->id, 'roundid' => $r->roundid]
            ))->out(false) : null], array_values(array_filter(
                $gates->reasons,
                // The feedback gate's reasons stand in for the comments themselves (output\moderation_received).
                fn($r) => $r->gate !== \mod_contribution\local\participation\gates::FEEDBACK
            ))),
            'breakdown' => null, 'position' => null, 'comparison' => null, 'comments' => null, 'appeal' => null];
        $out['hasgates'] = !empty($out['gates']);
        $out['factorhidden'] = $hideresults;
        $out['gradehidden'] = $hidegrade;
        $final = null;
        foreach ($rows as $row) {
            if (!(int)$row->roundid) {
                $final = $row;
                $out['hasfinal'] = true;
                $out['factor'] = $hideresults ? null : result::number($row->factor);
                $out['grade'] = $hidegrade ? null : $entity->grade($row->grade);
                $ends = adjudication::window_ends($this->contribution, $row);
                if ($row->state === result_store::ADJUDICATED) {
                    $out['status'] = get_string(
                        'results_final_adjudicated',
                        'mod_contribution',
                        userdate(adjudication::time_adjudicated($this->contribution, $userid))
                    );
                } else if ($ends > time()) {
                    $out['status'] = get_string('results_window', 'mod_contribution', userdate($ends));
                }
                continue;
            }
            $round = $rounds[(int)$row->roundid] ?? null;
            if ($round) {
                // The round's outcomes, when the round shows them to students (CS7).
                $labels = \mod_contribution\local\curriculum\tags::for_students($round)[0] ?? [];
                $hidden = !sections::round_open($gates, (int)$round->id);
                $out['rounds'][] = ['name' => $this->round_name($round),
                    'factor' => $hidden ? get_string('results_hidden', 'mod_contribution') : result::number($row->factor),
                    'raters' => (int)$row->nraters,
                    'outcomes' => implode('; ', $labels), 'sortorder' => (int)$round->sortorder];
            }
        }
        usort($out['rounds'], fn($a, $b) => $a['sortorder'] <=> $b['sortorder']);
        $out['hasrounds'] = !empty($out['rounds']);
        $out['hasoutcomes'] = (bool)array_filter(array_column($out['rounds'], 'outcomes'));

        // The sections of Section 12.4, each behind its gate and the teacher's switch (local\results\sections).
        if (sections::breakdown_shown($this->contribution, $final, $gates)) {
            $breakdown = new results_breakdown(breakdown::lines($final, $this->contribution, $rounds));
            $out['breakdown'] = $breakdown->export_for_template($output);
            $out['lines'] = $breakdown->texts();
        }
        $released = sections::released_rounds($rows, $rounds);
        $visible = sections::visible_rounds($rows, $rounds, $gates);
        $mode = sections::position_mode($this->contribution);
        $placeable = array_values(array_filter(array_keys($visible), fn($roundid) => position::placeable($rounds[$roundid])));
        if ($mode !== null && $placeable) {
            $places = position::for_rounds($this->contribution, $userid, $placeable);
            $list = array_map(fn($roundid) => (object)['name' => $this->round_name($rounds[$roundid]),
                'place' => $places[$roundid] ?? null], $placeable);
            $out['position'] = (new results_position($list, $mode))->export_for_template($output);
        }
        if (sections::comparison_on($this->contribution)) {
            $bars = comparison::bars($rounds, $visible);
            if (comparison::compares($bars)) {
                foreach ($bars as $bar) {
                    $bar->name = $this->round_name($rounds[$bar->roundid]);
                }
                $out['comparison'] = (new results_comparison($bars))->export_for_template($output);
            }
        }
        // The placeholders of the other parts of M6 (the template's blocks "commentssection" and "appealsection").
        // The comments get every released round: they wait for the feedback gate, not for the results gate.
        $out['comments'] = $this->export_comments($userid, $gates, $released, $output);
        $out['appeal'] = $this->export_appeal($userid, $final, $output);
        return $out;
    }

    /**
     * A round's name as plain text, its filters applied: the templates escape it (a name such as "R&D" reads as typed).
     *
     * @param stdClass $round The round.
     * @return string
     */
    protected function round_name(stdClass $round): string {
        return format_string($round->name, true, ['context' => $this->context, 'escape' => false]);
    }

    /**
     * Placeholder (M6, for the integrator): the comments the student received, from the moderation part (Section
     * 12.2 as the owner changed it; M6-D1 and M6-D2); the template places the section in its block "commentssection".
     * Nothing yet.
     *
     * The rounds come whatever their gates (sections::released_rounds()): the gates are independent, and a round's
     * comments wait for its feedback gate only, sections::round_open($closed, $roundid, gates::FEEDBACK). Its results
     * gate, which hides the other sections, says nothing about them.
     *
     * @param int $userid The student.
     * @param stdClass $closed The gates closed for the student (participation\gates::closed_for()).
     * @param stdClass[] $released roundid => the student's released round result, in the rounds' order, whatever its
     *     gates (sections::released_rounds()).
     * @param renderer_base $output The renderer.
     * @return array|null The context of the comments section, or null to show none.
     */
    protected function export_comments(int $userid, stdClass $closed, array $released, renderer_base $output): ?array {
        return null;
    }

    /**
     * Placeholder (M6, for the integrator): the appeal status and the appeal button while the window is open (Section
     * 13.4), from the appeals part; the template places them in its block "appealsection". Nothing yet.
     *
     * @param int $userid The student.
     * @param stdClass|null $final The student's released result for the activity, or null.
     * @param renderer_base $output The renderer.
     * @return array|null The context of the appeal section, or null to show none.
     */
    protected function export_appeal(int $userid, ?stdClass $final, renderer_base $output): ?array {
        return null;
    }
}
