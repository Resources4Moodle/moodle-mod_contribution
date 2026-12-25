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
 * The distribution of the factors: a histogram of the class's factors in bins of 0.05, the normal curve of their mean
 * and spread over it, the mean, the standard deviation and the skewness, each explained in plain words.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class distribution {
    /** @var float The width of a bin. */
    const BIN = 0.05;
    /** @var int The shipped smallest class for students. */
    const MIN_DEFAULT = 10;
    /** @var float The share of factors at 1.0 that makes a spike of equal splits. */
    const SPIKE = 0.3;
    /** @var float The skewness beyond which a tail is named. */
    const SKEW = 0.5;
    /** @var float The spread below which the factors hardly differ. */
    const NARROW = 0.05;

    /**
     * The factors of an activity's results: of the activity (round 0) or of one round, only released ones when asked,
     * only some teams' when asked (a teacher limited to their groups).
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid The round, or 0 for the activity's result.
     * @param bool $released Only results released to the students.
     * @param int[]|null $groups Only the results of these teams, or null for every team.
     * @return float[] userid => factor.
     */
    public static function factors(
        stdClass $contribution,
        int $roundid = 0,
        bool $released = false,
        ?array $groups = null
    ): array {
        global $DB;
        if ($groups !== null && !$groups) {
            return [];
        }
        $where = 'contributionid = :c AND roundid = :r AND criterionid = 0 AND factor IS NOT NULL';
        $params = ['c' => $contribution->id, 'r' => $roundid];
        if ($released) {
            $where .= " AND state IN ('released', 'adjudicated')";
        }
        if ($groups !== null) {
            [$in, $gparams] = $DB->get_in_or_equal(array_map('intval', $groups), SQL_PARAMS_NAMED, 'dg');
            $where .= " AND groupid $in";
            $params += $gparams;
        }
        return array_map('floatval', $DB->get_records_select_menu(
            'contribution_result',
            $where,
            $params,
            'userid',
            'userid, factor'
        ));
    }

    /**
     * The numbers of a set of factors: how many, mean, standard deviation, skewness, the bins and the curve.
     *
     * @param float[] $factors The factors.
     * @return stdClass {n, mean, sd, skewness, bins: [{from, to, count, curve}], spike (share at 1.0)}
     */
    public static function summary(array $factors): stdClass {
        $values = array_values($factors);
        $n = count($values);
        $out = (object)['n' => $n, 'mean' => null, 'sd' => null, 'skewness' => null, 'bins' => [], 'spike' => 0.0];
        if (!$n) {
            return $out;
        }
        $mean = array_sum($values) / $n;
        $m2 = array_sum(array_map(fn($v) => ($v - $mean) ** 2, $values)) / $n;
        $m3 = array_sum(array_map(fn($v) => ($v - $mean) ** 3, $values)) / $n;
        $sd = sqrt($m2);
        $out->mean = $mean;
        $out->sd = $sd;
        $out->skewness = $m2 > 0 ? $m3 / ($m2 ** 1.5) : 0.0;
        $out->spike = (float)(count(array_filter($values, fn($v) => abs($v - 1.0) < 0.01)) / $n);
        $low = floor(min($values) / self::BIN + 1e-9);
        $high = max($low + 1, floor(max($values) / self::BIN + 1e-9) + 1);
        for ($i = $low; $i < $high; $i++) {
            $from = round($i * self::BIN, 2);
            $to = round(($i + 1) * self::BIN, 2);
            $count = count(array_filter($values, fn($v) => $v >= $from - 1e-9 && $v < $to - 1e-9));
            $centre = ($from + $to) / 2;
            $curve = $sd > 0 ? $n * self::BIN * exp(-(($centre - $mean) ** 2) / (2 * $m2)) / ($sd * sqrt(2 * M_PI)) : 0.0;
            $out->bins[] = (object)['from' => $from, 'to' => $to, 'count' => $count, 'curve' => $curve];
        }
        return $out;
    }

    /**
     * The plain words of a summary: what its shape means.
     *
     * @param stdClass $summary From summary().
     * @return string[]
     */
    public static function explanations(stdClass $summary): array {
        if ($summary->n < 2) {
            return [get_string('distribution_toofew', 'mod_contribution')];
        }
        $out = [];
        if ($summary->spike >= self::SPIKE) {
            $out[] = get_string('distribution_spike', 'mod_contribution', format_float(100 * $summary->spike, 0));
        }
        if ($summary->sd < self::NARROW) {
            $out[] = get_string('distribution_narrow', 'mod_contribution');
        } else if ($summary->skewness < -self::SKEW) {
            $out[] = get_string('distribution_lefttail', 'mod_contribution');
        } else if ($summary->skewness > self::SKEW) {
            $out[] = get_string('distribution_skewright', 'mod_contribution');
        } else {
            $out[] = get_string('distribution_symmetric', 'mod_contribution');
        }
        return $out;
    }

    /**
     * The site's smallest class for students' view.
     *
     * @return int
     */
    public static function minimum(): int {
        $value = get_config('mod_contribution', 'distribution_min');
        return $value === false || $value === null || $value === '' || !is_numeric($value) ? self::MIN_DEFAULT
            : max(2, (int)$value);
    }

    /**
     * What a student sees: the class's released factors with their own marked, or null when the activity does not show
     * it, the student has no released factor or one that is not shown to them, or the class is smaller than the site's
     * minimum.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The student.
     * @return array|null [factors, own factor]
     */
    public static function for_student(stdClass $contribution, int $userid): ?array {
        global $DB;
        if (empty($contribution->showdistribution)) {
            return null;
        }
        $factors = self::factors($contribution, 0, true);
        if (!isset($factors[$userid]) || count($factors) < self::minimum()) {
            return null;
        }
        $final = $DB->get_record('contribution_result', ['contributionid' => $contribution->id, 'userid' => $userid,
            'roundid' => 0, 'criterionid' => 0]);
        if ($final && shield::hides_final_of($contribution, $final)) {
            // Their own factor would tell who gave it.
            return null;
        }
        return [$factors, $factors[$userid]];
    }
}
