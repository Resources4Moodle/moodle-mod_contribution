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

namespace mod_contribution\local\round;

use context_module;
use mod_contribution\local\refused;
use mod_contribution\local\rules\allocation;
use mod_contribution\local\rules\allocator;
use mod_contribution\local\rules\membership;
use mod_contribution\local\rules\rule;
use mod_contribution\local\rules\validator;
use mod_contribution\local\rules\warning;
use mod_contribution\local\table_statistics;
use stdClass;

/**
 * The stored preview of a round that has not opened (owner's decision D21, DECISIONS M3.1-02).
 *
 * Before a round opens, its pairs exist only as the allocator's answer to the course's groups now.
 * The allocation page lists them in tables built on report builder, which reads SQL, so the preview
 * is stored: the pairs in contribution_preview, and in contribution_preview_team one row per team
 * (members, fewest and most raters, its checks) plus one row with team 0 for the round as a whole
 * (the summary and every check, as JSON).
 *
 * Each row carries a fingerprint of what the preview was made from: the round's settings that decide
 * the pairs and the checks, its rules, its membership (teams with their names and members, leads,
 * people in two teams, the people of every group, grouping or role a rule names), the site's limit of
 * pairs per rater and the plugin's version. The preview is made again, under the activity's lock,
 * only when that fingerprint changed, so a page reads the summary and the checks without running the
 * allocator. It is emptied when the round opens (lifecycle::open()).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class preview_store {
    /** @var int The team number of the row that holds the round as a whole. */
    const ROUND_ROW = 0;

    /**
     * The fingerprint of what a round's preview is made from.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param membership $membership Its membership now.
     * @param rule[] $rules Its rules.
     * @return string A SHA-1 hash.
     */
    public static function fingerprint(stdClass $contribution, stdClass $round, membership $membership, array $rules): string {
        $teams = [];
        foreach ($membership->get_teams() as $team) {
            $teams[] = [$team->id, $team->name, $membership->get_team_position($team->id), array_values($team->members)];
        }
        $leads = array_keys(array_filter($membership->get_participants(), fn($p) => $p->islead));
        $sets = [];
        foreach ($rules as $rule) {
            $named = [[$rule->ratersettype, $rule->raterparam], [$rule->rateesettype, $rule->rateeparam]];
            foreach ($named as [$type, $param]) {
                $key = $type . ':' . (int)$param;
                if (isset($sets[$key]) || !isset(rule::PARAM_KINDS[$type])) {
                    continue;
                }
                $people = match ($type) {
                    'group' => $membership->group_members((int)$param),
                    'grouping' => $membership->grouping_members((int)$param),
                    default => array_filter($membership->role_users((int)$param), [$membership, 'can_rate']),
                };
                $sets[$key] = array_values($people);
            }
        }
        ksort($sets);
        $data = [
            'version' => (int)get_config('mod_contribution', 'version'),
            'round' => [(int)$round->id, (string)$round->roundtype, (int)$round->countsforgrade, (int)$round->minraters,
                (int)($round->allowmutual ?? 1)],
            'activity' => [membership::grouping_of($contribution, $round), (string)$contribution->leadsource,
                (int)$contribution->leadroleid],
            'rules' => array_map(fn(rule $r) => array_merge($r->signature(), [(int)$r->enabled]), $rules),
            'teams' => $teams,
            'leads' => $leads,
            'multigroup' => $membership->get_multigroup(),
            'sets' => $sets,
            'max' => (int)(get_config('mod_contribution', 'maxratingsperrater') ?: validator::MAX_RATINGS_DEFAULT),
        ];
        return sha1(json_encode($data));
    }

    /**
     * The preview of a round that has not opened: read back when it is up to date, otherwise made again
     * and stored. When another change holds the activity's lock, the preview is made in memory and not
     * stored ('stored' is then false and the tables may show the earlier preview).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round (draft or scheduled).
     * @param context_module $context The activity's context.
     * @return stdClass {membership, summary {pairs, required, optional, perrater, perratee}, warnings (warning[]),
     *     fingerprint, timecreated, stored (bool), rebuilt (bool), allocation (when made now, else null)}
     */
    public static function get(stdClass $contribution, stdClass $round, context_module $context): stdClass {
        $membership = membership::current($contribution, $round, $context);
        $rules = round_manager::get_rules((int)$round->id);
        $fingerprint = self::fingerprint($contribution, $round, $membership, $rules);
        $stored = self::stored($round, $fingerprint);
        if ($stored) {
            return self::from_row($stored, $membership, false);
        }
        try {
            return activity_lock::run($contribution, function () use ($contribution, $round, $membership, $rules, $fingerprint) {
                // Another request may have made it, or opened the round, while this one waited.
                $current = round_manager::get_round((int)$contribution->id, (int)$round->id);
                $stored = self::stored($current, $fingerprint);
                if ($stored) {
                    return self::from_row($stored, $membership, false);
                }
                [$allocation, $warnings] = self::make($membership, $current, $rules);
                if (lifecycle::is_locked($current)) {
                    return self::result($membership, $allocation, $warnings, $fingerprint, false);
                }
                self::write($current, $membership, $allocation, $warnings, $fingerprint);
                return self::result($membership, $allocation, $warnings, $fingerprint, true);
            });
        } catch (refused $e) {
            [$allocation, $warnings] = self::make($membership, $round, $rules);
            return self::result($membership, $allocation, $warnings, $fingerprint, false);
        }
    }

    /**
     * Runs the allocator and the checks.
     *
     * @param membership $membership The membership.
     * @param stdClass $round The round.
     * @param rule[] $rules The rules.
     * @return array [allocation, warning[]]
     */
    protected static function make(membership $membership, stdClass $round, array $rules): array {
        $type = round_manager::get_type($round->roundtype);
        $allocation = (new allocator($membership, $type))->allocate($rules);
        return [$allocation, validator::check($allocation, $type, $rules)];
    }

    /**
     * The round's row of the stored preview, when it was made from the same fingerprint.
     *
     * @param stdClass $round The round.
     * @param string $fingerprint The fingerprint now.
     * @return stdClass|null
     */
    protected static function stored(stdClass $round, string $fingerprint): ?stdClass {
        global $DB;
        if (lifecycle::is_locked($round)) {
            return null;
        }
        $row = $DB->get_record('contribution_preview_team', ['roundid' => $round->id, 'groupid' => self::ROUND_ROW]);
        return $row && $row->fingerprint === $fingerprint ? $row : null;
    }

    /**
     * The result of get() for a preview made now.
     *
     * @param membership $membership The membership.
     * @param allocation $allocation The pairs.
     * @param warning[] $warnings The checks.
     * @param string $fingerprint The fingerprint.
     * @param bool $stored Whether it was stored.
     * @return stdClass
     */
    protected static function result(
        membership $membership,
        allocation $allocation,
        array $warnings,
        string $fingerprint,
        bool $stored
    ): stdClass {
        return (object)[
            'membership' => $membership,
            'summary' => $allocation->summary(),
            'warnings' => $warnings,
            'fingerprint' => $fingerprint,
            'timecreated' => time(),
            'stored' => $stored,
            'rebuilt' => true,
            'allocation' => $allocation,
        ];
    }

    /**
     * The result of get() read from the round's stored row.
     *
     * @param stdClass $row The round's row (team 0).
     * @param membership $membership The membership.
     * @param bool $rebuilt Whether it was made in this request.
     * @return stdClass
     */
    protected static function from_row(stdClass $row, membership $membership, bool $rebuilt): stdClass {
        $data = json_decode((string)$row->checks, true) ?: [];
        $warnings = [];
        foreach ($data['warnings'] ?? [] as $w) {
            $a = $w['a'] ?? null;
            $warnings[] = new warning(
                (string)$w['code'],
                (string)$w['level'],
                $w['userids'] ?? [],
                $w['groupids'] ?? [],
                is_array($a) ? (object)$a : $a,
                (string)($w['component'] ?? 'mod_contribution')
            );
        }
        $summary = (object)($data['summary'] ?? []);
        foreach (['perrater', 'perratee'] as $key) {
            $summary->$key = (object)($summary->$key ?? ['min' => 0, 'median' => 0, 'max' => 0]);
        }
        return (object)[
            'membership' => $membership,
            'summary' => $summary,
            'warnings' => $warnings,
            'fingerprint' => $row->fingerprint,
            'timecreated' => (int)$row->timecreated,
            'stored' => true,
            'rebuilt' => $rebuilt,
            'allocation' => null,
        ];
    }

    /**
     * Stores a preview: the pairs, one row per team and the round's row, replacing what was stored.
     *
     * @param stdClass $round The round.
     * @param membership $membership The membership.
     * @param allocation $allocation The pairs.
     * @param warning[] $warnings The checks.
     * @param string $fingerprint The fingerprint.
     * @return void
     */
    public static function write(
        stdClass $round,
        membership $membership,
        allocation $allocation,
        array $warnings,
        string $fingerprint
    ): void {
        global $DB;
        $now = time();
        $type = round_manager::get_type($round->roundtype);
        $pairs = [];
        foreach ($allocation->get_pairs() as $raterid => $ratees) {
            $raterteam = $membership->team_of((int)$raterid);
            foreach ($ratees as $rateeid => $pair) {
                $pairs[] = [
                    'roundid' => $round->id,
                    'raterid' => $raterid,
                    'ratergroupid' => $raterteam,
                    'rateeid' => $rateeid,
                    'rateegroupid' => (int)$pair->groupid,
                    'optional' => $pair->optional ? 1 : 0,
                    'fingerprint' => $fingerprint,
                    'timecreated' => $now,
                ];
            }
        }

        // The checks that concern each team: the teams they name and the teams of the people they name.
        $codes = [];
        foreach ($warnings as $warning) {
            $teams = $warning->groupids;
            foreach ($warning->userids as $userid) {
                $teams[] = $membership->team_of($userid);
            }
            foreach (array_unique(array_filter($teams)) as $groupid) {
                $codes[$groupid][$warning->code] = true;
            }
        }
        $raters = $allocation->raters_per_ratee(true);
        $teams = [];
        foreach ($membership->get_teams() as $team) {
            $counts = [];
            foreach ($team->members as $userid) {
                if ($type->is_expected_ratee($membership->get_participants()[$userid])) {
                    $counts[] = $raters[$userid] ?? 0;
                }
            }
            $teams[] = [
                'roundid' => $round->id,
                'groupid' => $team->id,
                'members' => count($team->members),
                'fewestraters' => $counts ? min($counts) : 0,
                'mostraters' => $counts ? max($counts) : 0,
                'warnings' => count($codes[$team->id] ?? []),
                'checks' => implode(',', array_keys($codes[$team->id] ?? [])),
                'fingerprint' => $fingerprint,
                'timecreated' => $now,
            ];
        }
        $summary = $allocation->summary();
        $teams[] = [
            'roundid' => $round->id,
            'groupid' => self::ROUND_ROW,
            'members' => count($membership->get_participants()),
            'fewestraters' => (int)$summary->perratee->min,
            'mostraters' => (int)$summary->perratee->max,
            'warnings' => count($warnings),
            'checks' => json_encode([
                'summary' => $summary,
                'warnings' => array_map(fn(warning $w) => [
                    'code' => $w->code,
                    'level' => $w->level,
                    'userids' => $w->userids,
                    'groupids' => $w->groupids,
                    'a' => $w->a,
                    'component' => $w->component,
                ], $warnings),
            ]),
            'fingerprint' => $fingerprint,
            'timecreated' => $now,
        ];

        $transaction = $DB->start_delegated_transaction();
        self::delete($round);
        if ($pairs) {
            $DB->insert_records('contribution_preview', $pairs);
        }
        $DB->insert_records('contribution_preview_team', $teams);
        $transaction->allow_commit();
        table_statistics::refresh(['contribution_preview', 'contribution_preview_team'], count($pairs));
    }

    /**
     * Deletes a round's stored preview.
     *
     * @param stdClass $round The round.
     * @return void
     */
    public static function delete(stdClass $round): void {
        global $DB;
        $DB->delete_records('contribution_preview', ['roundid' => $round->id]);
        $DB->delete_records('contribution_preview_team', ['roundid' => $round->id]);
    }

    /**
     * Some of the stored preview's pairs as an allocation: those of some raters, or all of them.
     *
     * @param stdClass $round The round.
     * @param membership $membership The membership the preview was made from.
     * @param int[]|null $raterids The raters, or null for every pair.
     * @return allocation
     */
    public static function load(stdClass $round, membership $membership, ?array $raterids = null): allocation {
        global $DB;
        $allocation = new allocation($round, $membership);
        $select = 'roundid = :roundid';
        $params = ['roundid' => $round->id];
        if ($raterids !== null) {
            if (!$raterids) {
                return $allocation;
            }
            [$in, $inparams] = $DB->get_in_or_equal(array_map('intval', $raterids), SQL_PARAMS_NAMED);
            $select .= " AND raterid $in";
            $params += $inparams;
        }
        $rows = $DB->get_recordset_select(
            'contribution_preview',
            $select,
            $params,
            'raterid, rateeid',
            'id, raterid, rateeid, rateegroupid, optional'
        );
        foreach ($rows as $row) {
            $allocation->add((int)$row->raterid, (int)$row->rateeid, (int)$row->rateegroupid, !empty($row->optional));
        }
        $rows->close();
        return $allocation;
    }
}
