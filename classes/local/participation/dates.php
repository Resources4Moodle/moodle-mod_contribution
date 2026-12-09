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
 * A person's own dates in a round (Section 9.1): the round's due date and cut-off, replaced by the
 * latest approved extension for the person, or else for their team; and whether they are excused.
 *
 * "The latest approved one decides": of the approved excusals that name the person, the one decided
 * last (an extension gives new dates, an excusal excuses them); when none names the person, the latest
 * approved one of their team. An extension never makes a date earlier than the round's, and the cut-off
 * is never before the due date. A person's team is their team in the round's snapshot once the round
 * has opened, or their team in the round's grouping before.
 *
 * A person with an extension keeps rating after the round itself has closed, until their own cut-off
 * (Section 6.2: "closed: at timecutoff, or per user, at their extended cut-off").
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dates {
    /**
     * The dates of everyone named, directly or through their team, by an approved excusal of a round,
     * and the round's own dates for anyone else (the entry with key 0).
     *
     * @param stdClass $round The round.
     * @param int[]|null $groupof userid => groupid, for the people whose team decides (from the snapshot when null).
     * @return stdClass[] userid => {due, cutoff, extended, excused, excusalid, source}; key 0 holds the round's dates.
     */
    public static function for_round(stdClass $round, ?array $groupof = null): array {
        global $DB;
        $plain = self::plain($round);
        $out = [0 => $plain];
        $rows = $DB->get_records(
            'contribution_excusal',
            ['roundid' => $round->id, 'status' => excusals::APPROVED],
            'timedecided ASC, id ASC'
        );
        if (!$rows) {
            return $out;
        }
        $byuser = [];
        $bygroup = [];
        foreach ($rows as $row) {
            // Later rows replace earlier ones: the latest approved decides.
            if (!empty($row->userid)) {
                $byuser[(int)$row->userid] = $row;
            } else if (!empty($row->groupid)) {
                $bygroup[(int)$row->groupid] = $row;
            }
        }
        if ($bygroup) {
            $groupof = $groupof ?? self::groups_of($round);
            foreach ($groupof as $userid => $groupid) {
                if (!isset($byuser[(int)$userid]) && isset($bygroup[(int)$groupid])) {
                    $out[(int)$userid] = self::apply($plain, $bygroup[(int)$groupid], 'group');
                }
            }
        }
        foreach ($byuser as $userid => $row) {
            $out[$userid] = self::apply($plain, $row, 'user');
        }
        return $out;
    }

    /**
     * One person's dates in a round.
     *
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @param int|null $groupid Their team, when known.
     * @return stdClass {due, cutoff, extended, excused, excusalid, source}
     */
    public static function for_user(stdClass $round, int $userid, ?int $groupid = null): stdClass {
        global $DB;
        $plain = self::plain($round);
        $rows = $DB->get_records_select(
            'contribution_excusal',
            'roundid = :roundid AND status = :status AND (userid = :userid OR groupid > 0)',
            ['roundid' => $round->id, 'status' => excusals::APPROVED, 'userid' => $userid],
            'timedecided ASC, id ASC'
        );
        $mine = null;
        $team = null;
        foreach ($rows as $row) {
            if ((int)$row->userid === $userid) {
                $mine = $row;
            } else if (empty($row->userid)) {
                $groupid = $groupid ?? self::group_of($round, $userid);
                if ($groupid && (int)$row->groupid === $groupid) {
                    $team = $row;
                }
            }
        }
        if ($mine) {
            return self::apply($plain, $mine, 'user');
        }
        return $team ? self::apply($plain, $team, 'group') : $plain;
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
     * The latest cut-off anyone has in a round: the round's, or a later extended one.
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
     * Whether someone may rate in a round now: the round is open, or it has finished and the person's
     * own cut-off (an extension) is still to come. Before their cut-off in either case.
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
        if ($round->status === lifecycle::OPEN) {
            return true;
        }
        return engine::finished($round) && $dates->extended;
    }

    /**
     * The round's own dates, as a person without an excusal has them.
     *
     * @param stdClass $round The round.
     * @return stdClass
     */
    protected static function plain(stdClass $round): stdClass {
        return (object)['due' => (int)$round->timedue, 'cutoff' => max((int)$round->timecutoff, (int)$round->timedue),
            'extended' => false, 'excused' => false, 'excusalid' => 0, 'source' => null];
    }

    /**
     * The dates an approved excusal gives.
     *
     * @param stdClass $plain The round's dates.
     * @param stdClass $row The excusal.
     * @param string $source user or group.
     * @return stdClass
     */
    protected static function apply(stdClass $plain, stdClass $row, string $source): stdClass {
        $out = clone $plain;
        $out->excusalid = (int)$row->id;
        $out->source = $source;
        if ($row->kind === excusals::EXCUSED) {
            $out->excused = true;
            return $out;
        }
        $out->due = max($plain->due, (int)($row->newdue ?? 0));
        $out->cutoff = max($plain->cutoff, (int)($row->newcutoff ?? 0), $out->due);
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
        $contribution = $DB->get_record('contribution', ['id' => $round->contributionid], '*', MUST_EXIST);
        $groupingid = (int)($round->groupingid ?: $contribution->teamgrouping);
        $out = [];
        if ($groupingid) {
            foreach (groups_get_grouping_members($groupingid, 'u.id') as $member) {
                $out[(int)$member->id] = (int)(self::group_of($round, (int)$member->id) ?? 0);
            }
        }
        return array_filter($out);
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
}
