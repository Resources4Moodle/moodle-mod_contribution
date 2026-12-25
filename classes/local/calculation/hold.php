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

namespace mod_contribution\local\calculation;

use mod_contribution\local\activity_settings;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\checks;
use mod_contribution\local\integrity\flag_store;
use mod_contribution\local\integrity\runner;
use mod_contribution\local\refused;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use mod_contribution\task\run_integrity_checks;
use stdClass;

/**
 * The hold at release: "Hold a team's results while a high flag on level ratings is undecided", an activity setting,
 * off unless a teacher turns it on.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hold {
    /** @var string The check whose high flags hold a team: level ratings of a team, or of its lead. */
    const CHECK = 'flatshares';

    /**
     * Whether an activity holds flagged teams at release.
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    public static function on(stdClass $contribution): bool {
        return !empty($contribution->holdflagged);
    }

    /**
     * An activity's holds.
     *
     * @param int $contributionid The activity.
     * @return array roundid => [groupid => groupid]
     */
    public static function rows(int $contributionid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('contribution_hold', ['contributionid' => $contributionid], 'roundid, groupid') as $row) {
            $out[(int)$row->roundid][(int)$row->groupid] = (int)$row->groupid;
        }
        return $out;
    }

    /**
     * The undecided flags of some rounds: the teams they are on (the rule's point 1) and, for each, the teams the flags
     * are filed under, whose people gave the level lists: the same team unless other teams rated.
     *
     * @param int[] $roundids The rounds.
     * @return array roundid => [groupid => [the raters' groupid => the same]]
     */
    public static function undecided(array $roundids): array {
        global $DB;
        if (!$roundids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $roundids), SQL_PARAMS_NAMED);
        $rows = $DB->get_recordset_select(
            'contribution_flag',
            "roundid $in AND checktype = :type AND severity = :severity AND status = :open",
            $params + ['type' => self::CHECK, 'severity' => check_base::HIGH, 'open' => runner::OPEN],
            'roundid, groupid, id',
            'id, roundid, groupid, checktype, details'
        );
        $out = [];
        foreach ($rows as $row) {
            $team = flag_store::card($row);
            if ($team > 0) {
                $out[(int)$row->roundid][$team][(int)$row->groupid] = (int)$row->groupid;
            }
        }
        $rows->close();
        return $out;
    }

    /**
     * The teams with an undecided flag on them in some rounds.
     *
     * @param int[] $roundids The rounds.
     * @return array roundid => [groupid => groupid]
     */
    public static function flagged(array $roundids): array {
        return array_map(fn(array $teams) => array_combine(array_keys($teams), array_keys($teams)), self::undecided($roundids));
    }

    /**
     * Of the teams that wait for a decision, those with a flag that a teacher limited to some groups can decide: a flag
     * is decided by the teachers of the team it is filed under, which is another team when other teams rated.
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid The round they wait in.
     * @param int[] $teams The teams that wait, by id.
     * @param int[] $allowed The teacher's groups.
     * @return int[] groupid => groupid
     */
    public static function decidable(stdClass $contribution, int $roundid, array $teams, array $allowed): array {
        $out = [];
        $roundids = self::final($contribution) ? array_keys(self::rows((int)$contribution->id)) : [$roundid];
        foreach (self::undecided($roundids) as $flags) {
            foreach (array_intersect_key($flags, $teams) as $groupid => $raters) {
                if (array_intersect($raters, $allowed)) {
                    $out[$groupid] = $groupid;
                }
            }
        }
        return $out;
    }

    /**
     * Whether all of an activity's results come out together.
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    protected static function final(stdClass $contribution): bool {
        return $contribution->releasemode === activity_settings::RELEASE_FINAL;
    }

    /**
     * Who is held, and in which rounds: the people of the round's snapshot in a held team, and people of the team now
     * who are in no team of the round.
     *
     * @param stdClass $contribution The activity.
     * @return array userid => [roundid => true]; empty when nothing is held.
     */
    public static function people(stdClass $contribution): array {
        global $DB;
        $holds = self::rows((int)$contribution->id);
        if (!$holds) {
            return [];
        }
        $rounds = array_filter(round_manager::get_rounds((int)$contribution->id), [engine::class, 'finished']);
        $now = engine::people($contribution, $rounds, round_manager::get_context($contribution));
        [$in, $params] = $DB->get_in_or_equal(array_keys($holds), SQL_PARAMS_NAMED);
        $members = [];
        $rows = $DB->get_recordset_select('contribution_snapshot', "roundid $in", $params, '', 'id, roundid, userid, groupid');
        foreach ($rows as $row) {
            $members[(int)$row->roundid][(int)$row->userid][(int)$row->groupid] = (int)$row->groupid;
        }
        $rows->close();
        $out = [];
        foreach ($holds as $roundid => $groups) {
            $mine = $members[$roundid] ?? [];
            foreach (array_diff_key($now, $mine) as $userid => $groupid) {
                $mine[(int)$userid] = [(int)$groupid => (int)$groupid];
            }
            foreach ($mine as $userid => $teams) {
                foreach (array_intersect_key($teams, $groups) as $groupid) {
                    $out[$userid][$roundid] = true;
                    if (self::final($contribution)) {
                        // Released together, held together: every round the team is held in.
                        foreach ($holds as $other => $held) {
                            $out[$userid] += isset($held[$groupid]) ? [$other => true] : [];
                        }
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The rounds a person is held in.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return array roundid => true
     */
    public static function of(stdClass $contribution, int $userid): array {
        return self::people($contribution)[$userid] ?? [];
    }

    /**
     * An activity's rounds as they stand for someone held in some of them: those count as still closed.
     *
     * @param stdClass[] $rounds The rounds, by id.
     * @param array $held roundid => true
     * @return stdClass[] The rounds, the held ones copies.
     */
    public static function as_closed(array $rounds, array $held): array {
        foreach (array_intersect_key($rounds, $held) as $id => $round) {
            $rounds[$id] = clone $round;
            $rounds[$id]->status = lifecycle::CLOSED;
        }
        return $rounds;
    }

    /**
     * Runs the checks of some rounds whose checks still wait for their task, so that a release decides on what they
     * find: the task is queued when a round closes, and a teacher may release at once.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The rounds to be released.
     * @return void
     */
    public static function refresh_checks(stdClass $contribution, array $rounds): void {
        if (!self::on($contribution) || !checks::enabled(self::CHECK)) {
            return;
        }
        $waiting = [];
        foreach (\core\task\manager::get_adhoc_tasks(run_integrity_checks::class) as $task) {
            $waiting[(int)($task->get_custom_data()->roundid ?? 0)] = true;
        }
        foreach ($rounds as $round) {
            if (isset($waiting[(int)$round->id])) {
                runner::run($round);
            }
        }
    }

    /**
     * Of some rounds to be released, those whose checks wait because the round hides its raters from the teachers too
     * and somebody can still submit in it: a team these checks would flag is not held (the rule's point 6).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The rounds to be released, finished.
     * @return stdClass[]
     */
    public static function unchecked(stdClass $contribution, array $rounds): array {
        $on = self::on($contribution) && checks::enabled(self::CHECK);
        return $on ? array_filter($rounds, [itemised::class, 'is_open']) : [];
    }

    /**
     * The teams a release of some rounds would hold now, round by round (the rule's point 2).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The rounds released together.
     * @param array $freed Holds the same release removes: roundid => [groupid => groupid].
     * @return array roundid => [groupid => groupid]
     */
    public static function would_hold(stdClass $contribution, array $rounds, array $freed = []): array {
        $ids = array_map(fn($round) => (int)$round->id, array_values($rounds));
        $flagged = self::on($contribution) ? self::flagged($ids) : [];
        if (!self::final($contribution)) {
            return $flagged;
        }
        $teams = [];
        foreach (self::rows((int)$contribution->id) as $roundid => $groups) {
            $teams += array_diff_key($groups, $freed[$roundid] ?? []);
        }
        foreach ($flagged as $groups) {
            $teams += $groups;
        }
        ksort($teams);
        return $teams ? array_fill_keys($ids, $teams) : [];
    }

    /**
     * The holds that are ready: the next Release may free their teams (the rule's point 4).
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid Only this round's (results released round by round), or 0 for all.
     * @return array roundid => [groupid => groupid]
     */
    public static function ready(stdClass $contribution, int $roundid = 0): array {
        $rows = self::rows((int)$contribution->id);
        if ($roundid) {
            $rows = array_intersect_key($rows, [$roundid => true]);
        }
        if (!$rows || !self::on($contribution)) {
            return $rows;
        }
        $flagged = self::flagged(array_keys($rows));
        $still = [];
        foreach ($rows as $id => $groups) {
            $still += array_intersect_key($groups, $flagged[$id] ?? []);
        }
        $out = [];
        foreach ($rows as $id => $groups) {
            $free = array_diff_key($groups, self::final($contribution) ? $still : ($flagged[$id] ?? []));
            if ($free) {
                $out[$id] = $free;
            }
        }
        return $out;
    }

    /**
     * The holds of an activity in two parts: those that wait for a decision and those that are ready.
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid Only this round's, or 0 for all.
     * @return stdClass {waiting: [groupid => groupid], ready: [groupid => groupid]}
     */
    public static function teams(stdClass $contribution, int $roundid = 0): stdClass {
        $out = (object)['waiting' => [], 'ready' => []];
        $ready = self::ready($contribution, $roundid);
        foreach (self::rows((int)$contribution->id) as $id => $groups) {
            if ($roundid && $id !== $roundid) {
                continue;
            }
            $out->ready += $ready[$id] ?? [];
            $out->waiting += array_diff_key($groups, $ready[$id] ?? []);
        }
        $out->ready = array_diff_key($out->ready, $out->waiting);
        return $out;
    }

    /**
     * Writes the holds of a release; inside the activity's lock.
     *
     * @param stdClass $contribution The activity.
     * @param array $holds What would_hold() gave: roundid => [groupid => groupid].
     * @param int $now The time.
     * @return void
     */
    public static function place(stdClass $contribution, array $holds, int $now): void {
        global $DB;
        $rows = [];
        foreach ($holds as $roundid => $groups) {
            foreach ($groups as $groupid) {
                $rows[] = (object)['contributionid' => $contribution->id, 'roundid' => $roundid, 'groupid' => $groupid,
                    'timecreated' => $now];
            }
        }
        if ($rows) {
            $DB->insert_records('contribution_hold', $rows);
        }
        \mod_contribution\local\status::reset_cache();
    }

    /**
     * Removes some holds; inside the activity's lock.
     *
     * @param array $holds roundid => [groupid => groupid]
     * @return void
     */
    public static function free(array $holds): void {
        global $DB;
        foreach ($holds as $roundid => $groups) {
            [$in, $params] = $DB->get_in_or_equal(array_values($groups), SQL_PARAMS_NAMED);
            $DB->delete_records_select('contribution_hold', "roundid = :roundid AND groupid $in", $params
                + ['roundid' => $roundid]);
        }
        \mod_contribution\local\status::reset_cache();
    }

    /**
     * Removes every hold of some rounds: their release is withdrawn, or they are deleted.
     *
     * @param int[] $roundids The rounds.
     * @return void
     */
    public static function clear(array $roundids): void {
        global $DB;
        $DB->delete_records_list('contribution_hold', 'roundid', $roundids);
        \mod_contribution\local\status::reset_cache();
    }

    /**
     * Whether what is stored breaks the rule: a result released to someone of a held team, or a hold on a round that is
     * not released.
     *
     * @param int $contributionid The activity.
     * @return bool
     */
    public static function clash(int $contributionid): bool {
        global $DB;
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {contribution_hold} h
               JOIN {contribution_round} r ON r.id = h.roundid
              WHERE h.contributionid = :c AND r.status <> :released",
            ['c' => $contributionid, 'released' => lifecycle::RELEASED]
        ) || $DB->record_exists_sql(
            "SELECT 1
               FROM {contribution_hold} h
               JOIN {contribution_snapshot} s ON s.roundid = h.roundid AND s.groupid = h.groupid
               JOIN {contribution_result} r ON r.roundid = s.roundid AND r.userid = s.userid AND r.criterionid = 0
              WHERE h.contributionid = :c AND r.state <> :calculated",
            ['c' => $contributionid, 'calculated' => result_store::CALCULATED]
        );
    }

    /**
     * Makes a release of an activity with holds all or nothing: when what it stored breaks the rule, or it fails,
     * nothing of it stays and the teacher reads why.
     *
     * @param int $contributionid The activity.
     * @param callable $write What stores the release.
     * @return mixed What it returns.
     * @throws refused err_hold_clash
     */
    public static function checked(int $contributionid, callable $write) {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        try {
            $out = $write();
            if (self::clash($contributionid)) {
                throw new refused('err_hold_clash');
            }
            $transaction->allow_commit();
            return $out;
        } catch (\Throwable $e) {
            \mod_contribution\local\status::reset_cache();
            $transaction->rollback($e);
        }
    }

    /**
     * The names of some teams, for a teacher.
     *
     * @param int[] $groupids The teams.
     * @param \context $context The context to format them in.
     * @return string[] groupid => name, by name.
     */
    public static function names(array $groupids, \context $context): array {
        global $DB;
        $names = [];
        foreach ($DB->get_records_list('groups', 'id', $groupids, '', 'id, name') as $group) {
            $names[(int)$group->id] = format_string($group->name, true, ['context' => $context]);
        }
        \core_collator::asort($names);
        return $names;
    }

    /**
     * The names of teams that wait for a decision, each with the teams that gave the level lists where those are
     * others, so that the teacher finds the flag: it is filed under the raters' team.
     *
     * @param int[] $groupids The teams.
     * @param int[] $roundids The rounds whose undecided flags are looked at.
     * @param \context $context The context to format them in.
     * @return string[] groupid => name, by name.
     */
    public static function waiting_names(array $groupids, array $roundids, \context $context): array {
        $by = [];
        foreach (self::undecided($roundids) as $flags) {
            foreach (array_intersect_key($flags, array_flip($groupids)) as $groupid => $raters) {
                $by[$groupid] = ($by[$groupid] ?? []) + array_diff_key($raters, [$groupid => 0]);
            }
        }
        $names = self::names($groupids, $context);
        foreach (array_filter(array_intersect_key($by, $names)) as $groupid => $raters) {
            $names[$groupid] = get_string('held_team_by', 'mod_contribution', (object)['team' => $names[$groupid],
                'raters' => implode(', ', self::names($raters, $context))]);
        }
        return $names;
    }
}
