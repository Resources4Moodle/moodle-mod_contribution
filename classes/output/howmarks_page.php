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

use mod_contribution\calc\registry as calculators;
use mod_contribution\local\calculation\review_mark;
use mod_contribution\local\gradebook;
use mod_contribution\local\rating\explainer;
use renderable;
use renderer_base;
use stdClass;
use templatable;

/**
 * The page "How the marks are calculated", the only place with formulas.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class howmarks_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var bool Whether a teacher reads it. */
    protected $staff;

    /**
     * The page of an activity.
     *
     * @param stdClass $contribution The activity.
     * @param bool $staff Whether a teacher reads it: the review mark is explained to them whatever its weight.
     */
    public function __construct(stdClass $contribution, bool $staff = false) {
        $this->contribution = $contribution;
        $this->staff = $staff;
    }

    /**
     * The steps from the ratings to the grade, with the activity's own limits.
     *
     * @return array [{number, title, text, why}]
     */
    protected function factor_steps(): array {
        $c = $this->contribution;
        $calculator = calculators::for_activity($c);
        $formula = $calculator->get_type() === 'formula';
        $values = [
            4 => ['min' => format_float((float)$c->factorcapmin, 2), 'max' => format_float((float)$c->factorcapmax, 2)],
            5 => ['share' => format_float((float)($calculator->decode($c->calcconfig ?? null)['share'] ?? 100), -1),
                'max' => format_float(gradebook::internal_max($c), -1)],
            6 => ['cap' => format_float((float)$c->totalpenaltycap, -1)],
        ];
        $steps = [];
        for ($i = 1; $i <= 6; $i++) {
            $steps[] = ['number' => $i, 'title' => get_string('howmarks_factor' . $i . '_title', 'mod_contribution'),
                'text' => get_string(
                    'howmarks_factor' . $i . ($i === 5 && $formula ? '_formula' : ''),
                    'mod_contribution',
                    (object)($values[$i] ?? [])
                ),
                'why' => get_string('howmarks_factor' . $i . '_why', 'mod_contribution')];
        }
        return $steps;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $review = $this->staff || (float)$this->contribution->reviewweight > 0;
        return ['intro' => get_string('howmarks_start', 'mod_contribution'), 'factorsteps' => $this->factor_steps(),
            'example4' => explainer::example($this->contribution), 'review' => $review ? $this->review_part() : null];
    }

    /**
     * The part about the review mark.
     *
     * @return array {intro, settings, steps, example, people, reviewers, pools, reading}
     */
    protected function review_part(): array {
        $c = $this->contribution;
        $e = review_mark::EXAMPLE;
        $settings = [
            ['label' => get_string('reviewweight', 'mod_contribution'), 'value' => format_float((float)$c->reviewweight, -1) . '%'],
            ['label' => get_string('reviewpool', 'mod_contribution'),
                'value' => get_string('reviewpool_' . review_mark::settings($c, 1.0)->pool, 'mod_contribution')],
            ['label' => get_string('reviewmin', 'mod_contribution'),
                'value' => (string)(int)($c->reviewmin ?? review_mark::MIN_DEFAULT)],
            ['label' => get_string('reviewsdk', 'mod_contribution'), 'value' => format_float((float)($c->reviewsdk ?? 1), -1)],
            ['label' => get_string('reviewfloor', 'mod_contribution'), 'value' => !empty($c->reviewfloor)
                ? get_string('howmarks_flooron', 'mod_contribution', format_float((float)$c->reviewfloormark, -1))
                : get_string('no')],
        ];
        $steps = [];
        for ($i = 1; $i <= 6; $i++) {
            $steps[] = ['number' => $i, 'title' => get_string('howmarks_step' . $i . '_title', 'mod_contribution'),
                'text' => get_string('howmarks_step' . $i, 'mod_contribution'),
                'why' => get_string('howmarks_step' . $i . '_why', 'mod_contribution')];
        }
        $people = [];
        foreach ($e['teams'] as $team => $names) {
            foreach ($names as $name) {
                $people[] = ['name' => $name, 'team' => $team];
            }
        }
        $reviewers = [];
        foreach ($e['ratings'] as $reviewer => $given) {
            $cells = [];
            foreach ($people as $person) {
                $cells[] = ['value' => implode(', ', $given[$person['name']])];
            }
            $habit = get_string('howmarks_habit_' . strtolower($reviewer), 'mod_contribution');
            $reviewers[] = ['name' => $reviewer, 'habit' => $habit,
                'cells' => $cells];
        }
        $pools = [];
        foreach (review_mark::POOLS as $pool) {
            $plain = review_mark::example($pool, false);
            $floor = review_mark::example($pool, true);
            $rows = [];
            foreach ($plain as $name => $p) {
                $rows[] = ['name' => $name, 'team' => $p->team, 'm' => format_float($p->m, 3), 's' => format_float($p->s, 3),
                    'n' => $p->n, 'r' => format_float($p->r, 3), 'f' => format_float($p->f, 3),
                    'mark' => format_float($p->mark, 2), 'markfloor' => format_float($floor[$name]->mark, 2),
                    'contribution' => format_float($p->contribution, 2), 'grade' => format_float($p->grade, 2),
                    'gradefloor' => format_float($floor[$name]->grade, 2)];
            }
            $pools[] = ['title' => get_string('howmarks_pool_' . $pool, 'mod_contribution'), 'rows' => $rows];
        }
        return [
            'intro' => get_string('howmarks_reviewintro', 'mod_contribution'),
            'settings' => $settings,
            'steps' => $steps,
            'example' => get_string('howmarks_example', 'mod_contribution', (object)['weight' => format_float($e['weight'], -1),
                'min' => $e['min'], 'k' => format_float($e['k'], -1), 'floor' => format_float($e['floormark'], -1),
                'max' => format_float($e['max'], -1)]),
            'people' => $people,
            'reviewers' => $reviewers,
            'pools' => $pools,
            'reading' => get_string('howmarks_reading', 'mod_contribution'),
        ];
    }
}
