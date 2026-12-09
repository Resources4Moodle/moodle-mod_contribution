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

namespace mod_contribution\local\appeals;

use context_module;
use mod_contribution\local\gradebook;
use mod_contribution\local\refused;
use mod_contribution\local\review\overrides;
use stdClass;

/**
 * The change of the result that upholding an appeal starts (Section 13.4: "a pre-filled override proposal, which
 * follows 13.3").
 *
 * The teacher who upholds gets the change filled in from the appeal: an adjusted factor (the person's factor as it
 * stands, within the activity's factor limits) or a set grade (the grade as it stands, from 0 to the maximum), and a
 * reason naming the appeal, which they complete. The change is made through the review's overrides (M4.1,
 * local\review\overrides; a proposal for another teacher's approval under the four-eyes rule, Section 13.3, M6-06),
 * never by writing a grade here: the same reason of at least 20 characters, the same limits,
 * the same refusals (an adjudicated result, a person outside the teacher's groups), the same record of who, when,
 * before and after, the results worked out again and, after a release, the gradebook and the student's notice. The
 * appeal keeps the change (`overrideid`). A teacher may uphold without a change here, for example when they left a
 * rating out on the review page first.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class proposal {
    /** @var string No change here. */
    const NONE = 'none';
    /** @var string[] The changes an upheld appeal may make: adjust the factor, set the grade, or none. */
    const TARGETS = [overrides::FACTOR, overrides::GRADE, self::NONE];

    /**
     * The change filled in for the teacher who upholds an appeal: the factor first, with the person's factor and grade
     * as they stand (to two decimals), the limits of each, a reason that names the appeal, and the stored values the
     * form is built from (basefactor, basegrade: value_text(), '' for none), which the form carries so that a value left
     * as it was is no change and a result changed meanwhile is never overwritten (the review's finding 1).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $appeal The appeal.
     * @return stdClass {target, factor (float|null), grade (float|null), factormin, factormax, grademax, reason,
     *     basefactor, basegrade}
     */
    public static function prefill(stdClass $contribution, stdClass $appeal): stdClass {
        $final = overrides::final_result($contribution, (int)$appeal->userid);
        $date = userdate((int)$appeal->timecreated, get_string('strftimedate', 'langconfig'));
        $base = fn(string $field) => $final && $final->$field !== null ? overrides::value_text((float)$final->$field) : '';
        return (object)[
            'target' => overrides::FACTOR,
            'factor' => $final && $final->factor !== null ? round((float)$final->factor, 2) : null,
            'grade' => $final && $final->grade !== null ? round((float)$final->grade, 2) : null,
            'factormin' => (float)$contribution->factorcapmin,
            'factormax' => (float)$contribution->factorcapmax,
            'grademax' => gradebook::internal_max($contribution),
            'reason' => get_string('appeals_proposal_reason', 'mod_contribution', $date),
            'basefactor' => $base('factor'),
            'basegrade' => $base('grade'),
        ];
    }

    /**
     * The change chosen in the decision form, or null for none.
     *
     * @param stdClass $data The form's data: target, factor, grade, reason, and the values it was built from
     *     (basefactor, basegrade).
     * @return stdClass|null {target, value, reason, base (the stored value of the target the form was built from, '' for
     *     none, or null when the form did not carry it)}
     */
    public static function from_form(stdClass $data): ?stdClass {
        $target = (string)($data->target ?? self::NONE);
        if ($target === self::NONE) {
            return null;
        }
        $field = $target === overrides::GRADE ? 'grade' : 'factor';
        $value = isset($data->$field) && $data->$field !== '' && $data->$field !== null ? (float)$data->$field : null;
        $base = $data->{'base' . $field} ?? null;
        $base = $base === null ? null : trim((string)$base);
        if ($base !== null && $base !== '' && !is_numeric($base)) {
            $base = null;
        }
        return (object)['target' => $target, 'value' => $value, 'reason' => (string)($data->reason ?? ''), 'base' => $base];
    }

    /**
     * Whether a value chosen is the value the form showed, which is no change (the review's finding 1): the stored value
     * itself, or that value to the two decimals the form shows.
     *
     * @param string|null $base The stored value the form was built from ('' or null for none).
     * @param float $value The value chosen.
     * @return bool
     */
    public static function unchanged(?string $base, float $value): bool {
        if ($base === null || $base === '' || !is_numeric($base)) {
            return false;
        }
        return abs((float)$base - $value) < 0.000005 || abs(round((float)$base, 2) - $value) < 0.000001;
    }

    /**
     * Makes the change through the review's overrides (M4.1).
     *
     * A value left as the form showed it is no change: nothing is written or pinned (the review's finding 1). Otherwise
     * the change is made only while the result still has the value the form was built from (`base`; when the caller
     * gives none, the result as it is now): a result changed meanwhile, for example by a rating left out on the review
     * page, is refused inside the activity's lock (err_review_changed) and nothing changes.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $appeal The appeal being upheld.
     * @param stdClass $change {target, value, reason, base (optional)}.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass|null The override row written (applied, or a proposal under the four-eyes rule), or null for no
     *     change.
     * @throws refused When the change is not one of TARGETS, has no value, or the overrides refuse it.
     */
    public static function apply(
        stdClass $contribution,
        stdClass $appeal,
        stdClass $change,
        int $actorid,
        ?array $allowed
    ): ?stdClass {
        $target = (string)($change->target ?? '');
        if ($target === self::NONE) {
            return null;
        }
        if (!in_array($target, self::TARGETS, true)) {
            throw new refused('appeals_err_target');
        }
        $base = isset($change->base) && $change->base !== null ? trim((string)$change->base) : null;
        if (!isset($change->value) || !is_numeric($change->value)) {
            if ($base === '') {
                // The form had no value to fill in and none was typed: no change.
                return null;
            }
            throw new refused('appeals_err_value');
        }
        $userid = (int)$appeal->userid;
        $reason = (string)($change->reason ?? '');
        $field = $target === overrides::FACTOR ? 'factor' : 'grade';
        if ($base === null) {
            $final = overrides::final_result($contribution, $userid);
            $base = $final && $final->$field !== null ? overrides::value_text((float)$final->$field) : '';
        }
        if (self::unchanged($base, (float)$change->value)) {
            return null;
        }
        // One path for every change (Section 13.3): under the four-eyes rule the change is a proposal that another
        // teacher approves; otherwise it takes effect at once, as the review's changes do (M6-05, M6-06).
        $propose = overrides::must_propose(\mod_contribution\local\round\round_manager::get_context($contribution), $actorid);
        if ($target === overrides::FACTOR) {
            return overrides::set_factor(
                $contribution,
                $userid,
                (float)$change->value,
                $reason,
                $actorid,
                $allowed,
                $propose,
                $base
            );
        }
        return overrides::set_grade($contribution, $userid, (float)$change->value, $reason, $actorid, $allowed, $propose, $base);
    }

    /**
     * Voids an entry made on a student's behalf after the student's dispute (SPEC 21.10): the same path as the change an
     * upheld appeal makes, through the review's overrides with the four-eyes rule (Section 13.3, M6-06), so a teacher who
     * must propose makes a proposal that another teacher approves, and otherwise the void takes effect at once. The
     * reason is the review's (at least 20 characters).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $entry The row of contribution_onbehalf, disputed.
     * @param string $reason Why.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return stdClass The override row written (applied, or a proposal under the four-eyes rule).
     * @throws refused When the student is outside the teacher's groups, the reason is too short, or the entry is not
     *     disputed.
     */
    public static function void_entry(
        stdClass $contribution,
        stdClass $entry,
        string $reason,
        int $actorid,
        ?array $allowed
    ): stdClass {
        if (!\mod_contribution\local\onbehalf\entries::in_groups($contribution, $entry, $allowed)) {
            throw new refused('err_groupslimited');
        }
        $propose = overrides::must_propose(\mod_contribution\local\round\round_manager::get_context($contribution), $actorid);
        return overrides::void_entry($contribution, $entry, $reason, $actorid, $propose);
    }

    /**
     * The change an upheld appeal made, or null.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $appeal The appeal.
     * @return stdClass|null The override row.
     */
    public static function made(stdClass $contribution, stdClass $appeal): ?stdClass {
        global $DB;
        if (!(int)$appeal->overrideid) {
            return null;
        }
        return $DB->get_record('contribution_override', ['id' => $appeal->overrideid, 'contributionid' => $contribution->id])
            ?: null;
    }

    /**
     * The change an upheld appeal made, in words for the student and the teachers ("Factor adjusted from 0.67 to
     * 1.00"), or '' when it made none.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param stdClass $appeal The appeal.
     * @return string Plain text.
     */
    public static function describe(stdClass $contribution, context_module $context, stdClass $appeal): string {
        $row = self::made($contribution, $appeal);
        if (!$row) {
            return '';
        }
        $text = overrides::describe($row, $contribution, $context, false);
        // A proposal under the four-eyes rule waits for a second teacher; a rejected or withdrawn one was not made.
        if ($row->status === overrides::PROPOSED) {
            $text .= ' ' . get_string('appeals_change_waiting', 'mod_contribution');
        } else if (in_array($row->status, [overrides::REJECTED, overrides::WITHDRAWN], true)) {
            $text .= ' ' . get_string('appeals_change_notmade', 'mod_contribution');
        }
        return $text;
    }

    /**
     * What became of the change an upheld appeal started, for the student (their appeals and their privacy export),
     * by the state of the change (the review's finding 2): a proposal still waiting for a second teacher, a change made
     * (in effect, or replaced or taken away since), or a change not made (rejected or withdrawn). No figures: the
     * student reads the values on their results page, where its gates apply. '' when the appeal started no change.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $appeal The appeal.
     * @return string Plain text.
     */
    public static function student_text(stdClass $contribution, stdClass $appeal): string {
        $row = self::made($contribution, $appeal);
        if (!$row) {
            return '';
        }
        if ($row->status === overrides::PROPOSED) {
            return get_string('appeals_changed_waiting', 'mod_contribution');
        }
        if (in_array($row->status, [overrides::REJECTED, overrides::WITHDRAWN], true)) {
            return get_string('appeals_changed_notmade', 'mod_contribution');
        }
        return get_string('appeals_changed', 'mod_contribution');
    }
}
