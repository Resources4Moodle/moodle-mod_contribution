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

namespace mod_contribution\cli;

use mod_contribution\local\features;
use mod_contribution\local\participation\backup_raters;
use mod_contribution\local\participation\closing;
use mod_contribution\local\participation\date_overrides;
use mod_contribution\local\participation\excusals;
use mod_contribution\local\participation\reminders;
use mod_contribution\local\participation\status;
use mod_contribution\local\refused;

/**
 * Non-participation from the command line (cli/participation.php): the raters' statuses of a round, the extensions and
 * excusals (list, grant, request, approve, reject, revoke), reminding pending raters, adding backup raters and applying
 * cut-offs now.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class participation extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'participation';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'status' => ['cmid!', 'roundid!'],
            'excusals' => ['cmid!'],
            'grant' => ['cmid!', 'roundid!', 'kind!', 'userids', 'groupids', 'newdue', 'newcutoff', 'reason!'],
            'request' => ['cmid!', 'roundid!', 'kind!', 'newdue', 'reason!'],
            'approve' => ['cmid!', 'excusalid!', 'note', 'newdue', 'newcutoff'],
            'reject' => ['cmid!', 'excusalid!', 'note!'],
            'revoke' => ['cmid!', 'excusalid!', 'note!'],
            'remind' => ['cmid!', 'roundid!'],
            'backup' => ['cmid!', 'roundid!', 'confirm'],
            'close' => ['cmid!'],
            // Overrides of a round's dates and network address: list, save (add or replace), delete.
            'overrides' => ['cmid!', 'roundid'],
            'override' => ['cmid!', 'roundid!', 'userid', 'groupid', 'timeopen', 'timedue', 'timecutoff', 'subnetmode', 'subnet',
                'reason'],
            'deleteoverride' => ['cmid!', 'overrideid!'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action: those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        $features = ['status' => 'allocation', 'excusals' => 'excusal_decide', 'grant' => 'excusal_grant',
            'request' => 'excusal_request', 'approve' => 'excusal_decide', 'reject' => 'excusal_decide',
            'revoke' => 'excusal_decide', 'remind' => 'remind_pending', 'backup' => 'backup_raters', 'close' => 'recalculate',
            'overrides' => 'dateoverrides', 'override' => 'dateoverride_edit', 'deleteoverride' => 'dateoverride_edit'];
        return \mod_contribution\local\features::CAPABILITIES[$features[$action] ?? 'recalculate'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return array
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context, $cm] = $this->load_activity($options);
        $userid = (int)$this->user->id;
        $allowed = $this->allowed($cm);
        $ids = fn(string $name) => array_values(array_filter(array_map('intval', explode(',', (string)($options[$name] ?? '')))));
        switch ($action) {
            case 'status':
                // The allocation page's condition: the person reaches the activity and sees its rounds.
                $this->require_any($context, ['mod/contribution:viewreports', 'mod/contribution:managerounds']);
                $round = $this->load_round($contribution, $options);
                features::require_feature('allocation', $contribution, $cm, $context, $userid, $round);
                $out = [];
                // What the quality check found tells of a rater's list: not where raters are hidden from the teachers
                // too.
                $hidden = \mod_contribution\local\review\itemised::guards($round);
                foreach (status::for_round($round) as $raterid => $info) {
                    if ($allowed !== null && !in_array($info->groupid, array_map('intval', $allowed), true)) {
                        continue;
                    }
                    $out[] = ['userid' => $raterid, 'groupid' => $info->groupid, 'lead' => $info->islead, 'status' => $info->status,
                        'due' => $info->dates->due, 'cutoff' => $info->dates->cutoff, 'extended' => $info->dates->extended,
                        'lateminutes' => $info->lateminutes, 'quality' => $hidden ? [] : $info->qualityflags,
                        'blockedby' => $info->blocked];
                }
                return ['round' => (int)$round->id, 'raters' => $out];
            case 'excusals':
                $this->require_any($context, ['mod/contribution:manageexcusals']);
                features::require_feature('excusal_decide', $contribution, $cm, $context, $userid);
                return ['excusals' => array_values(array_map(
                    fn($r) => ['id' => (int)$r->id, 'roundid' => (int)$r->roundid,
                    'userid' => (int)$r->userid, 'groupid' => (int)$r->groupid, 'kind' => $r->kind, 'status' => $r->status,
                    'newdue' => (int)$r->newdue, 'newcutoff' => (int)$r->newcutoff, 'reason' => $r->reason],
                    excusals::for_activity($contribution, null, $allowed)
                ))];
            case 'grant':
                $round = $this->load_round($contribution, $options);
                features::require_feature('excusal_grant', $contribution, $cm, $context, $userid, $round);
                $rows = excusals::grant(
                    $contribution,
                    $round,
                    (string)$options['kind'],
                    $ids('userids'),
                    $ids('groupids'),
                    (int)($options['newdue'] ?? 0),
                    (int)($options['newcutoff'] ?? 0),
                    (string)$options['reason'],
                    $userid,
                    $allowed
                );
                return ['granted' => array_map(fn($r) => (int)$r->id, $rows)];
            case 'request':
                $round = $this->load_round($contribution, $options);
                features::require_feature('excusal_request', $contribution, $cm, $context, $userid);
                if (!isset(features::request_rounds($contribution, $userid)[(int)$round->id])) {
                    throw new refused('err_excusal_request_state');
                }
                $row = excusals::request(
                    $contribution,
                    $round,
                    $userid,
                    (string)$options['kind'],
                    (int)($options['newdue'] ?? 0),
                    (string)$options['reason']
                );
                return ['requested' => (int)$row->id];
            case 'approve':
            case 'reject':
                features::require_feature('excusal_decide', $contribution, $cm, $context, $userid);
                $due = ($options['newdue'] ?? null) !== null ? (int)$options['newdue'] : null;
                $cutoff = ($options['newcutoff'] ?? null) !== null ? (int)$options['newcutoff'] : null;
                $row = excusals::decide(
                    $contribution,
                    (int)$options['excusalid'],
                    $action === 'approve',
                    (string)($options['note'] ?? ''),
                    $userid,
                    $allowed,
                    $due,
                    $cutoff
                );
                return ['excusal' => (int)$row->id, 'status' => $row->status];
            case 'revoke':
                features::require_feature('excusal_decide', $contribution, $cm, $context, $userid);
                $row = excusals::revoke($contribution, (int)$options['excusalid'], (string)$options['note'], $userid, $allowed);
                return ['excusal' => (int)$row->id, 'status' => $row->status];
            case 'remind':
                $round = $this->load_round($contribution, $options);
                features::require_feature('remind_pending', $contribution, $cm, $context, $userid, $round);
                return ['reminded' => reminders::remind_pending($contribution, $round, $allowed)];
            case 'overrides':
                features::require_feature('dateoverrides', $contribution, $cm, $context, $userid);
                $roundid = (int)($options['roundid'] ?? 0);
                if ($roundid) {
                    $this->load_round($contribution, $options);
                }
                return ['overrides' => array_values(array_map(
                    fn($r) => ['id' => (int)$r->id, 'roundid' => (int)$r->roundid, 'userid' => (int)$r->userid,
                        'groupid' => (int)$r->groupid, 'timeopen' => $r->timeopen === null ? null : (int)$r->timeopen,
                        'timedue' => $r->timedue === null ? null : (int)$r->timedue,
                        'timecutoff' => $r->timecutoff === null ? null : (int)$r->timecutoff, 'subnetmode' => $r->subnetmode,
                        'subnet' => $r->subnet, 'reason' => $r->reason],
                    date_overrides::for_activity($contribution, $roundid, $allowed)
                ))];
            case 'override':
                $round = $this->load_round($contribution, $options);
                features::require_feature('dateoverride_edit', $contribution, $cm, $context, $userid, $round);
                $data = [];
                foreach (['userid', 'groupid', 'timeopen', 'timedue', 'timecutoff', 'subnetmode', 'subnet', 'reason'] as $field) {
                    $data[$field] = $options[$field] ?? null;
                }
                $row = date_overrides::save($contribution, $round, $data, $userid, $allowed);
                return ['override' => (int)$row->id];
            case 'deleteoverride':
                [, $round] = date_overrides::load($contribution, (int)$options['overrideid']);
                features::require_feature('dateoverride_edit', $contribution, $cm, $context, $userid, $round);
                $row = date_overrides::delete($contribution, (int)$options['overrideid'], $allowed);
                return ['deleted' => (int)$row->id];
            case 'backup':
                $round = $this->load_round($contribution, $options);
                features::require_feature('backup_raters', $contribution, $cm, $context, $userid, $round);
                if (empty($options['confirm'])) {
                    $plan = backup_raters::plan($contribution, $round);
                    return ['dryrun' => true, 'short' => $plan->short, 'people' => $plan->people, 'raters' => $plan->raters,
                        'pairs' => count($plan->pairs)];
                }
                return (array)backup_raters::add($contribution, $round, $context, $allowed);
            default:
                // Close: the cut-offs of this activity's rounds applied now, as the scheduled task does; the condition
                // of the page's Recalculate (managerounds, every group, the activity reached).
                $this->require_any($context, ['mod/contribution:managerounds']);
                features::require_feature('recalculate', $contribution, $cm, $context, $userid);
                return (array)closing::run_for($contribution);
        }
    }
}
