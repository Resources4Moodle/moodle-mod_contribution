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

namespace mod_contribution\local\results;

use stdClass;

/**
 * A student's position in a round (Section 12.4, item 2): where they stand among the people rated with them (their
 * team; in a cross-team round, their team as the other teams rated it), as a band of thirds by default, or as the
 * exact place with the relative score when the teacher's setting asks.
 *
 * Display only, from the stored round results: people are compared by their relative score in the round (rawscore,
 * the mean over their raters; 1 is an average contribution). Someone whose round fell back for want of raters
 * (Section 9.5) has no score to compare there: they are not placed, and nobody is placed against them. Equal scores
 * share a place. A self-placement round places nobody: each person rates only themselves there.
 *
 * A person is not placed for one of two reasons, and the page says which: they have no score of their own (NOSCORE:
 * too few ratings), or they have one but nobody else rated with them can be placed (NOCOMPARE: every team-mate fell
 * back, or they have no team in the round). The place counts only the people placed; the page says the place without
 * that count, which would tell a student how many team-mates had too few ratings.
 *
 * The bands are thirds of the scale q = (n - m) / (n - 1), from 1 for the first of n people to 0 for the last, m being
 * the person's place (equal scores take the mean of the places they share): the top third above 2/3, the bottom third
 * below 1/3, the middle third between them, bounds included. The bounds are strict on both sides, so the top band is as
 * wide as the bottom one: of two people, one at the top and one at the bottom; of three, one in each band; of four,
 * one at the top, two in the middle, one at the bottom; of six, two in each.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class position {
    /** @var string The top third. */
    const TOP = 'top';
    /** @var string The middle third. */
    const MIDDLE = 'middle';
    /** @var string The bottom third. */
    const BOTTOM = 'bottom';

    /** @var string Not placed: no score of one's own (no result, or it fell back for want of raters). */
    const NOSCORE = 'noscore';
    /** @var string Not placed: a score of one's own, but nobody else rated with one to be placed against. */
    const NOCOMPARE = 'nocompare';

    /** @var float Two scores closer than this are equal (results are stored with five decimals). */
    const EPSILON = 0.000005;

    /** @var string[] The round types that place nobody: in a self-placement round each person rates only themselves. */
    const UNPLACED_TYPES = ['self'];

    /**
     * Whether a round places its people.
     *
     * @param stdClass $round The round (roundtype).
     * @return bool
     */
    public static function placeable(stdClass $round): bool {
        return !in_array((string)$round->roundtype, self::UNPLACED_TYPES, true);
    }

    /**
     * The band of a place, worked out in whole numbers so that no rounding moves a place across a bound.
     *
     * @param int $higher How many people scored higher.
     * @param int $equal How many people share the score, the person included (at least 1).
     * @param int $n How many people were placed.
     * @return string TOP, MIDDLE or BOTTOM.
     */
    public static function band(int $higher, int $equal, int $n): string {
        // Twice the distance from the last place, 2 (n - m), with m = higher + (equal + 1) / 2.
        $twice = 2 * $n - 2 * $higher - max(1, $equal) - 1;
        if (3 * $twice > 4 * ($n - 1)) {
            // The value q = (n - m) / (n - 1) is above 2/3.
            return self::TOP;
        }
        if (3 * $twice < 2 * ($n - 1)) {
            // The value q is below 1/3.
            return self::BOTTOM;
        }
        return self::MIDDLE;
    }

    /**
     * A person's place among the scores of the people rated with them.
     *
     * @param array $scores userid => relative score, or null for someone not to be placed.
     * @param int $userid The person.
     * @return stdClass {placed (bool), reason (null when placed, else NOSCORE or NOCOMPARE), place (1 for the first;
     *     equal scores share the best place), of (how many were placed), shared (bool), band, score (the person's own,
     *     null when they have none)}; place, of and band are null when the person is not placed.
     */
    public static function place(array $scores, int $userid): stdClass {
        $mine = $scores[$userid] ?? null;
        if ($mine === null) {
            return self::unplaced(self::NOSCORE, null);
        }
        $mine = (float)$mine;
        $scores = array_filter($scores, fn($score) => $score !== null);
        $n = count($scores);
        if ($n < 2) {
            return self::unplaced(self::NOCOMPARE, $mine);
        }
        $higher = 0;
        $equal = 0;
        foreach ($scores as $score) {
            if ((float)$score > $mine + self::EPSILON) {
                $higher++;
            } else if (abs((float)$score - $mine) <= self::EPSILON) {
                $equal++;
            }
        }
        return (object)['placed' => true, 'reason' => null, 'place' => $higher + 1, 'of' => $n, 'shared' => $equal > 1,
            'band' => self::band($higher, $equal, $n), 'score' => $mine];
    }

    /**
     * What place() gives for a person not placed.
     *
     * @param string $reason NOSCORE or NOCOMPARE.
     * @param float|null $score The person's own score, or null when they have none.
     * @return stdClass As place().
     */
    protected static function unplaced(string $reason, ?float $score): stdClass {
        return (object)['placed' => false, 'reason' => $reason, 'place' => null, 'of' => null, 'shared' => false,
            'band' => null, 'score' => $score];
    }

    /**
     * A student's place in some rounds, from the stored results of the people rated with them in each: one query.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student.
     * @param int[] $roundids The rounds.
     * @return stdClass[] roundid => place() (NOSCORE where the student has no result)
     */
    public static function for_rounds(stdClass $contribution, int $userid, array $roundids): array {
        global $DB;
        $roundids = array_values(array_unique(array_map('intval', $roundids)));
        if (!$roundids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($roundids, SQL_PARAMS_NAMED, 'rd');
        $params += ['contributionid' => $contribution->id, 'mine' => $contribution->id, 'userid' => $userid];
        // The student's own result, and the people rated with them: the same round and team (a result's team is the
        // team it was rated as). Without a team the student is alone, with a score or without.
        $rows = $DB->get_records_sql(
            "SELECT r.id, r.roundid, r.userid, r.rawscore, r.fallbackused
               FROM {contribution_result} r
               JOIN {contribution_result} m ON m.roundid = r.roundid AND m.criterionid = 0
                    AND m.contributionid = :mine AND m.userid = :userid
                    AND (m.id = r.id OR (m.groupid > 0 AND m.groupid = r.groupid))
              WHERE r.contributionid = :contributionid AND r.criterionid = 0 AND r.roundid $in",
            $params
        );
        $scores = array_fill_keys($roundids, []);
        foreach ($rows as $row) {
            $valid = $row->rawscore !== null && (string)($row->fallbackused ?? '') === '';
            $scores[(int)$row->roundid][(int)$row->userid] = $valid ? (float)$row->rawscore : null;
        }
        $out = [];
        foreach ($scores as $roundid => $list) {
            $out[(int)$roundid] = self::place($list, $userid);
        }
        return $out;
    }
}
