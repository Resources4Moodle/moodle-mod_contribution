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
use moodle_url;
use stdClass;

/**
 * The flags page's requests for a decision and for its undoing, read from the request so the page stays thin: the
 * selection (the flags ticked, the clusters ticked, or every flag that matches the filter), the confirmation naming how
 * many flags and students, then the decision and its summary of what was done and what was refused.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class decision_request {
    /**
     * The flags a request selects: those ticked, those of the clusters ticked, every one that matches the filter.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param array $filters The page's filters.
     * @param int[] $flagids The flags ticked.
     * @param int[] $clusterids The clusters ticked.
     * @param bool $matchall Every flag that matches the filter.
     * @return int[]
     */
    public static function selection(
        stdClass $contribution,
        ?array $allowed,
        array $filters,
        array $flagids,
        array $clusterids,
        bool $matchall
    ): array {
        $ids = array_map('intval', $flagids);
        foreach (clusters::flags_of($contribution, $allowed, $filters, array_map('intval', $clusterids)) as $flags) {
            $ids = array_merge($ids, array_keys($flags));
        }
        if ($matchall) {
            $ids = array_merge($ids, clusters::matching_flags($contribution, $allowed, $filters));
        }
        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);
        return $ids;
    }

    /**
     * A decision: the confirmation first, then, confirmed, the decision and its summary.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $viewer The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param array $filters The page's filters.
     * @param moodle_url $back The flags page with its filters.
     * @return string HTML.
     */
    public static function decide(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $viewer,
        ?array $allowed,
        array $filters,
        moodle_url $back
    ): string {
        require_sesskey();
        $ids = self::selection(
            $contribution,
            $allowed,
            $filters,
            optional_param_array('flagids', [], PARAM_INT),
            optional_param_array('clusters', [], PARAM_INT),
            optional_param('matchall', 0, PARAM_BOOL)
        );
        $kind = optional_param('kind', '', PARAM_ALPHA);
        $note = trim(optional_param('note', '', PARAM_RAW));
        $weight = optional_param('weight', 0.5, PARAM_FLOAT);
        $propose = optional_param('propose', 0, PARAM_BOOL);
        if (!$ids) {
            redirect($back, get_string('err_decision_none', 'mod_contribution'), null, \core\output\notification::NOTIFY_ERROR);
        }
        if (!in_array($kind, decisions::KINDS, true)) {
            redirect($back, get_string('err_decision_kind', 'mod_contribution'), null, \core\output\notification::NOTIFY_ERROR);
        }
        $action = new moodle_url('/mod/contribution/flags.php', ['id' => $cm->id, 'do' => 'decide'] + array_filter($filters));
        if (!optional_param('confirm', 0, PARAM_BOOL)) {
            $members = decisions::members($contribution, $cm, self::flags_by_id($contribution, $allowed, $ids), $kind, $allowed);
            $question = get_string('decision_confirm', 'mod_contribution', (object)['kind' => get_string(
                'decision_kind_' . $kind,
                'mod_contribution'
            ), 'flags' => count($ids), 'members' => count($members), 'note' => $note]);
            return decision_steps::confirm($action, $question, ['flagids' => $ids, 'kind' => $kind, 'note' => $note,
                'weight' => $weight, 'propose' => (int)$propose], $back);
        }
        try {
            $out = decisions::apply(
                $contribution,
                $cm,
                $context,
                $ids,
                $kind,
                $note,
                $viewer,
                $allowed,
                ['weight' => $weight, 'propose' => $propose]
            );
        } catch (refused $e) {
            redirect($back, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        $done = get_string('decision_done', 'mod_contribution', (object)['kind' => get_string(
            'decision_kind_' . $kind,
            'mod_contribution'
        ), 'flags' => count($out->flags), 'members' => count($out->members), 'done' => $out->done,
            'proposed' => $out->proposed]);
        return decision_steps::result($done, $out->refused, $back);
    }

    /**
     * The flags of some ids the teacher sees.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param int[] $ids The flags.
     * @return stdClass[]
     */
    protected static function flags_by_id(stdClass $contribution, ?array $allowed, array $ids): array {
        $out = [];
        foreach ($ids as $id) {
            $flag = flag_store::get($contribution, $allowed, (int)$id);
            if ($flag) {
                $out[(int)$id] = $flag;
            }
        }
        return $out;
    }

    /**
     * The undoing of a decision: a form with its note, then the undoing.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param \context_module $context The activity's context.
     * @param int $viewer The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param moodle_url $back The flags page.
     * @return string HTML.
     */
    public static function undo(
        stdClass $contribution,
        $cm,
        \context_module $context,
        int $viewer,
        ?array $allowed,
        moodle_url $back
    ): string {
        global $DB;
        $decisionid = required_param('decisionid', PARAM_INT);
        $decision = $DB->get_record('contribution_decision', ['id' => $decisionid, 'contributionid' => $contribution->id,
            'status' => decisions::APPLIED]);
        if (!$decision) {
            redirect(
                $back,
                get_string('err_decision_notfound', 'mod_contribution'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        $note = trim(optional_param('note', '', PARAM_RAW));
        if (!optional_param('confirm', 0, PARAM_BOOL) || $note === '') {
            $action = new moodle_url('/mod/contribution/flags.php', ['id' => $back->get_param('id'), 'do' => 'undo',
                'decisionid' => $decisionid]);
            $form = \html_writer::tag(
                'label',
                get_string('decision_undonote', 'mod_contribution'),
                ['for' => 'mod_contribution-undonote']
            )
                . \html_writer::tag('textarea', s($note), ['name' => 'note', 'id' => 'mod_contribution-undonote',
                    'class' => 'form-control mb-2', 'rows' => 2]);
            $question = get_string('decision_undo_confirm', 'mod_contribution', get_string(
                'decision_kind_' . $decision->kind,
                'mod_contribution'
            ));
            return decision_steps::confirm($action, $question, [], $back, $form);
        }
        require_sesskey();
        try {
            $out = decisions::undo($contribution, $cm, $context, $decisionid, $note, $viewer, $allowed);
        } catch (refused $e) {
            redirect($back, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        $done = get_string('decision_undone', 'mod_contribution', $out);
        if ($out->skipped) {
            // Changes about raters whose data a data request deleted: nothing left to take back.
            $done .= ' ' . get_string('decision_undone_skipped', 'mod_contribution', $out->skipped);
        }
        return decision_steps::result($done, $out->refused, $back);
    }
}
