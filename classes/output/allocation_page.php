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
use core_reportbuilder\system_report_factory;
use mod_contribution\form\team_picker_form;
use mod_contribution\local\group_access;
use mod_contribution\local\participation\progress;
use mod_contribution\local\round\allocation_store;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\preview_store;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\snapshot;
use mod_contribution\local\rules\allocation;
use mod_contribution\local\rules\membership;
use mod_contribution\local\rules\warning;
use mod_contribution\local\status;
use mod_contribution\reportbuilder\local\systemreports\pairs;
use mod_contribution\reportbuilder\local\systemreports\teams;
use moodle_url;
use single_button;
use stdClass;

/**
 * The allocation page of a round (allocation.php, Section 7.4, owner's decision D21).
 *
 * Before the round opens it shows the stored preview of the allocation against the course's groups
 * now (local\round\preview_store); once open, the frozen pairs with aliases and the membership changes
 * since opening (Section 6.3). At the top: the rules in words, the checks and the summary. Then a
 * matrix of who rates whom: every person for up to MATRIX_MAX people, otherwise the matrix of one team
 * chosen with a type-to-search box (and the one team's matrix whenever a team is asked for, as an integrity flag's
 * link does). Then the Pairs and Teams tables, built on Moodle's report builder
 * (filters, sorting, paging, download), and for managers the forms to change single pairs.
 *
 * Once the round has opened, the page is also the round's progress page ("See progress and remind", M5.1-25):
 * each pair of the matrix shows its rater's status as a mark, by colour and by shape, with a legend above the
 * matrix, and the progress summary at the top counts the raters by mark and the teams whose grades have come
 * from a linked activity (local\participation\progress; the owner's look OL-3, DECISIONS M5.2-01 to M5.2-04).
 * A viewer limited to their own groups sees and counts only those groups.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allocation_page implements renderable, templatable {
    /** @var int Up to this many people the matrix shows everyone (Section 7.4); above it, one team at a time. */
    const MATRIX_MAX = 60;

    /** @var int How many people or teams a check names before "and N more". */
    const CONCERNS_SHOWN = 10;

    /** @var stdClass The activity. */
    protected $contribution;
    /** @var stdClass The round. */
    protected $round;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var string HTML of the forms shown under the page (primary teams, pair edits), already rendered. */
    protected $forms;
    /** @var int[]|null The viewer's groups when limited to them (separate groups), or null for all. */
    protected $allowed;
    /** @var int The team whose matrix is shown when the round is too large for the whole matrix (0: none chosen). */
    protected $teamid;
    /** @var bool Whether to render the two tables (the page does; some tests leave them out). */
    protected $withreports;
    /** @var stdClass|null The state, once worked out. */
    protected $state = null;
    /** @var string[] The marks the matrix shows (for the legend), mark => mark. */
    protected $marksshown = [];

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param string $forms HTML of the forms to show (rendered by the page script).
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for all.
     * @param int $teamid The team of the one-team matrix, 0 for none.
     * @param bool $withreports Whether to render the Pairs and Teams tables.
     */
    public function __construct(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        string $forms = '',
        ?array $allowed = null,
        int $teamid = 0,
        bool $withreports = true
    ) {
        $this->contribution = $contribution;
        $this->round = $round;
        $this->context = $context;
        $this->forms = $forms;
        $this->allowed = $allowed;
        $this->teamid = $teamid;
        $this->withreports = $withreports;
    }

    /**
     * The allocation as it stands: the stored preview before opening (made again when out of date),
     * the snapshot and the frozen pairs after.
     *
     * @return stdClass {locked, membership, summary, warnings (warning[], before opening only)}
     */
    public function get_state(): stdClass {
        if ($this->state !== null) {
            return $this->state;
        }
        $locked = lifecycle::is_locked($this->round);
        $made = null;
        if ($locked) {
            $membership = membership::from_snapshot($this->contribution, $this->round, $this->context);
            $summary = allocation_store::summary($this->round, $membership);
            $warnings = [];
        } else {
            $preview = preview_store::get($this->contribution, $this->round, $this->context);
            $membership = $preview->membership;
            $summary = $preview->summary;
            $warnings = $preview->warnings;
            // A preview made in this request but not stored (another change held the lock) is used as it is.
            $made = $preview->stored ? null : $preview->allocation;
        }
        $this->state = (object)['locked' => $locked, 'membership' => $membership, 'summary' => $summary,
            'warnings' => $warnings, 'made' => $made];
        if ($this->allowed !== null) {
            // A viewer limited to their groups sees the summary of the pairs they may see.
            $this->state->summary = $this->get_allocation()->summary();
        }
        return $this->state;
    }

    /**
     * The pairs the viewer may see, of some raters or of everyone: for a viewer limited to their own
     * groups, only the pairs in which the rater or the person rated is in one of those groups (finding
     * C6, review pass 2 W1).
     *
     * @param int[]|null $raterids The raters, or null for every pair.
     * @return allocation
     */
    public function get_allocation(?array $raterids = null): allocation {
        $state = $this->get_state();
        $membership = $state->membership;
        if ($state->locked) {
            $allocation = allocation_store::load_some($this->round, $membership, $raterids);
        } else if ($state->made) {
            $allocation = $raterids === null ? $state->made : $state->made->only_raters($raterids);
        } else {
            $allocation = preview_store::load($this->round, $membership, $raterids);
        }
        if ($this->allowed !== null) {
            $allocation = $allocation->restricted_to(group_access::people_of($membership, $this->allowed));
        }
        return $allocation;
    }

    /**
     * The participation buttons of an open round: Remind pending now and Add backup raters (M5), each shown
     * exactly when its action is allowed for the viewer (local\features).
     *
     * @param int $cmid The course module.
     * @return array {buttons: [{label, url}], hasbuttons}
     */
    protected function participation_buttons(int $cmid): array {
        global $USER;
        $cm = get_fast_modinfo($this->contribution->course)->get_cm($cmid);
        $buttons = [];
        foreach (['remind' => 'remind_pending', 'backup' => 'backup_raters'] as $do => $feature) {
            if (
                \mod_contribution\local\features::can(
                    $feature,
                    $this->contribution,
                    $cm,
                    $this->context,
                    (int)$USER->id,
                    $this->round
                )
            ) {
                $buttons[] = ['label' => get_string('allocation_' . $do, 'mod_contribution'),
                    'url' => (new moodle_url('/mod/contribution/allocation.php', ['id' => $cmid, 'roundid' => $this->round->id,
                        'do' => $do]))->out(false)];
            }
        }
        return ['buttons' => $buttons, 'hasbuttons' => !empty($buttons)];
    }

    /**
     * Whether the whole matrix is shown: the people the viewer may see are at most MATRIX_MAX.
     *
     * @param membership $membership The membership.
     * @return bool
     */
    public function shows_whole_matrix(membership $membership): bool {
        $people = $this->allowed === null ? count($membership->get_participants())
            : count(group_access::people_of($membership, $this->allowed));
        return $people <= self::MATRIX_MAX;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/allocation_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $cmid = (int)$this->context->instanceid;
        // The forms show exactly when their action is allowed (local\features, audit item #21).
        $canmanage = \mod_contribution\local\features::can(
            'allocation_edit',
            $this->contribution,
            get_fast_modinfo($this->contribution->course)->get_cm($cmid),
            $this->context,
            (int)$USER->id,
            $this->round
        );
        $state = $this->get_state();
        $membership = $state->membership;
        $type = round_manager::get_type($this->round->roundtype);

        $roundrules = round_manager::get_rules((int)$this->round->id);
        $names = self::rule_names((int)$this->contribution->course, $roundrules);
        $rules = [];
        foreach ($roundrules as $rule) {
            $rules[] = ['sentence' => $rule->to_sentence($names), 'disabled' => !$rule->enabled];
        }
        $status = status::round($this->contribution, $this->round, $this->context, (int)$USER->id);
        $summary = $state->summary;

        $data = [
            'cmid' => $cmid,
            'roundid' => (int)$this->round->id,
            'roundname' => format_string($this->round->name, true, ['context' => $this->context]),
            'name' => format_string($this->round->name, true, ['context' => $this->context]),
            'typename' => $type->get_name(),
            'chips' => status_export::chips($status->chips),
            'next' => status_export::next($status->next, $cmid),
            'groupslimited' => $this->allowed === null ? null : ['message' => get_string('groupslimited', 'mod_contribution'),
                'closebutton' => false, 'announce' => false],
            'locked' => $state->locked,
            'canmanage' => $canmanage,
            'backurl' => (new moodle_url('/mod/contribution/view.php', ['id' => $cmid, 'action' => 'rounds']))->out(false),
            // Remind pending now (Section 9.9) and Add backup raters (Section 9.5), M5: each when its action is allowed.
            'participation' => $this->participation_buttons($cmid),
            'rules' => $rules,
            'hasrules' => !empty($rules),
            'warnings' => $this->export_warnings($state->warnings, $membership),
            'haswarnings' => !empty($state->warnings),
            'hasblocking' => warning::any_blocking($state->warnings),
            'notready' => !$state->locked && $this->round->status === lifecycle::DRAFT,
            'summary' => [
                'pairs' => $summary->pairs,
                'required' => $summary->required,
                'optional' => $summary->optional,
                'perrater' => (array)$summary->perrater,
                'perratee' => (array)$summary->perratee,
            ],
            'forms' => $this->forms,
            'hasforms' => $this->forms !== '',
            'matrix' => null,
            'teammatrix' => null,
            'reports' => null,
        ];
        $data['changes'] = $state->locked ? $this->export_changes($membership, $output) : null;

        // A team asked for (an integrity flag's "See the allocation of the team", Section 11) shows that team's matrix
        // even when the whole matrix would fit.
        if (!$this->teamid && $this->shows_whole_matrix($membership)) {
            $allocation = $this->get_allocation();
            $people = $this->allowed === null ? array_keys($membership->get_participants())
                : $this->visible_people($allocation, $membership);
            $raters = array_values(array_unique(array_merge($people, $allocation->get_raters())));
            $data['matrix'] = $this->export_matrix($allocation, $membership, $raters, $people);
        } else {
            $data['teammatrix'] = $this->export_team_matrix($membership);
        }
        // After the matrix, whose marks the legend lists; the legend sits in the matrix's header, which stays in view
        // while the matrix scrolls (the owner's look of 29 Nov 2026).
        $data['progress'] = $this->export_progress();
        if ($data['progress']) {
            $legend = ['haslegend' => true, 'legend' => $data['progress']['legend']];
            if ($data['matrix']) {
                $data['matrix'] = $legend + $data['matrix'];
            }
            if (!empty($data['teammatrix']['matrix'])) {
                $data['teammatrix']['matrix'] = $legend + $data['teammatrix']['matrix'];
            }
        }
        if ($this->withreports) {
            $data['reports'] = [
                'pairs' => $this->render_report(pairs::class, 'pairs'),
                'teams' => $this->render_report(teams::class, 'teams'),
            ];
        }
        return $data;
    }

    /**
     * Renders one of the two tables.
     *
     * @param string $class The system report's class.
     * @param string $area Its area (pairs or teams).
     * @return string HTML
     */
    protected function render_report(string $class, string $area): string {
        $report = system_report_factory::create(
            $class,
            $this->context,
            'mod_contribution',
            $area,
            (int)$this->round->id,
            ['roundid' => (int)$this->round->id]
        );
        return $report->output();
    }

    /**
     * The people shown in the whole matrix for a limited viewer: the members of their groups and the
     * people of the pairs they may see.
     *
     * @param allocation $allocation The pairs shown.
     * @param membership $membership The membership.
     * @return int[] User ids.
     */
    protected function visible_people(allocation $allocation, membership $membership): array {
        $people = group_access::people_of($membership, $this->allowed ?? []);
        foreach ($allocation->get_pairs() as $raterid => $ratees) {
            $people = array_merge($people, [$raterid], array_keys($ratees));
        }
        return array_values(array_intersect(array_keys($membership->get_participants()), array_unique($people)));
    }

    /**
     * The round's progress at a glance, once it has opened (M5.2): the raters counted by mark, each with the share of
     * a bar, the teams whose grades have come from a linked activity, and the legend of the matrix's marks (the
     * marks always shown, and "not required" when the matrix has it). A viewer limited to their own groups counts
     * only those groups. Null before the round opens.
     *
     * @return array|null {raterstext, lines: [{key, glyph, class, name, label, count, counttext, percent}], teamgrades:
     *     null or {label, counttext, percent, problem}, legend: [{key, glyph, class, name}]}
     */
    protected function export_progress(): ?array {
        $summary = progress::summary($this->contribution, $this->round, $this->get_state()->membership, $this->allowed);
        if ($summary === null) {
            return null;
        }
        $percent = fn(int $part, int $whole): int => $whole ? (int)round(100 * $part / $whole) : 0;
        $lines = [];
        foreach ($summary->counts as $mark => $count) {
            if ($mark === progress::NOTREQUIRED && !$count) {
                continue;
            }
            $lines[] = progress::export_mark($mark) + [
                'label' => get_string('progress_' . $mark, 'mod_contribution'),
                'count' => $count,
                'counttext' => get_string('progress_count', 'mod_contribution', (object)['count' => $count,
                    'total' => $summary->raters]),
                'percent' => $percent($count, $summary->raters),
            ];
        }
        $teamgrades = null;
        if ($summary->teamgrades) {
            $received = $summary->teamgrades;
            $teamgrades = [
                'label' => $received->activity !== ''
                    ? get_string('progress_teamgrades', 'mod_contribution', $received->activity)
                    : get_string('progress_teamgrades_noname', 'mod_contribution'),
                'counttext' => $received->problem
                    ? get_string('flag_' . $received->problem, 'mod_contribution')
                    : get_string('progress_teamgrades_count', 'mod_contribution', $received),
                'percent' => $received->problem ? 0 : $percent($received->received, $received->teams),
                'problem' => $received->problem !== null,
            ];
        }
        return [
            'raterstext' => get_string(
                $this->allowed === null ? 'progress_raters' : 'progress_raters_limited',
                'mod_contribution',
                $summary->raters
            ),
            'lines' => $lines,
            'teamgrades' => $teamgrades,
            'legend' => progress::legend(array_values($this->marksshown)),
        ];
    }

    /**
     * Checks with the people and teams they concern; long lists are cut after CONCERNS_SHOWN names.
     *
     * @param warning[] $warnings The findings.
     * @param membership $membership The membership.
     * @return array
     */
    protected function export_warnings(array $warnings, membership $membership): array {
        $out = [];
        foreach ($warnings as $warning) {
            $total = count($warning->userids) + count($warning->groupids);
            $people = array_values($membership->get_names(array_slice($warning->userids, 0, self::CONCERNS_SHOWN)));
            $teams = array_map(
                fn($id) => $membership->team_name($id),
                array_slice($warning->groupids, 0, max(0, self::CONCERNS_SHOWN - count($people)))
            );
            $shown = array_merge($people, $teams);
            $concerns = implode(', ', $shown);
            if ($total > count($shown)) {
                $concerns = get_string('concernsmore', 'mod_contribution', (object)['names' => $concerns,
                    'more' => $total - count($shown)]);
            }
            $out[] = [
                'code' => $warning->code,
                'level' => $warning->level,
                'levellabel' => get_string('warninglevel_' . $warning->level, 'mod_contribution'),
                'alertclass' => match ($warning->level) {
                    warning::BLOCKING => 'alert-danger',
                    warning::WARNING => 'alert-warning',
                    default => 'alert-info',
                },
                'message' => $warning->get_message(),
                'concerns' => $concerns,
            ];
        }
        return $out;
    }

    /**
     * A matrix: raters as rows, people rated as columns (Section 7.4). Once the round has opened, each pair carries
     * its rater's status as a mark (local\participation\progress), and its label names the status too.
     *
     * @param allocation $allocation The pairs.
     * @param membership $membership The membership.
     * @param int[] $raters The rows.
     * @param int[] $ratees The columns.
     * @return array {columns, rows}
     */
    protected function export_matrix(allocation $allocation, membership $membership, array $raters, array $ratees): array {
        $usernames = $membership->get_names(array_values(array_unique(array_merge($raters, $ratees))));
        $locked = $this->round && lifecycle::is_locked($this->round);
        $aliases = $locked ? allocation_store::aliases($this->round, $ratees) : [];
        // The raters' statuses: one set of queries for the whole matrix (M5.2).
        $statuses = $locked ? progress::raters($this->round, $raters) : null;
        $columns = [];
        foreach ($ratees as $rateeid) {
            $columns[] = [
                'name' => $usernames[$rateeid] ?? '',
                'team' => $membership->team_name($membership->team_of($rateeid)),
                'alias' => $aliases[$rateeid] ?? null,
            ];
        }
        $rows = [];
        foreach ($raters as $raterid) {
            $cells = [];
            $mine = $allocation->ratees_of($raterid);
            // Every rater with pairs has a status; "not required" is only a safeguard.
            $rater = $statuses === null ? null
                : ($statuses[(int)$raterid] ?? (object)['status' => progress::NOTREQUIRED, 'stored' => null]);
            foreach ($ratees as $rateeid) {
                $mark = isset($mine[$rateeid]) ? ($mine[$rateeid][1] ? 'optional' : 'required') : 'none';
                $label = get_string('matrixcell_' . $mark, 'mod_contribution', (object)[
                    'rater' => $usernames[$raterid] ?? '', 'ratee' => $usernames[$rateeid] ?? '']);
                $status = null;
                if ($rater && $mark !== 'none') {
                    $key = progress::mark_of($rater->status, $this->round);
                    $this->marksshown[$key] = $key;
                    $status = progress::export_mark($key);
                    $label = get_string('matrixcell_status', 'mod_contribution', (object)['pair' => $label,
                        'status' => progress::status_text($rater, $this->round)]);
                }
                $cells[] = [
                    'required' => $mark === 'required',
                    'optional' => $mark === 'optional',
                    'label' => $label,
                    'status' => $status,
                ];
            }
            $rows[] = [
                'name' => $usernames[$raterid] ?? '',
                'team' => $membership->team_name($membership->team_of($raterid)),
                'count' => count($mine),
                'cells' => $cells,
            ];
        }
        // The legend joins once the progress is worked out (export_for_template()).
        return ['columns' => $columns, 'rows' => $rows, 'colspan' => count($ratees) + 1, 'haslegend' => false,
            'legend' => []];
    }

    /**
     * The matrix of one team, for rounds too large for the whole matrix: the team's members as rows and
     * the people they rate as columns, ordered by team and name. The team must be one the viewer sees.
     *
     * @param membership $membership The membership.
     * @return array {picker (HTML), team (name or null), matrix (or null), notfound (bool), empty (bool)}
     */
    protected function export_team_matrix(membership $membership): array {
        $cmid = (int)$this->context->instanceid;
        $team = $membership->get_teams()[$this->teamid] ?? null;
        $visible = $this->allowed === null || in_array($this->teamid, $this->allowed, true);
        $shown = $team && $visible;
        // The picker searches the round's teams on the server (D22); it starts with the team shown.
        $picker = new team_picker_form(
            new moodle_url('/mod/contribution/allocation.php', ['id' => $cmid, 'roundid' => $this->round->id]),
            ['cmid' => $cmid, 'roundid' => (int)$this->round->id, 'teamid' => $shown ? $this->teamid : 0,
                'teamname' => $shown ? $team->name : ''],
            'get',
            '',
            ['id' => 'mod_contribution-teampicker']
        );
        $out = ['picker' => $picker->render(), 'team' => null, 'matrix' => null, 'notfound' => false, 'empty' => false];
        if (!$this->teamid) {
            return $out;
        }
        if (!$shown) {
            $out['notfound'] = true;
            return $out;
        }
        $out['team'] = $team->name;
        $raters = array_values($team->members);
        $allocation = $this->get_allocation($raters);
        $ratees = [];
        foreach ($raters as $raterid) {
            foreach (array_keys($allocation->ratees_of($raterid)) as $rateeid) {
                $ratees[$rateeid] = $rateeid;
            }
        }
        if (!$raters || !$ratees) {
            $out['empty'] = true;
            return $out;
        }
        // Columns by team (in team order), then by name.
        $names = $membership->get_names(array_values($ratees));
        $order = array_flip(array_keys($membership->get_teams()));
        $ratees = array_values($ratees);
        usort($ratees, fn($a, $b) => [$order[$membership->team_of($a)] ?? PHP_INT_MAX, \core_text::strtolower($names[$a])]
            <=> [$order[$membership->team_of($b)] ?? PHP_INT_MAX, \core_text::strtolower($names[$b])]);
        $out['matrix'] = $this->export_matrix($allocation, $membership, $raters, $ratees);
        return $out;
    }

    /**
     * Membership changes since the round opened, with the teacher's three answers as buttons: keep
     * is sent by POST at once; re-allocating and excluding lead to a confirmation first (C7). A viewer
     * limited to their own groups sees the changes of their groups and can exclude only there; keep and
     * re-allocate act on every team and are not offered to them.
     *
     * @param membership $membership The snapshot membership.
     * @param renderer_base $output The renderer.
     * @return array|null
     */
    protected function export_changes(membership $membership, renderer_base $output): ?array {
        $changes = snapshot::changes($this->contribution, $this->round, $this->context);
        if ($this->allowed !== null) {
            $mine = array_flip($this->allowed);
            $changes = array_values(array_filter(
                $changes,
                fn($c) => isset($mine[(int)$c->fromgroup]) || isset($mine[(int)$c->togroup])
            ));
        }
        if (!$changes) {
            return null;
        }
        $cmid = (int)$this->context->instanceid;
        $url = new moodle_url('/mod/contribution/allocation.php', ['id' => $cmid, 'roundid' => $this->round->id]);
        $names = $membership->get_names(array_column($changes, 'userid'));
        $items = [];
        foreach ($changes as $change) {
            $exclude = new single_button(
                new moodle_url($url, ['do' => 'exclude', 'userid' => $change->userid]),
                get_string('change_exclude', 'mod_contribution'),
                'get',
                single_button::BUTTON_SECONDARY
            );
            $items[] = [
                'name' => $names[$change->userid],
                'description' => get_string('change_' . $change->kind, 'mod_contribution', (object)[
                    'from' => $membership->team_name((int)$change->fromgroup),
                    'to' => $membership->team_name((int)$change->togroup),
                ]),
                'excludebutton' => $output->render($exclude),
            ];
        }
        $whole = $this->allowed === null;
        $acknowledged = !snapshot::needs_attention($this->round, $changes);
        return [
            'message' => get_string(
                'membershipchanges' . (count($changes) === 1 ? '_one' : ''),
                'mod_contribution',
                count($changes)
            ),
            'acknowledged' => $acknowledged,
            'items' => $items,
            'reallocatebutton' => $whole ? $output->render(new single_button(
                new moodle_url($url, ['do' => 'reallocate']),
                get_string('change_reallocate', 'mod_contribution'),
                'get',
                single_button::BUTTON_PRIMARY
            )) : '',
            'keepbutton' => $whole && !$acknowledged ? $output->render(new single_button(
                new moodle_url($url, ['do' => 'keep']),
                get_string('change_keep', 'mod_contribution'),
                'post',
                single_button::BUTTON_SECONDARY
            )) : '',
        ];
    }

    /**
     * Names of the course's groups, groupings and roles, for rule sentences: of every group and grouping,
     * or only of those some rules name (a course with a thousand teams need not format them all).
     *
     * @param int $courseid The course.
     * @param \mod_contribution\local\rules\rule[]|null $rules The rules, or null for every group and grouping.
     * @return array ['group' => [id => name], 'grouping' => ..., 'role' => ...]
     */
    public static function rule_names(int $courseid, ?array $rules = null): array {
        global $DB;
        $names = ['group' => [], 'grouping' => [], 'role' => []];
        $names['role'] = role_get_names(\context_course::instance($courseid), ROLENAME_ALIAS, true);
        if ($rules === null) {
            foreach (groups_get_all_groups($courseid, 0, 0, 'g.id, g.name') as $group) {
                $names['group'][(int)$group->id] = format_string($group->name);
            }
            foreach (groups_get_all_groupings($courseid) as $grouping) {
                $names['grouping'][(int)$grouping->id] = format_string($grouping->name);
            }
            return $names;
        }
        $ids = ['group' => [], 'grouping' => []];
        foreach ($rules as $rule) {
            foreach ([[$rule->ratersettype, $rule->raterparam], [$rule->rateesettype, $rule->rateeparam]] as [$type, $param]) {
                if (isset($ids[$type]) && $param) {
                    $ids[$type][] = (int)$param;
                }
            }
        }
        foreach (['group' => 'groups', 'grouping' => 'groupings'] as $kind => $table) {
            if ($ids[$kind]) {
                foreach ($DB->get_records_list($table, 'id', array_unique($ids[$kind]), '', 'id, courseid, name') as $row) {
                    if ((int)$row->courseid === $courseid) {
                        $names[$kind][(int)$row->id] = format_string($row->name);
                    }
                }
            }
        }
        return $names;
    }
}
