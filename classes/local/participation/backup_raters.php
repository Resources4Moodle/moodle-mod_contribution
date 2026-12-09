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

namespace mod_contribution\local\participation;

use context_module;
use mod_contribution\local\group_access;
use mod_contribution\local\refused;
use mod_contribution\local\round\activity_lock;
use mod_contribution\local\round\allocation_store;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\new_pairs_notice;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\snapshot;
use mod_contribution\local\rules\seeded_random;
use mod_contribution\local\rules\validator;
use stdClass;

/**
 * "Add backup raters" (Section 9.5, cross-team reassignment): before the cut-off of an open cross-team round,
 * people rated by fewer raters who submitted than the round's minimum get extra raters from teams that do
 * not rate their team yet.
 *
 * For each team rated whose members fall short, the shortfall (the largest among its members) is made up
 * with raters from other teams: those who have already submitted in the round first (they are taking
 * part), then the others, fewest pairs first, in an order fixed by the round (seeded); one rater per team
 * before a second from the same team. A backup rater rates every member of the team (one card, as in any
 * cross-team round). Without mutual grading (D24) no team gets a rater from a team it rates. The new
 * raters are told at once (notice "new people to rate", D23) and have the time left until the cut-off.
 * Only a teacher who sees all groups adds them: it changes the whole round.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_raters {
    /**
     * Why backup raters cannot be added to a round now, or null.
     *
     * @param stdClass $round The round.
     * @param int|null $now The time.
     * @return string|null An error string identifier.
     */
    public static function refusal(stdClass $round, ?int $now = null): ?string {
        $now = $now ?? time();
        if (!round_manager::get_type((string)$round->roundtype)->rates_other_teams()) {
            return 'err_backup_notcross';
        }
        if ($round->status !== lifecycle::OPEN) {
            return 'err_notopen';
        }
        if ($now > (int)$round->timecutoff) {
            return 'err_rate_cutoff';
        }
        return null;
    }

    /**
     * The teams rated that fall short, and who would be added: what "Add backup raters" would do now.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (open, cross-team).
     * @param int|null $now The time.
     * @return stdClass {short: [groupid => shortfall], people: int (people rated below the minimum), pairs: [[raterid,
     *     rateeid, groupid]], raters: [raterid => groupid of the team they will rate]}
     */
    public static function plan(stdClass $contribution, stdClass $round, ?int $now = null): stdClass {
        global $DB;
        $now = $now ?? time();
        $type = round_manager::get_type((string)$round->roundtype);
        $snap = [];
        foreach (
            $DB->get_records(
                'contribution_snapshot',
                ['roundid' => $round->id, 'state' => snapshot::ACTIVE],
                'id',
                'id, userid, groupid, isratee, israter'
            ) as $row
        ) {
            if ((int)$row->groupid) {
                $snap[(int)$row->userid] = $row;
            }
        }
        $pairs = $DB->get_records(
            'contribution_allocation',
            ['roundid' => $round->id],
            'id',
            'id, raterid, rateeid, rateegroupid, optional'
        );
        $infos = status::for_round($round, null, $now);
        $counted = fn(int $raterid) => isset($infos[$raterid]) && $infos[$raterid]->stored !== null
            && status::ratings_count((string)$infos[$raterid]->stored, $round);

        $required = [];
        $submitted = [];
        $rates = [];
        $pairsof = [];
        foreach ($pairs as $pair) {
            $raterid = (int)$pair->raterid;
            $rateeid = (int)$pair->rateeid;
            $pairsof[$raterid] = ($pairsof[$raterid] ?? 0) + 1;
            $from = (int)($snap[$raterid]->groupid ?? 0);
            if ($from) {
                $rates[$from][(int)$pair->rateegroupid] = true;
            }
            if (!$pair->optional) {
                $required[$rateeid][$raterid] = true;
            }
            if ($counted($raterid)) {
                $submitted[$rateeid][$raterid] = true;
            }
        }
        $minimum = validator::minimum_raters($round, $type);
        $short = [];
        $people = 0;
        foreach ($snap as $userid => $row) {
            if (empty($row->isratee)) {
                continue;
            }
            $needed = max($minimum, (int)ceil((int)$round->minraterspct / 100 * count($required[$userid] ?? [])));
            $gap = $needed - count($submitted[$userid] ?? []);
            if ($gap > 0) {
                $people++;
                $short[(int)$row->groupid] = max($short[(int)$row->groupid] ?? 0, $gap);
            }
        }
        ksort($short);

        // Candidates: active participants of the other teams, submitted first, fewest pairs, seeded order.
        $members = [];
        foreach ($snap as $userid => $row) {
            $members[(int)$row->groupid][] = $userid;
        }
        $order = array_flip((new seeded_random((int)$round->id * 7 + 3))->shuffle(array_keys($snap)));
        $out = (object)['short' => $short, 'people' => $people, 'pairs' => [], 'raters' => []];
        $taken = [];
        foreach ($short as $groupid => $gap) {
            $teams = [];
            foreach ($members as $teamid => $userids) {
                if ($teamid === $groupid || isset($rates[$teamid][$groupid])) {
                    continue;
                }
                if (!(int)($round->allowmutual ?? 1) && isset($rates[$groupid][$teamid])) {
                    // Without mutual grading (D24) a team never rates a team that rates it.
                    continue;
                }
                $candidates = array_values(array_filter($userids, fn($u) => !isset($taken[$u])));
                usort($candidates, fn($a, $b) => ((int)$counted($b) <=> (int)$counted($a))
                    ?: (($pairsof[$a] ?? 0) <=> ($pairsof[$b] ?? 0)) ?: ($order[$a] <=> $order[$b]));
                if ($candidates) {
                    $teams[$teamid] = $candidates;
                }
            }
            uksort($teams, fn($a, $b) => $order[$teams[$a][0]] <=> $order[$teams[$b][0]]);
            $chosen = [];
            while (count($chosen) < $gap && $teams) {
                foreach (array_keys($teams) as $teamid) {
                    if (count($chosen) >= $gap) {
                        break;
                    }
                    $chosen[] = array_shift($teams[$teamid]);
                    if (!$teams[$teamid]) {
                        unset($teams[$teamid]);
                    }
                }
            }
            foreach ($chosen as $raterid) {
                $taken[$raterid] = true;
                $out->raters[$raterid] = $groupid;
                $rates[(int)$snap[$raterid]->groupid][$groupid] = true;
                foreach ($members[$groupid] ?? [] as $rateeid) {
                    if (!empty($snap[$rateeid]->isratee) && $rateeid !== $raterid) {
                        $out->pairs[] = [$raterid, $rateeid, $groupid];
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Adds the backup raters of plan() and tells them.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int[]|null $allowed The caller's groups when limited to them (refused: it changes the whole round), or null.
     * @param int|null $now The time.
     * @return stdClass {teams, raters, pairs, notified}
     * @throws refused When the round is not an open cross-team round before its cut-off, or the caller is limited.
     */
    public static function add(
        stdClass $contribution,
        stdClass $round,
        context_module $context,
        ?array $allowed = null,
        ?int $now = null
    ): stdClass {
        group_access::require_whole($allowed);
        $result = activity_lock::run($contribution, function () use ($contribution, $round, $context, $now): stdClass {
            global $DB;
            $round = round_manager::get_round((int)$contribution->id, (int)$round->id);
            if ($error = self::refusal($round, $now)) {
                throw new refused($error);
            }
            $plan = self::plan($contribution, $round, $now);
            $transaction = $DB->start_delegated_transaction();
            $added = allocation_store::add_backup_pairs($round, $plan->pairs, $context);
            $transaction->allow_commit();
            return (object)['round' => $round, 'plan' => $plan, 'added' => $added];
        });
        $gains = [];
        foreach ($result->plan->pairs as [$raterid]) {
            $gains[$raterid] = ($gains[$raterid] ?? 0) + 1;
        }
        // The notice goes after the change is saved, outside its transaction (as every "new people to rate").
        $notified = $gains ? new_pairs_notice::send($contribution, $result->round, $context, $gains) : 0;
        \mod_contribution\local\completion_rules::queue($contribution);
        return (object)['teams' => count(array_unique($result->plan->raters)), 'raters' => count($result->plan->raters),
            'pairs' => $result->added, 'notified' => $notified];
    }
}
