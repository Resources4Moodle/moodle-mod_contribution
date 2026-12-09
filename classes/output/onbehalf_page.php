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
use mod_contribution\local\onbehalf\entries;
use mod_contribution\local\review\overrides;
use moodle_url;
use stdClass;

/**
 * The page "Entries on a student's behalf" (SPEC 21.8, 21.10), rendered with the mod_contribution/onbehalf_page
 * template. Staff who see everyone's results read every entry among their groups' students, newest first: the mark
 * ("Entered on (student)'s behalf by (operator), (date): (reason)"), whether it changed since, the evidence, the
 * dispute with its file and the decision; the teachers who decide keep or void a disputed entry, and approve, reject or
 * withdraw a void proposed under the four-eyes rule. A student reads their own entries with the same mark (the
 * operator's name as the site shows it to students), opens the evidence and disputes an entry while it may be disputed.
 * Every link is in the data only when local\features allows it.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class onbehalf_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The viewer. */
    protected $userid;

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The viewer.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context, int $userid) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->userid = $userid;
    }

    /**
     * The mark of an entry for the student's own page (the rating page of its round, the statement page): the mark, its
     * state, the evidence and the link to the page of entries, where it is disputed (SPEC 21.8). HTML, escaped.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context Its context.
     * @param int $cmid The course module.
     * @param stdClass $row The row.
     * @return string
     */
    public static function notice_html(stdClass $contribution, context_module $context, int $cmid, stdClass $row): string {
        $parts = [s(entries::mark_text($row, true)), s('(' . entries::state_text($row) . ')')];
        $evidence = entries::file_link($context, entries::FILEAREA_EVIDENCE, (int)$row->id);
        if ($evidence) {
            $parts[] = \html_writer::link($evidence['url'], s(get_string(
                'onbehalf_evidence_open',
                'mod_contribution',
                $evidence['name']
            )));
        }
        $key = entries::window_open($contribution, $row) ? 'onbehalf_open_dispute' : 'onbehalf_open';
        $parts[] = \html_writer::link(
            new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cmid]),
            s(get_string($key, 'mod_contribution'))
        );
        return \html_writer::span(implode(' ', $parts), '', ['data-region' => 'mod_contribution-onbehalfmark']);
    }

    /**
     * The note for staff on the pages of results and of a round's allocation (SPEC 21.8): how many entries among the
     * teacher's groups' students were made on a student's behalf (in the round, when one is given), how many wait for a
     * decision, and the link to their page; '' when there are none or the person does not reach that page. HTML, escaped.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context Its context.
     * @param int $userid The person.
     * @param int $roundid The round, or 0 for the activity.
     * @return string
     */
    public static function staff_note(stdClass $contribution, $cm, context_module $context, int $userid, int $roundid = 0): string {
        if (!features::can('onbehalf', $contribution, $cm, $context, $userid)) {
            return '';
        }
        $rows = entries::for_activity($contribution, group_access::allowed_groups($cm, $userid));
        if ($roundid) {
            $rows = array_filter($rows, fn($row) => (int)$row->roundid === $roundid);
        }
        if (!$rows) {
            return '';
        }
        $disputed = count(array_filter($rows, fn($row) => $row->disputestate === entries::DISPUTED));
        $text = get_string('onbehalf_staffnote', 'mod_contribution', (object)['count' => count($rows), 'disputed' => $disputed]);
        $link = \html_writer::link(
            new moodle_url('/mod/contribution/onbehalf.php', ['id' => $cm->id]),
            s(get_string('onbehalf_open', 'mod_contribution'))
        );
        return \html_writer::span(s($text) . ' ' . $link, '', ['data-region' => 'mod_contribution-onbehalfnote']);
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/onbehalf_page: staff, entries (what, mark, state, changed, evidence,
     *     dispute, disputefile, decision, actions (label, url, primary)), hasentries.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB;
        $staff = features::can_see_all_results($this->context, $this->userid);
        $rows = $staff ? entries::for_activity($this->contribution, group_access::allowed_groups($this->cm, $this->userid))
            : entries::for_student($this->contribution, $this->userid);
        $base = new moodle_url('/mod/contribution/onbehalf.php', ['id' => $this->cm->id]);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $items = [];
        foreach ($rows as $row) {
            $actions = [];
            if ($staff) {
                $decide = features::can(
                    'onbehalf_decide',
                    $this->contribution,
                    $this->cm,
                    $this->context,
                    $this->userid,
                    null,
                    (int)$row->userid
                );
                $proposal = (int)$row->overrideid ? $DB->get_record('contribution_override', ['id' => $row->overrideid]) : null;
                if ($decide && $row->disputestate === entries::DISPUTED && !$proposal) {
                    foreach (['keep' => false, 'void' => true] as $do => $primary) {
                        $actions[] = ['label' => get_string('onbehalf_do_' . $do, 'mod_contribution'), 'primary' => $primary,
                            'url' => (new moodle_url($base, ['do' => $do, 'entryid' => $row->id]))->out(false)];
                    }
                }
                if ($decide && $proposal && $proposal->status === overrides::PROPOSED) {
                    $mine = (int)$proposal->proposedby === $this->userid;
                    $todo = $mine ? ['withdrawvoid'] : ['approvevoid', 'rejectvoid'];
                    if ($mine && !overrides::four_eyes()) {
                        $todo[] = 'approvevoid';
                    }
                    foreach ($todo as $do) {
                        $actions[] = ['label' => get_string('onbehalf_do_' . $do, 'mod_contribution'),
                            'primary' => $do === 'approvevoid',
                            'url' => (new moodle_url($base, ['do' => $do, 'overrideid' => $proposal->id]))->out(false)];
                    }
                }
            } else if ((int)$row->userid === $this->userid && entries::window_open($this->contribution, $row)) {
                $actions[] = ['label' => get_string('onbehalf_do_dispute', 'mod_contribution'), 'primary' => true,
                    'url' => (new moodle_url($base, ['do' => 'dispute', 'entryid' => $row->id]))->out(false)];
            }
            $decider = (int)$row->decidedby ? \core_user::get_user((int)$row->decidedby) : null;
            $items[] = [
                'what' => entries::what_text($row, $this->context),
                'mark' => entries::mark_text($row, !$staff),
                'state' => entries::state_text($row),
                'changed' => entries::changed($row),
                'evidence' => entries::file_link($this->context, entries::FILEAREA_EVIDENCE, (int)$row->id),
                'dispute' => (string)($row->disputetext ?? ''),
                'disputefile' => entries::file_link($this->context, entries::FILEAREA_DISPUTE, (int)$row->id),
                'decision' => in_array($row->disputestate, [entries::KEPT, entries::VOIDED], true)
                    ? get_string('onbehalf_decision_line', 'mod_contribution', (object)[
                        'who' => $decider && ($staff || entries::name_shown_to_student()) ? fullname($decider)
                            : get_string('onbehalf_operator_staff', 'mod_contribution'),
                        'date' => userdate((int)$row->timedecided, $format),
                        'reason' => (string)$row->decisionreason])
                    : '',
                'actions' => $actions,
            ];
        }
        return ['staff' => $staff, 'entries' => $items, 'hasentries' => !empty($items)];
    }
}
