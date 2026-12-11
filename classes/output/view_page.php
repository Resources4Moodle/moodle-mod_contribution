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
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\status;
use moodle_url;
use stdClass;

/**
 * The main page of an activity (view.php), rendered with the mod_contribution/view_page template.
 *
 * It shows the activity's status chips and next step (O5), the set-up notices (no team grouping
 * chosen; no enabled round), and the rounds with their own chips and next step: all of them for
 * staff, the rounds that are planned or running for participants.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class view_page implements renderable, templatable {
    /** @var stdClass The activity record. */
    protected $contribution;

    /** @var context_module The activity's context. */
    protected $context;

    /**
     * Sets up the page for an activity, as seen by the current user.
     *
     * @param stdClass $contribution The activity record.
     * @param context_module $context The activity's context.
     */
    public function __construct(stdClass $contribution, context_module $context) {
        $this->contribution = $contribution;
        $this->context = $context;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/view_page: notices (core/notification_info contexts),
     *     chips, next, staff, roundsurl, leadsurl, statementurl, resultsurl, resultslabel, rounds, hasrounds.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB, $USER;

        $canmanage = has_capability('mod/contribution:managerounds', $this->context);
        $staff = $canmanage || has_capability('mod/contribution:viewreports', $this->context);
        $notice = fn(string $key) => ['message' => get_string($key, 'mod_contribution'),
            'extraclasses' => 'mod_contribution-setupnotice', 'closebutton' => false, 'announce' => false];
        $notices = [];
        if ($staff && empty($this->contribution->teamgrouping)) {
            // A team grouping of 0 means "not chosen" (correction 6 of order R1; decision D13).
            $notices[] = $notice('setupnotice_nogrouping');
        }
        if (!$DB->record_exists('contribution_round', ['contributionid' => $this->contribution->id, 'enabled' => 1])) {
            $notices[] = $notice($canmanage ? 'setupnotice_manager' : 'setupnotice_student');
        }

        $cmid = (int)$this->context->instanceid;
        $status = status::activity($this->contribution, $this->context, (int)$USER->id);
        $rounds = [];
        $format = get_string('strftimedatetimeshort', 'langconfig');
        // Each button shows exactly when its page opens for the viewer (local\features, D29).
        $cm = get_fast_modinfo($this->contribution->course)->get_cm($cmid);
        $can = fn(string $feature) => features::can($feature, $this->contribution, $cm, $this->context, (int)$USER->id);
        $overrides = $staff && $can('dateoverrides');
        $allowed = $overrides ? \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id) : null;
        foreach (round_manager::get_rounds((int)$this->contribution->id) as $round) {
            $visible = !empty($round->enabled) && $round->status !== lifecycle::DRAFT;
            if (!$staff && !$visible) {
                continue;
            }
            $roundstatus = $status->rounds[(int)$round->id];
            // A participant sees their own dates: an override moves them, earlier or later (SPEC 22.3, 22.7).
            $dates = $staff ? null : \mod_contribution\local\participation\dates::for_user($round, (int)$USER->id);
            $open = $dates && (int)$dates->open ? (int)$dates->open : ($round->opentrigger === 'date' ? (int)$round->timeopen : 0);
            // The links "Change dates" and "Overrides (n)" for someone who may edit the round (SPEC 22.7).
            $canedit = $staff && features::can('round_edit', $this->contribution, $cm, $this->context, (int)$USER->id, $round);
            $count = $overrides ? \mod_contribution\local\participation\date_overrides::count_for_round($round, $allowed) : 0;
            $rounds[] = [
                'name' => format_string($round->name, true, ['context' => $this->context]),
                'chips' => status_export::chips($roundstatus->chips),
                'next' => status_export::next($roundstatus->next, $cmid),
                'opens' => $open ? userdate($open, $format) : get_string('opens_trigger', 'mod_contribution'),
                'due' => userdate($dates ? (int)$dates->due : (int)$round->timedue, $format),
                'cutoff' => userdate($dates ? (int)$dates->cutoff : (int)$round->timecutoff, $format),
                'changedatesurl' => $canedit ? (new moodle_url('/mod/contribution/view.php', ['id' => $cmid, 'action' => 'rounds',
                    'editround' => $round->id]))->out(false) : null,
                'overridesurl' => $count ? (new moodle_url('/mod/contribution/overrides.php', ['id' => $cmid,
                    'roundid' => $round->id]))->out(false) : null,
                'overridescount' => $count,
            ];
        }
        $flagsopen = $this->flags_open($can, $cm);
        return [
            'notices' => $notices,
            'chips' => status_export::chips($status->chips),
            'next' => status_export::next($status->next, $cmid),
            'staff' => $staff,
            'roundsurl' => $can('rounds')
                ? (new moodle_url('/mod/contribution/view.php', ['id' => $cmid, 'action' => 'rounds']))->out(false)
                : null,
            'leadsurl' => $can('leads') ? (new moodle_url('/mod/contribution/leads.php', ['id' => $cmid]))->out(false) : null,
            // Statements (Section 8.5): for those who write one, in an activity with a cross-team round.
            'statementurl' => $can('statement')
                ? (new moodle_url('/mod/contribution/statement.php', ['id' => $cmid]))->out(false) : null,
            // Results (M4): everyone's for staff, one's own once released.
            'resultsurl' => $can('results')
                ? (new moodle_url('/mod/contribution/results.php', ['id' => $cmid]))->out(false) : null,
            'resultslabel' => get_string($staff ? 'results' : 'results_yours', 'mod_contribution'),
            // Extensions and excusals (M5): teachers manage them (with the requests waiting); students ask.
            'excusalsurl' => $this->excusals_link($can, $cmid),
            'excusalslabel' => $this->excusals_label($can),
            // Integrity flags (M6, SPEC 13.5's count badge, integrity-flags-8): while some are open in the viewer's groups.
            'flagsurl' => $flagsopen
                ? (new moodle_url('/mod/contribution/flags.php', ['id' => $cmid, 'status' => 'open']))->out(false) : null,
            'flagslabel' => $flagsopen ? get_string('flags_button_open', 'mod_contribution', $flagsopen) : '',
            // Templates (M7): set up an activity without rounds from one (Section 5's setup step), or save this one's setup.
            'setupurl' => $can('template_apply') && $can('templates')
                ? (new moodle_url('/mod/contribution/templates.php', ['id' => $cmid]))->out(false) : null,
            'savetemplateurl' => $can('template_save')
                ? (new moodle_url('/mod/contribution/templates.php', ['id' => $cmid, 'do' => 'save']))->out(false) : null,
            'rounds' => $rounds,
            'hasrounds' => !empty($rounds),
        ];
    }

    /**
     * How many integrity flags are open for the viewer: in the teams they see, for someone who reaches the flags page;
     * 0 otherwise.
     *
     * @param callable $can features::can() for the viewer.
     * @param \cm_info $cm The course module.
     * @return int
     */
    protected function flags_open(callable $can, \cm_info $cm): int {
        global $USER;
        if (!$can('flags')) {
            return 0;
        }
        return \mod_contribution\local\integrity\flag_store::open_count(
            $this->contribution,
            \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id)
        );
    }

    /**
     * The link to the excusals page: for a teacher who manages them; for a student who may ask now or has
     * asked before.
     *
     * @param callable $can features::can() for the viewer.
     * @param int $cmid The course module.
     * @return string|null
     */
    protected function excusals_link(callable $can, int $cmid): ?string {
        global $DB, $USER;
        $url = (new moodle_url('/mod/contribution/excusals.php', ['id' => $cmid]))->out(false);
        if ($can('excusal_decide')) {
            return $url;
        }
        if (!$can('excusals')) {
            return null;
        }
        $mine = $DB->record_exists_sql(
            'SELECT 1 FROM {contribution_excusal} e JOIN {contribution_round} r ON r.id = e.roundid
              WHERE r.contributionid = :c AND e.userid = :u',
            ['c' => $this->contribution->id, 'u' => (int)$USER->id]
        );
        if ($can('excusal_request') && !$mine) {
            // Nothing of their own yet: straight to the request form, one step instead of two (audit item #59).
            return (new moodle_url('/mod/contribution/excusals.php', ['id' => $cmid, 'do' => 'request']))->out(false);
        }
        return $can('excusal_request') || $mine ? $url : null;
    }

    /**
     * The label of the excusals button: with the number of requests waiting, for a teacher.
     *
     * @param callable $can features::can() for the viewer.
     * @return string
     */
    protected function excusals_label(callable $can): string {
        global $USER;
        if (!$can('excusal_decide')) {
            return get_string($can('excusal_request') ? 'excusal_ask' : 'excusal_yours', 'mod_contribution');
        }
        $cm = get_fast_modinfo($this->contribution->course)->get_cm((int)$this->context->instanceid);
        $waiting = \mod_contribution\local\participation\excusals::pending_count(
            $this->contribution,
            \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id)
        );
        return $waiting ? get_string('excusals_waiting', 'mod_contribution', $waiting) : get_string('excusals', 'mod_contribution');
    }
}
