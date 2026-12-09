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

namespace mod_contribution\local\review;

use mod_contribution\local\calculation\scores;
use mod_contribution\local\gradebook;
use stdClass;

/**
 * The flags that ask a teacher to look at a result before it is released or adjudicated (Section 13,
 * plan item 7): below the activity's review threshold, raters missing, an override of the grade in the
 * gradebook, and the calculation's own flags that need a decision (too few raters, a team that did not
 * take part, a team grade missing or differing, a formula that failed).
 *
 * The threshold and the missing raters are worked out with the results and stored with them; the
 * gradebook's override is read from the gradebook when the page is shown, since a teacher can override a
 * grade there at any time.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flags {
    /** @var string The combined factor before the limits is below the activity's review threshold. */
    const BELOW_THRESHOLD = 'below_threshold';
    /** @var string The person's own submission failed the quality check (Section 9.7, M5). */
    const QUALITY = 'quality_failed';
    /** @var string The person missed a round of the grade as a rater (Section 9.1, M5). */
    const MISSED = 'missed_round';

    /** @var string[] The flags that ask for a teacher's review, in the order they are shown. */
    const REVIEW = [self::BELOW_THRESHOLD, self::QUALITY, self::MISSED, scores::FLAG_MISSINGRATERS, gradebook::FLAG_OVERRIDDEN,
        scores::FLAG_FEWRATERS,
        scores::FLAG_NEEDSDECISION, scores::FLAG_TEAM_NONPARTICIPATION, 'teamgrade_mismatch', 'teamgrade_missing',
        gradebook::LINKED_MISSING, gradebook::LINKED_NOGRADES, 'formula_error', gradebook::FLAG_USERLOCKED,
        gradebook::FLAG_ITEMLOCKED];

    /**
     * The review flags of a result, in the order of REVIEW.
     *
     * @param string|null $stored The result's stored flags.
     * @param bool $gradebookoverride Whether the gradebook overrides the person's grade now.
     * @return string[]
     */
    public static function review_flags(?string $stored, bool $gradebookoverride = false): array {
        $have = array_flip(array_filter(explode(',', (string)$stored)));
        if ($gradebookoverride) {
            $have[gradebook::FLAG_OVERRIDDEN] = true;
        }
        return array_values(array_filter(self::REVIEW, fn($flag) => isset($have[$flag])));
    }

    /**
     * The results flagged for a review and not reviewed yet (the owner's answer to M51-D15): each person's
     * activity result that is calculated (not reviewed, released or adjudicated, M4.1-05) and carries a review
     * flag, of the people in the given groups. "Mark as reviewed" or an override takes a result out.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for everyone.
     * @return stdClass[] userid => {userid, groupid, flags}, by the people's names.
     */
    public static function unreviewed(stdClass $contribution, ?array $allowed = null): array {
        global $DB;
        if ($allowed !== null && !$allowed) {
            return [];
        }
        $params = ['contributionid' => $contribution->id, 'state' => \mod_contribution\local\calculation\result_store::CALCULATED];
        $where = 'r.contributionid = :contributionid AND r.roundid = 0 AND r.criterionid = 0 AND r.state = :state
                  AND r.flags IS NOT NULL';
        if ($allowed !== null) {
            [$in, $gparams] = $DB->get_in_or_equal(array_map('intval', $allowed), SQL_PARAMS_NAMED, 'g');
            $where .= " AND r.groupid $in";
            $params += $gparams;
        }
        $rows = $DB->get_records_sql(
            "SELECT r.userid, r.groupid, r.flags
               FROM {contribution_result} r
               JOIN {user} u ON u.id = r.userid
              WHERE $where AND u.deleted = 0
           ORDER BY u.lastname, u.firstname, u.id",
            $params
        );
        return array_filter($rows, fn($row) => (bool)self::review_flags($row->flags));
    }

    /**
     * Whether a person's combined factor before the limits asks for a review: the activity's threshold is
     * set (above 0) and the factor is below it.
     *
     * @param stdClass $contribution The activity.
     * @param float|null $rawfactor The combined factor before the limits.
     * @return bool
     */
    public static function below_threshold(stdClass $contribution, ?float $rawfactor): bool {
        $threshold = (float)($contribution->reviewbelow ?? 0);
        return $threshold > 0 && $rawfactor !== null && $rawfactor < $threshold - 0.000005;
    }

    /**
     * The grades the gradebook overrides now, for the activity's grade item: userid => the overridden grade
     * out of the activity's internal maximum (a scale's item as a percentage), or null for an override with no
     * grade.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $userids Only these people, or null for everyone.
     * @return array userid => float|null
     */
    public static function gradebook_overrides(stdClass $contribution, ?array $userids = null): array {
        global $DB;
        $item = (int)$contribution->grade !== 0 ? gradebook::item($contribution) : null;
        if (!$item) {
            return [];
        }
        $params = ['itemid' => $item->id];
        $where = 'itemid = :itemid AND overridden > 0';
        if ($userids !== null) {
            if (!$userids) {
                return [];
            }
            [$in, $uparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED);
            $where .= " AND userid $in";
            $params += $uparams;
        }
        $out = [];
        $max = gradebook::internal_max($contribution);
        foreach ($DB->get_records_select('grade_grades', $where, $params, '', 'id, userid, finalgrade') as $grade) {
            $out[(int)$grade->userid] = $grade->finalgrade === null ? null : (float)\grade_grade::standardise_score(
                (float)$grade->finalgrade,
                (float)$item->grademin,
                (float)$item->grademax,
                0,
                $max
            );
        }
        return $out;
    }
}
