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

use mod_contribution\local\calculation\engine;
use stdClass;

/**
 * Clusters of linked students (we should be able to give the decisions in one shot"): every flag links the students it
 * names; flags that share a student, in one round or across rounds, belong to one cluster.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class clusters {
    /** @var int Clusters per page on the flags page. */
    const PERPAGE = 50;
    /** @var string[] The orders the page offers. */
    const SORTS = ['severity', 'size', 'round'];
    /** @var int The largest cluster whose evidence heatmap is drawn. */
    const HEATMAP_MAX = 12;

    /**
     * Works out the clusters of an activity's flags and stores them on the flags.
     *
     * @param stdClass $contribution The activity.
     * @return int How many clusters there are.
     */
    public static function rebuild(stdClass $contribution): int {
        global $DB;
        $rows = $DB->get_recordset_sql(
            "SELECT f.id, f.subjects, f.details, f.status, f.clusterid, f.clustersize, r.anonymity, r.roundtype
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :contributionid
           ORDER BY f.id",
            ['contributionid' => $contribution->id]
        );
        $parent = [];
        $find = function (string $x) use (&$parent): string {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }
            return $x;
        };
        $union = function (string $a, string $b) use (&$parent, $find): void {
            $parent[$a] = $parent[$a] ?? $a;
            $parent[$b] = $parent[$b] ?? $b;
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parent[$rb] = $ra;
            }
        };
        $flags = [];
        foreach ($rows as $row) {
            $node = 'f' . $row->id;
            $parent[$node] = $parent[$node] ?? $node;
            // A dismissed flag links nobody: it is a cluster of its own students, which it shares with no flag.
            $hidden = \mod_contribution\local\review\itemised::guards($row);
            $prefix = $row->status === runner::DISMISSED || $hidden ? 'd' . $row->id . ':' : 'u';
            $people = $hidden ? card_findings::people(json_decode((string)$row->details, true) ?: [])
                : array_map('intval', json_decode((string)$row->subjects, true) ?: []);
            foreach (array_unique($people) as $userid) {
                $union($node, $prefix . $userid);
            }
            $flags[(int)$row->id] = [(int)$row->clusterid, (int)$row->clustersize];
        }
        $rows->close();
        $first = [];
        $members = [];
        foreach (array_keys($parent) as $node) {
            $root = $find($node);
            if ($node[0] === 'f') {
                $first[$root] = min($first[$root] ?? PHP_INT_MAX, (int)substr($node, 1));
            } else {
                $members[$root] = ($members[$root] ?? 0) + 1;
            }
        }
        $changes = [];
        foreach ($flags as $flagid => [$cluster, $size]) {
            $root = $find('f' . $flagid);
            $want = [$first[$root], $members[$root] ?? 0];
            if ($want !== [$cluster, $size]) {
                $changes[implode(':', $want)][] = $flagid;
            }
        }
        foreach ($changes as $want => $ids) {
            [$cluster, $size] = array_map('intval', explode(':', $want));
            foreach (array_chunk($ids, 500) as $chunk) {
                [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
                $DB->execute(
                    "UPDATE {contribution_flag} SET clusterid = :cluster, clustersize = :size WHERE id $in",
                    $params + ['cluster' => $cluster, 'size' => $size]
                );
            }
        }
        return count($first);
    }

    /**
     * Works the clusters out when some flag has none yet (flags stored before release 1.0.3), or a round that hides its
     * raters from the teachers too has flags stored before release 1.0.5, which are brought into their form first
     * (card_findings), under the activity's lock.
     *
     * @param stdClass $contribution The activity.
     * @return void
     */
    public static function ensure(stdClass $contribution): void {
        global $DB;
        $guarded = array_keys(array_filter(
            \mod_contribution\local\round\round_manager::get_rounds((int)$contribution->id),
            [\mod_contribution\local\review\itemised::class, 'guards']
        ));
        [$in, $params] = $DB->get_in_or_equal($guarded ?: [0], SQL_PARAMS_NAMED);
        $missing = card_findings::are_untidy($contribution) || $DB->record_exists_sql(
            "SELECT 1 FROM {contribution_flag} f JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :contributionid AND (f.clusterid = 0 OR (f.roundid $in AND f.clusterid <> f.id))",
            $params + ['contributionid' => $contribution->id]
        );
        if ($missing) {
            \mod_contribution\local\round\activity_lock::run($contribution, function () use ($contribution): void {
                card_findings::tidy($contribution);
                self::rebuild($contribution);
            }, engine::LOCKWAIT);
        }
    }

    /**
     * The WHERE clause of the flags of the clusters a viewer sees, with the filters: the flags filters (state, round,
     * check, team) and the clusters' own (severity, least size).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null.
     * @param array $filters status, roundid, checktype, groupid, severity, minsize.
     * @return array|null [sql, params], or null when the viewer sees none.
     */
    protected static function where(stdClass $contribution, ?array $allowed, array $filters): ?array {
        global $DB;
        if ($allowed !== null && !$allowed) {
            return null;
        }
        [$infinished, $params] = $DB->get_in_or_equal(engine::FINISHED, SQL_PARAMS_NAMED, 'fst');
        $params['contributionid'] = $contribution->id;
        $where = "r.contributionid = :contributionid AND r.enabled = 1 AND r.status $infinished";
        foreach (['roundid' => 'f.roundid', 'groupid' => 'f.groupid'] as $name => $column) {
            if (!empty($filters[$name])) {
                $where .= " AND $column = :$name";
                $params[$name] = (int)$filters[$name];
            }
        }
        foreach (['status' => 'f.status', 'checktype' => 'f.checktype', 'severity' => 'f.severity'] as $name => $column) {
            if (!empty($filters[$name])) {
                $where .= " AND $column = :$name";
                $params[$name] = (string)$filters[$name];
            }
        }
        if (!empty($filters['minsize'])) {
            $where .= ' AND f.clustersize >= :minsize';
            $params['minsize'] = (int)$filters['minsize'];
        }
        if ($allowed !== null) {
            [$in, $gparams] = $DB->get_in_or_equal(array_map('intval', $allowed), SQL_PARAMS_NAMED, 'cg');
            $where .= " AND f.groupid $in";
            $params += $gparams;
        }
        // Not those of a round hidden from the teachers too that would tell what one list says.
        [$shown, $sparams] = \mod_contribution\local\review\itemised::where_shown((int)$contribution->id);
        return [$where . $shown, $params + $sparams];
    }

    /**
     * How many clusters match.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups, or null.
     * @param array $filters See where().
     * @return int
     */
    public static function count(stdClass $contribution, ?array $allowed, array $filters = []): int {
        global $DB;
        $where = self::where($contribution, $allowed, $filters);
        if (!$where) {
            return 0;
        }
        [$sql, $params] = $where;
        return (int)$DB->count_records_sql(
            "SELECT COUNT(DISTINCT f.clusterid)
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE $sql",
            $params
        );
    }

    /**
     * A page of clusters: their ids, worst severity, flags, rounds and size, in the order asked.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups, or null.
     * @param array $filters See where().
     * @param string $sort One of SORTS.
     * @param int $page From 0.
     * @param int $perpage Clusters per page, 0 for all.
     * @return stdClass[] {clusterid, severity (3 high, 2 warn, 1 info), flags, rounds, size, open}
     */
    public static function page(
        stdClass $contribution,
        ?array $allowed,
        array $filters,
        string $sort = 'severity',
        int $page = 0,
        int $perpage = self::PERPAGE
    ): array {
        global $DB;
        $where = self::where($contribution, $allowed, $filters);
        if (!$where) {
            return [];
        }
        [$sql, $params] = $where;
        $orders = [
            'severity' => 'sev DESC, csize DESC, f.clusterid',
            'size' => 'csize DESC, sev DESC, f.clusterid',
            'round' => 'firstround, sev DESC, f.clusterid',
        ];
        $order = $orders[$sort] ?? $orders['severity'];
        $rows = $DB->get_records_sql(
            "SELECT f.clusterid,
                    MAX(CASE f.severity WHEN 'high' THEN 3 WHEN 'warn' THEN 2 ELSE 1 END) AS sev,
                    COUNT(1) AS nflags, COUNT(DISTINCT f.roundid) AS nrounds, MAX(f.clustersize) AS csize,
                    SUM(CASE WHEN f.status = 'open' THEN 1 ELSE 0 END) AS nopen, MIN(r.sortorder) AS firstround
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE $sql
           GROUP BY f.clusterid
           ORDER BY $order",
            $params,
            $perpage ? $page * $perpage : 0,
            $perpage
        );
        return array_values(array_map(fn($row) => (object)['clusterid' => (int)$row->clusterid,
            'severity' => (int)$row->sev, 'flags' => (int)$row->nflags, 'rounds' => (int)$row->nrounds,
            'size' => (int)$row->csize, 'open' => (int)$row->nopen], $rows));
    }

    /**
     * The flags of some clusters the viewer sees with the filters, by cluster.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups, or null.
     * @param array $filters See where().
     * @param int[] $clusterids The clusters.
     * @return array clusterid => [flag id => flag]
     */
    public static function flags_of(stdClass $contribution, ?array $allowed, array $filters, array $clusterids): array {
        global $DB;
        $where = self::where($contribution, $allowed, $filters);
        if (!$where || !$clusterids) {
            return [];
        }
        [$sql, $params] = $where;
        [$in, $cparams] = $DB->get_in_or_equal(array_map('intval', $clusterids), SQL_PARAMS_NAMED, 'cl');
        $out = [];
        $rows = $DB->get_records_sql(
            "SELECT f.*
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE $sql AND f.clusterid $in
           ORDER BY r.sortorder, f.id",
            $params + $cparams
        );
        foreach ($rows as $row) {
            $out[(int)$row->clusterid][(int)$row->id] = $row;
        }
        return $out;
    }

    /**
     * The ids of every flag that matches the filters ("Select all that match the filter"), in SQL.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups, or null.
     * @param array $filters See where().
     * @return int[]
     */
    public static function matching_flags(stdClass $contribution, ?array $allowed, array $filters): array {
        global $DB;
        $where = self::where($contribution, $allowed, $filters);
        if (!$where) {
            return [];
        }
        [$sql, $params] = $where;
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT f.id FROM {contribution_flag} f JOIN {contribution_round} r ON r.id = f.roundid WHERE $sql ORDER BY f.id",
            $params
        ));
    }

    /**
     * The students a set of flags names.
     *
     * @param stdClass[] $flags The flags.
     * @return int[]
     */
    public static function members(array $flags): array {
        $out = [];
        foreach ($flags as $flag) {
            foreach (json_decode((string)$flag->subjects, true) ?: [] as $userid) {
                $out[(int)$userid] = (int)$userid;
            }
        }
        sort($out);
        return array_values($out);
    }

    /**
     * The evidence of a cluster in one round: who gave whom what against the consensus, among the members, from the
     * round's matrices (only the cards that rate a member).
     *
     * @param stdClass $round The round.
     * @param int[] $members The members.
     * @return array rater => [person => residual (agreement:card(): the rater's score less the others' view, in equal
     *     shares, steps or places)]
     */
    public static function heatmap(stdClass $round, array $members): array {
        global $DB;
        if (!$members) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED, 'm');
        $cards = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT rateegroupid FROM {contribution_allocation} WHERE roundid = :roundid AND rateeid $in",
            $params + ['roundid' => $round->id]
        ));
        $wanted = array_flip($members);
        $out = [];
        $kind = agreement::kind($round);
        $steps = agreement::steps($round);
        $flat = agreement::flat_threshold($round);
        foreach (runner::matrices($round, $cards) as $team) {
            // The residuals of the card's analysis: each rater against the others' view, in the method's own unit.
            foreach (check\favour::residuals($team, $kind, $steps, $flat) as $raterid => $residuals) {
                if (!isset($wanted[$raterid])) {
                    continue;
                }
                foreach ($residuals as $rateeid => $residual) {
                    if (isset($wanted[$rateeid])) {
                        $out[$raterid][$rateeid] = round($residual, 2);
                    }
                }
            }
        }
        return $out;
    }
}
