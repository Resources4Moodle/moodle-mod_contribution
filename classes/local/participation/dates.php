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

use mod_contribution\local\calculation\engine;
use mod_contribution\local\round\lifecycle;
use stdClass;

/**
 * A person's own dates in a round (Section 9.1 as SPEC 22 changed it): the round's opening, due date and cut-off, each
 * replaced by the person's overrides (date_overrides::effective(): their own override first, then the most lenient of
 * their teams'), earlier or later; then an approved extension or request for more time on top, as 1.0.2 read it; and
 * whether an approved excusal excuses them.
 *
 * The approved rows of contribution_excusal (extensions and excusals) keep 1.0.2's rule (DECISIONS R103-22): of the
 * approved rows that name the person, the one decided last decides; when none names the person, the latest approved one
 * of their teams. An excusal excuses; an extension gives "at least" dates: the due date is the later of the one the
 * overrides give and the extension's, the cut-off likewise, so an extension never makes a date earlier and follows the
 * round when the round moves later. With no override this is 1.0.2's reading exactly, so the upgrade changes no date and
 * no status (F-3). An excusal and an override are independent (R103-05). The cut-off is never before the due date. A
 * person's team is their team in the round's snapshot once the round has opened, or their team in its grouping before.
 *
 * A person whose own cut-off is later than the round's keeps rating after the round itself has closed, until their
 * own cut-off (Section 6.2: "closed: at timecutoff, or per user, at their extended cut-off"); a person whose own
 * opening has not come cannot rate yet (SPEC 22.3).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dates {
    /**
     * The dates of everyone an override or an approved excusal of a round concerns (directly or through their team),
     * and the round's own dates for anyone else (the entry with key 0).
     *
     * @param stdClass $round The round.
     * @param array|null $groupof userid => groupid (or groupid[]), for the people whose team decides (from the snapshot,
     *     or the round's grouping, when null).
     * @return stdClass[] userid => {open, due, cutoff, extended, overridden, excused, excusalid, source, overrideid, subnet,
     *     subnetoverridden}; key 0 holds the round's dates.
     */
    public static function for_round(stdClass $round, ?array $groupof = null): array {
        global $DB;
        $plain = self::plain($round);
        $out = [0 => $plain];
        $excusals = $DB->get_records(
            'contribution_excusal',
            ['roundid' => $round->id, 'status' => excusals::APPROVED],
            'timedecided ASC, id ASC'
        );
        $overrides = date_overrides::for_round($round);
        if (!$excusals && !$overrides) {
            return $out;
        }
        [$byuser, $bygroup] = self::excusals_by_target($excusals);
        $people = array_fill_keys(array_keys($byuser), true);
        $teamoverrides = [];
        foreach ($overrides as $row) {
            if ((int)$row->userid) {
                $people[(int)$row->userid] = true;
            } else {
                $teamoverrides[(int)$row->groupid] = true;
            }
        }
        $teams = [];
        if ($bygroup || $teamoverrides) {
            // Every team of each person, as for_user() reads them (G-6): a student in two teams has the most lenient of
            // their teams' overrides here as there. The teams the caller names are added to theirs.
            $teams = self::teams_by_user($round);
            foreach ($groupof ?? [] as $userid => $groupids) {
                $teams[(int)$userid] = array_values(array_unique(array_merge(
                    $teams[(int)$userid] ?? [],
                    array_filter(array_map('intval', (array)$groupids))
                )));
            }
            foreach ($teams as $userid => $groupids) {
                foreach ($groupids as $groupid) {
                    if (isset($bygroup[(int)$groupid]) || isset($teamoverrides[(int)$groupid])) {
                        $people[(int)$userid] = true;
                    }
                }
            }
        }
        foreach (array_keys($people) as $userid) {
            $out[$userid] = self::compute($round, $plain, $userid, $teams[$userid] ?? [], $byuser, $bygroup, $overrides);
        }
        return $out;
    }

    /**
     * Every team of everyone in a round, read at once: their teams in its snapshot once it opened, else their groups in
     * its grouping (as groups_for() reads one person's).
     *
     * @param stdClass $round The round.
     * @return int[][] userid => groupids
     */
    public static function teams_by_user(stdClass $round): array {
        global $DB;
        if (lifecycle::is_locked($round)) {
            $rows = $DB->get_records_select(
                'contribution_snapshot',
                'roundid = ? AND groupid > 0',
                [$round->id],
                'id',
                'id, userid, groupid'
            );
        } else {
            $contribution = $DB->get_record('contribution', ['id' => $round->contributionid], 'id, teamgrouping', MUST_EXIST);
            $groupingid = (int)($round->groupingid ?: $contribution->teamgrouping);
            if (!$groupingid) {
                return [];
            }
            $rows = $DB->get_records_sql(
                "SELECT gm.id, gm.userid, gm.groupid
                   FROM {groups_members} gm
                   JOIN {groupings_groups} gg ON gg.groupid = gm.groupid
                  WHERE gg.groupingid = :groupingid
               ORDER BY gm.id",
                ['groupingid' => $groupingid]
            );
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row->userid][(int)$row->groupid] = (int)$row->groupid;
        }
        return array_map('array_values', $out);
    }

    /**
     * One person's dates in a round.
     *
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @param int|null $groupid Their team, when known.
     * @return stdClass {open, due, cutoff, extended, overridden, excused, excusalid, source, overrideid, subnet,
     *     subnetoverridden}
     */
    public static function for_user(stdClass $round, int $userid, ?int $groupid = null): stdClass {
        global $DB;
        $plain = self::plain($round);
        $excusals = $DB->get_records_select(
            'contribution_excusal',
            'roundid = :roundid AND status = :status AND (userid = :userid OR groupid > 0)',
            ['roundid' => $round->id, 'status' => excusals::APPROVED, 'userid' => $userid],
            'timedecided ASC, id ASC'
        );
        $overrides = date_overrides::for_round($round);
        if (!$excusals && !$overrides) {
            return $plain;
        }
        [$byuser, $bygroup] = self::excusals_by_target($excusals);
        $needteams = $bygroup || array_filter($overrides, fn($row) => (int)$row->groupid > 0);
        $groupids = [];
        if ($needteams) {
            // Every team of the person, as for_round() reads them (G-6); the team the caller names counts too.
            $groupids = array_values(array_unique(array_merge(self::groups_for($round, $userid), $groupid ? [$groupid] : [])));
        }
        return self::compute($round, $plain, $userid, $groupids, $byuser, $bygroup, $overrides);
    }

    /**
     * One person's dates if a row of contribution_excusal naming them decided (the one decided last): an approval
     * worked out before it is written (excusals::decide(), F-1).
     *
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @param stdClass $row The row (kind, newdue, newcutoff, userid).
     * @return stdClass As for_user().
     */
    public static function with_decision(stdClass $round, int $userid, stdClass $row): stdClass {
        $overrides = date_overrides::for_round($round);
        $groupids = array_filter($overrides, fn($o) => (int)$o->groupid > 0) ? self::groups_for($round, $userid) : [];
        return self::compute($round, self::plain($round), $userid, $groupids, [$userid => $row], [], $overrides);
    }

    /**
     * The dates of someone in the array for_round() gives.
     *
     * @param stdClass[] $dates As for_round() gives them.
     * @param int $userid The person.
     * @return stdClass
     */
    public static function pick(array $dates, int $userid): stdClass {
        return $dates[$userid] ?? $dates[0];
    }

    /**
     * The latest cut-off anyone has in a round: the round's, or a later one of an override.
     *
     * @param stdClass $round The round.
     * @return int
     */
    public static function latest_cutoff(stdClass $round): int {
        $latest = (int)$round->timecutoff;
        foreach (self::for_round($round) as $dates) {
            $latest = max($latest, (int)$dates->cutoff);
        }
        return $latest;
    }

    /**
     * Whether someone may rate in a round now: their own opening has come, it is not past their own cut-off, and the
     * round is open, or it has finished and their own cut-off is later than the round's (an override or an extension;
     * a finished round's dates cannot move any more, F-2).
     *
     * @param stdClass $round The round.
     * @param stdClass $dates The person's dates.
     * @param int|null $now The time.
     * @return bool
     */
    public static function rating_open(stdClass $round, stdClass $dates, ?int $now = null): bool {
        $now = $now ?? time();
        if (empty($round->enabled) || $now > (int)$dates->cutoff) {
            // A disabled round takes no ratings (audit item #17); a person's own cut-off decides (DECISIONS M5.1-13).
            return false;
        }
        if ($now < (int)($dates->open ?? 0)) {
            // The person's own opening has not come (SPEC 22.3 (a)): the round opened earlier for someone else.
            return false;
        }
        if ($round->status === lifecycle::OPEN) {
            return true;
        }
        return engine::finished($round) && $dates->extended;
    }

    /**
     * Whether a person's own opening is still to come in a round that has opened (SPEC 22.3 (a)): "Opens for you on
     * ...". Whatever the round's own state since it opened: an own opening after the round's own cut-off comes when the
     * round has closed for the others (F-7).
     *
     * @param stdClass $round The round.
     * @param stdClass $dates The person's dates.
     * @param int|null $now The time.
     * @return bool
     */
    public static function opens_later(stdClass $round, stdClass $dates, ?int $now = null): bool {
        $now = $now ?? time();
        return !empty($round->enabled) && ($round->status === lifecycle::OPEN || engine::finished($round))
            && $now < (int)($dates->open ?? 0) && $now <= (int)$dates->cutoff;
    }

    /**
     * The round's own dates, as a person without an override or excusal has them. The opening is the round's opening
     * date when it opens on a date (every opened round does: opening it on another trigger sets the date), else 0. The
     * network address is the round's (SPEC 22.9; '' for none).
     *
     * @param stdClass $round The round.
     * @return stdClass
     */
    public static function plain(stdClass $round): stdClass {
        return (object)['open' => ($round->opentrigger ?? 'date') === 'date' ? (int)$round->timeopen : 0,
            'due' => (int)$round->timedue, 'cutoff' => max((int)$round->timecutoff, (int)$round->timedue),
            'extended' => false, 'overridden' => false, 'granted' => false, 'excused' => false, 'excusalid' => 0,
            'source' => null, 'overrideid' => 0, 'subnet' => network::normalise((string)($round->subnet ?? '')),
            'subnetoverridden' => false];
    }

    /**
     * The approved excusals of a round by the person and by the team they name: the one decided last wins.
     *
     * @param stdClass[] $rows The excusals, oldest decision first.
     * @return array [userid => row, groupid => row]
     */
    protected static function excusals_by_target(array $rows): array {
        $byuser = [];
        $bygroup = [];
        foreach ($rows as $row) {
            if (!empty($row->userid)) {
                $byuser[(int)$row->userid] = $row;
            } else if (!empty($row->groupid)) {
                $bygroup[(int)$row->groupid] = $row;
            }
        }
        return [$byuser, $bygroup];
    }

    /**
     * The approved row of contribution_excusal that decides for a person in a round (1.0.2's rule, DECISIONS R103-22):
     * of those that name the person, the one decided last; when none names them, the one decided last of their teams.
     *
     * @param int $userid The person.
     * @param int[] $groupids Their teams in the round.
     * @param stdClass[] $byuser Approved rows by the person they name (the latest).
     * @param stdClass[] $bygroup Approved rows by the team they name (the latest).
     * @return stdClass|null
     */
    protected static function deciding(int $userid, array $groupids, array $byuser, array $bygroup): ?stdClass {
        $row = $byuser[$userid] ?? null;
        if ($row) {
            return $row;
        }
        foreach ($groupids as $groupid) {
            $candidate = $bygroup[(int)$groupid] ?? null;
            $later = $candidate && (!$row
                || [(int)$candidate->timedecided, (int)$candidate->id] > [(int)$row->timedecided, (int)$row->id]);
            if ($later) {
                $row = $candidate;
            }
        }
        return $row;
    }

    /**
     * One person's dates: their overrides' dates in place of the round's, then the approved extension or request for
     * more time that decides for them on top ("at least"), or the excusal that excuses them.
     *
     * @param stdClass $round The round.
     * @param stdClass $plain The round's dates (plain()).
     * @param int $userid The person.
     * @param int[] $groupids Their teams in the round.
     * @param stdClass[] $byuser Approved rows of contribution_excusal by the person they name.
     * @param stdClass[] $bygroup Approved rows of contribution_excusal by the team they name.
     * @param stdClass[] $overrides The round's overrides.
     * @return stdClass
     */
    protected static function compute(
        stdClass $round,
        stdClass $plain,
        int $userid,
        array $groupids,
        array $byuser,
        array $bygroup,
        array $overrides
    ): stdClass {
        $out = clone $plain;
        if ($overrides) {
            $eff = date_overrides::effective($overrides, $userid, $groupids);
            // The network address (SPEC 22.9 (b)): their own override, else their teams' (none beats a list, lists joined).
            [$out->subnet, $subnetsource] = network::effective((string)($round->subnet ?? ''), $eff->mine, $eff->teams);
            if ($subnetsource !== null) {
                $out->overrideid = $eff->mine && $subnetsource === 'user' ? (int)$eff->mine->id : $out->overrideid;
                $out->subnetoverridden = true;
            }
            if ($eff->timeopen !== null || $eff->timedue !== null || $eff->timecutoff !== null) {
                $out->open = $eff->timeopen ?? $plain->open;
                $out->due = $eff->timedue ?? $plain->due;
                $out->cutoff = max($eff->timecutoff ?? (int)$round->timecutoff, $out->due);
                $out->overridden = true;
                $out->overrideid = $eff->userid ?: $eff->groupid;
                $out->source = $eff->own ? 'user' : 'group';
            }
        }
        $row = self::deciding($userid, $groupids, $byuser, $bygroup);
        if ($row) {
            $out->excusalid = (int)$row->id;
            if ($row->kind === excusals::EXCUSED) {
                $out->excused = true;
                $out->source = $out->source ?? (!empty($row->userid) ? 'user' : 'group');
            } else {
                // An extension or an approved request for more time: "at least" its dates (R103-22).
                $due = max($out->due, (int)($row->newdue ?? 0));
                $cutoff = max($out->cutoff, (int)($row->newcutoff ?? 0), $due);
                $out->granted = $due > $out->due || $cutoff > $out->cutoff;
                $out->due = $due;
                $out->cutoff = $cutoff;
                if ($out->granted || !$out->overridden) {
                    $out->source = !empty($row->userid) ? 'user' : 'group';
                }
            }
        }
        $out->extended = $out->due > $plain->due || $out->cutoff > $plain->cutoff;
        return $out;
    }

    /**
     * Everyone's team in a round: in its snapshot once it opened, else in its grouping now.
     *
     * @param stdClass $round The round.
     * @return int[] userid => groupid
     */
    public static function groups_of(stdClass $round): array {
        global $DB;
        if (lifecycle::is_locked($round)) {
            $out = [];
            foreach ($DB->get_records('contribution_snapshot', ['roundid' => $round->id], 'id', 'id, userid, groupid') as $row) {
                if ((int)$row->groupid) {
                    $out[(int)$row->userid] = (int)$row->groupid;
                }
            }
            return $out;
        }
        // Each person's first team in the grouping, as group_of() gives it; a person in two teams is read once (G-6).
        return array_map(fn(array $groupids) => (int)min($groupids), array_filter(self::teams_by_user($round)));
    }

    /**
     * A person's team in a round: in its snapshot once it opened, else their first team in its grouping.
     *
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @return int|null
     */
    public static function group_of(stdClass $round, int $userid): ?int {
        global $DB;
        if (lifecycle::is_locked($round)) {
            $groupid = $DB->get_field_select(
                'contribution_snapshot',
                'MAX(groupid)',
                'roundid = ? AND userid = ?',
                [$round->id, $userid]
            );
            return $groupid ? (int)$groupid : null;
        }
        $contribution = $DB->get_record('contribution', ['id' => $round->contributionid], 'id, course, teamgrouping', MUST_EXIST);
        $groupingid = (int)($round->groupingid ?: $contribution->teamgrouping);
        if (!$groupingid) {
            return null;
        }
        $groups = groups_get_user_groups((int)$contribution->course, $userid)[$groupingid] ?? [];
        return $groups ? (int)min($groups) : null;
    }

    /**
     * Every team of a person in a round, for the overrides of their teams (SPEC 22.1: the most lenient of the team
     * overrides that apply): their teams in its snapshot once it opened, else their groups in its grouping.
     *
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @return int[]
     */
    public static function groups_for(stdClass $round, int $userid): array {
        global $DB;
        if (lifecycle::is_locked($round)) {
            return array_values(array_unique(array_filter(array_map('intval', $DB->get_fieldset_select(
                'contribution_snapshot',
                'groupid',
                'roundid = ? AND userid = ?',
                [$round->id, $userid]
            )))));
        }
        $contribution = $DB->get_record('contribution', ['id' => $round->contributionid], 'id, course, teamgrouping', MUST_EXIST);
        $groupingid = (int)($round->groupingid ?: $contribution->teamgrouping);
        if (!$groupingid) {
            return [];
        }
        return array_values(array_map('intval', groups_get_user_groups((int)$contribution->course, $userid)[$groupingid] ?? []));
    }
}
