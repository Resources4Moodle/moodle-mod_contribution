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
use mod_contribution\local\results\breakdown;

/**
 * The grade breakdown of a student's results page (Section 12.4, item 1), rendered with the
 * mod_contribution/results_breakdown template: one line a step, in plain words, each penalty set in under the grade
 * before penalties with its reason, the grade last and in bold. The kind of a line is said in its words ("minus"),
 * never by its look alone.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class results_breakdown implements renderable, templatable {
    /** @var \stdClass[] The lines (local\results\breakdown::lines()). */
    protected $lines;

    /**
     * Sets up the section.
     *
     * @param \stdClass[] $lines The lines, {key, kind, text} (local\results\breakdown::lines()).
     */
    public function __construct(array $lines) {
        $this->lines = array_values($lines);
    }

    /**
     * The lines' words only, one item each, as the results page gave them before M6 (its "lines").
     *
     * @return array[] [{text}]
     */
    public function texts(): array {
        return array_map(fn($line) => ['text' => $line->text], $this->lines);
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/results_breakdown: lines [{text, kind, ispenalty, isnote, isfinal}],
     *     helpicon (HTML).
     */
    public function export_for_template(renderer_base $output): array {
        return [
            'lines' => array_map(fn($line) => ['text' => $line->text, 'kind' => $line->kind,
                'ispenalty' => $line->kind === breakdown::PENALTY, 'isnote' => $line->kind === breakdown::NOTE,
                'isfinal' => $line->kind === breakdown::FINAL], $this->lines),
            'helpicon' => $output->help_icon('results_breakdown', 'mod_contribution'),
        ];
    }
}
