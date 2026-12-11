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
use html_writer;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\results\distribution as numbers;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Where the distribution of the factors shows (SPEC 23.10): the review page's section for teachers (the activity's
 * results and each finished round's, folded), and the student's results page (their own factor on the released class
 * histogram, when the activity shows it and the class is large enough).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class distribution_section {
    /**
     * The teachers' section: nothing before any result; a teacher limited to their groups sees their groups' results
     * only (B-4, R103-B-62), as on the rest of the review page.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param \renderer_base $output The renderer.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return string HTML.
     */
    public static function html(
        stdClass $contribution,
        context_module $context,
        \renderer_base $output,
        ?array $allowed = null
    ): string {
        $parts = [];
        $factors = numbers::factors($contribution, 0, false, $allowed);
        if ($factors) {
            $parts[] = $output->render(new distribution('mod_contribution-dist-0', get_string(
                'distribution_activity',
                'mod_contribution'
            ), $factors));
        }
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            $byround = engine::finished($round) ? numbers::factors($contribution, (int)$round->id, false, $allowed) : [];
            if ($byround) {
                $parts[] = $output->render(new distribution('mod_contribution-dist-' . $round->id, format_string(
                    $round->name,
                    true,
                    ['context' => $context]
                ), $byround));
            }
        }
        if (!$parts) {
            return '';
        }
        return html_writer::tag('details', html_writer::tag(
            'summary',
            get_string('distribution_title', 'mod_contribution'),
            ['class' => 'h5']
        ) . implode('', $parts), ['class' => 'mt-3', 'data-region' => 'mod_contribution-distributions']);
    }

    /**
     * A student's view on their results page, or ''.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student.
     * @param \renderer_base $output The renderer.
     * @return string HTML.
     */
    public static function for_student(stdClass $contribution, int $userid, \renderer_base $output): string {
        $view = numbers::for_student($contribution, $userid);
        if (!$view) {
            return '';
        }
        [$factors, $own] = $view;
        return html_writer::tag('h3', get_string('distribution_yours', 'mod_contribution'), ['class' => 'h5 mt-3'])
            . $output->render(new distribution('mod_contribution-dist-own', get_string(
                'distribution_activity',
                'mod_contribution'
            ), $factors, $own));
    }
}
