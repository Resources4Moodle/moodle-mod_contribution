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
use mod_contribution\local\integrity\checks;
use mod_contribution\local\integrity\flag_store;
use mod_contribution\local\integrity\runner;
use mod_contribution\local\round\round_manager;
use moodle_url;
use renderable;
use renderer_base;
use stdClass;
use templatable;

/**
 * The integrity flags page (flags.php; Section 11, M6-D3), rendered with mod_contribution/flags_page: the flags of the
 * teams the teacher sees, the open ones first, filtered by state, round, check and team and read a page at a time
 * (integrity-flags-4); each with its round and team, the check and its weight, what it found in plain words, the
 * people it concerns (linked to their review page when the teacher reaches it), its state and the history of what
 * teachers did, and the actions: "Dismiss", "Leave a rater out", "Write to the people" and "See the team's
 * allocation" (the team's matrix of who rates whom; the ratings heatmap of Section 11 is M8's, with the teacher reports).
 * A flag never changes a grade and never blocks a release.
 *
 * Every name, team and review link of a page is read at once: one query for the names, one for the teams, one for the
 * people's results.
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
        return [
            'status' => in_array($status, runner::STATES, true) ? $status : '',
            'roundid' => max(0, (int)($filters['roundid'] ?? 0)),
            'checktype' => in_array($check, checks::NAMES, true) ? $check : '',
            'groupid' => max(0, (int)($filters['groupid'] ?? 0)),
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
        $teams = array_map(
            fn($name) => format_string($name, true, ['context' => $this->context]),
            flag_store::teams($this->contribution, $allowed)
        );
        $all = fn(string $key) => get_string('flags_filter_' . $key, 'mod_contribution');
        return [
            'status' => $options($states, $this->filters['status'], $all('all')),
            'roundid' => $options($roundnames, $this->filters['roundid'], $all('allrounds')),
            'checktype' => $options($checknames, $this->filters['checktype'], $all('allchecks')),
            'groupid' => $options($teams, $this->filters['groupid'], $all('allteams')),
        ];
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array {cmid, actionurl, filters, flags: [{round, team, check, severity, severityclass, found, people:
     *     [{name, url}], open, state, history: [{text}], hashistory, dismissurl, excludeurl, messageurl, matrixurl}],
     *     hasflags, opentext, totaltext, paging}
     */
    public function export_for_template(renderer_base $output): array {
        global $USER, $DB;
        $viewer = (int)$USER->id;
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        $allowed = group_access::allowed_groups($this->cm, $viewer);
        $total = flag_store::count($this->contribution, $allowed, $this->filters);
        $flags = flag_store::page($this->contribution, $allowed, $this->filters, $this->page, flag_store::PERPAGE);

        // Everything the page names, read at once.
        $userids = [];
        $groupids = [];
        foreach ($flags as $flag) {
            $details = json_decode((string)$flag->details, true) ?: [];
            $subjects = json_decode((string)$flag->subjects, true) ?: [];
            $userids = array_merge($userids, $subjects, flag_store::people($flag), flag_store::raters($flag));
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
        // The review link of a person: the feature review_person (everyone's results, a result, in the viewer's groups).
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
        $matrix = [];
        $out = [];
        foreach ($flags as $flag) {
            $round = $rounds[(int)$flag->roundid] ?? null;
            if (!$round) {
                continue;
            }
            $out[] = $this->export_flag($flag, $round, $names, $teams, $reachable, $allowed, $matrix);
        }
        $paging = '';
        if ($total > flag_store::PERPAGE) {
            $paging = $output->render(new \paging_bar($total, $this->page, flag_store::PERPAGE, $this->url()));
        }
        return [
            'cmid' => (int)$this->cm->id,
            'selectclass' => theme_classes::select(),
            'actionurl' => (new moodle_url('/mod/contribution/flags.php'))->out(false),
            'filters' => $this->export_filters($rounds, $allowed),
            'flags' => $out,
            'hasflags' => !empty($out),
            'opentext' => get_string('flags_opencount', 'mod_contribution', flag_store::open_count($this->contribution, $allowed)),
            'totaltext' => get_string('flags_shown', 'mod_contribution', (object)['shown' => count($out), 'total' => $total]),
            'paging' => $paging,
        ];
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
        // In a round anonymous to everyone the raters stay unnamed (M6-03): only the people rated are listed.
        $details = json_decode((string)$flag->details, true) ?: [];
        $aboutrated = isset($details['person']) || isset($details['people']);
        if ($round->anonymity === 'anon_all' && !$aboutrated) {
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
            'round' => format_string($round->name, true, ['context' => $this->context]),
            'team' => $teamname,
            'check' => get_string('settings_integrity_' . $flag->checktype, 'mod_contribution'),
            'severity' => get_string('flags_severity_' . $flag->severity, 'mod_contribution'),
            'severityclass' => ['high' => 'danger', 'warn' => 'warning', 'info' => 'info'][$flag->severity] ?? 'info',
            'found' => flag_store::describe($flag, $round, $names, $teams),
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
