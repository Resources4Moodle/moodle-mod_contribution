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
use mod_contribution\local\review\overrides;
use moodle_url;
use stdClass;

/**
 * The Appeals tab of the review queue (Sections 13.4 and 13.5), rendered with the mod_contribution/appeal_queue
 * template: the appeals waiting, the oldest first, each with the student (linked to their review page), their team,
 * the appeal and its file, its status and the teacher's actions (take into review, uphold, reject), shown exactly when
 * the teacher may decide it (local\appeals\access); then the decided appeals, the newest first, with the response and
 * the change an upheld appeal made. A teacher limited to their own groups sees their groups' appeals only.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeal_queue implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;

    /**
     * Sets up the queue.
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
     * @return array Context for mod_contribution/appeal_queue.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $viewer = (int)$USER->id;
        $allowed = group_access::allowed_groups($this->cm, $viewer);
        $waiting = [];
        foreach (appeals::for_activity($this->contribution, appeals::WAITING, $allowed) as $appeal) {
            $waiting[] = $this->item($appeal, $viewer);
        }
        $decided = [];
        foreach (appeals::for_activity($this->contribution, appeals::DECIDED, $allowed, true) as $appeal) {
            $decided[] = $this->item($appeal, $viewer);
        }
        $count = count($waiting);
        return [
            'waiting' => $waiting,
            'haswaiting' => $count > 0,
            'decided' => $decided,
            'hasdecided' => !empty($decided),
            'count' => $count,
            'countlabel' => get_string('appeals_waiting_count' . ($count === 1 ? '_one' : ''), 'mod_contribution', $count),
            'sesskey' => sesskey(),
        ];
    }

    /**
     * One appeal of the queue, with the viewer's actions on it.
     *
     * @param stdClass $appeal The appeal.
     * @param int $viewer The teacher.
     * @return array The fields of appeal_status::export_appeal() and name, reviewurl, team, takeurl, upholdurl,
     *     rejecturl, hasactions.
     */
    protected function item(stdClass $appeal, int $viewer): array {
        global $DB;
        $item = appeal_status::export_appeal($this->contribution, $this->context, $appeal, true);
        $student = \core_user::get_user((int)$appeal->userid);
        $team = $appeal->groupid ? $DB->get_field('groups', 'name', ['id' => $appeal->groupid]) : false;
        $item['name'] = $student ? fullname($student) : '-';
        $item['team'] = $team !== false ? format_string($team, true, ['context' => $this->context])
            : get_string('noteam', 'mod_contribution');
        $item['reviewurl'] = overrides::final_result($this->contribution, (int)$appeal->userid)
            ? (new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id, 'userid' => $appeal->userid]))->out(false)
            : null;
        $item['takeurl'] = $item['upholdurl'] = $item['rejecturl'] = null;
        $mine = in_array($appeal->status, appeals::WAITING, true)
            && access::decide_refusal($this->contribution, $this->cm, $this->context, $viewer, (int)$appeal->userid) === null;
        if ($mine) {
            $base = new moodle_url('/mod/contribution/appeals.php', ['id' => $this->cm->id, 'appealid' => $appeal->id]);
            if ($appeal->status === appeals::OPEN) {
                // A POST with the session key takes it at once; the page asks first when reached by a link.
                $item['takeurl'] = (new moodle_url($base, ['do' => 'take', 'confirm' => 1]))->out(false);
            }
            $item['upholdurl'] = (new moodle_url($base, ['do' => 'decide', 'decision' => 'uphold']))->out(false);
            $item['rejecturl'] = (new moodle_url($base, ['do' => 'decide', 'decision' => 'reject']))->out(false);
        }
        $item['hasactions'] = $mine;
        return $item;
    }
}
