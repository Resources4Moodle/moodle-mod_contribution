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
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\integrity\card_findings;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\checks;
use mod_contribution\local\integrity\clusters;
use mod_contribution\local\integrity\decisions;
use mod_contribution\local\integrity\flag_store;
use mod_contribution\local\integrity\runner;
use mod_contribution\local\review\itemised;
use mod_contribution\local\review\lines;
use mod_contribution\local\round\round_manager;
use moodle_url;
use renderable;
use renderer_base;
use stdClass;
use templatable;

/**
 * The integrity flags page (flags.php), rendered with mod_contribution/flags_page: the flags of the teams the teacher
 * sees, the open ones first, filtered by state, round, check and team and read a page at a time (integrity-flags-4);
 * each with its round and team, the check and its weight, what it found in plain words, the people it concerns (linked
 * to their review page when the teacher reaches it), its state and the history of what teachers did, and the actions:
 * "Dismiss", "Leave a rater out", "Write to the people" and "See the team's allocation" (the team's matrix of who rates
 * whom, with the teacher reports).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flags_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var array The filters: status, roundid, checktype, groupid. */
    protected $filters;
    /** @var int The page, from 0. */
    protected $page;
    /** @var lines[] What raters wrote when asked why, by round (read_lines()). */
    protected $lines = [];

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param array $filters status, roundid, checktype, groupid (empty for all).
     * @param int $page The page, from 0.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context, array $filters = [], int $page = 0) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->filters = self::clean_filters($filters);
        $this->page = max(0, $page);
    }

    /**
     * The filters with only valid values.
     *
     * @param array $filters The filters asked for.
     * @return array status, roundid, checktype, groupid.
     */
    public static function clean_filters(array $filters): array {
        $status = (string)($filters['status'] ?? '');
        $check = (string)($filters['checktype'] ?? '');
        $severity = (string)($filters['severity'] ?? '');
        $sort = (string)($filters['sort'] ?? '');
        return [
            'status' => in_array($status, runner::STATES, true) ? $status : '',
            'roundid' => max(0, (int)($filters['roundid'] ?? 0)),
            'checktype' => in_array($check, [...checks::NAMES, card_findings::CARD], true) ? $check : '',
            'groupid' => max(0, (int)($filters['groupid'] ?? 0)),
            // The clusters' own filters and order.
            'severity' => in_array($severity, [check_base::INFO, check_base::WARN, check_base::HIGH], true) ? $severity : '',
            'minsize' => max(0, min(1000, (int)($filters['minsize'] ?? 0))),
            'sort' => in_array($sort, clusters::SORTS, true) && $sort !== clusters::SORTS[0] ? $sort : '',
        ];
    }

    /**
     * The page's address with the filters (and a page).
     *
     * @param int $page The page.
     * @return moodle_url
     */
    public function url(int $page = 0): moodle_url {
        $params = ['id' => $this->cm->id] + array_filter($this->filters);
        if ($page) {
            $params['page'] = $page;
        }
        return new moodle_url('/mod/contribution/flags.php', $params);
    }

    /**
     * The filters' choices, each with the one chosen.
     *
     * @param stdClass[] $rounds The activity's rounds.
     * @param int[]|null $allowed The viewer's groups, or null.
     * @return array {status, roundid, checktype, groupid: [{value, label, selected}]}
     */
    protected function export_filters(array $rounds, ?array $allowed): array {
        $options = function (array $choices, $chosen, string $all): array {
            $out = [['value' => '', 'label' => $all, 'selected' => $chosen === '' || $chosen === 0]];
            foreach ($choices as $value => $label) {
                $out[] = ['value' => (string)$value, 'label' => $label, 'selected' => (string)$value === (string)$chosen];
            }
            return $out;
        };
        $states = [];
        foreach (runner::STATES as $state) {
            $states[$state] = get_string('flags_filter_state_' . $state, 'mod_contribution');
        }
        $roundnames = [];
        foreach ($rounds as $round) {
            if (\mod_contribution\local\calculation\engine::finished($round)) {
                $roundnames[(int)$round->id] = format_string($round->name, true, ['context' => $this->context]);
            }
        }
        $checknames = [];
        foreach (checks::NAMES as $name) {
            $checknames[$name] = get_string('settings_integrity_' . $name, 'mod_contribution');
        }
        if (array_filter($rounds, [itemised::class, 'guards'])) {
            $checknames[card_findings::CARD] = get_string('flags_check_card', 'mod_contribution');
        }
        $teams = array_map(
            fn($name) => format_string($name, true, ['context' => $this->context]),
            flag_store::teams($this->contribution, $allowed)
        );
        $all = fn(string $key) => get_string('flags_filter_' . $key, 'mod_contribution');
        $severities = [];
        foreach ([check_base::HIGH, check_base::WARN, check_base::INFO] as $severity) {
            $severities[$severity] = get_string('flags_severity_' . $severity, 'mod_contribution');
        }
        $sizes = [];
        foreach ([2, 3, 4, 6, 10] as $size) {
            $sizes[$size] = get_string('flags_filter_minsize_n', 'mod_contribution', $size);
        }
        $sorts = [];
        foreach (array_slice(clusters::SORTS, 1) as $sort) {
            $sorts[$sort] = get_string('flags_sort_' . $sort, 'mod_contribution');
        }
        return [
            'status' => $options($states, $this->filters['status'], $all('all')),
            'roundid' => $options($roundnames, $this->filters['roundid'], $all('allrounds')),
            'checktype' => $options($checknames, $this->filters['checktype'], $all('allchecks')),
            'groupid' => $options($teams, $this->filters['groupid'], $all('allteams')),
            'severity' => $options($severities, $this->filters['severity'], $all('allseverities')),
            'minsize' => $options($sizes, $this->filters['minsize'], $all('anysize')),
            'sort' => $options($sorts, $this->filters['sort'], get_string('flags_sort_severity', 'mod_contribution')),
        ];
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array {cmid, actionurl, filters, flags: [{round, team, check, severity, severityclass, found, lines,
     *     people: [{name, url}], open, state, history: [{text}], hashistory, dismissurl, excludeurl, messageurl,
     *     matrixurl}], hasflags, opentext, totaltext, paging}
     */
    public function export_for_template(renderer_base $output): array {
        global $USER, $DB;
        $viewer = (int)$USER->id;
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        $allowed = group_access::allowed_groups($this->cm, $viewer);
        // Clusters of linked students, 50 to a page, counted, filtered and sorted in SQL.
        clusters::ensure($this->contribution);
        $total = clusters::count($this->contribution, $allowed, $this->filters);
        $page = clusters::page(
            $this->contribution,
            $allowed,
            $this->filters,
            $this->filters['sort'] ?: clusters::SORTS[0],
            $this->page,
            clusters::PERPAGE
        );
        $bycluster = clusters::flags_of($this->contribution, $allowed, $this->filters, array_column($page, 'clusterid'));
        $flags = [];
        foreach ($bycluster as $clusterflags) {
            $flags += $clusterflags;
        }

        // Everything the page names, read at once.
        $userids = [];
        $groupids = [];
        foreach ($flags as $flag) {
            $details = json_decode((string)$flag->details, true) ?: [];
            $subjects = json_decode((string)$flag->subjects, true) ?: [];
            $userids = array_merge(
                $userids,
                $subjects,
                flag_store::people($flag),
                flag_store::raters($flag),
                lines::people_of($flag)
            );
            $userids[] = (int)$flag->reviewedby;
            foreach (flag_store::history($flag) as $entry) {
                $userids[] = (int)($entry['userid'] ?? 0);
                $userids[] = (int)($entry['rater'] ?? 0);
            }
            $groupids[] = (int)$flag->groupid;
            $groupids[] = (int)($details['card'] ?? 0);
        }
        $names = flag_store::user_names($userids);
        $teams = flag_store::group_names($groupids);
        $people = [];
        foreach ($flags as $flag) {
            foreach (flag_store::people($flag) as $userid) {
                $people[$userid] = $userid;
            }
        }
        // The review link of a person: the feature review_person (everyone's results, a result, in the viewer's
        // groups).
        $reachable = [];
        if ($people && features::can_see_all_results($this->context, $viewer)) {
            [$in, $params] = $DB->get_in_or_equal(array_values($people), SQL_PARAMS_NAMED);
            $finals = $DB->get_records_select_menu(
                'contribution_result',
                "contributionid = :c AND roundid = 0 AND criterionid = 0 AND userid $in",
                $params + ['c' => $this->contribution->id],
                '',
                'userid, groupid'
            );
            foreach ($finals as $userid => $groupid) {
                $reachable[(int)$userid] = $allowed === null || in_array((int)$groupid, array_map('intval', $allowed), true);
            }
        }
        $this->read_lines($flags, $rounds);
        $matrix = [];
        $clusters = [];
        $candecide = decisions::can_change($this->context, $viewer);
        foreach ($page as $summary) {
            $clusterflags = $bycluster[$summary->clusterid] ?? [];
            $rows = [];
            $checknames = [];
            $roundnames = [];
            foreach ($clusterflags as $flag) {
                $round = $rounds[(int)$flag->roundid];
                $rows[] = $this->export_flag($flag, $round, $names, $teams, $reachable, $allowed, $matrix);
                $checknames[$flag->checktype] = flag_store::check_name($flag);
                $roundnames[(int)$round->id] = format_string($round->name, true, ['context' => $this->context]);
            }
            // The raters of a round hidden from the teachers too stay unnamed.
            $members = flag_store::named($clusterflags, $rounds);
            $clusters[] = [
                'clusterid' => $summary->clusterid,
                'id' => 'mod_contribution-cluster-' . $summary->clusterid,
                'severity' => get_string(
                    'flags_severity_' . [3 => 'high', 2 => 'warn', 1 => 'info'][$summary->severity],
                    'mod_contribution'
                ),
                'severityclass' => [3 => 'danger', 2 => 'warning', 1 => 'info'][$summary->severity],
                // A flag of a round hidden from the teachers too says how many people it names, not how many it is
                // about.
                'heading' => $summary->size || !$clusterflags || !itemised::guards($rounds[(int)reset($clusterflags)->roundid])
                    ? get_string('cluster_heading', 'mod_contribution', (object)['size' => $summary->size,
                        'flags' => $summary->flags, 'rounds' => $summary->rounds])
                    : get_string('cluster_heading_unnamed', 'mod_contribution', $summary->flags),
                'checks' => implode(', ', $checknames),
                'rounds' => implode(', ', $roundnames),
                'members' => array_map(fn($userid) => ['name' => $names[$userid] ?? '-', 'url' => !empty($reachable[$userid])
                    ? (new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id, 'userid' => $userid]))->out(false)
                    : null], $members),
                'heatmaps' => $this->heatmaps($clusterflags, $rounds, $members, $names),
                'flags' => $rows,
            ];
        }
        $paging = '';
        if ($total > clusters::PERPAGE) {
            $paging = $output->render(new \paging_bar($total, $this->page, clusters::PERPAGE, $this->url()));
        }
        $matching = count(clusters::matching_flags($this->contribution, $allowed, $this->filters));
        // A decision that changes results is not made on the flags of a round hidden from the teachers too.
        $changes = $candecide && (!$flags || array_filter($flags, fn($flag) => !itemised::guards($rounds[(int)$flag->roundid])));
        $notes = flag_store::note_count($this->contribution, $allowed);
        return [
            'cmid' => (int)$this->cm->id,
            'sesskey' => sesskey(),
            'selectclass' => theme_classes::select(),
            'actionurl' => (new moodle_url('/mod/contribution/flags.php'))->out(false),
            'filters' => $this->export_filters($rounds, $allowed),
            'filtervalues' => array_values(array_map(
                fn($name, $value) => ['name' => $name, 'value' => (string)$value],
                array_keys(array_filter($this->filters)),
                array_filter($this->filters)
            )),
            'clusters' => $clusters,
            'waits' => itemised::notices($rounds, 'flags_waits', $this->context, true),
            'hasflags' => !empty($clusters),
            'kinds' => array_values(array_map(
                fn($kind) => ['value' => $kind,
                'label' => get_string('decision_kind_' . $kind, 'mod_contribution')],
                array_filter(decisions::KINDS, fn($kind) => $changes || !in_array($kind, decisions::CHANGES, true))
            )),
            'weighs' => $changes || !$candecide,
            'matchingtext' => get_string('flags_selectmatching', 'mod_contribution', $matching),
            'opentext' => get_string('flags_opencount', 'mod_contribution', flag_store::open_count($this->contribution, $allowed))
                . ($notes ? ' ' . get_string('flags_notescount', 'mod_contribution', $notes) : ''),
            'totaltext' => get_string('clusters_shown', 'mod_contribution', (object)['shown' => count($clusters),
                'total' => $total]),
            'paging' => $paging,
            'decisions' => $this->recent_decisions($names),
        ];
    }


    /**
     * Reads what the raters of the page's flags wrote when asked why, a round's cards at once.
     *
     * @param stdClass[] $flags The flags of the page.
     * @param stdClass[] $rounds The activity's rounds.
     * @return void
     */
    protected function read_lines(array $flags, array $rounds): void {
        $cards = [];
        foreach (array_filter($flags, [lines::class, 'belong_to']) as $flag) {
            $cards[(int)$flag->roundid][] = flag_store::card($flag);
        }
        foreach ($cards as $roundid => $groups) {
            $this->lines[$roundid] = new lines($rounds[$roundid], array_values(array_unique($groups)));
        }
    }

    /**
     * The evidence of a cluster: per round of its flags, a table of who gave whom what against the other raters, among
     * the members; none for a cluster larger than clusters:HEATMAP_MAX or a round anonymous to everyone.
     *
     * @param stdClass[] $flags The cluster's flags.
     * @param stdClass[] $rounds The activity's rounds.
     * @param int[] $members The members.
     * @param string[] $names id => full name.
     * @return array[] {round, people: [{name}], rows: [{name, cells: [{text, class}]}]}
     */
    protected function heatmaps(array $flags, array $rounds, array $members, array $names): array {
        if (count($members) > clusters::HEATMAP_MAX || count($members) < 2) {
            return [];
        }
        $out = [];
        foreach (array_unique(array_map(fn($f) => (int)$f->roundid, $flags)) as $roundid) {
            $round = $rounds[$roundid];
            if ($round->anonymity === 'anon_all') {
                continue;
            }
            $map = clusters::heatmap($round, $members);
            if (!$map) {
                continue;
            }
            $rows = [];
            foreach ($members as $raterid) {
                $cells = [];
                foreach ($members as $rateeid) {
                    $value = $map[$raterid][$rateeid] ?? null;
                    $cells[] = ['text' => $value === null ? '-' : ($value > 0 ? '+' : '') . format_float($value, 2),
                        'class' => $value === null || abs($value) < 0.15 ? '' : ($value > 0 ? 'mod_contribution-heat-up'
                            : 'mod_contribution-heat-down')];
                }
                $rows[] = ['name' => $names[$raterid] ?? '-', 'cells' => $cells];
            }
            $out[] = ['round' => format_string($round->name, true, ['context' => $this->context]),
                'people' => array_map(fn($userid) => ['name' => $names[$userid] ?? '-'], $members), 'rows' => $rows];
        }
        return $out;
    }

    /**
     * The activity's recent decisions, each with "Undo" while it is in effect.
     *
     * @param string[] $names id => full name, read for the page.
     * @return array[] {text, undourl}
     */
    protected function recent_decisions(array $names): array {
        $out = [];
        foreach (decisions::recent($this->contribution) as $decision) {
            $params = json_decode((string)$decision->params, true) ?: [];
            $user = $names[(int)$decision->userid] ?? fullname(\core_user::get_user((int)$decision->userid));
            $a = (object)['kind' => get_string('decision_kind_' . $decision->kind, 'mod_contribution'), 'name' => $user,
                'time' => userdate((int)$decision->timecreated), 'members' => count(json_decode(
                    (string)$decision->members,
                    true
                ) ?: []), 'done' => (int)($params['done'] ?? 0) + (int)($params['proposed'] ?? 0),
                'refused' => (int)($params['refused'] ?? 0), 'note' => (string)$decision->note];
            $out[] = ['text' => get_string(
                'decision_summary' . ($decision->status === decisions::UNDONE ? '_undone' : ''),
                'mod_contribution',
                $a
            ), 'undourl' => $decision->status === decisions::APPLIED ? (new moodle_url(
                '/mod/contribution/flags.php',
                ['id' => $this->cm->id, 'do' => 'undo', 'decisionid' => $decision->id]
            ))->out(false) : null];
        }
        return $out;
    }

    /**
     * One flag's row.
     *
     * @param stdClass $flag The flag.
     * @param stdClass $round Its round.
     * @param string[] $names id => full name.
     * @param string[] $teams id => team name (raw).
     * @param bool[] $reachable person => whether the viewer reaches their review page.
     * @param int[]|null $allowed The viewer's groups, or null.
     * @param bool[] $matrix round id => whether the viewer reaches its allocation page (filled as rounds come).
     * @return array
     */
    protected function export_flag(
        stdClass $flag,
        stdClass $round,
        array $names,
        array $teams,
        array $reachable,
        ?array $allowed,
        array &$matrix
    ): array {
        global $USER;
        $viewer = (int)$USER->id;
        $isopen = $flag->status === runner::OPEN;
        $people = [];
        foreach (flag_store::people($flag) as $userid) {
            $people[] = ['name' => $names[$userid] ?? '-', 'url' => !empty($reachable[$userid]) ? (new moodle_url(
                '/mod/contribution/review.php',
                ['id' => $this->cm->id, 'userid' => $userid]
            ))->out(false) : null];
        }
        // In a round anonymous to everyone the raters stay unnamed: only the people rated are listed.
        $details = json_decode((string)$flag->details, true) ?: [];
        $aboutrated = isset($details['person']) || isset($details['people']);
        if ($round->anonymity === 'anon_all' && (!$aboutrated || itemised::flag_waits($flag, $round))) {
            $people = [];
        }
        // The history; a dismissal is the flag's state already (a flag is dismissed once).
        $history = [];
        foreach (flag_store::history($flag) as $entry) {
            if (($entry['action'] ?? '') !== flag_store::ACTION_DISMISS) {
                $history[] = ['text' => flag_store::describe_action($entry, $round, $names)];
            }
        }
        if (!isset($matrix[(int)$round->id])) {
            $matrix[(int)$round->id] = features::can('allocation', $this->contribution, $this->cm, $this->context, $viewer, $round);
        }
        $do = fn(string $action) => (new moodle_url('/mod/contribution/flags.php', ['id' => $this->cm->id, 'do' => $action,
            'flagid' => $flag->id]))->out(false);
        $state = get_string('flags_state_' . $flag->status, 'mod_contribution');
        if ($flag->status === runner::DISMISSED) {
            $state = get_string('flags_state_dismissed', 'mod_contribution', (object)['name' => $names[(int)$flag->reviewedby]
                ?? '-', 'time' => userdate((int)$flag->timereviewed), 'note' => (string)$flag->note]);
        }
        $teamname = $flag->groupid ? format_string($teams[(int)$flag->groupid] ?? '-', true, ['context' => $this->context]) : '-';
        return [
            'flagid' => (int)$flag->id,
            'round' => format_string($round->name, true, ['context' => $this->context]),
            'team' => $teamname,
            'check' => flag_store::check_name($flag),
            'severity' => get_string('flags_severity_' . $flag->severity, 'mod_contribution'),
            'severityclass' => ['high' => 'danger', 'warn' => 'warning', 'info' => 'info'][$flag->severity] ?? 'info',
            'found' => flag_store::describe($flag, $round, $names, $teams),
            'lines' => array_map(
                fn($line) => ['text' => $line],
                isset($this->lines[(int)$round->id]) ? $this->lines[(int)$round->id]->of_flag($flag, $names) : []
            ),
            'people' => $people,
            'open' => $isopen,
            'state' => $state,
            'history' => $history,
            'hashistory' => !empty($history),
            'dismissurl' => $isopen ? $do('dismiss') : null,
            'excludeurl' => flag_store::can_exclude($flag, $round, $this->context, $viewer, $allowed) ? $do('exclude') : null,
            'messageurl' => in_array($flag->status, flag_store::MESSAGEABLE, true) ? $do('message') : null,
            'matrixurl' => $matrix[(int)$round->id] && $flag->groupid ? (new moodle_url('/mod/contribution/allocation.php', [
                'id' => $this->cm->id, 'roundid' => $round->id, 'teamid' => $flag->groupid]))->out(false) : null,
            'matrixlabel' => get_string('flags_matrix', 'mod_contribution', $teamname),
        ];
    }
}
