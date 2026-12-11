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

use mod_contribution\local\features;
use mod_contribution\local\participation\date_overrides;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The Overrides page's bulk deletion (SPEC 23.11): the overrides the teacher sees, filtered by round and by kind
 * (students or teams); each deleted as the page deletes one, with its event, the dates of its people following the round
 * and their other overrides again.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overrides extends provider {
    /** @var string[] The names of the page's filters. */
    const FILTERS = ['roundid', 'kind'];

    /** @var stdClass[]|null The overrides the teacher sees, read once. */
    protected $rows = null;

    /**
     * The page's key.
     *
     * @return string
     */
    public function get_name(): string {
        return 'overrides';
    }

    /**
     * The feature of the page.
     *
     * @return string
     */
    public function feature(): string {
        return 'dateoverrides';
    }

    /**
     * The page.
     *
     * @return moodle_url
     */
    public function page_url(): moodle_url {
        return new moodle_url('/mod/contribution/overrides.php', ['id' => $this->cm->id]
            + ($this->filters['roundid'] ? ['roundid' => $this->filters['roundid']] : []));
    }


    /**
     * Only a round of the activity, and a known kind.
     *
     * @param array $filters The filters asked for.
     * @return array
     */
    protected function clean_filters(array $filters): array {
        $out = parent::clean_filters($filters);
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        $out['roundid'] = isset($rounds[(int)$out['roundid']]) ? (int)$out['roundid'] : 0;
        $out['kind'] = in_array($out['kind'], ['user', 'group'], true) ? $out['kind'] : '';
        return $out;
    }

    /**
     * The filters' choices.
     *
     * @return array
     */
    public function filter_choices(): array {
        $rounds = [0 => get_string('bulk_allrounds', 'mod_contribution')];
        foreach (round_manager::get_rounds((int)$this->contribution->id) as $round) {
            $rounds[(int)$round->id] = format_string($round->name, true, ['context' => $this->context]);
        }
        return ['roundid' => $rounds, 'kind' => ['' => get_string('bulk_all', 'mod_contribution'),
            'user' => get_string('bulk_kind_user', 'mod_contribution'),
            'group' => get_string('bulk_kind_group', 'mod_contribution')]];
    }

    /**
     * The overrides the teacher sees, of the round filtered.
     *
     * @return stdClass[]
     */
    protected function rows(): array {
        if ($this->rows === null) {
            $this->rows = date_overrides::for_activity($this->contribution, (int)$this->filters['roundid'], $this->allowed);
        }
        return $this->rows;
    }

    /**
     * The overrides that match the filters: id => who and round.
     *
     * @return string[]
     */
    public function items(): array {
        $out = [];
        foreach ($this->rows() as $row) {
            $kind = (int)$row->userid ? 'user' : 'group';
            if ($this->filters['kind'] !== '' && $kind !== $this->filters['kind']) {
                continue;
            }
            $out[(string)$row->id] = get_string('bulk_item_override', 'mod_contribution', (object)[
                'who' => date_overrides::target_name($row, $this->context),
                'round' => format_string($row->roundname, true, ['context' => $this->context]),
                'kind' => get_string('bulk_kind_' . $kind, 'mod_contribution')]);
        }
        return $out;
    }

    /**
     * Delete.
     *
     * @return stdClass[]
     */
    public function actions(): array {
        return ['delete' => (object)['label' => get_string('bulk_override_delete', 'mod_contribution'),
            'feature' => 'dateoverride_edit']];
    }

    /**
     * The round's feature and the teacher's groups.
     *
     * @param string $id The override.
     * @param string $action The action.
     * @return string|null
     */
    public function check(string $id, string $action): ?string {
        $row = $this->rows()[(int)$id] ?? null;
        if (!$row) {
            return 'err_bulk_gone';
        }
        $round = round_manager::get_round((int)$this->contribution->id, (int)$row->roundid);
        return features::refusal('dateoverride_edit', $this->contribution, $this->cm, $this->context, $this->viewer, $round)
            ?? (date_overrides::in_groups($row, $this->allowed) ? null : 'err_groupslimited');
    }

    /**
     * The page's own deletion.
     *
     * @param string $id The override.
     * @param string $action The action.
     * @param array $params Not used.
     * @return void
     */
    public function run(string $id, string $action, array $params): void {
        date_overrides::delete($this->contribution, (int)$id, $this->allowed);
    }
}
