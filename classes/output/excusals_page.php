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
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\participation\excusals;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The page of extensions and excusals (excusals.php, Section 9.8), rendered with the
 * mod_contribution/excusals_page template.
 *
 * A teacher who manages excusals sees a button per round to grant an extension or excusal, the requests
 * waiting for a decision (with Approve and Reject), and every extension and excusal of the activity in their
 * groups (with Revoke for those in effect). A student sees their own requests and decisions, and the button
 * to ask while there is a round they may ask in.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusals_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;

    /**
     * Sets up the page.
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
     * @return array Context for mod_contribution/excusals_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $userid = (int)$USER->id;
        $cmid = (int)$this->cm->id;
        $base = new moodle_url('/mod/contribution/excusals.php', ['id' => $cmid]);
        $rounds = round_manager::get_rounds((int)$this->contribution->id);
        $out = ['manage' => false, 'grantrounds' => [], 'requests' => [], 'excusals' => [], 'own' => [],
            'requesturl' => null];
        if (features::can('excusal_decide', $this->contribution, $this->cm, $this->context, $userid)) {
            $out['manage'] = true;
            foreach ($rounds as $round) {
                if (features::can('excusal_grant', $this->contribution, $this->cm, $this->context, $userid, $round)) {
                    $out['grantrounds'][] = ['name' => format_string($round->name, true, ['context' => $this->context]),
                        'url' => (new moodle_url($base, ['do' => 'grant', 'roundid' => $round->id]))->out(false)];
                }
            }
            $allowed = group_access::allowed_groups($this->cm, $userid);
            foreach (excusals::for_activity($this->contribution, null, $allowed) as $row) {
                $item = $this->item($row, $base);
                if ($row->status === excusals::REQUESTED) {
                    $out['requests'][] = $item;
                } else {
                    $out['excusals'][] = $item;
                }
            }
        }
        if (has_capability('mod/contribution:requestexcusal', $this->context, $userid)) {
            foreach (excusals::for_activity($this->contribution) as $row) {
                if ((int)$row->userid === $userid) {
                    $out['own'][] = $this->item($row, $base, false);
                }
            }
            if (features::can('excusal_request', $this->contribution, $this->cm, $this->context, $userid)) {
                $out['requesturl'] = (new moodle_url($base, ['do' => 'request']))->out(false);
            }
        }
        foreach (['grantrounds', 'requests', 'excusals', 'own'] as $list) {
            $out['has' . $list] = !empty($out[$list]);
        }
        return $out;
    }

    /**
     * One extension or excusal as the template shows it.
     *
     * @param stdClass $row The excusal (with roundname).
     * @param moodle_url $base The page.
     * @param bool $actions Whether to give the teacher's actions.
     * @return array
     */
    protected function item(stdClass $row, moodle_url $base, bool $actions = true): array {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        if ($row->userid) {
            $user = \core_user::get_user((int)$row->userid);
            $who = $user ? fullname($user) : '-';
        } else {
            $group = groups_get_group((int)$row->groupid, 'id, name');
            $who = get_string('excusal_team', 'mod_contribution', $group ? format_string($group->name) : '-');
        }
        $dates = [];
        if ($row->newdue) {
            $dates[] = get_string('excusal_duelabel', 'mod_contribution', userdate((int)$row->newdue, $format));
        }
        if ($row->newcutoff) {
            $dates[] = get_string('excusal_cutofflabel', 'mod_contribution', userdate((int)$row->newcutoff, $format));
        }
        $file = null;
        foreach (
            get_file_storage()->get_area_files(
                $this->context->id,
                'mod_contribution',
                excusals::FILEAREA,
                $row->id,
                'filename',
                false
            ) as $stored
        ) {
            $file = ['name' => $stored->get_filename(), 'url' => moodle_url::make_pluginfile_url(
                $this->context->id,
                'mod_contribution',
                excusals::FILEAREA,
                $row->id,
                '/',
                $stored->get_filename()
            )->out(false)];
        }
        $decider = $row->decidedby ? \core_user::get_user((int)$row->decidedby) : null;
        $item = [
            'round' => format_string($row->roundname, true, ['context' => $this->context]),
            'who' => $who,
            'kind' => get_string('excusal_kind_' . $row->kind, 'mod_contribution'),
            'dates' => implode('; ', $dates),
            'reason' => (string)$row->reason,
            'file' => $file,
            'status' => get_string('excusal_status_' . $row->status, 'mod_contribution'),
            'asked' => userdate((int)$row->timecreated, $format),
            'decided' => $row->timedecided ? userdate((int)$row->timedecided, $format) . ($decider ? ', ' . fullname($decider) : '')
                : '',
            'note' => (string)($row->decisionnote ?? ''),
            'approveurl' => null, 'rejecturl' => null, 'revokeurl' => null,
        ];
        if ($actions) {
            $decide = fn(string $decision) => (new moodle_url($base, ['do' => 'decide', 'excusalid' => $row->id,
                'decision' => $decision]))->out(false);
            if ($row->status === excusals::REQUESTED) {
                // Approving a request for more time makes an override (SPEC 22.2, DECISIONS R103-03).
                $mayapprove = $row->kind !== excusals::EXTENSION
                    || has_capability('mod/contribution:manageoverrides', $this->context);
                $item['approveurl'] = $mayapprove ? $decide('approve') : null;
                $item['rejecturl'] = $decide('reject');
            } else if ($row->status === excusals::APPROVED) {
                $item['revokeurl'] = $decide('revoke');
            }
        }
        return $item;
    }
}
