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

use mod_contribution\local\gradebook;
use mod_contribution\local\refused;
use stdClass;

/**
 * Where each person's team grade comes from (Section 5.1, owner's decision D26, policy options P10 and
 * P11): typed in this activity for each team ("manual"); the median of the team's grades in a linked
 * activity, flagged when the members' grades differ ("assign"); the activity's maximum, so the grade is
 * the peer part alone ("full"); or each member's own grade in the linked activity ("each").
 *
 * Team grades are out of the activity's maximum (100 for a scale or no grade). The linked activity may
 * be any activity with a grade item; its grades are read through the grade API and scaled to this
 * activity's maximum, and nothing is assumed to exist (D30): a missing activity, item or grade gives no
 * team grade and a flag.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_grades {
    /** @var string Typed in this activity, per team. */
    const MANUAL = 'manual';
    /** @var string The median of the team's grades in the linked activity. */
    const LINKED_MEDIAN = 'assign';
    /** @var string The activity's maximum: the grade is the peer part alone. */
    const FULL = 'full';
    /** @var string Each member's own grade in the linked activity. */
    const LINKED_EACH = 'each';

    /** @var string[] The sources, in the order the activity form lists them. */
    const SOURCES = [self::MANUAL, self::LINKED_MEDIAN, self::LINKED_EACH, self::FULL];

    /** @var string The team has no team grade (yet). */
    const FLAG_MISSING = 'teamgrade_missing';
    /** @var string The members' grades in the linked activity differ; the median is used. */
    const FLAG_MISMATCH = 'teamgrade_mismatch';

    /**
     * Whether a source reads the linked activity.
     *
     * @param string $source The source.
     * @return bool
     */
    public static function is_linked(string $source): bool {
        return $source === self::LINKED_MEDIAN || $source === self::LINKED_EACH;
    }

    /**
     * The team grade of each person of a team.
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team (0 for people without a team).
     * @param int[] $userids The people.
     * @return stdClass[] userid => {grade (float or null), flags (string[])}
     */
    public static function for_team(stdClass $contribution, int $groupid, array $userids): array {
        global $DB;
        $max = gradebook::internal_max($contribution);
        $source = (string)$contribution->teamgradesource;
        $out = [];
        $set = function (?float $grade, array $flags) use (&$out, $userids, $max): void {
            foreach ($userids as $userid) {
                $out[(int)$userid] = (object)['grade' => $grade === null ? null : max(0.0, min($max, $grade)),
                    'flags' => $flags];
            }
        };
        if ($source === self::FULL) {
            $set($max, []);
            return $out;
        }
        if (!self::is_linked($source)) {
            $grade = $groupid ? $DB->get_field(
                'contribution_teamgrade',
                'grade',
                ['contributionid' => $contribution->id, 'groupid' => $groupid]
            ) : false;
            $set($grade === false ? null : (float)$grade, $grade === false ? [self::FLAG_MISSING] : []);
            return $out;
        }
        [$grades, $flag] = gradebook::linked_grades($contribution, $userids, $max);
        if ($flag !== null) {
            $set(null, [self::FLAG_MISSING, $flag]);
            return $out;
        }
        if ($source === self::LINKED_EACH) {
            foreach ($grades as $userid => $grade) {
                $out[$userid] = (object)['grade' => $grade === null ? null : max(0.0, min($max, $grade)),
                    'flags' => $grade === null ? [self::FLAG_MISSING] : []];
            }
            return $out;
        }
        $given = array_values(array_filter($grades, fn($g) => $g !== null));
        if (!$given) {
            $set(null, [self::FLAG_MISSING]);
            return $out;
        }
        $mismatch = count(array_unique(array_map(fn($g) => (string)round($g, 5), $given))) > 1
            || count($given) < count($grades);
        $set(self::median($given), $mismatch ? [self::FLAG_MISMATCH] : []);
        return $out;
    }

    /**
     * The median of some numbers (the mean of the two middle ones for an even count).
     *
     * @param float[] $values The numbers, at least one.
     * @return float
     */
    public static function median(array $values): float {
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);
        return $count % 2 ? (float)$values[$middle] : ((float)$values[$middle - 1] + (float)$values[$middle]) / 2;
    }

    /**
     * The team grades typed in an activity.
     *
     * @param stdClass $contribution The activity.
     * @return float[] groupid => grade
     */
    public static function typed(stdClass $contribution): array {
        global $DB;
        return array_map('floatval', $DB->get_records_menu(
            'contribution_teamgrade',
            ['contributionid' => $contribution->id],
            '',
            'groupid, grade'
        ));
    }

    /**
     * Types a team's grade, or removes it (null).
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team: a group of the activity's team grouping.
     * @param float|null $grade The grade, from 0 to the maximum; null removes it.
     * @param int $userid Who types it.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return void
     * @throws refused err_teamgrade_team or err_teamgrade_range.
     */
    public static function set(stdClass $contribution, int $groupid, ?float $grade, int $userid, ?array $allowed = null): void {
        global $DB;
        $teams = groups_get_all_groups((int)$contribution->course, 0, (int)$contribution->teamgrouping, 'g.id');
        if (!$contribution->teamgrouping || !isset($teams[$groupid]) || ($allowed !== null && !in_array($groupid, $allowed))) {
            throw new refused('err_teamgrade_team');
        }
        $max = gradebook::internal_max($contribution);
        if ($grade !== null && (!is_finite($grade) || $grade < 0 || $grade > $max)) {
            throw new refused('err_teamgrade_range', format_float($max, -1));
        }
        $existing = $DB->get_record('contribution_teamgrade', ['contributionid' => $contribution->id, 'groupid' => $groupid]);
        if ($grade === null) {
            if ($existing) {
                $DB->delete_records('contribution_teamgrade', ['id' => $existing->id]);
            }
            return;
        }
        $record = (object)['contributionid' => $contribution->id, 'groupid' => $groupid, 'grade' => $grade,
            'usermodified' => $userid, 'timemodified' => time()];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('contribution_teamgrade', $record);
        } else {
            $DB->insert_record('contribution_teamgrade', $record);
        }
    }

    /**
     * Scales the typed team grades when the maximum changes and the teacher asks to rescale the grades
     * (Section 14, contribution_rescale_activity_grades()).
     *
     * @param stdClass $contribution The activity.
     * @param float $oldmax The old maximum.
     * @param float $newmax The new maximum.
     * @return void
     */
    public static function rescale(stdClass $contribution, float $oldmax, float $newmax): void {
        global $DB;
        if ($oldmax <= 0 || $newmax <= 0 || abs($oldmax - $newmax) < 0.000005) {
            return;
        }
        foreach ($DB->get_records('contribution_teamgrade', ['contributionid' => $contribution->id]) as $row) {
            $DB->set_field('contribution_teamgrade', 'grade', round((float)$row->grade * $newmax / $oldmax, 5), ['id' => $row->id]);
        }
    }
}
