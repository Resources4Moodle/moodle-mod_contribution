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

use renderable;
use renderer_base;
use templatable;

/**
 * The page "What the words mean": the words the activity uses, each in two sentences with one example.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class glossary_page implements renderable, templatable {
    /** @var string[] The words, in the order a person meets them. */
    const TERMS = ['teamgrade', 'factor', 'limits', 'round', 'rater', 'release', 'contributionmark', 'reviewmark', 'penalty',
        'minimum', 'appeal', 'flag', 'hold'];

    /** @var string[] The words only teachers meet. */
    const TEACHERS = ['flag', 'hold'];

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array {intro, terms: [{key, term, text, example, teachers}]}
     */
    public function export_for_template(renderer_base $output): array {
        $terms = [];
        foreach (self::TERMS as $key) {
            $terms[] = [
                'key' => $key,
                'term' => get_string('glossary_' . $key, 'mod_contribution'),
                'text' => get_string('glossary_' . $key . '_text', 'mod_contribution'),
                'example' => get_string('glossary_example', 'mod_contribution', get_string(
                    'glossary_' . $key . '_example',
                    'mod_contribution'
                )),
                'teachers' => in_array($key, self::TEACHERS, true),
            ];
        }
        return ['intro' => get_string('glossary_intro', 'mod_contribution'), 'terms' => $terms];
    }
}
