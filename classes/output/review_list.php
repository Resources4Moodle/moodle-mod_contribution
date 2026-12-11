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
use moodle_url;
use stdClass;

/**
 * What the review list (review.php without a person, M4.1) shows above its table: the two tabs (flagged,
 * everyone), the buttons for the whole list (mark every calculated result as reviewed, adjudicate every result
 * that can be, the requests for extensions and excusals) and the notice of the requests waiting. Each button shows
 * exactly when local\features allows its action for the viewer (audit item #21), rendered with the
 * mod_contribution/results_page template.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_list implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int 1 for the flagged results, 0 for everyone's. */
    protected $flagged;

    /**
     * Sets up the list.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $flagged 1 for the flagged results, 0 for everyone's.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context, int $flagged) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->flagged = $flagged;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/results_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $viewer = (int)$USER->id;
        $url = new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id]);
        $tabs = [];
        foreach ([1 => 'review_tab_flagged', 0 => 'review_tab_everyone'] as $value => $label) {
            $tabs[] = ['name' => get_string($label, 'mod_contribution'), 'active' => $this->flagged === $value,
                'url' => (new moodle_url($url, ['flagged' => $value]))->out(false)];
        }
        $buttons = [];
        foreach (['reviewed' => 'mark_reviewed', 'adjudicate' => 'adjudicate'] as $action => $feature) {
            if (features::can($feature, $this->contribution, $this->cm, $this->context, $viewer)) {
                $buttons[] = ['label' => get_string('review_action_' . $action . '_all', 'mod_contribution'),
                    'primary' => false,
                    'url' => (new moodle_url($url, ['do' => $action, 'flagged' => $this->flagged]))->out(false)];
            }
        }
        $notices = [];
        // The moderation of comments and the integrity flags wait in the same review list (Sections 11, 12.2, 13.5, M6).
        $entry = moderation_page::review_list_entry($this->contribution, $this->cm, $this->context, $viewer);
        if ($entry) {
            $buttons[] = $entry['button'];
            if ($entry['notice']) {
                $notices[] = $entry['notice'];
            }
        }
        if (features::can('flags', $this->contribution, $this->cm, $this->context, $viewer)) {
            $open = \mod_contribution\local\integrity\flag_store::open_count(
                $this->contribution,
                \mod_contribution\local\group_access::allowed_groups($this->cm, $viewer)
            );
            $buttons[] = ['label' => $open ? get_string('flags_button_open', 'mod_contribution', $open)
                : get_string('flags_title', 'mod_contribution'), 'primary' => $open > 0,
                'url' => (new moodle_url('/mod/contribution/flags.php', ['id' => $this->cm->id]))->out(false)];
        }
        // Appeals wait in the same review list (Sections 13.4 and 13.5, M6), with the count in the teacher's groups.
        $badge = (new appeal_badge($this->contribution, $this->cm, $this->context))->export_for_template($output);
        if ($badge['show']) {
            $buttons[] = ['label' => $badge['tablabel'], 'primary' => $badge['hascount'], 'url' => $badge['url']];
        }
        // The changes proposed and waiting (Sections 13.3 and 13.5, the review's finding 8), for the teachers who
        // propose or approve changes, with the count in their groups: primary for those who approve while some wait.
        $proposed = self::proposals_entry($this->contribution, $this->cm, $this->context, $viewer);
        if ($proposed) {
            $buttons[] = $proposed;
        }
        // Entries made on students' behalf from the command line (SPEC 21.8), with the disputes waiting in the teacher's
        // groups: primary for those who decide while some wait.
        if (features::can('onbehalf', $this->contribution, $this->cm, $this->context, $viewer)) {
            $disputed = \mod_contribution\local\onbehalf\entries::disputed_count(
                $this->contribution,
                \mod_contribution\local\group_access::allowed_groups($this->cm, $viewer)
            );
            $buttons[] = ['label' => $disputed ? get_string('onbehalf_button_disputed', 'mod_contribution', $disputed)
                : get_string('onbehalf', 'mod_contribution'),
                'primary' => $disputed > 0 && \mod_contribution\local\onbehalf\entries::may_decide($this->context, $viewer),
                'url' => (new moodle_url('/mod/contribution/onbehalf.php', ['id' => $this->cm->id]))->out(false)];
        }
        // The team grades typed in the activity, for who types them (RB-12: a route to enter marks).
        if (features::can('teamgrades', $this->contribution, $this->cm, $this->context, $viewer)) {
            $buttons[] = ['label' => get_string('teamgrades_nav', 'mod_contribution'), 'primary' => false,
                'url' => (new moodle_url('/mod/contribution/results.php', ['id' => $this->cm->id, 'do' => 'teamgrades']))
                    ->out(false)];
        }
        // Requests for extensions and excusals wait in the same review list (Sections 9.8 and 13.5, M5).
        if (features::can('excusal_decide', $this->contribution, $this->cm, $this->context, $viewer)) {
            $waiting = \mod_contribution\local\participation\excusals::pending_count(
                $this->contribution,
                \mod_contribution\local\group_access::allowed_groups($this->cm, $viewer)
            );
            $buttons[] = ['label' => $waiting ? get_string('excusals_waiting', 'mod_contribution', $waiting)
                : get_string('excusals', 'mod_contribution'), 'primary' => $waiting > 0,
                'url' => (new moodle_url('/mod/contribution/excusals.php', ['id' => $this->cm->id]))->out(false)];
            if ($waiting) {
                $key = 'review_excusalswaiting' . ($waiting === 1 ? '_one' : '');
                $notices[] = ['text' => get_string($key, 'mod_contribution', $waiting)];
            }
        }
        // Comments written or edited after their round's release wait for its next release (G2-21, R103-B-56), counted
        // within the teacher's groups (B-4).
        if (features::can('moderation', $this->contribution, $this->cm, $this->context, $viewer)) {
            $held = \mod_contribution\local\moderation\visibility::held(
                $this->contribution,
                \mod_contribution\local\group_access::allowed_groups($this->cm, $viewer)
            );
            if ($held) {
                $notices[] = ['text' => get_string('review_feedbackheld', 'mod_contribution', $held)];
            }
        }
        // The share of every grade the cross-team review mark decides (SPEC 23.9, RB-11b), said where the marks are
        // reviewed, with the page that explains it.
        if ((float)($this->contribution->reviewweight ?? 0) > 0) {
            $notices[] = ['text' => get_string(
                'review_reviewweight',
                'mod_contribution',
                format_float((float)$this->contribution->reviewweight, -1)
            )];
            $buttons[] = ['label' => get_string('howmarks', 'mod_contribution'), 'primary' => false,
                'url' => (new moodle_url('/mod/contribution/results.php', ['id' => $this->cm->id, 'do' => 'howmarks']))
                    ->out(false)];
        }
        return ['staff' => true, 'own' => null, 'tabs' => $tabs, 'buttons' => $buttons, 'hasbuttons' => !empty($buttons),
            'notices' => $notices];
    }

    /**
     * The review list's entry of the changes proposed and waiting: "Changes proposed (N)" leading to their list, for a
     * teacher who sees everyone's results and proposes or approves changes; null for anyone else.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $viewer The teacher.
     * @return array|null A button {label, primary, url}.
     */
    public static function proposals_entry(stdClass $contribution, $cm, context_module $context, int $viewer): ?array {
        $approves = has_capability('mod/contribution:approveoverride', $context, $viewer);
        if (
            !features::can('review', $contribution, $cm, $context, $viewer)
                || (!$approves && !has_capability('mod/contribution:proposeoverride', $context, $viewer))
        ) {
            return null;
        }
        $count = \mod_contribution\local\review\overrides::waiting_count(
            $contribution,
            \mod_contribution\local\group_access::allowed_groups($cm, $viewer)
        );
        return ['label' => $count ? get_string('review_proposals_tab', 'mod_contribution', $count)
            : get_string('review_proposals', 'mod_contribution'), 'primary' => $approves && $count > 0,
            'url' => (new moodle_url('/mod/contribution/review.php', ['id' => $cm->id, 'view' => 'proposals']))->out(false)];
    }
}
