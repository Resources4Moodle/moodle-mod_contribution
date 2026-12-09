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

use mod_contribution\local\calculation\team_grades;
use mod_contribution\local\gradebook;
use mod_contribution\local\group_access;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\rules\membership;
use stdClass;

/**
 * A round's progress at a glance (the owner's look of 29 Nov 2026, OL-3; DECISIONS M5.2-01 to M5.2-04): each pair's
 * status as a mark, shown by colour and by shape, never by colour alone, and the number of raters with each mark,
 * with the teams whose team grades have come from a linked activity.
 *
 * A pair's mark is its rater's effective status (status::for_round(): approved excusals, the person's own dates and
 * dependency blocks included), so every pair of a rater has the same mark:
 *
 * | mark | rater's status | shown as |
 * |---|---|---|
 * | submitted | submitted, late, or low quality that only takes off a partial penalty | green check |
 * | draft | draft saved | amber pencil |
 * | notstarted | nothing saved, still time | grey empty circle |
 * | excused | an approved excusal (also when they had submitted) | blue E |
 * | missed | not submitted by their own cut-off, or low quality that the round treats as missed | red cross |
 * | notrequired | blocked by a dependency, no required pairs, or no longer active in the round | grey slashed circle |
 *
 * The marks are one table (MARKS): the glyphs and the CSS classes that colour them (styles.css) change in one place;
 * the excused letter is a language string, so it can follow the language.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class progress {
    /** @var string Ratings submitted. */
    const SUBMITTED = 'submitted';
    /** @var string A draft saved, not submitted yet. */
    const DRAFT = 'draft';
    /** @var string Nothing saved yet, and still time. */
    const NOTSTARTED = 'notstarted';
    /** @var string Excused. */
    const EXCUSED = 'excused';
    /** @var string Not submitted by the person's cut-off. */
    const MISSED = 'missed';
    /** @var string Not required to rate. */
    const NOTREQUIRED = 'notrequired';

    /**
     * @var array[] The marks, in the order of the legend and of the summary: the glyph that gives the mark its shape
     *     (null: a language string, mark_<mark>_glyph) and the CSS class that colours it.
     */
    const MARKS = [
        self::SUBMITTED => ['glyph' => "\u{2713}", 'class' => 'mod_contribution-mark-submitted'],
        self::DRAFT => ['glyph' => "\u{270E}", 'class' => 'mod_contribution-mark-draft'],
        self::NOTSTARTED => ['glyph' => "\u{25CB}", 'class' => 'mod_contribution-mark-notstarted'],
        self::EXCUSED => ['glyph' => null, 'class' => 'mod_contribution-mark-excused'],
        self::MISSED => ['glyph' => "\u{2717}", 'class' => 'mod_contribution-mark-missed'],
        self::NOTREQUIRED => ['glyph' => "\u{2298}", 'class' => 'mod_contribution-mark-notrequired'],
    ];

    /** @var string[] The marks the legend always shows; the others only when a pair has them. */
    const ALWAYS_SHOWN = [self::SUBMITTED, self::DRAFT, self::NOTSTARTED, self::EXCUSED, self::MISSED];

    /**
     * The mark of a rater's effective status.
     *
     * @param string $status The effective status (status::for_round()).
     * @param stdClass $round The round (its quality mode).
     * @return string One of the MARKS keys.
     */
    public static function mark_of(string $status, stdClass $round): string {
        if (status::counts_as_missed($status, $round)) {
            return self::MISSED;
        }
        return match ($status) {
            status::SUBMITTED, status::LATE, status::LOWQUALITY => self::SUBMITTED,
            status::DRAFT => self::DRAFT,
            status::NOTSTARTED => self::NOTSTARTED,
            status::EXCUSED => self::EXCUSED,
            default => self::NOTREQUIRED,
        };
    }

    /**
     * A rater's status in words, for the text alternative of their marks: the status itself (submitted late, did not
     * pass the quality check ...), and for an excused rater whether their ratings were submitted anyway.
     *
     * @param stdClass $rater {status (effective), stored (the submission row's status, or null)}.
     * @param stdClass $round The round.
     * @return string
     */
    public static function status_text(stdClass $rater, stdClass $round): string {
        $status = (string)$rater->status;
        if ($status === status::LOWQUALITY && status::counts_as_missed($status, $round)) {
            $key = 'submission_lowqualitymissed';
        } else if ($status === status::EXCUSED && in_array((string)$rater->stored, status::SUBMITTEDLIKE, true)) {
            $key = 'submission_excusedsubmitted';
        } else {
            $key = 'submission_' . clean_param($status, PARAM_ALPHA);
        }
        return get_string_manager()->string_exists($key, 'mod_contribution') ? get_string($key, 'mod_contribution') : s($status);
    }

    /**
     * The glyph of a mark.
     *
     * @param string $mark One of the MARKS keys.
     * @return string
     */
    public static function glyph(string $mark): string {
        $glyph = self::MARKS[$mark]['glyph'] ?? null;
        return $glyph ?? get_string('mark_' . $mark . '_glyph', 'mod_contribution');
    }

    /**
     * A mark for a template.
     *
     * @param string $mark One of the MARKS keys.
     * @return array {key, glyph, class, name}
     */
    public static function export_mark(string $mark): array {
        return [
            'key' => $mark,
            'glyph' => self::glyph($mark),
            'class' => self::MARKS[$mark]['class'],
            'name' => get_string('mark_' . $mark, 'mod_contribution'),
        ];
    }

    /**
     * The legend of the marks: the marks always shown, and the others when some pair has them.
     *
     * @param string[] $present The marks the pairs on the page have.
     * @return array[] export_mark() of each, in the order of MARKS.
     */
    public static function legend(array $present): array {
        $out = [];
        foreach (array_keys(self::MARKS) as $mark) {
            if (in_array($mark, self::ALWAYS_SHOWN, true) || in_array($mark, $present, true)) {
                $out[] = self::export_mark($mark);
            }
        }
        return $out;
    }

    /**
     * The raters of an opened round with their effective and stored statuses; nothing before it opens.
     *
     * @param stdClass $round The round.
     * @param int[]|null $raterids Only these raters, or null for everyone with pairs.
     * @param int|null $now The time.
     * @return stdClass[] userid => {status, stored}
     */
    public static function raters(stdClass $round, ?array $raterids = null, ?int $now = null): array {
        $out = [];
        foreach (status::for_round($round, $raterids, $now) as $userid => $rater) {
            $out[(int)$userid] = (object)['status' => (string)$rater->status, 'stored' => $rater->stored];
        }
        return $out;
    }

    /**
     * The progress of an opened round: how many raters have each mark, and, when the team grade comes from a
     * linked activity, how many teams' grades have come in. A viewer limited to their own groups counts only the
     * people and teams of those groups. Null before the round opens: there is nothing to count yet.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param membership $membership The round's membership (its snapshot once it has opened).
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for all.
     * @param int|null $now The time.
     * @return stdClass|null {raters (everyone counted), counts (mark => count, every mark), teamgrades
     *     (team_grades_received())}
     */
    public static function summary(
        stdClass $contribution,
        stdClass $round,
        membership $membership,
        ?array $allowed = null,
        ?int $now = null
    ): ?stdClass {
        if (!lifecycle::is_locked($round)) {
            return null;
        }
        $raters = self::raters($round, null, $now);
        if ($allowed !== null) {
            $raters = array_intersect_key($raters, array_flip(group_access::people_of($membership, $allowed)));
        }
        $counts = array_fill_keys(array_keys(self::MARKS), 0);
        foreach ($raters as $rater) {
            $counts[self::mark_of($rater->status, $round)]++;
        }
        return (object)[
            'raters' => count($raters),
            'counts' => $counts,
            'teamgrades' => self::team_grades_received($contribution, $membership, $allowed),
        ];
    }

    /**
     * How many teams' grades have come from the grader, when the team grade is read from a linked activity: with the
     * median of the members' grades (team_grades::LINKED_MEDIAN) a team's grade is there once one member has a
     * grade; with each member's own grade (team_grades::LINKED_EACH), once every member has one. Only the teams of
     * the viewer's groups when limited to them. Null for the other sources (typed by the teacher, or the full grade).
     *
     * @param stdClass $contribution The activity (teamgradesource, linkedcmid, course).
     * @param membership $membership The round's membership.
     * @param int[]|null $allowed The viewer's groups when limited to them, or null for all.
     * @return stdClass|null {activity (the linked activity's name, or ''), received, teams, problem (null, or
     *     gradebook::LINKED_MISSING or LINKED_NOGRADES: then nothing can come in)}
     */
    public static function team_grades_received(
        stdClass $contribution,
        membership $membership,
        ?array $allowed = null
    ): ?stdClass {
        $source = (string)($contribution->teamgradesource ?? team_grades::MANUAL);
        if (!team_grades::is_linked($source)) {
            return null;
        }
        $teams = array_filter($membership->get_teams(), fn($team) => !empty($team->members));
        if ($allowed !== null) {
            $teams = array_intersect_key($teams, array_flip($allowed));
        }
        $people = [];
        foreach ($teams as $team) {
            foreach ($team->members as $userid) {
                $people[(int)$userid] = (int)$userid;
            }
        }
        [$grades, $problem] = gradebook::linked_grades(
            $contribution,
            array_values($people),
            gradebook::internal_max($contribution)
        );
        $received = 0;
        if ($problem === null) {
            foreach ($teams as $team) {
                $given = 0;
                foreach ($team->members as $userid) {
                    $given += ($grades[(int)$userid] ?? null) === null ? 0 : 1;
                }
                $complete = $source === team_grades::LINKED_EACH ? $given === count($team->members) : $given > 0;
                $received += $complete ? 1 : 0;
            }
        }
        return (object)[
            'activity' => self::linked_name($contribution),
            'received' => $received,
            'teams' => count($teams),
            'problem' => $problem,
        ];
    }

    /**
     * The name of the linked activity, or '' when it is gone.
     *
     * @param stdClass $contribution The activity.
     * @return string
     */
    protected static function linked_name(stdClass $contribution): string {
        $cmid = (int)($contribution->linkedcmid ?? 0);
        $cms = $cmid ? get_fast_modinfo((int)$contribution->course)->get_cms() : [];
        if (!isset($cms[$cmid])) {
            return '';
        }
        return format_string($cms[$cmid]->name, true, ['context' => \context_module::instance($cmid)]);
    }
}
