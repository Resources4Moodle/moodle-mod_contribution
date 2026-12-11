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

use mod_contribution\form\dateoverride_form;
use mod_contribution\local\features;
use mod_contribution\local\participation\date_overrides;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The same override for several students or teams of a round (SPEC 23.11): the round's students or teams the teacher
 * may give one, checked on the list, then the override's form once; each saved as the page saves one (an existing
 * override of that student or team is replaced, as quiz does), each checked against that student's or team's own dates.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overrides_add extends provider {
    /** @var string[] The names of the page's filters. */
    const FILTERS = ['roundid', 'kind'];

    /** @var stdClass|null The round. */
    protected $round = null;

    /**
     * The page's key.
     *
     * @return string
     */
    public function get_name(): string {
        return 'overrides_add';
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
     * The page, on the round.
     *
     * @return moodle_url
     */
    public function page_url(): moodle_url {
        return new moodle_url('/mod/contribution/overrides.php', ['id' => $this->cm->id]
            + ($this->filters['roundid'] ? ['roundid' => $this->filters['roundid']] : []));
    }

    /**
     * The bulk address names what is done: adding.
     *
     * @return array
     */
    protected function url_params(): array {
        return ['what' => 'add'];
    }


    /**
     * A round of the activity, and a kind.
     *
     * @param array $filters The filters asked for.
     * @return array
     */
    protected function clean_filters(array $filters): array {
        $out = parent::clean_filters($filters);
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        if (!isset($rounds[(int)$out['roundid']])) {
            $first = reset($rounds);
            $out['roundid'] = $first ? (int)$first->id : 0;
        }
        $out['kind'] = $out['kind'] === 'group' ? 'group' : 'user';
        return $out;
    }

    /**
     * The round.
     *
     * @return stdClass
     */
    protected function round(): stdClass {
        if ($this->round === null) {
            $this->round = round_manager::get_round((int)$this->contribution->id, (int)$this->filters['roundid']);
        }
        return $this->round;
    }

    /**
     * The filters' choices (no "all": an override belongs to one round, for students or for teams).
     *
     * @return array
     */
    public function filter_choices(): array {
        $rounds = [];
        foreach (round_manager::get_rounds((int)$this->contribution->id) as $round) {
            $rounds[(int)$round->id] = format_string($round->name, true, ['context' => $this->context]);
        }
        return ['roundid' => $rounds, 'kind' => ['user' => get_string('bulk_kind_user', 'mod_contribution'),
            'group' => get_string('bulk_kind_group', 'mod_contribution')]];
    }

    /**
     * The round's students or teams the teacher may give an override: u<id> or g<id> => name.
     *
     * @return string[]
     */
    public function items(): array {
        if (!$this->filters['roundid']) {
            return [];
        }
        $out = [];
        if ($this->filters['kind'] === 'group') {
            foreach (date_overrides::team_choices($this->contribution, $this->round(), $this->allowed) as $groupid => $name) {
                $out['g' . $groupid] = $name;
            }
        } else {
            foreach (date_overrides::people_choices($this->contribution, $this->round(), $this->allowed) as $userid => $name) {
                $out['u' . $userid] = $name;
            }
        }
        return $out;
    }

    /**
     * Add.
     *
     * @return stdClass[]
     */
    public function actions(): array {
        return ['add' => (object)['label' => get_string('bulk_override_add', 'mod_contribution'),
            'feature' => 'dateoverride_edit']];
    }

    /**
     * The override's form, naming the students or teams chosen.
     *
     * @param string $action The action.
     * @param string[] $ids The items selected.
     * @return \moodleform
     */
    public function form(string $action, array $ids): ?\moodleform {
        $items = $this->items();
        $names = array_values(array_filter(array_map(fn($id) => $items[$id] ?? null, $ids)));
        return new dateoverride_form($this->bulk_url(), ['cmid' => $this->cm->id, 'contribution' => $this->contribution,
            'round' => $this->round(), 'do' => 'bulk', 'mode' => 'several', 'existing' => null, 'allowed' => $this->allowed,
            'targets' => $ids, 'names' => $names]);
    }

    /**
     * The round's feature.
     *
     * @param string $id The student or team.
     * @param string $action The action.
     * @return string|null
     */
    public function check(string $id, string $action): ?string {
        return features::refusal(
            'dateoverride_edit',
            $this->contribution,
            $this->cm,
            $this->context,
            $this->viewer,
            $this->round()
        );
    }

    /**
     * The page's own saving, for this student or team.
     *
     * @param string $id u<id> or g<id>.
     * @param string $action The action.
     * @param array $params The form's values.
     * @return void
     */
    public function run(string $id, string $action, array $params): void {
        $values = ['userid' => $id[0] === 'u' ? (int)substr($id, 1) : 0, 'groupid' => $id[0] === 'g' ? (int)substr($id, 1) : 0];
        foreach (['timeopen', 'timedue', 'timecutoff', 'subnetmode', 'subnet', 'reason'] as $field) {
            $values[$field] = $params[$field] ?? null;
        }
        date_overrides::save($this->contribution, $this->round(), $values, $this->viewer, $this->allowed);
    }
}
