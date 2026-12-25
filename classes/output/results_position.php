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

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_contribution\local\results\position;
use mod_contribution\local\results\sections;
use mod_contribution\local\results\words;

/**
 * A student's place in each round (item 2), rendered with the mod_contribution/results_position template: a table of
 * the rounds, each with the band (top, middle or bottom third, the default) or, when the teacher's setting asks, the
 * exact place with the relative score.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class results_position implements renderable, templatable {
    /** @var \stdClass[] The rounds, {name (plain text), place (local\results\position:place(), or null)}. */
    protected $rows;
    /** @var string sections:POSITION_BAND or sections:POSITION_RANK. */
    protected $mode;

    /**
     * Sets up the section.
     *
     * @param \stdClass[] $rows The rounds in order, {name (plain text, which the template escapes), place
     *     (local\results\position:place(); null counts as no score of one's own)}.
     * @param string $mode sections:POSITION_BAND or sections:POSITION_RANK.
     */
    public function __construct(array $rows, string $mode) {
        $this->rows = array_values($rows);
        $this->mode = $mode;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/results_position: rows [{name, position, score, placed, band, says}],
     *     showscore, helpicon (HTML).
     */
    public function export_for_template(renderer_base $output): array {
        $rank = $this->mode === sections::POSITION_RANK;
        $rows = [];
        foreach ($this->rows as $row) {
            $place = $row->place ?? null;
            $placed = $place !== null && !empty($place->placed);
            if (!$placed) {
                $text = get_string(match ($place->reason ?? position::NOSCORE) {
                    position::NOCOMPARE => 'results_position_nocompare',
                    position::SHIELDED => 'results_toofew',
                    default => 'results_position_notplaced',
                }, 'mod_contribution');
                $score = $rank ? '-' : null;
            } else if ($rank) {
                $text = get_string(
                    $place->shared ? 'results_position_placeshared' : 'results_position_place',
                    'mod_contribution',
                    (object)['place' => $place->place]
                );
                $score = format_float($place->score, 2);
            } else {
                $text = get_string('results_position_' . $place->band, 'mod_contribution');
                $score = null;
            }
            $rows[] = ['name' => $row->name, 'position' => $text, 'score' => $score, 'placed' => $placed,
                'band' => $placed ? $place->band : null, 'says' => words::place($place, $rank)];
        }
        return ['rows' => $rows, 'showscore' => $rank,
            'helpicon' => $output->help_icon('results_position', 'mod_contribution')];
    }
}
