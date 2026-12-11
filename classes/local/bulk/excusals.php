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

use mod_contribution\local\participation\date_overrides;
use mod_contribution\local\participation\excusals as store;
use moodle_url;
use stdClass;

/**
 * The bulk actions of Extensions and excusals (SPEC 23.11): the requests waiting (approve as asked, or decline with a
 * note) and the approved ones (revoke with a note), filtered by round and kind. Each is the page's own decision, with
 * its checks: an extension approved needs the overrides' capability, and an approval that would move no date is refused.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusals extends provider {
    /** @var string[] The names of the page's filters. */
    const FILTERS = ['status', 'roundid', 'kind'];

    /** @var string[] The actions, by the status of the rows they act on. */
    const ACTIONS = ['approve' => store::REQUESTED, 'reject' => store::REQUESTED, 'revoke' => store::APPROVED];

    /** @var stdClass[]|null The rows the teacher sees, read once. */
    protected $rows = null;

    /**
     * The page's key.
     *
     * @return string
     */
    public function get_name(): string {
        return 'excusals';
    }

    /**
     * The feature of the page's decisions.
     *
     * @return string
     */
    public function feature(): string {
        return 'excusal_decide';
    }

    /**
     * The page.
     *
     * @return moodle_url
     */
    public function page_url(): moodle_url {
        return new moodle_url('/mod/contribution/excusals.php', ['id' => $this->cm->id]);
    }


    /**
     * The filters, the status waiting by default.
     *
     * @param array $filters The filters asked for.
     * @return array
     */
    protected function clean_filters(array $filters): array {
        $out = parent::clean_filters($filters);
        $out['status'] = in_array($out['status'], [store::REQUESTED, store::APPROVED], true) ? $out['status'] : store::REQUESTED;
        $out['kind'] = in_array($out['kind'], store::KINDS, true) ? $out['kind'] : '';
        return $out;
    }

    /**
     * The filters' choices.
     *
     * @return array
     */
    public function filter_choices(): array {
        $rounds = [0 => get_string('bulk_allrounds', 'mod_contribution')];
        foreach (\mod_contribution\local\round\round_manager::get_rounds((int)$this->contribution->id) as $round) {
            $rounds[(int)$round->id] = format_string($round->name, true, ['context' => $this->context]);
        }
        $kinds = ['' => get_string('bulk_all', 'mod_contribution')];
        foreach (store::KINDS as $kind) {
            $kinds[$kind] = get_string('excusal_kind_' . $kind, 'mod_contribution');
        }
        return ['status' => [store::REQUESTED => get_string('excusal_status_requested', 'mod_contribution'),
            store::APPROVED => get_string('excusal_status_approved', 'mod_contribution')], 'roundid' => $rounds,
            'kind' => $kinds];
    }

    /**
     * The rows of the status filtered, the teacher sees.
     *
     * @return stdClass[]
     */
    protected function rows(): array {
        if ($this->rows === null) {
            $this->rows = store::for_activity($this->contribution, [$this->filters['status']], $this->allowed);
        }
        return $this->rows;
    }

    /**
     * The rows that match the filters: id => who, round and kind.
     *
     * @return string[]
     */
    public function items(): array {
        $out = [];
        foreach ($this->rows() as $row) {
            if ($this->filters['roundid'] && (int)$row->roundid !== (int)$this->filters['roundid']) {
                continue;
            }
            if ($this->filters['kind'] !== '' && $row->kind !== $this->filters['kind']) {
                continue;
            }
            $out[(string)$row->id] = get_string('bulk_item_excusal', 'mod_contribution', (object)[
                'who' => date_overrides::target_name(
                    (object)['userid' => (int)$row->userid, 'groupid' => (int)$row->groupid],
                    $this->context
                ),
                'round' => format_string($row->roundname, true, ['context' => $this->context]),
                'kind' => get_string('excusal_kind_' . $row->kind, 'mod_contribution')]);
        }
        return $out;
    }

    /**
     * The actions for the status filtered.
     *
     * @return stdClass[]
     */
    public function actions(): array {
        $out = [];
        foreach (self::ACTIONS as $action => $status) {
            if ($status === $this->filters['status']) {
                $out[$action] = (object)['label' => get_string('bulk_excusal_' . $action, 'mod_contribution'),
                    'feature' => 'excusal_decide'];
            }
        }
        return $out;
    }

    /**
     * Declining and revoking need a note.
     *
     * @param string $action The action.
     * @param array $params note.
     * @return string|null
     */
    public function check_params(string $action, array $params): ?string {
        return $action !== 'approve' && trim((string)($params['note'] ?? '')) === '' ? 'err_bulk_note' : null;
    }

    /**
     * The row is still in the status its action needs.
     *
     * @param string $id The row.
     * @param string $action The action.
     * @return string|null
     */
    public function check(string $id, string $action): ?string {
        $row = $this->rows()[(int)$id] ?? null;
        if (!$row || $row->status !== self::ACTIONS[$action]) {
            return 'err_bulk_state';
        }
        return null;
    }

    /**
     * The page's own decision.
     *
     * @param string $id The row.
     * @param string $action The action.
     * @param array $params note.
     * @return void
     */
    public function run(string $id, string $action, array $params): void {
        $note = trim((string)($params['note'] ?? ''));
        if ($action === 'revoke') {
            store::revoke($this->contribution, (int)$id, $note, $this->viewer, $this->allowed);
        } else {
            store::decide($this->contribution, (int)$id, $action === 'approve', $note, $this->viewer, $this->allowed);
        }
    }
}
