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
use mod_contribution\local\integrity\decisions;
use mod_contribution\local\integrity\flag_store;
use mod_contribution\local\rating\evidence;
use mod_contribution\local\review\itemised;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The decisions for one team, rendered with mod_contribution/team_decision_page: the team's members with their factors,
 * grades, how often each was named in the nominations and whether they gave flat shares, then one form: the factors
 * from the other teams' reviews, less weight for the flat raters, or a teacher mark for each member, with a note; and
 * the team chooser that leads to it.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_decision_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The team. */
    protected $groupid;
    /** @var int[]|null The viewer's groups, or null. */
    protected $allowed;

    /**
     * Sets the page up.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $groupid The team.
     * @param int[]|null $allowed The viewer's groups, or null.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context, int $groupid, ?array $allowed) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->groupid = $groupid;
        $this->allowed = $allowed;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array {cmid, groupid, sesskey, actionurl, team, members: [{userid, name, factor, grade, most, next, flat,
     *     markid}], rathernot: {most, next}, kinds: [{value, label, id, checked}], weighs, hidden: [{text}], canchange,
     *     maxgrade}
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $members = decisions::team_members($this->contribution, $this->groupid);
        $names = flag_store::user_names($members);
        $flat = array_flip(decisions::flat_raters($this->contribution, $this->groupid, true));
        // Not the nominations of a round hidden from the teachers too: in a small team the counts tell who named whom.
        $rounds = array_keys(array_filter(
            round_manager::get_rounds((int)$this->contribution->id),
            fn($round) => !itemised::guards($round)
        ));
        $counts = evidence::counts($rounds, $members);
        $rows = [];
        foreach ($members as $userid) {
            $final = overrides::final_result($this->contribution, $userid);
            $rows[] = ['userid' => $userid, 'name' => $names[$userid] ?? '-',
                'factor' => $final && $final->factor !== null ? format_float((float)$final->factor, 2) : '-',
                'grade' => $final && $final->grade !== null ? format_float((float)$final->grade, 2) : '-',
                'most' => (int)($counts[$userid]->most ?? 0), 'next' => (int)($counts[$userid]->next ?? 0),
                'flat' => isset($flat[$userid]), 'markid' => 'mod_contribution-teammark-' . $userid];
        }
        // The ratings of a round hidden from the teachers too are not weighed: said by name, and not offered when the
        // team has no other round.
        $hidden = decisions::team_rounds($this->contribution, $this->groupid, true);
        $weighs = !$hidden || decisions::team_rounds($this->contribution, $this->groupid);
        $kinds = [];
        foreach (decisions::TEAM_KINDS as $i => $kind) {
            if ($kind === decisions::TEAM_WEIGHT && !$weighs) {
                continue;
            }
            $kinds[] = ['value' => $kind, 'label' => get_string('decision_kind_' . $kind, 'mod_contribution'),
                'id' => 'mod_contribution-teamkind-' . $kind, 'checked' => $i === 0];
        }
        return [
            'cmid' => (int)$this->cm->id,
            'groupid' => $this->groupid,
            'sesskey' => sesskey(),
            'actionurl' => (new moodle_url('/mod/contribution/review.php'))->out(false),
            'team' => format_string((string)groups_get_group_name($this->groupid), true, ['context' => $this->context]),
            'members' => $rows,
            // The answers "I would rather not say", counted.
            'rathernot' => (array)evidence::abstentions($rounds, $this->groupid),
            'kinds' => $kinds,
            'weighs' => (bool)$weighs,
            'hidden' => array_map(fn($round) => ['text' => get_string('teamdecision_hidden', 'mod_contribution', format_string(
                $round->name,
                true,
                ['context' => $this->context, 'escape' => false]
            ))], $hidden),
            'canchange' => decisions::can_change($this->context, (int)$USER->id),
            'maxgrade' => format_float(\mod_contribution\local\gradebook::internal_max($this->contribution), -1, false),
        ];
    }

    /**
     * The team chooser of the review page: the teams the viewer sees, each leading to its decisions.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param int[]|null $allowed The viewer's groups, or null.
     * @return string HTML, or '' without teams.
     */
    public static function chooser(stdClass $contribution, $cm, ?array $allowed): string {
        $teams = [];
        foreach (groups_get_all_groups((int)$contribution->course, 0, (int)$contribution->teamgrouping) as $group) {
            if ($allowed === null || in_array((int)$group->id, array_map('intval', $allowed), true)) {
                $teams[(int)$group->id] = format_string($group->name);
            }
        }
        if (!$teams) {
            return '';
        }
        $select = new \single_select(
            new moodle_url('/mod/contribution/review.php', ['id' => $cm->id, 'do' => 'team']),
            'groupid',
            $teams,
            '',
            ['' => get_string('teamdecision_choose', 'mod_contribution')]
        );
        $select->set_label(get_string('teamdecision_title', 'mod_contribution'));
        global $OUTPUT;
        return \html_writer::div($OUTPUT->render($select), 'mt-3', ['data-region' => 'mod_contribution-teamchooser']);
    }
}
