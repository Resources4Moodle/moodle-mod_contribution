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

namespace mod_contribution\local\integrity;

use context_module;
use mod_contribution\local\refused;
use mod_contribution\output\decision_steps;
use mod_contribution\output\team_decision_page;
use moodle_url;
use stdClass;

/**
 * The review page's decisions for one team (SPEC 23.9), read from the request so the page stays thin: the team's page,
 * the confirmation, then the decision and its summary.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_request {
    /**
     * The page's body for a team decision.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $viewer The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param \renderer_base $output The renderer.
     * @return string HTML.
     */
    public static function page(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $viewer,
        ?array $allowed,
        \renderer_base $output
    ): string {
        $groupid = required_param('groupid', PARAM_INT);
        $back = new moodle_url('/mod/contribution/review.php', ['id' => $cm->id]);
        $here = new moodle_url('/mod/contribution/review.php', ['id' => $cm->id, 'do' => 'team', 'groupid' => $groupid]);
        if ($allowed !== null && !in_array($groupid, array_map('intval', $allowed), true)) {
            throw new refused('err_groupslimited', null, $back);
        }
        // A group of another course or outside the team grouping is not one of the activity's teams (R1-4).
        if (!decisions::is_team($contribution, $groupid)) {
            throw new refused('err_decision_noteam', null, $back);
        }
        $kind = optional_param('kind', '', PARAM_ALPHA);
        if ($kind === '') {
            return $output->render(new team_decision_page($contribution, $cm, $context, $groupid, $allowed));
        }
        require_sesskey();
        $note = trim(optional_param('note', '', PARAM_RAW));
        $weight = optional_param('weight', 0.5, PARAM_FLOAT);
        $propose = optional_param('propose', 0, PARAM_BOOL);
        $marks = array_filter(optional_param_array('marks', [], PARAM_RAW), fn($m) => trim((string)$m) !== '');
        $marks = array_map(fn($m) => unformat_float((string)$m), $marks);
        if (!optional_param('confirm', 0, PARAM_BOOL)) {
            $question = get_string('teamdecision_confirm', 'mod_contribution', (object)['kind' => get_string('decision_kind_'
                . $kind, 'mod_contribution'), 'team' => format_string((string)groups_get_group_name($groupid)),
                'note' => $note]);
            $fields = ['id' => $cm->id, 'do' => 'team', 'groupid' => $groupid, 'kind' => $kind, 'note' => $note,
                'weight' => $weight, 'propose' => (int)$propose];
            foreach ($marks as $userid => $mark) {
                $fields['marks[' . (int)$userid . ']'] = (string)$mark;
            }
            return decision_steps::confirm(new moodle_url('/mod/contribution/review.php'), $question, $fields, $here);
        }
        try {
            $out = decisions::apply_team(
                $contribution,
                $cm,
                $context,
                $groupid,
                $kind,
                $note,
                $viewer,
                $allowed,
                ['weight' => $weight, 'propose' => $propose, 'marks' => $marks]
            );
        } catch (refused $e) {
            redirect($here, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        $done = get_string('teamdecision_done', 'mod_contribution', (object)['kind' => get_string(
            'decision_kind_' . $kind,
            'mod_contribution'
        ), 'done' => $out->done, 'proposed' => $out->proposed]);
        return decision_steps::result($done, $out->refused, $back);
    }
}
