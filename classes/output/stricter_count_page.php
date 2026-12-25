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
use mod_contribution\local\calculation\hold;
use mod_contribution\local\calculation\stricter_count;
use mod_contribution\reportbuilder\local\entities\result;
use stdClass;

/**
 * What the stricter count of a round would change: each person whose result changes, with their factor in the round,
 * their factor and their grade before and after, for the teacher who releases results to read before they confirm.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stricter_count_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var stdClass The round. */
    protected $round;
    /** @var context_module The activity's context. */
    protected $context;

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     */
    public function __construct(stdClass $contribution, stdClass $round, context_module $context) {
        $this->contribution = $contribution;
        $this->round = $round;
        $this->context = $context;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/stricter_count_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB;
        $changes = stricter_count::preview($this->contribution, $this->round);
        $people = $changes ? $DB->get_records_list('user', 'id', array_keys($changes), '', 'id, ' . implode(
            ', ',
            \core_user\fields::get_name_fields()
        )) : [];
        $teams = hold::names(array_unique(array_column($changes, 'groupid')), $this->context);
        $entity = (new result())->configure(['result' => 'r', 'team' => 'g'], $this->context, $this->contribution);

        $rows = [];
        foreach ($changes as $userid => $change) {
            $rows[] = [
                'name' => isset($people[$userid]) ? fullname($people[$userid])
                    : get_string('unknownuser', 'mod_contribution', $userid),
                'team' => $teams[$change->groupid] ?? '-',
                'roundbefore' => result::number($change->round[0]),
                'roundafter' => result::number($change->round[1]),
                'factorbefore' => result::number($change->factor[0]),
                'factorafter' => result::number($change->factor[1]),
                'gradebefore' => $entity->grade($change->grade[0]),
                'gradeafter' => $entity->grade($change->grade[1]),
            ];
        }
        \core_collator::asort_array_of_arrays_by_key($rows, 'name');
        $count = count($rows);
        return ['rows' => array_values($rows), 'hasrows' => $count > 0,
            'intro' => get_string('strictercount_intro', 'mod_contribution'),
            'summary' => $count ? get_string('strictercount_changes' . ($count === 1 ? '_one' : ''), 'mod_contribution', $count)
                : get_string('strictercount_nochange', 'mod_contribution')];
    }
}
