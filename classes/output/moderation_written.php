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
use mod_contribution\local\moderation\visibility;
use stdClass;

/**
 * The comments a rater wrote that a teacher withheld, with the teacher's note (the owner's M6-D2), rendered with the
 * mod_contribution/moderation_written template; nothing when none is withheld.
 *
 * Each says whom the comment was about (as the rating page named them) and in which round, the teacher's note, when,
 * and what the rater wrote. The teacher who withheld it is not named.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderation_written implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var int The rater. */
    protected $raterid;

    /**
     * Sets the list up.
     *
     * @param stdClass $contribution The activity.
     * @param int $raterid The rater (the viewer).
     */
    public function __construct(stdClass $contribution, int $raterid) {
        $this->contribution = $contribution;
        $this->raterid = $raterid;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/moderation_written: items [{heading, note, when, justification,
     *     answers: [{label, text}]}], hasitems.
     */
    public function export_for_template(renderer_base $output): array {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $items = [];
        foreach (visibility::written($this->contribution, $this->raterid) as $comment) {
            $items[] = [
                'heading' => get_string('moderation_written_item', 'mod_contribution', (object)['about' => $comment->about,
                    'round' => $comment->roundname]),
                'note' => get_string('moderation_received_note', 'mod_contribution', $comment->note),
                'when' => get_string('moderation_written_when', 'mod_contribution', userdate($comment->timewithheld, $format)),
                'justification' => $comment->justification,
                'answers' => $comment->answers,
            ];
        }
        return ['items' => $items, 'hasitems' => !empty($items)];
    }
}
