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

namespace mod_contribution\local;

use grade_grade;
use grade_item;
use stdClass;

/**
 * The activity's part in Moodle's gradebook.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gradebook {
    /** @var string The linked activity is gone. */
    const LINKED_MISSING = 'linked_missing';
    /** @var string The linked activity has no grade item that holds numbers (grade type None, or text). */
    const LINKED_NOGRADES = 'linked_nogrades';
    /** @var string The activity's grade item is locked: nothing was written. */
    const FLAG_ITEMLOCKED = 'gradebook_locked';
    /** @var string The person's grade is overridden in the gradebook: the override stays. */
    const FLAG_OVERRIDDEN = 'gradebook_overridden';
    /** @var string The person's grade is locked in the gradebook: it was not written. */
    const FLAG_USERLOCKED = 'gradebook_userlocked';
    /** @var string The prefix of the flags the gradebook sets; a calculation keeps them. */
    const FLAG_PREFIX = 'gradebook_';

    /**
     * The activity's own grade item (item number 0), or null when it has none (grade type None).
     *
     * @param stdClass $contribution The activity.
     * @return grade_item|null
     */
    public static function item(stdClass $contribution): ?grade_item {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = grade_item::fetch(['courseid' => $contribution->course, 'itemtype' => 'mod', 'itemmodule' => 'contribution',
            'iteminstance' => $contribution->id, 'itemnumber' => 0]);
        return $item ?: null;
    }

    /**
     * A result's grade as the gradebook takes it: points as they are; on a scale the nearest item of the scale, from
     * the percentage of the maximum.
     *
     * @param stdClass $contribution The activity.
     * @param float $grade The grade, out of internal_max().
     * @param int|null $items How many items the scale has (read when not given).
     * @return float
     */
    public static function to_gradebook(stdClass $contribution, float $grade, ?int $items = null): float {
        global $DB;
        if ((int)$contribution->grade >= 0) {
            return round($grade, 5);
        }
        if ($items === null) {
            $scale = $DB->get_field('scale', 'scale', ['id' => -(int)$contribution->grade]);
            $items = $scale === false ? 1 : count(explode(',', (string)$scale));
        }
        $items = max(1, $items);
        return (float)(1 + (int)round(($items - 1) * max(0.0, min(100.0, $grade)) / 100));
    }

    /**
     * The short feedback the gradebook shows with a grade: the lines of the result's breakdown, as plain text, one a
     * line.
     *
     * @param stdClass $result The final result.
     * @param stdClass|null $contribution The activity, for its team grade source.
     * @return string
     */
    public static function feedback(stdClass $result, ?stdClass $contribution = null): string {
        return implode("\n", self::breakdown_lines($result, $contribution));
    }

    /**
     * The feedback a student reads beside their grade: feedback(), with the contribution factor left out where it would
     * tell who gave it (local\results\shield).
     *
     * @param stdClass $result The final result.
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The activity's rounds, by id.
     * @param stdClass[] $rows The person's round results, by round id (results\shield:counted_rows()).
     * @return string
     */
    public static function student_feedback(stdClass $result, stdClass $contribution, array $rounds, array $rows): string {
        $hidden = results\shield::hides_final($contribution, $rounds, $rows, $result);
        return implode("\n", array_map(
            fn($line) => $line->text,
            results\breakdown::lines($result, $contribution, $rounds, $hidden)
        ));
    }

    /**
     * The lines of a result's breakdown in plain words, one string each.
     *
     * @param stdClass $result The result (its breakdown JSON).
     * @param stdClass|null $contribution The activity, for its team grade source and its rounds' names.
     * @return string[]
     */
    public static function breakdown_lines(stdClass $result, ?stdClass $contribution = null): array {
        $fullmarks = $contribution && ($contribution->teamgradesource ?? '') === calculation\team_grades::FULL;
        $rounds = null;
        $lines = [];
        foreach (json_decode((string)$result->breakdown, true) ?: [] as $line) {
            $name = clean_param((string)($line['key'] ?? ''), PARAM_ALPHANUMEXT);
            $key = 'breakdown_' . ($fullmarks && $name === 'teamgrade' ? 'fullmarks' : $name);
            if (!get_string_manager()->string_exists($key, 'mod_contribution')) {
                continue;
            }
            $value = $line['value'] ?? null;
            if (is_array($value)) {
                if ($rounds === null) {
                    $rounds = $contribution ? round\round_manager::get_rounds((int)$contribution->id) : [];
                }
                $value = self::line_values($value, $rounds, $contribution);
            } else if (is_numeric($value)) {
                $value = format_float((float)$value, 2);
            }
            $lines[] = get_string($key, 'mod_contribution', $value);
        }
        return $lines;
    }

    /**
     * The values of a structured breakdown line, ready for its string.
     *
     * @param array $values The stored values.
     * @param stdClass[] $rounds The activity's rounds, by id.
     * @param stdClass|null $contribution The activity.
     * @return stdClass
     */
    protected static function line_values(array $values, array $rounds, ?stdClass $contribution): stdClass {
        $context = $contribution ? round\round_manager::get_context($contribution) : null;
        $name = function ($id) use ($rounds, $context): string {
            $round = $rounds[(int)$id] ?? null;
            return $round ? format_string($round->name, true, $context ? ['context' => $context] : [])
                : get_string('breakdown_roundgone', 'mod_contribution');
        };
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $out = new stdClass();
        foreach ($values as $key => $value) {
            if (in_array($key, ['round', 'earlier'], true)) {
                $out->$key = $name($value);
            } else if ($key === 'rounds') {
                $out->$key = implode(', ', array_map($name, (array)$value));
            } else if (in_array($key, ['due', 'cutoff'], true)) {
                $out->$key = userdate((int)$value, $format);
            } else if ($key === 'n') {
                // A count (of reviews).
                $out->$key = (string)(int)$value;
            } else if ($key === 'weight' && is_numeric($value)) {
                $out->$key = format_float((float)$value, -1);
            } else if (is_numeric($value)) {
                $out->$key = format_float((float)$value, 2);
            } else {
                $out->$key = (string)$value;
            }
        }
        return $out;
    }

    /**
     * The grades of the released results, as the gradebook takes them (contribution_get_user_grades()).
     *
     * @param stdClass $contribution The activity.
     * @param int $userid One person, or 0 for everyone.
     * @return stdClass[] userid => {userid, rawgrade, feedback, feedbackformat, dategraded}
     */
    public static function user_grades(stdClass $contribution, int $userid = 0): array {
        global $DB;
        // Released and adjudicated results reach the gradebook (an adjudicated one is final).
        [$instates, $params] = $DB->get_in_or_equal(calculation\result_store::VISIBLE, SQL_PARAMS_NAMED, 'st');
        $params += ['contributionid' => $contribution->id];
        $where = "contributionid = :contributionid AND roundid = 0 AND criterionid = 0 AND state $instates";
        if ($userid) {
            $where .= ' AND userid = :userid';
            $params['userid'] = $userid;
        }
        $out = [];
        $items = null;
        if ((int)$contribution->grade < 0) {
            $scale = $DB->get_field('scale', 'scale', ['id' => -(int)$contribution->grade]);
            $items = $scale === false ? 1 : count(explode(',', (string)$scale));
        }
        $results = $DB->get_records_select('contribution_result', $where, $params, 'userid');
        // While the results gate is closed, the breakdown is not in the gradebook's feedback either.
        $people = array_map(fn($r) => (int)$r->userid, $results);
        $infos = $people ? participation\gates::infos_for($contribution, $people) : [];
        $rounds = $people ? round\round_manager::get_rounds((int)$contribution->id) : [];
        $counted = results\shield::counted_rows($contribution, $rounds, $userid);
        foreach ($results as $result) {
            if ($result->grade === null) {
                continue;
            }
            $closed = participation\gates::closed_for($contribution, (int)$result->userid, null, $infos)->activity;
            $out[(int)$result->userid] = (object)[
                'userid' => (int)$result->userid,
                'rawgrade' => self::to_gradebook($contribution, (float)$result->grade, $items),
                'feedback' => empty($closed[participation\gates::RESULTS])
                    ? self::student_feedback($result, $contribution, $rounds, $counted[(int)$result->userid] ?? [])
                    : get_string('gate_gradebookfeedback', 'mod_contribution'),
                'feedbackformat' => FORMAT_PLAIN,
                'dategraded' => (int)$result->timereleased ?: (int)$result->timecalculated,
            ];
        }
        return $out;
    }

    /**
     * Brings the gradebook in step with the results: the released grades are written, the grades of results that are no
     * longer released are cleared, and nothing is written for an activity without a grade item (grade type None), into
     * a locked grade item, or over a person's locked grade.
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $userids Only these people, or null for everyone with a result.
     * @return stdClass {written, cleared, locked (bool), overridden: int[], userlocked: int[]}
     */
    public static function push(stdClass $contribution, ?array $userids = null): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/contribution/lib.php');
        $out = (object)['written' => 0, 'cleared' => 0, 'locked' => false, 'overridden' => [], 'userlocked' => []];
        contribution_grade_item_update($contribution);
        $item = (int)$contribution->grade !== 0 ? self::item($contribution) : null;
        $params = ['contributionid' => $contribution->id, 'roundid' => 0, 'criterionid' => 0];
        $finals = $DB->get_records('contribution_result', $params, 'userid', 'id, userid, flags, state');
        // An adjudicated result is final: its grade, locked in the gradebook, is never written again.
        $finals = array_filter($finals, fn($r) => $r->state !== calculation\result_store::ADJUDICATED);
        if ($userids !== null) {
            $wanted = array_flip(array_map('intval', $userids));
            $finals = array_filter($finals, fn($r) => isset($wanted[(int)$r->userid]));
        }
        if (!$item || !$finals) {
            return $out;
        }
        $flags = [];
        if ($item->is_locked()) {
            $out->locked = true;
            foreach ($finals as $final) {
                $flags[(int)$final->userid] = [self::FLAG_ITEMLOCKED];
            }
            self::set_flags($finals, $flags);
            return $out;
        }
        $released = self::user_grades($contribution);
        $existing = grade_grade::fetch_users_grades($item, array_map(fn($r) => (int)$r->userid, $finals), false);
        $grades = [];
        foreach ($finals as $final) {
            $userid = (int)$final->userid;
            $flags[$userid] = [];
            $grade = $existing[$userid] ?? null;
            if ($grade && $grade->is_locked()) {
                $flags[$userid][] = self::FLAG_USERLOCKED;
                $out->userlocked[] = $userid;
                continue;
            }
            if ($grade && $grade->is_overridden()) {
                $flags[$userid][] = self::FLAG_OVERRIDDEN;
                $out->overridden[] = $userid;
            }
            if (isset($released[$userid])) {
                $grades[$userid] = $released[$userid];
                $out->written++;
            } else if ($grade && $grade->rawgrade !== null) {
                $grades[$userid] = (object)['userid' => $userid, 'rawgrade' => null];
                $out->cleared++;
            }
        }
        if ($grades) {
            contribution_grade_item_update($contribution, $grades);
            $written = array_keys(array_filter($grades, fn($g) => $g->rawgrade !== null));
            // Moodle 5.0+ core grade penalties take the late part when the site has them on.
            participation\core_penalty::apply($contribution, $written);
            // The grade gate: hidden until the final release date while it is closed.
            participation\gates::sync_gradebook($contribution, $written);
        }
        self::set_flags($finals, $flags);
        return $out;
    }

    /**
     * Sets the gradebook's flags on final results, keeping the calculation's own flags.
     *
     * @param stdClass[] $finals The final results {id, userid, flags}.
     * @param array $flags userid => the gradebook's flags now.
     * @return void
     */
    protected static function set_flags(array $finals, array $flags): void {
        global $DB;
        foreach ($finals as $final) {
            $own = array_filter(
                explode(',', (string)$final->flags),
                fn($f) => $f !== '' && !str_starts_with($f, self::FLAG_PREFIX)
            );
            $all = array_values(array_unique(array_merge($own, $flags[(int)$final->userid] ?? [])));
            $value = $all ? implode(',', $all) : null;
            if ($value !== ($final->flags === '' ? null : $final->flags)) {
                $DB->set_field('contribution_result', 'flags', $value, ['id' => $final->id]);
            }
        }
    }

    /**
     * The maximum the activity's grades are worked out of: its points, or 100 for a scale or no grade (a scale's item
     * is chosen from the percentage when the grade is pushed).
     *
     * @param stdClass $contribution The activity.
     * @return float
     */
    public static function internal_max(stdClass $contribution): float {
        return (int)$contribution->grade > 0 ? (float)$contribution->grade : 100.0;
    }

    /**
     * The grade item of an activity of the course (item number 0), if it holds numbers.
     *
     * @param int $courseid The course.
     * @param int $cmid The activity's course module.
     * @return array [grade_item|null, string|null flag]: the item, or null with the reason.
     */
    public static function linked_item(int $courseid, int $cmid): array {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $cm = $cmid ? get_coursemodule_from_id('', $cmid, $courseid) : false;
        if (!$cm || !empty($cm->deletioninprogress)) {
            return [null, self::LINKED_MISSING];
        }
        $item = grade_item::fetch(['courseid' => $courseid, 'itemtype' => 'mod', 'itemmodule' => $cm->modname,
            'iteminstance' => $cm->instance, 'itemnumber' => 0]);
        if (
            !$item || !in_array((int)$item->gradetype, [GRADE_TYPE_VALUE, GRADE_TYPE_SCALE], true)
                || (float)$item->grademax <= (float)$item->grademin
        ) {
            return [null, self::LINKED_NOGRADES];
        }
        return [$item, null];
    }

    /**
     * Some people's grades in the linked activity, out of a maximum of this activity's: each final grade (overridden or
     * not, hidden or not) placed proportionally between the item's minimum and maximum (a scale's lowest item is 0, its
     * highest the maximum).
     *
     * @param stdClass $contribution The activity (course, linkedcmid).
     * @param int[] $userids The people.
     * @param float $max The maximum to scale to.
     * @return array [userid => float|null, flag or null]
     */
    public static function linked_grades(stdClass $contribution, array $userids, float $max): array {
        [$item, $flag] = self::linked_item((int)$contribution->course, (int)($contribution->linkedcmid ?? 0));
        $out = array_fill_keys(array_map('intval', $userids), null);
        if (!$item || !$userids) {
            return [$out, $flag];
        }
        $grades = grade_grade::fetch_users_grades($item, array_keys($out), false);
        foreach ($grades as $userid => $grade) {
            if ($grade->finalgrade === null || !array_key_exists((int)$userid, $out)) {
                continue;
            }
            $out[(int)$userid] = (float)grade_grade::standardise_score(
                (float)$grade->finalgrade,
                (float)$item->grademin,
                (float)$item->grademax,
                0,
                $max
            );
        }
        return [$out, null];
    }

    /**
     * The activities of a course that can supply team grades: any activity with a grade item that holds numbers or a
     * scale (item number 0), other than Contribution 360 activities.
     *
     * @param int $courseid The course.
     * @return array cmid => name
     */
    public static function graded_activities(int $courseid): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/gradelib.php');
        $items = $DB->get_records_select(
            'grade_items',
            "courseid = :courseid AND itemtype = 'mod' AND itemnumber = 0 AND gradetype IN (:value, :scale)
                AND itemmodule <> 'contribution'",
            ['courseid' => $courseid, 'value' => GRADE_TYPE_VALUE, 'scale' => GRADE_TYPE_SCALE],
            '',
            'id, itemmodule, iteminstance'
        );
        $graded = [];
        foreach ($items as $item) {
            $graded[$item->itemmodule . ':' . $item->iteminstance] = true;
        }
        $out = [];
        foreach (get_fast_modinfo($courseid)->get_cms() as $cm) {
            if (isset($graded[$cm->modname . ':' . $cm->instance]) && empty($cm->deletioninprogress)) {
                $out[$cm->id] = $cm->get_formatted_name();
            }
        }
        return $out;
    }
}
