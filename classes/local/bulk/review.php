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

namespace mod_contribution\local\bulk;

use mod_contribution\local\calculation\result_store;
use mod_contribution\local\features;
use mod_contribution\local\gradebook;
use mod_contribution\local\review\adjudication;
use mod_contribution\local\review\overrides;
use moodle_url;
use stdClass;

/**
 * The review page's bulk actions (SPEC 23.11): the activity's results, filtered by state and team, and four actions:
 * accept as reviewed, set the same factor (a decision), set the same grade (the teacher's mark) and adjudicate (the
 * final release of a result, R103-B-15). Each is the person's own action on the review page, with its feature: a
 * change by someone who may only propose, or under the four-eyes rule, is a proposal.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review extends provider {
    /** @var string[] The names of the page's filters. */
    const FILTERS = ['state', 'groupid'];

    /** @var string[] The actions and their features. */
    const ACTIONS = ['reviewed' => 'mark_reviewed', 'factor' => 'override', 'grade' => 'override',
        'adjudicate' => 'adjudicate'];

    /** @var stdClass[]|null userid => final result with the person's name, read once. */
    protected $results = null;

    /**
     * The page's key.
     *
     * @return string
     */
    public function get_name(): string {
        return 'review';
    }

    /**
     * The feature of the page.
     *
     * @return string
     */
    public function feature(): string {
        return 'review';
    }

    /**
     * The review page.
     *
     * @return moodle_url
     */
    public function page_url(): moodle_url {
        return new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id]);
    }


    /**
     * The filters' choices.
     *
     * @return array
     */
    public function filter_choices(): array {
        $states = ['' => get_string('bulk_all', 'mod_contribution')];
        foreach ([result_store::CALCULATED, result_store::REVIEWED, result_store::RELEASED, result_store::ADJUDICATED] as $state) {
            $states[$state] = get_string('resultstate_' . $state, 'mod_contribution');
        }
        $teams = [0 => get_string('bulk_allteams', 'mod_contribution')];
        foreach ($this->all_results() as $row) {
            if ((int)$row->groupid && !isset($teams[(int)$row->groupid])) {
                $teams[(int)$row->groupid] = (string)$row->teamname;
            }
        }
        return ['state' => $states, 'groupid' => $teams];
    }

    /**
     * Every final result the teacher sees, with the person's name and team, by the person's name.
     *
     * @return stdClass[] userid => row
     */
    protected function all_results(): array {
        global $DB;
        if ($this->results === null) {
            $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
            $rows = $DB->get_records_sql(
                "SELECT r.userid, r.groupid, r.state, r.factor, r.grade, g.name AS teamname, $fields
                   FROM {contribution_result} r
                   JOIN {user} u ON u.id = r.userid AND u.deleted = 0
              LEFT JOIN {groups} g ON g.id = r.groupid
                  WHERE r.contributionid = :c AND r.roundid = 0 AND r.criterionid = 0
               ORDER BY u.lastname, u.firstname, r.userid",
                ['c' => $this->contribution->id]
            );
            $allowed = $this->allowed === null ? null : array_map('intval', $this->allowed);
            $this->results = array_filter($rows, fn($row) => $allowed === null || in_array((int)$row->groupid, $allowed, true));
        }
        return $this->results;
    }

    /**
     * The results that match the filters: userid => the person's name, team and state.
     *
     * @return string[]
     */
    public function items(): array {
        $out = [];
        foreach ($this->all_results() as $userid => $row) {
            if ($this->filters['state'] !== '' && $row->state !== $this->filters['state']) {
                continue;
            }
            if ($this->filters['groupid'] && (int)$row->groupid !== (int)$this->filters['groupid']) {
                continue;
            }
            $out[(string)$userid] = get_string('bulk_item_result', 'mod_contribution', (object)['name' => fullname($row),
                'team' => $row->teamname === null ? '-' : format_string($row->teamname, true, ['context' => $this->context]),
                'state' => get_string('resultstate_' . $row->state, 'mod_contribution')]);
        }
        return $out;
    }

    /**
     * The actions the teacher holds the capabilities for.
     *
     * @return stdClass[]
     */
    public function actions(): array {
        $out = [];
        $changes = has_any_capability(
            ['mod/contribution:approveoverride', 'mod/contribution:proposeoverride'],
            $this->context,
            $this->viewer
        );
        $can = ['reviewed' => has_capability('mod/contribution:approveoverride', $this->context, $this->viewer),
            'factor' => $changes, 'grade' => $changes,
            'adjudicate' => has_capability('mod/contribution:adjudicate', $this->context, $this->viewer)];
        $propose = overrides::must_propose($this->context, $this->viewer);
        foreach (self::ACTIONS as $action => $feature) {
            if ($can[$action]) {
                $label = get_string('bulk_review_' . $action, 'mod_contribution');
                if ($propose && $feature === 'override') {
                    $label .= ' ' . get_string('bulk_willpropose', 'mod_contribution');
                }
                $out[$action] = (object)['label' => $label, 'feature' => $feature,
                    'value' => $action === 'factor' || $action === 'grade'];
            }
        }
        return $out;
    }

    /**
     * A factor or a grade needs its value in range and a reason; the other actions take an optional note.
     *
     * @param string $action The action.
     * @param array $params note, value.
     * @return string|null
     */
    public function check_params(string $action, array $params): ?string {
        if ($action !== 'factor' && $action !== 'grade') {
            return null;
        }
        $value = unformat_float((string)($params['value'] ?? ''), true);
        if ($value === null || $value === false) {
            return 'err_bulk_value';
        }
        $range = $action === 'factor' ? [(float)$this->contribution->factorcapmin, (float)$this->contribution->factorcapmax]
            : [0.0, gradebook::internal_max($this->contribution)];
        if ($value < $range[0] || $value > $range[1]) {
            return 'err_bulk_value';
        }
        return \core_text::strlen(trim((string)($params['note'] ?? ''))) < overrides::MINREASON ? 'err_review_reason' : null;
    }

    /**
     * The person's own feature for the action.
     *
     * @param string $id The person.
     * @param string $action The action.
     * @return string|null
     */
    public function check(string $id, string $action): ?string {
        return features::refusal(
            self::ACTIONS[$action],
            $this->contribution,
            $this->cm,
            $this->context,
            $this->viewer,
            null,
            (int)$id
        );
    }

    /**
     * The person's own action, as the review page takes it.
     *
     * @param string $id The person.
     * @param string $action The action.
     * @param array $params note, value.
     * @return void
     */
    public function run(string $id, string $action, array $params): void {
        $note = trim((string)($params['note'] ?? ''));
        $propose = overrides::must_propose($this->context, $this->viewer);
        switch ($action) {
            case 'reviewed':
                overrides::mark_reviewed($this->contribution, (int)$id, $note, $this->viewer, $this->allowed);
                break;
            case 'factor':
                overrides::set_factor(
                    $this->contribution,
                    (int)$id,
                    (float)unformat_float((string)$params['value']),
                    $note,
                    $this->viewer,
                    $this->allowed,
                    $propose
                );
                break;
            case 'grade':
                overrides::set_grade(
                    $this->contribution,
                    (int)$id,
                    (float)unformat_float((string)$params['value']),
                    $note,
                    $this->viewer,
                    $this->allowed,
                    $propose
                );
                break;
            default:
                adjudication::adjudicate($this->contribution, (int)$id, $note, $this->viewer, $this->allowed);
        }
    }
}
