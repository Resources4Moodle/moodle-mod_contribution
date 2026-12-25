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
use mod_contribution\local\group_access;
use mod_contribution\local\review\overrides;
use mod_contribution\reportbuilder\local\entities\result;
use moodle_url;
use stdClass;

/**
 * The changes proposed and waiting, rendered with the mod_contribution/review_proposals template: the oldest first,
 * among the people whose results the teacher sees, each with the person (linked to their review page, where it is
 * approved, rejected or withdrawn), their team, the change with its before and after, the result now, the reason, who
 * proposed it and when, and a note when the result has changed since, so it can no longer be approved as it stands.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_proposals implements renderable, templatable {
    /** @var int The most proposals listed at once. */
    const LIMIT = 200;

    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;

    /**
     * Sets up the list.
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
     * @return array Context for mod_contribution/review_proposals: proposals (name, reviewurl, team, what, now, reason,
     *     proposer, time, stale), hasproposals, count, countlabel, more, listurl.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB, $USER;
        $allowed = group_access::allowed_groups($this->cm, (int)$USER->id);
        $count = overrides::waiting_count($this->contribution, $allowed);
        $rows = $count ? overrides::waiting_proposals($this->contribution, $allowed, self::LIMIT) : [];
        $userids = [];
        $groupids = [];
        foreach ($rows as $row) {
            $userids[(int)$row->userid] = (int)$row->userid;
            $userids[(int)$row->proposedby] = (int)$row->proposedby;
            $groupids[(int)$row->groupid] = (int)$row->groupid;
        }
        $users = $userids ? $DB->get_records_list('user', 'id', array_values($userids)) : [];
        $groups = $groupids ? $DB->get_records_list('groups', 'id', array_values($groupids), '', 'id, name') : [];
        $entity = (new result())->configure(['result' => 'r', 'team' => 'g'], $this->context, $this->contribution);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $items = [];
        foreach ($rows as $row) {
            $person = $users[(int)$row->userid] ?? null;
            $proposer = $users[(int)$row->proposedby] ?? null;
            $group = $groups[(int)$row->groupid] ?? null;
            $items[] = [
                'name' => $person ? fullname($person) : '-',
                'reviewurl' => (new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id,
                    'userid' => $row->userid]))->out(false),
                'team' => $group ? format_string($group->name, true, ['context' => $this->context])
                    : get_string('noteam', 'mod_contribution'),
                'what' => overrides::describe($row, $this->contribution, $this->context, true)
                    . (overrides::tells_a_rating($this->contribution, (string)$row->target, (int)$row->roundid)
                        ? '. ' . get_string('review_proposal_onerater', 'mod_contribution') : ''),
                'now' => get_string('review_proposal_now', 'mod_contribution', (object)[
                    'factor' => result::number($row->nowfactor), 'grade' => $entity->grade($row->nowgrade)]),
                'reason' => (string)$row->reason,
                'proposer' => $proposer ? fullname($proposer) : '-',
                'time' => userdate((int)$row->timecreated, $format),
                'stale' => !overrides::proposal_current($this->contribution, $row),
            ];
        }
        $more = max(0, $count - count($items));
        return [
            'proposals' => $items,
            'hasproposals' => !empty($items),
            'count' => $count,
            'countlabel' => get_string('review_proposals_count' . ($count === 1 ? '_one' : ''), 'mod_contribution', $count),
            'more' => $more ? get_string('review_proposals_more', 'mod_contribution', $more) : '',
            'listurl' => (new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id]))->out(false),
        ];
    }
}
