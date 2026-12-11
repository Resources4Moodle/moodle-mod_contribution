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
use mod_contribution\local\round\allocation_store;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The allocation page's bulk removal of pairs (SPEC 23.11): a round's pairs with no rating yet, filtered by the team of
 * the person rated; each removed as the page removes one (the round open or closed, both people in the teacher's
 * groups, no rating), with its event.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allocation extends provider {
    /** @var string[] The names of the page's filters. */
    const FILTERS = ['roundid', 'teamid'];

    /** @var stdClass|null The round. */
    protected $round = null;

    /**
     * The page's key.
     *
     * @return string
     */
    public function get_name(): string {
        return 'allocation';
    }

    /**
     * The feature of the page.
     *
     * @return string
     */
    public function feature(): string {
        return 'allocation_edit';
    }

    /**
     * The round, named by the page.
     *
     * @return stdClass
     */
    public function round(): stdClass {
        if ($this->round === null) {
            $this->round = round_manager::get_round((int)$this->contribution->id, (int)$this->filters['roundid']);
        }
        return $this->round;
    }

    /**
     * The page, on the round.
     *
     * @return moodle_url
     */
    public function page_url(): moodle_url {
        return new moodle_url('/mod/contribution/allocation.php', ['id' => $this->cm->id, 'roundid' => $this->round()->id]);
    }


    /**
     * The filters' choices (the round is the page's, not a choice).
     *
     * @return array
     */
    public function filter_choices(): array {
        global $DB;
        $teams = [0 => get_string('bulk_allteams', 'mod_contribution')];
        $sql = "SELECT DISTINCT g.id, g.name
                  FROM {contribution_allocation} a
                  JOIN {groups} g ON g.id = a.rateegroupid
                 WHERE a.roundid = ?
              ORDER BY g.name, g.id";
        foreach ($DB->get_records_sql($sql, [$this->round()->id]) as $group) {
            if ($this->allowed === null || in_array((int)$group->id, array_map('intval', $this->allowed), true)) {
                $teams[(int)$group->id] = format_string($group->name, true, ['context' => $this->context]);
            }
        }
        return ['teamid' => $teams];
    }

    /**
     * The round's pairs with no rating, in the teacher's groups: raterid-rateeid => rater, person rated and team.
     *
     * @return string[]
     */
    public function items(): array {
        global $DB;
        $params = ['roundid' => $this->round()->id];
        $where = 'a.roundid = :roundid AND NOT EXISTS (SELECT 1 FROM {contribution_rating} rt WHERE rt.allocationid = a.id)';
        if ($this->filters['teamid']) {
            $where .= ' AND a.rateegroupid = :teamid';
            $params['teamid'] = (int)$this->filters['teamid'];
        }
        $pairs = $DB->get_records_sql("SELECT a.id, a.raterid, a.rateeid, a.rateegroupid
                                         FROM {contribution_allocation} a
                                        WHERE $where
                                     ORDER BY a.rateegroupid, a.rateeid, a.raterid", $params);
        $ids = [];
        foreach ($pairs as $pair) {
            $ids[] = (int)$pair->raterid;
            $ids[] = (int)$pair->rateeid;
        }
        $names = [];
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        foreach ($ids ? $DB->get_records_list('user', 'id', array_unique($ids), '', $fields) : [] as $user) {
            $names[(int)$user->id] = fullname($user);
        }
        $allowed = $this->allowed === null ? null : array_map('intval', $this->allowed);
        $out = [];
        foreach ($pairs as $pair) {
            if ($allowed !== null && !in_array((int)$pair->rateegroupid, $allowed, true)) {
                continue;
            }
            $out[(int)$pair->raterid . '-' . (int)$pair->rateeid] = get_string('bulk_item_pair', 'mod_contribution', (object)[
                'rater' => $names[(int)$pair->raterid] ?? '-', 'ratee' => $names[(int)$pair->rateeid] ?? '-',
                'team' => format_string(
                    (string)groups_get_group_name((int)$pair->rateegroupid),
                    true,
                    ['context' => $this->context]
                )]);
        }
        return $out;
    }

    /**
     * Remove.
     *
     * @return stdClass[]
     */
    public function actions(): array {
        return ['remove' => (object)['label' => get_string('bulk_pair_remove', 'mod_contribution'),
            'feature' => 'allocation_edit']];
    }

    /**
     * The round's feature.
     *
     * @param string $id raterid-rateeid.
     * @param string $action The action.
     * @return string|null
     */
    public function check(string $id, string $action): ?string {
        return features::refusal(
            'allocation_edit',
            $this->contribution,
            $this->cm,
            $this->context,
            $this->viewer,
            $this->round()
        );
    }

    /**
     * The page's own removal.
     *
     * @param string $id raterid-rateeid.
     * @param string $action The action.
     * @param array $params Not used.
     * @return void
     */
    public function run(string $id, string $action, array $params): void {
        [$raterid, $rateeid] = array_map('intval', explode('-', $id) + [1 => 0]);
        allocation_store::remove_pair(
            $this->contribution,
            $this->round(),
            $this->context,
            $raterid,
            $rateeid,
            $this->allowed
        );
    }
}
