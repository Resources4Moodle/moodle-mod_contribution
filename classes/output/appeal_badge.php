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
use mod_contribution\local\appeals\access;
use mod_contribution\local\appeals\appeals;
use mod_contribution\local\group_access;
use moodle_url;
use stdClass;

/**
 * The count badge of the appeals on the activity's teacher view (Section 13.5: "Each tab shows a count badge on the
 * activity's teacher view"), rendered with the mod_contribution/appeal_badge template: a button to the appeals with
 * the number waiting among the teacher's groups, in words for screen readers too. Shown only to a teacher who decides
 * appeals (local\appeals\access); the same label serves the review queue's Appeals tab.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeal_badge implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;

    /**
     * Sets up the badge.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/appeal_badge: show, url, label, count, hascount, countlabel, tablabel.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $viewer = (int)$USER->id;
        $label = get_string('appeals_title', 'mod_contribution');
        $decides = access::may_decide($this->context, $viewer)
            && access::page_refusal($this->contribution, $this->cm, $this->context, $viewer) === null;
        if (!$decides) {
            return ['show' => false, 'url' => null, 'label' => $label, 'count' => 0, 'hascount' => false, 'countlabel' => '',
                'tablabel' => $label];
        }
        $count = appeals::waiting_count($this->contribution, group_access::allowed_groups($this->cm, $viewer));
        return [
            'show' => true,
            'url' => (new moodle_url('/mod/contribution/appeals.php', ['id' => $this->cm->id]))->out(false),
            'label' => $label,
            'count' => $count,
            'hascount' => $count > 0,
            'countlabel' => get_string('appeals_waiting_count' . ($count === 1 ? '_one' : ''), 'mod_contribution', $count),
            'tablabel' => $count ? get_string('appeals_tab', 'mod_contribution', $count) : $label,
        ];
    }
}
