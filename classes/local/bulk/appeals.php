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

use mod_contribution\local\appeals\appeals as store;
use mod_contribution\local\features;
use moodle_url;
use stdClass;

/**
 * The appeals' bulk actions (SPEC 23.11): the appeals waiting, filtered by status and team; take several into review,
 * or reject several with one response. Upholding stays one appeal at a time: it carries the person's own change
 * (R103-B-16). Each is the page's own action with the person's feature.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeals extends provider {
    /** @var string[] The names of the page's filters. */
    const FILTERS = ['status', 'groupid'];

    /** @var stdClass[]|null The appeals waiting the teacher sees, read once. */
    protected $rows = null;

    /**
     * The page's key.
     *
     * @return string
     */
    public function get_name(): string {
        return 'appeals';
    }

    /**
     * The feature of the page.
     *
     * @return string
     */
    public function feature(): string {
        return 'appeals';
    }

    /**
     * The page.
     *
     * @return moodle_url
     */
    public function page_url(): moodle_url {
        return new moodle_url('/mod/contribution/appeals.php', ['id' => $this->cm->id]);
    }


    /**
     * A waiting status, or both.
     *
     * @param array $filters The filters asked for.
     * @return array
     */
    protected function clean_filters(array $filters): array {
        $out = parent::clean_filters($filters);
        $out['status'] = in_array($out['status'], store::WAITING, true) ? $out['status'] : '';
        return $out;
    }

    /**
     * The filters' choices.
     *
     * @return array
     */
    public function filter_choices(): array {
        $statuses = ['' => get_string('bulk_all', 'mod_contribution')];
        foreach (store::WAITING as $status) {
            $statuses[$status] = get_string('appeals_status_' . $status, 'mod_contribution');
        }
        $teams = [0 => get_string('bulk_allteams', 'mod_contribution')];
        foreach ($this->rows() as $row) {
            if ((int)$row->groupid && !isset($teams[(int)$row->groupid])) {
                $teams[(int)$row->groupid] = format_string(
                    (string)groups_get_group_name((int)$row->groupid),
                    true,
                    ['context' => $this->context]
                );
            }
        }
        return ['status' => $statuses, 'groupid' => $teams];
    }

    /**
     * The appeals waiting, oldest first.
     *
     * @return stdClass[]
     */
    protected function rows(): array {
        if ($this->rows === null) {
            $this->rows = store::for_activity($this->contribution, store::WAITING, $this->allowed, false);
        }
        return $this->rows;
    }

    /**
     * The appeals that match the filters: id => the student, when and the status.
     *
     * @return string[]
     */
    public function items(): array {
        $out = [];
        foreach ($this->rows() as $row) {
            if ($this->filters['status'] !== '' && $row->status !== $this->filters['status']) {
                continue;
            }
            if ($this->filters['groupid'] && (int)$row->groupid !== (int)$this->filters['groupid']) {
                continue;
            }
            $user = \core_user::get_user((int)$row->userid);
            $out[(string)$row->id] = get_string('bulk_item_appeal', 'mod_contribution', (object)[
                'name' => $user ? fullname($user) : '-', 'time' => userdate(
                    (int)$row->timecreated,
                    get_string('strftimedatetimeshort', 'langconfig')
                ),
                'status' => get_string('appeals_status_' . $row->status, 'mod_contribution')]);
        }
        return $out;
    }

    /**
     * Take into review, reject.
     *
     * @return stdClass[]
     */
    public function actions(): array {
        return ['take' => (object)['label' => get_string('bulk_appeal_take', 'mod_contribution'), 'feature' => 'appeal_decide'],
            'reject' => (object)['label' => get_string('bulk_appeal_reject', 'mod_contribution'),
                'feature' => 'appeal_decide']];
    }

    /**
     * Rejecting needs a response.
     *
     * @param string $action The action.
     * @param array $params note (the response).
     * @return string|null
     */
    public function check_params(string $action, array $params): ?string {
        return $action === 'reject' && trim((string)($params['note'] ?? '')) === '' ? 'err_bulk_note' : null;
    }

    /**
     * The person's feature, and an open appeal to take.
     *
     * @param string $id The appeal.
     * @param string $action The action.
     * @return string|null
     */
    public function check(string $id, string $action): ?string {
        $row = $this->rows()[(int)$id] ?? null;
        if (!$row) {
            return 'err_bulk_gone';
        }
        if ($action === 'take' && $row->status !== store::OPEN) {
            return 'err_bulk_state';
        }
        return features::refusal(
            'appeal_decide',
            $this->contribution,
            $this->cm,
            $this->context,
            $this->viewer,
            null,
            (int)$row->userid
        );
    }

    /**
     * The page's own action.
     *
     * @param string $id The appeal.
     * @param string $action The action.
     * @param array $params note (the response).
     * @return void
     */
    public function run(string $id, string $action, array $params): void {
        if ($action === 'take') {
            store::take($this->contribution, (int)$id, $this->viewer, $this->allowed);
        } else {
            store::reject($this->contribution, (int)$id, trim((string)$params['note']), $this->viewer, $this->allowed);
        }
    }
}
