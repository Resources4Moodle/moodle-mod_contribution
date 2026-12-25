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
use mod_contribution\local\calculation\hold;
use mod_contribution\local\calculation\result_store;
use mod_contribution\local\features;
use mod_contribution\local\gradebook;
use mod_contribution\local\participation\gates;
use mod_contribution\local\results\breakdown;
use mod_contribution\local\results\comparison;
use mod_contribution\local\results\position;
use mod_contribution\local\results\sections;
use mod_contribution\local\results\shield;
use mod_contribution\local\results\words;
use mod_contribution\local\review\adjudication;
use mod_contribution\local\review\flags;
use mod_contribution\local\round\round_manager;
use mod_contribution\reportbuilder\local\entities\result;
use moodle_url;
use stdClass;

/**
 * The results page (results.php), rendered with the mod_contribution/results_page template.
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
     * The notice of a release's confirmation: release is never blocked, but the teacher reads first which flagged
     * results nobody reviewed, each linked to its review page; null when none.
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
     * What the confirmation of a release says about the teams it holds back and the ones it frees, or null: read before
     * the teacher confirms, so the checks that still wait are run first.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round, or null for the final release.
     * @param \context $context The activity's context.
     * @return string|null HTML.
     */
    public static function hold_notice(stdClass $contribution, ?stdClass $round, \context $context): ?string {
        $rounds = $round ? [$round] : round_manager::get_rounds((int)$contribution->id);
        $rounds = array_filter(
            $rounds,
            fn($r) => engine::finished($r) && $r->status !== \mod_contribution\local\round\lifecycle::RELEASED
        );
        hold::refresh_checks($contribution, $rounds);
        $ready = hold::ready($contribution, $round ? (int)$round->id : 0);
        $out = '';
        $parts = ['release_holds' => hold::would_hold($contribution, $rounds, $ready), 'release_frees' => $ready];
        foreach ($parts as $key => $holds) {
            $groups = [];
            foreach ($holds as $ids) {
                $groups += $ids;
            }
            if ($groups) {
                $names = array_map('s', $key === 'release_holds' ? hold::waiting_names($groups, self::hold_rounds(
                    $contribution,
                    $rounds
                ), $context) : hold::names($groups, $context));
                $key .= count($groups) === 1 ? '_one' : '';
                $out .= \html_writer::div(get_string($key, 'mod_contribution', count($groups)) . \html_writer::alist($names));
            }
        }
        // A decision about a held team moves the review marks of the others where the whole class is compared.
        $pool = array_filter(
            array_intersect_key(round_manager::get_rounds((int)$contribution->id), $parts['release_holds']),
            fn($r) => \mod_contribution\local\calculation\review_mark::reaches_other_teams($contribution, $r)
        );
        $out .= $pool ? \html_writer::div(get_string('release_holds_pool', 'mod_contribution')) : '';
        // The checks of a round hidden from the teachers too wait until nobody can submit any more.
        foreach (hold::unchecked($contribution, $rounds) as $open) {
            $out .= \html_writer::div(get_string(
                'release_holds_open',
                'mod_contribution',
                format_string($open->name, true, ['context' => $context])
            ));
        }
        return $out === '' ? null : $out;
    }

    /**
     * The rounds whose undecided flags tell why a team is held at a release: those released and those it is held in
     * already.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The rounds to be released.
     * @return int[]
     */
    protected static function hold_rounds(stdClass $contribution, array $rounds): array {
        return array_merge(array_map(fn($r) => (int)$r->id, array_values($rounds)), array_keys(hold::rows((int)$contribution->id)));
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
        if ($round && $can('stricter_count')) {
            $buttons[] = $action('strictercount', get_string('strictercount_use', 'mod_contribution'));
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
            // The review: how many results ask for a look, are adjudicated, or differ from a calculation.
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
            // One final release: rounds finished after it wait for the next Release.
            $waiting = engine::rounds_waiting_release($this->contribution, $rounds);
            if ($waiting) {
                $notices[] = get_string('results_waitingrelease', 'mod_contribution', implode(', ', array_map(
                    fn($r) => $this->round_name($r),
                    $waiting
                )));
            }
        }
        if ($round && \mod_contribution\local\calculation\stricter_count::offered($round)) {
            // Released counting silent raters towards the minimum.
            $notices[] = get_string('strictercount_note', 'mod_contribution');
        }
        // Teams held back at release, of this round or of the whole activity.
        $held = hold::teams($this->contribution, $this->roundid);
        foreach (['waiting' => 'results_held', 'ready' => 'results_heldready'] as $which => $key) {
            if ($held->$which) {
                $count = count($held->$which);
                $names = $which === 'waiting' ? hold::waiting_names(
                    $held->$which,
                    self::hold_rounds($this->contribution, []),
                    $this->context
                ) : hold::names($held->$which, $this->context);
                $notices[] = get_string($key . ($count === 1 ? '_one' : ''), 'mod_contribution', (object)['count' => $count,
                    'teams' => implode(', ', $names)]);
            }
        }
        return ['tabs' => $tabs, 'buttons' => $buttons, 'hasbuttons' => !empty($buttons),
            'notices' => array_map(fn($n) => ['text' => $n], $notices)];
    }

    /**
     * A person's own released results, with the sections their gates and the teacher's settings let them see.
     *
     * @param int $userid The person.
     * @param renderer_base $output The renderer.
     * @return array {held (the student's team is held back in some round, or null), hasfinal, factor, grade,
     *     factorhidden, gradehidden, lines (the breakdown's words), status, factorsays (the factor in one sentence),
     *     rounds: [{name, factor, raters, says, outcomes}], hasrounds, hasoutcomes, gates: [{text, rateurl}], hasgates,
     *     breakdown, position, comparison (each the context of its template, or null), comments, appeal (the placeholders'
     *     data, or null)}
     */
    protected function export_own(int $userid, renderer_base $output): array {
        global $DB;
        $entity = (new result())->configure(['result' => 'r', 'team' => 'g'], $this->context, $this->contribution);
        // Released and adjudicated results (the life of a mark).
        [$in, $params] = $DB->get_in_or_equal(result_store::VISIBLE, SQL_PARAMS_NAMED);
        $params += ['c' => $this->contribution->id, 'u' => $userid];
        $rows = $DB->get_records_select(
            'contribution_result',
            "contributionid = :c AND userid = :u AND criterionid = 0 AND state $in",
            $params
        );
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        // Give-to-get: what the closed gates hide, and why, with what to do.
        $gates = gates::closed_for($this->contribution, $userid);
        $hideresults = !empty($gates->activity[gates::RESULTS]);
        $hidegrade = !empty($gates->activity[gates::GRADE]);
        $held = hold::of($this->contribution, $userid) ? get_string('results_held_student', 'mod_contribution') : null;
        $out = ['held' => $held, 'hasfinal' => false, 'factor' => null, 'factorsays' => null,
            'grade' => null, 'lines' => [], 'rounds' => [], 'status' => null,
            'gates' => array_map(fn($r) => ['text' => $r->text, 'rateurl' => $r->canrate ? (new moodle_url(
                '/mod/contribution/rate.php',
                ['id' => $this->cm->id, 'roundid' => $r->roundid]
            ))->out(false) : null], array_values(array_filter(
                $gates->reasons,
                // The feedback gate's reasons stand in for the comments themselves (output\moderation_received).
                fn($r) => $r->gate !== \mod_contribution\local\participation\gates::FEEDBACK
            ))),
            'breakdown' => null, 'position' => null, 'comparison' => null, 'comments' => null, 'appeal' => null,
            // How it works, with invented people and this activity's settings, and the way to the full page.
            'example' => \mod_contribution\local\rating\explainer::example($this->contribution)
                + ['links' => help_panel::links((int)$this->cm->id)]];
        $out['hasgates'] = !empty($out['gates']);
        $out['factorhidden'] = $hideresults;
        $out['gradehidden'] = $hidegrade;
        $final = null;
        $released = sections::released_rounds($rows, $rounds);
        // Where the raters are hidden, a number that rests on fewer than two people who really rated is not shown.
        $shielded = array_filter(
            $released,
            fn($row, $roundid) => shield::hides($this->contribution, $rounds[$roundid], $row),
            ARRAY_FILTER_USE_BOTH
        );
        $toofew = get_string('results_toofew', 'mod_contribution');
        $finalshielded = false;
        foreach ($rows as $row) {
            if (!(int)$row->roundid) {
                $final = $row;
                $out['hasfinal'] = true;
                $finalshielded = shield::hides_final($this->contribution, $rounds, $released, $row);
                $out['factor'] = $hideresults ? null : ($finalshielded ? $toofew : result::number($row->factor));
                // What the factor means for the grade, in one sentence.
                $says = $finalshielded ? get_string('breakdown_factor_toofew', 'mod_contribution')
                    : words::factor($this->contribution, $row);
                $out['factorsays'] = $hideresults ? null : $says;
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
                // The round's outcomes, when the round shows them to students.
                $labels = \mod_contribution\local\curriculum\tags::for_students($round)[0] ?? [];
                $hidden = !sections::round_open($gates, (int)$round->id);
                $factor = isset($shielded[(int)$round->id]) ? $toofew : result::number($row->factor);
                $out['rounds'][] = ['name' => $this->round_name($round),
                    'factor' => $hidden ? get_string('results_hidden', 'mod_contribution') : $factor,
                    // The people who really rated, never those counted as having given equal shares.
                    'raters' => shield::real_raters($this->contribution, $round, $row),
                    // What it means: who put them there, or why the round counts as an equal share.
                    'says' => $hidden ? '' : words::round($round, $row, isset($shielded[(int)$round->id])),
                    'outcomes' => implode('; ', $labels), 'sortorder' => (int)$round->sortorder];
            }
        }
        usort($out['rounds'], fn($a, $b) => $a['sortorder'] <=> $b['sortorder']);
        $out['hasrounds'] = !empty($out['rounds']);
        $out['hasoutcomes'] = (bool)array_filter(array_column($out['rounds'], 'outcomes'));

        // The sections, each behind its gate and the teacher's switch (local\results\sections).
        if (sections::breakdown_shown($this->contribution, $final, $gates)) {
            $breakdown = new results_breakdown(breakdown::lines($final, $this->contribution, $rounds, $finalshielded));
            $out['breakdown'] = $breakdown->export_for_template($output);
            $out['lines'] = $breakdown->texts();
        }
        $visible = sections::visible_rounds($rows, $rounds, $gates);
        $mode = sections::position_mode($this->contribution);
        $placeable = array_values(array_filter(array_keys($visible), fn($roundid) => position::placeable($rounds[$roundid])));
        if ($mode !== null && $placeable) {
            $places = position::for_rounds($this->contribution, $userid, $placeable);
            $list = array_map(fn($roundid) => (object)['name' => $this->round_name($rounds[$roundid]),
                'place' => isset($shielded[$roundid]) ? position::shielded() : ($places[$roundid] ?? null)], $placeable);
            $out['position'] = (new results_position($list, $mode))->export_for_template($output);
        }
        if (sections::comparison_on($this->contribution)) {
            $bars = comparison::bars($rounds, array_diff_key($visible, $shielded));
            if (comparison::compares($bars)) {
                foreach ($bars as $bar) {
                    $bar->name = $this->round_name($rounds[$bar->roundid]);
                }
                $out['comparison'] = (new results_comparison($bars))->export_for_template($output);
            }
        }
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
     * Placeholder (for the integrator): the comments the student received, from the moderation part; the template
     * places the section in its block "commentssection".
     *
     * @param int $userid The student.
     * @param stdClass $closed The gates closed for the student (participation\gates:closed_for()).
     * @param stdClass[] $released roundid => the student's released round result, in the rounds' order, whatever its
     *     gates (sections:released_rounds()).
     * @param renderer_base $output The renderer.
     * @return array|null The context of the comments section, or null to show none.
     */
    protected function export_comments(int $userid, stdClass $closed, array $released, renderer_base $output): ?array {
        return null;
    }

    /**
     * Placeholder (for the integrator): the appeal status and the appeal button while the window is open, from the
     * appeals part; the template places them in its block "appealsection".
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
