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
use mod_contribution\local\calculation\scores;
use mod_contribution\local\participation\dates;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\activity_lock;
use stdClass;

/**
 * Runs the integrity checks of a finished round (task run_integrity_checks, queued when a round closes and when a late
 * submission changes a finished round) and keeps their flags.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class runner {
    /** @var string A flag waiting for a teacher. */
    const OPEN = 'open';
    /** @var string A flag a teacher dismissed, with a note. */
    const DISMISSED = 'dismissed';
    /** @var string A flag a teacher acted on: a rater's ratings left out, or proposed to be. */
    const ACTIONED = 'actioned';
    /** @var string An open flag a teacher had written about (a message) that a later run no longer found. */
    const CLEARED = 'cleared';
    /** @var string[] The states of a finding a teacher decided: it is not raised again. */
    const DECIDED = [self::DISMISSED, self::ACTIONED];
    /** @var string[] Every state, in the order the flags page offers them. */
    const STATES = [self::OPEN, self::DISMISSED, self::ACTIONED, self::CLEARED];

    /** @var int About how many pairs one batch of cards holds in memory. */
    const BATCHPAIRS = 20000;

    /**
     * Runs the checks the site uses on a finished round.
     *
     * @param stdClass $round The round.
     * @param int|null $now The time.
     * @return stdClass {flags (how many open flags the run leaves), checks (the names run), skipped (true when the
     *     round was no longer finished, or gone, when the flags were to be kept), until (when the round hides its raters
     *     from the teachers too and somebody can still submit: until when, and nothing was checked; else 0), created (the
     *     flags written new), notices (how many teachers were told of them)}
     */
    public static function run(stdClass $round, ?int $now = null): stdClass {
        global $DB;
        $names = checks::enabled_names();
        $out = (object)['flags' => 0, 'checks' => $names, 'skipped' => false, 'until' => 0, 'created' => [], 'notices' => 0];
        if (!engine::finished($round)) {
            return $out;
        }
        $out->until = itemised::guards($round) ? itemised::open_until($round, $now) : 0;
        if ($out->until) {
            return $out;
        }
        $found = $names ? self::find($round, $names) : [];
        if (itemised::guards($round)) {
            $found = card_findings::merge(array_diff_key($found, itemised::flags_waiting($round, $found)));
        }
        $contribution = $DB->get_record('contribution', ['id' => $round->contributionid]);
        if (!$contribution) {
            $out->skipped = true;
            return $out;
        }
        $out->flags = activity_lock::run($contribution, function () use ($round, $found, $now, $out): int {
            global $DB;
            $current = $DB->get_record('contribution_round', ['id' => $round->id]);
            if (!$current || !engine::finished($current)) {
                $out->skipped = true;
                return 0;
            }
            return self::store($current, $found, $now ?? time(), $out);
        }, engine::LOCKWAIT);
        // The teachers who look at the flags hear of new ones once, outside the lock (flags_ready).
        if ($out->created) {
            $out->notices = flags_notice::send($contribution, $round, $out->created);
        }
        return $out;
    }

    /**
     * The findings of the checks on a round, card batch by card batch.
     *
     * @param stdClass $round The round.
     * @param string[] $names The checks.
     * @return stdClass[] The flags found.
     */
    protected static function find(stdClass $round, array $names): array {
        $checks = [];
        foreach ($names as $name) {
            $class = __NAMESPACE__ . '\\check\\' . $name;
            $checks[$name] = new $class();
        }
        $setup = engine::round_setup($round);
        $ratergroups = dates::groups_of($round);
        $found = [];
        $counted = [];
        foreach (self::batches(self::cards($round)) as $groups) {
            $teams = self::matrices($round, $groups, $ratergroups, $setup);
            foreach ($teams as $team) {
                foreach ($team->raters() as $raterid) {
                    $counted[$raterid] = true;
                }
            }
            foreach ($checks as $check) {
                if (!$check->per_team_of_raters()) {
                    array_push($found, ...$check->run($round, $teams));
                }
            }
            unset($teams);
        }
        $byraters = array_filter($checks, fn($check) => $check->per_team_of_raters());
        if ($byraters) {
            $teams = self::rater_teams($round, $counted, $ratergroups);
            foreach ($byraters as $check) {
                array_push($found, ...$check->run($round, $teams));
            }
        }
        // Checks that compare across the round or across rounds, once everything else is found.
        foreach ($checks as $check) {
            array_push($found, ...$check->after($round, $found));
        }
        return $found;
    }

    /**
     * The round's cards: the teams rated, with how many pairs each holds, in one query.
     *
     * @param stdClass $round The round.
     * @return int[] group id => pairs.
     */
    public static function cards(stdClass $round): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT rateegroupid, COUNT(1) AS pairs
               FROM {contribution_allocation}
              WHERE roundid = :roundid
           GROUP BY rateegroupid
           ORDER BY rateegroupid",
            ['roundid' => $round->id]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row->rateegroupid] = (int)$row->pairs;
        }
        return $out;
    }

    /**
     * The cards in batches of about BATCHPAIRS pairs (a larger card alone).
     *
     * @param int[] $cards group id => pairs.
     * @param int $size Pairs per batch.
     * @return int[][] Group ids per batch.
     */
    public static function batches(array $cards, int $size = self::BATCHPAIRS): array {
        $out = [];
        $batch = [];
        $pairs = 0;
        foreach ($cards as $groupid => $count) {
            if ($batch && $pairs + $count > $size) {
                $out[] = $batch;
                $batch = [];
                $pairs = 0;
            }
            $batch[] = (int)$groupid;
            $pairs += $count;
        }
        if ($batch) {
            $out[] = $batch;
        }
        return $out;
    }

    /**
     * Matrices of some of the round's cards (all when no groups are given): the scores from one read as the calculation
     * makes it, the justifications from one more; only raters whose ratings count, about people still in the round.
     *
     * @param stdClass $round The round.
     * @param int[]|null $groups The teams rated, or null for every card of the round.
     * @param int[]|null $ratergroups rater => own team in the round, or null to read it from the snapshot.
     * @param stdClass|null $setup The round's setup (engine:round_setup()), or null to work it out.
     * @return team_matrix[] By group id.
     */
    public static function matrices(
        stdClass $round,
        ?array $groups = null,
        ?array $ratergroups = null,
        ?stdClass $setup = null
    ): array {
        global $DB;
        $groups = $groups ?? array_keys(self::cards($round));
        $teams = [];
        if (!$groups) {
            return $teams;
        }
        $setup = $setup ?? engine::round_setup($round);
        $ratergroups = $ratergroups ?? dates::groups_of($round);
        $results = scores::for_lists(
            $setup->round,
            $setup->type,
            $setup->method,
            $setup->config,
            $setup->criteria,
            $groups,
            scores::MISSING_LEAVEOUT
        );
        foreach ($results as $userid => $result) {
            $groupid = (int)$result->groupid;
            $teams[$groupid] = $teams[$groupid] ?? new team_matrix($groupid);
            if ($result->normscore !== null) {
                $teams[$groupid]->norms[(int)$userid] = (float)$result->normscore;
            }
            if ($result->rawscore !== null) {
                $teams[$groupid]->factors[(int)$userid] = (float)$result->rawscore;
            }
            foreach ($result->silent ?? [] as $raterid) {
                $teams[$groupid]->silent[(int)$raterid][(int)$userid] = true;
            }
            foreach ($result->byrater ?? [] as $raterid => $score) {
                if ($score !== null) {
                    $teams[$groupid]->scores[(int)$raterid][(int)$userid] = (float)$score;
                    $teams[$groupid]->levels[(int)$raterid][(int)$userid] = (float)($result->levels[$raterid] ?? $score);
                }
            }
        }
        unset($results);
        // Where raters are hidden from the teachers too the same lists give the same findings, whatever the order of
        // their rows: of two that stand out alike a check takes the first.
        foreach (itemised::guards($round) ? $teams : [] as $team) {
            $team->in_order();
        }
        foreach ($teams as $team) {
            foreach (array_merge($team->raters(), array_keys($team->silent)) as $raterid) {
                if (isset($ratergroups[$raterid])) {
                    $team->ratergroups[$raterid] = (int)$ratergroups[$raterid];
                }
            }
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $groups), SQL_PARAMS_NAMED);
        $rows = $DB->get_recordset_sql(
            "SELECT a.id, a.raterid, a.rateeid, a.rateegroupid, rt.justification
               FROM {contribution_allocation} a
               JOIN {contribution_submission} s ON s.roundid = a.roundid AND s.raterid = a.raterid
               JOIN {contribution_rating} rt ON rt.submissionid = s.id AND rt.allocationid = a.id AND rt.criterionid = 0
              WHERE a.roundid = :roundid AND a.rateegroupid $in",
            $params + ['roundid' => $round->id]
        );
        foreach ($rows as $row) {
            $team = $teams[(int)$row->rateegroupid] ?? null;
            $raterid = (int)$row->raterid;
            $rateeid = (int)$row->rateeid;
            // Only what the calculation counts: a rater whose ratings count, about someone still rated.
            if (!$team || $raterid === $rateeid || !isset($team->scores[$raterid][$rateeid])) {
                continue;
            }
            if (trim((string)$row->justification) !== '') {
                $team->texts[$raterid][$rateeid] = (string)$row->justification;
            }
        }
        $rows->close();
        ksort($teams);
        return $teams;
    }

    /**
     * The normalised scores of a round's people, card batch by card batch, keeping only the scores.
     *
     * @param stdClass $round The round.
     * @return float[] person => normalised score (0 to 1).
     */
    public static function norms(stdClass $round): array {
        $setup = engine::round_setup($round);
        $out = [];
        foreach (self::batches(self::cards($round)) as $groups) {
            $results = scores::for_lists(
                $setup->round,
                $setup->type,
                $setup->method,
                $setup->config,
                $setup->criteria,
                $groups,
                scores::MISSING_LEAVEOUT
            );
            foreach ($results as $userid => $result) {
                if ($result->normscore !== null) {
                    $out[(int)$userid] = (float)$result->normscore;
                }
            }
        }
        return $out;
    }

    /**
     * The teams of the raters, each with its members' submission times, every rater once (the timing check): the raters
     * whose ratings count, grouped by their own team in the round.
     *
     * @param stdClass $round The round.
     * @param bool[] $counted rater => true, the raters whose ratings count.
     * @param int[] $ratergroups rater => own team.
     * @return team_matrix[] By group id.
     */
    protected static function rater_teams(stdClass $round, array $counted, array $ratergroups): array {
        global $DB;
        $teams = [];
        if (!$counted) {
            return $teams;
        }
        $rows = $DB->get_recordset_select(
            'contribution_submission',
            'roundid = :roundid AND timesubmitted > 0',
            ['roundid' => $round->id],
            '',
            'id, raterid, timesubmitted'
        );
        foreach ($rows as $row) {
            $raterid = (int)$row->raterid;
            $teamid = (int)($ratergroups[$raterid] ?? 0);
            if (!isset($counted[$raterid]) || !$teamid) {
                continue;
            }
            $teams[$teamid] = $teams[$teamid] ?? new team_matrix($teamid);
            $teams[$teamid]->times[$raterid] = (int)$row->timesubmitted;
        }
        $rows->close();
        ksort($teams);
        return $teams;
    }

    /**
     * The key of a stored flag's finding: written with the flag (details "key"), or, for a flag stored before keys were
     * kept, its check, team and people.
     *
     * @param stdClass $row The flag (checktype, groupid, subjects, details).
     * @return string
     */
    public static function key_of(stdClass $row): string {
        $details = json_decode((string)$row->details, true) ?: [];
        if (!empty($details['key'])) {
            return (string)$details['key'];
        }
        $subjects = array_map('intval', json_decode((string)$row->subjects, true) ?: []);
        sort($subjects);
        return check_base::finding((string)$row->checktype, (int)$row->groupid, ['subjects' => $subjects]);
    }

    /**
     * Keeps a run's flags, under the activity's lock: each finding by its key.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $flags The flags found.
     * @param int $now The time.
     * @param stdClass|null $out The run's result: its "created" list gets the flags written new (for the notice
     *     flags_ready).
     * @return int How many open flags the run leaves.
     */
    protected static function store(stdClass $round, array $flags, int $now, ?stdClass $out = null): int {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        $context = null;
        $existing = [];
        $rows = $DB->get_records(
            'contribution_flag',
            ['roundid' => $round->id],
            'id',
            'id, checktype, severity, groupid, subjects, details, status, actions'
        );
        $hidden = itemised::guards($round);
        foreach ($rows as $row) {
            if ($hidden && card_findings::is_silent($row) && $row->status === self::OPEN) {
                // Notes nobody was shown have no state to keep: each run writes them anew.
                $DB->delete_records('contribution_flag', ['id' => $row->id]);
                continue;
            }
            // One flag for a team where raters are hidden from the teachers too, whenever it was stored.
            $key = $hidden ? card_findings::key($row->checktype, (int)$row->groupid, json_decode((string)$row->details, true) ?: [])
                : self::key_of($row);
            $existing[$key][] = $row;
        }
        if ($hidden) {
            // Of several stored before release 1.0.5 the one with a history is kept.
            foreach ($existing as $key => $mine) {
                usort($mine, fn($a, $b) => card_findings::is_untouched($a) <=> card_findings::is_untouched($b));
                $existing[$key] = $mine;
            }
        }
        $seen = [];
        $count = 0;
        foreach ($flags as $flag) {
            $key = (string)$flag->key;
            if (isset($seen[$key])) {
                continue;
            }
            $mine = $existing[$key] ?? [];
            if ($hidden) {
                $flag = card_findings::undecided($flag, $mine);
                $mine = array_values(array_filter($mine, fn($row) => !in_array($row->status, self::DECIDED, true)));
                if (!$flag) {
                    // Its open flags, if any, are of findings no longer there.
                    continue;
                }
            }
            $record = (object)['roundid' => $round->id, 'checktype' => $flag->checktype, 'severity' => $flag->severity,
                'subjects' => json_encode($flag->subjects), 'details' => json_encode($flag->details),
                'status' => self::OPEN, 'groupid' => (int)$flag->groupid];
            if ($hidden && card_findings::is_silent($record)) {
                // Notes of a round hidden from the teachers too: kept for the other rounds' checks, told to nobody.
                $DB->insert_record('contribution_flag', (object)((array)$record + ['timecreated' => $now]));
                continue;
            }
            $seen[$key] = true;
            if (array_filter($mine, fn($row) => in_array($row->status, self::DECIDED, true))) {
                continue;
            }
            if ($mine) {
                $record->id = (int)$mine[0]->id;
                $DB->update_record('contribution_flag', $record);
                // Others of the team, stored before release 1.0.5 and untouched: the one flag stands for them.
                $rest = $hidden ? array_filter(array_slice($mine, 1), [card_findings::class, 'is_untouched']) : [];
                $DB->delete_records_list('contribution_flag', 'id', array_column($rest, 'id'));
            } else {
                $record->timecreated = $now;
                $record->id = $DB->insert_record('contribution_flag', $record);
                // A new finding is logged; one found again is the same flag and logs nothing.
                $context = $context ?? \mod_contribution\local\round\round_manager::get_context(
                    $DB->get_record('contribution', ['id' => $round->contributionid], 'id, course', MUST_EXIST)
                );
                \mod_contribution\event\flag_created::create_from_flag($record, $context)->trigger();
                if ($out) {
                    $out->created[] = $record;
                }
            }
            $count++;
        }
        foreach ($existing as $key => $mine) {
            if (isset($seen[$key])) {
                continue;
            }
            foreach ($mine as $row) {
                if ($row->status !== self::OPEN) {
                    continue;
                }
                if (trim((string)$row->actions) === '' || trim((string)$row->actions) === '[]') {
                    $DB->delete_records('contribution_flag', ['id' => $row->id]);
                } else {
                    $DB->set_field('contribution_flag', 'status', self::CLEARED, ['id' => $row->id]);
                }
            }
        }
        // The clusters of linked students follow every change of the flags.
        clusters::rebuild((object)['id' => (int)$round->contributionid]);
        $transaction->allow_commit();
        return $count;
    }
}
