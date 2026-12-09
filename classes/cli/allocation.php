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

use mod_contribution\local\round\allocation_store;
use mod_contribution\local\round\snapshot;
use mod_contribution\local\search;
use mod_contribution\local\rules\membership;
use mod_contribution\local\rules\warning;

/**
 * Who rates whom, from the command line (cli/allocation.php): preview the allocation, list and
 * answer membership changes (re-allocate, keep, exclude), edit single pairs, choose a primary team,
 * and the searches of the page's type-to-search boxes. Each action calls the class that the
 * allocation page calls.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allocation extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'allocation';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'preview' => ['cmid!', 'roundid!', 'teamid'],
            'changes' => ['cmid!', 'roundid!'],
            'reallocate' => ['cmid!', 'roundid!', 'confirm', 'notify', 'no-notify'],
            'keep' => ['cmid!', 'roundid!'],
            'exclude' => ['cmid!', 'roundid!', 'userid!', 'confirm'],
            'addpair' => ['cmid!', 'roundid!', 'raterid!', 'rateeid!', 'notify', 'no-notify'],
            'removepair' => ['cmid!', 'roundid!', 'raterid!', 'rateeid!'],
            'move' => ['cmid!', 'roundid!', 'userid!', 'groupid!', 'notify', 'no-notify'],
            'primaryteam' => ['cmid!', 'roundid!', 'userid!', 'groupid!'],
            'searchpeople' => ['cmid!', 'roundid!', 'query'],
            'searchteams' => ['cmid!', 'roundid!', 'query'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return in_array($action, ['preview', 'changes', 'searchteams'], true)
            ? ['mod/contribution:managerounds', 'mod/contribution:viewreports'] : ['mod/contribution:managerounds'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return mixed
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context, $cm] = $this->load_activity($options);
        $this->require_any($context, in_array($action, ['preview', 'changes', 'searchteams'], true)
            ? ['mod/contribution:managerounds', 'mod/contribution:viewreports'] : ['mod/contribution:managerounds']);
        $round = $this->load_round($contribution, $options);
        $allowed = $this->allowed($cm);
        // Notices of new people to rate (D23): --notify or --no-notify, else the round's setting.
        $notify = !empty($options['notify']) ? true : (!empty($options['no-notify']) ? false : null);
        $notified = 0;
        switch ($action) {
            case 'preview':
                return self::report($contribution, $round, $context, $allowed, (int)($options['teamid'] ?? 0));
            case 'changes':
                return self::changes($contribution, $round, $context);
            case 'reallocate':
                self::require_confirm($options);
                $added = snapshot::reallocate($contribution, $round, $context, $allowed, $notify, $notified);
                return ['pairsadded' => $added, 'notified' => $notified];
            case 'keep':
                return ['kept' => snapshot::keep($contribution, $round, $context, $allowed)];
            case 'exclude':
                self::require_confirm($options);
                snapshot::exclude($contribution, $round, $context, (int)$options['userid'], $allowed);
                return ['excluded' => (int)$options['userid']];
            case 'addpair':
                $notified = allocation_store::add_pair(
                    $contribution,
                    $round,
                    $context,
                    (int)$options['raterid'],
                    (int)$options['rateeid'],
                    $allowed,
                    $notify
                );
                return ['added' => [(int)$options['raterid'], (int)$options['rateeid']], 'notified' => $notified];
            case 'removepair':
                allocation_store::remove_pair(
                    $contribution,
                    $round,
                    $context,
                    (int)$options['raterid'],
                    (int)$options['rateeid'],
                    $allowed
                );
                return ['removed' => [(int)$options['raterid'], (int)$options['rateeid']]];
            case 'move':
                $added = allocation_store::move_rater(
                    $contribution,
                    $round,
                    $context,
                    (int)$options['userid'],
                    (int)$options['groupid'],
                    $allowed,
                    $notify,
                    $notified
                );
                return ['pairsadded' => $added, 'notified' => $notified];
            case 'primaryteam':
                membership::choose_primary_team(
                    $contribution,
                    $round,
                    $context,
                    (int)$options['userid'],
                    (int)$options['groupid'],
                    $allowed
                );
                return ['primaryteam' => (int)$options['groupid']];
            case 'searchpeople':
                // The type-to-search boxes' searches (D22), as the page's boxes ask them.
                return search::people($round, (string)($options['query'] ?? ''), $allowed);
            case 'searchteams':
                return search::teams(
                    $contribution,
                    $round,
                    $context,
                    (string)($options['query'] ?? ''),
                    search::SCOPE_ROUND,
                    $allowed
                );
        }
        return null;
    }

    /**
     * The allocation as it stands: summary, checks and pairs (all of them, or those of one team's raters).
     *
     * @param \stdClass $contribution The activity.
     * @param \stdClass $round The round.
     * @param \context_module $context The activity's context.
     * @param int[]|null $allowed The groups of a user limited to them: only pairs touching them are listed.
     * @param int $teamid A team: only the pairs its members give are listed (the summary and checks stay whole).
     * @return array
     * @throws \mod_contribution\local\refused When the team is not one of the round's teams.
     */
    public static function report(
        \stdClass $contribution,
        \stdClass $round,
        \context_module $context,
        ?array $allowed = null,
        int $teamid = 0
    ): array {
        [$allocation, $warnings, $membership, $aliases] = allocation_store::current($contribution, $round, $context);
        if ($allowed !== null) {
            $allocation = $allocation->restricted_to(\mod_contribution\local\group_access::people_of($membership, $allowed));
        }
        $summary = $allocation->summary();
        $listed = $allocation;
        if ($teamid) {
            $team = $membership->get_teams()[$teamid] ?? null;
            if (!$team) {
                throw new \mod_contribution\local\refused('err_cli_teamid', $teamid);
            }
            $listed = $allocation->only_raters(array_values($team->members));
        }
        $everyone = [];
        foreach ($listed->get_pairs() as $raterid => $ratees) {
            $everyone[$raterid] = $raterid;
            foreach (array_keys($ratees) as $rateeid) {
                $everyone[$rateeid] = $rateeid;
            }
        }
        $names = $membership->get_names(array_values($everyone));
        $pairs = [];
        foreach ($listed->get_pairs() as $raterid => $ratees) {
            foreach ($ratees as $rateeid => $pair) {
                $pairs[] = ['raterid' => $raterid, 'rater' => $names[$raterid], 'rateeid' => $rateeid, 'ratee' => $names[$rateeid],
                    'team' => $membership->team_name((int)$pair->groupid), 'optional' => (bool)$pair->optional,
                    'alias' => $aliases[$rateeid] ?? null];
            }
        }
        return [
            'round' => rounds::summary($round),
            'summary' => ['pairs' => $summary->pairs, 'required' => $summary->required, 'optional' => $summary->optional,
                'perrater' => (array)$summary->perrater, 'perratee' => (array)$summary->perratee],
            'checks' => array_map(fn(warning $w) => ['code' => $w->code, 'level' => $w->level, 'message' => $w->get_message(),
                'users' => $w->userids, 'teams' => $w->groupids], $warnings),
            'blocking' => warning::any_blocking($warnings),
            'pairs' => $pairs,
        ];
    }

    /**
     * The membership changes since the round opened.
     *
     * @param \stdClass $contribution The activity.
     * @param \stdClass $round The round.
     * @param \context_module $context The activity's context.
     * @return array
     */
    public static function changes(\stdClass $contribution, \stdClass $round, \context_module $context): array {
        $changes = snapshot::changes($contribution, $round, $context);
        return [
            'needsattention' => snapshot::needs_attention($round, $changes),
            'changes' => array_map(fn($c) => (array)$c, $changes),
        ];
    }
}
