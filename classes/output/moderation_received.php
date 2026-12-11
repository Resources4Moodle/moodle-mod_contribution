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
use mod_contribution\local\moderation\visibility;
use mod_contribution\local\participation\gates;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The comments a person received, for their results page (Section 12.4, item 4, as the owner's M6-D1 and M6-D2 shape
 * it), rendered with the mod_contribution/moderation_received template; nothing when no released round rated them.
 *
 * For each released round in which the person was rated: the comments as the round shows them, grouped by prompt
 * (without the rater's name by default, with it only where the round names raters, or a sentence when the round keeps
 * them to the teachers), then "A comment was withheld by your teacher" with the note for each withheld comment. When
 * the give-to-get feedback gate hides them, the gate's reason and what to do, with "Rate now" while the person can
 * still rate (Section 9.3).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderation_received implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The person rated. */
    protected $userid;
    /** @var int Only this round, or 0 for every released round. */
    protected $roundid;

    /**
     * Sets the list up.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid The person rated (the viewer, on their own results page).
     * @param int $roundid Only this round, or 0 for every released round.
     */
    public function __construct(stdClass $contribution, context_module $context, int $userid, int $roundid = 0) {
        $this->contribution = $contribution;
        $this->context = $context;
        $this->userid = $userid;
        $this->roundid = $roundid;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/moderation_received: rounds [{id, name, shown, intro, rateurl, groups:
     *     [{label, items: [{name, text}]}], withheld: [{note}], hascomments}], hasrounds.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB;
        $rounds = [];
        $closed = null;
        foreach (round_manager::get_rounds((int)$this->contribution->id) as $round) {
            if ($this->roundid && (int)$round->id !== $this->roundid) {
                continue;
            }
            if (!$DB->record_exists('contribution_allocation', ['roundid' => $round->id, 'rateeid' => $this->userid])) {
                // Nobody rated the person in this round.
                continue;
            }
            if ($closed === null && $round->status === lifecycle::RELEASED) {
                $closed = gates::closed_for($this->contribution, $this->userid);
            }
            $seen = visibility::received($this->contribution, $round, $this->userid, $closed);
            if ($seen->state === visibility::NOTRELEASED) {
                continue;
            }
            $gate = $seen->state === visibility::GATED ? self::gate($closed, $round, (int)$this->context->instanceid) : null;
            if ($gate) {
                $intro = $gate['text'];
            } else if ($seen->state === visibility::HIDDEN) {
                $intro = get_string('moderation_received_hidden', 'mod_contribution');
            } else if ($seen->state === visibility::TOOFEW) {
                // The privacy minimum (SPEC 23.1).
                $intro = get_string('moderation_received_toofew', 'mod_contribution');
            } else {
                $intro = get_string($seen->visibility === visibility::NAMED ? 'moderation_received_named'
                    : 'moderation_received_anonymous', 'mod_contribution');
            }
            // One list, each comment with what it answers (SPEC 23.1, the owner's A1b).
            $items = array_map(fn($item) => [
                'label' => $item->label,
                'name' => $item->name === null ? '' : get_string('moderation_received_by', 'mod_contribution', $item->name),
                'text' => $item->text,
            ], $seen->items);
            $withheld = array_map(
                fn($notice) => ['note' => get_string('moderation_received_note', 'mod_contribution', $notice->note)],
                $seen->withheld
            );
            $rounds[] = [
                'id' => 'mod_contribution-received-' . (int)$round->id,
                'name' => format_string($round->name, true, ['context' => $this->context, 'escape' => false]),
                'shown' => $seen->state === visibility::SHOWN,
                'intro' => $intro,
                'rateurl' => $gate['rateurl'] ?? null,
                'items' => $items,
                'withheld' => $withheld,
                'hascomments' => $items || $withheld,
            ];
        }
        return ['rounds' => $rounds, 'hasrounds' => !empty($rounds)];
    }

    /**
     * Why the feedback gate hides a round's comments from the person, and what to do: the gate's own reason
     * (local\participation\gates::closed_for(), with "Rate now" while the person can still rate), or a general sentence
     * when it gives none for the feedback gate.
     *
     * @param stdClass|null $closed What gates::closed_for() gave for the person.
     * @param stdClass $round The round.
     * @param int $cmid The course module.
     * @return array {text, rateurl (or null)}
     */
    public static function gate(?stdClass $closed, stdClass $round, int $cmid): array {
        foreach ($closed->reasons ?? [] as $reason) {
            if ((int)$reason->roundid === (int)$round->id && $reason->gate === gates::FEEDBACK) {
                $url = new moodle_url('/mod/contribution/rate.php', ['id' => $cmid, 'roundid' => $round->id]);
                return ['text' => (string)$reason->text, 'rateurl' => !empty($reason->canrate) ? $url->out(false) : null];
            }
        }
        return ['text' => get_string('moderation_received_gated', 'mod_contribution'), 'rateurl' => null];
    }
}
