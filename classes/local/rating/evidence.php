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

namespace mod_contribution\local\rating;

use stdClass;

/**
 * Evidence first (SPEC 23.3, 23.4; the owner's B1 and B2 of 10 December 2026): the round's evidence questions, the
 * answers a rater gives about each person rated on four anchored levels, the split of points the answers propose, and
 * the two confidential nominations.
 *
 * - A question has a text, four anchors (one line each of what never, sometimes, mostly and always mean) and a weight.
 *   A new within-team round starts with the site's six (the words in language strings, the weights site settings
 *   evidence_q1 to evidence_q6, 0 leaving a question out); the round dialogue edits them until the round opens.
 * - The proposal (points rounds): each person's score is the weighted sum of their levels; their share of the total is
 *   their score over the sum of the scores, in whole points by the largest remainder (ties of the remainder go to the
 *   person shown first), so it always adds up to the total; all-zero answers give equal shares (DECISIONS R103-B-06).
 * - A person whose points differ from the proposal by more than the tolerance (site setting evidence_tolerance, points
 *   per 100 of the total) needs a reason of at least MINREASON characters.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class evidence {
    /** @var int[] The levels: never, sometimes, mostly, always. */
    const LEVELS = [0, 1, 2, 3];
    /** @var int How many questions the site ships. */
    const DEFAULT_COUNT = 6;
    /** @var string[] The nominations: who contributed most, who the rater would want on their next team. */
    const NOMINATIONS = ['most', 'next'];
    /** @var int The shortest reason for points that differ from the proposal, and for confirming a flat split. */
    const MINREASON = 10;
    /** @var int The shipped tolerance, points per 100 of the total. */
    const TOLERANCE_DEFAULT = 10;
    /** @var int The longest question text. */
    const MAXTEXT = 255;

    /**
     * A round's questions, in order.
     *
     * @param int $roundid The round.
     * @return stdClass[] id => {id, sortorder, text, anchors (four strings), weight}
     */
    public static function questions(int $roundid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('contribution_question', ['roundid' => $roundid], 'sortorder, id') as $question) {
            $out[(int)$question->id] = self::shape($question);
        }
        return $out;
    }

    /**
     * A stored question in the shape the code reads: four anchors always (a missing line is the level's name).
     *
     * @param stdClass $question The row.
     * @return stdClass
     */
    public static function shape(stdClass $question): stdClass {
        $anchors = is_array($question->anchors) ? $question->anchors : json_decode((string)$question->anchors, true);
        $anchors = is_array($anchors) ? array_values($anchors) : [];
        $out = [];
        foreach (self::LEVELS as $level) {
            $line = trim((string)($anchors[$level] ?? ''));
            $out[] = $line;
        }
        return (object)['id' => (int)($question->id ?? 0), 'sortorder' => (int)($question->sortorder ?? 0),
            'text' => (string)$question->text, 'anchors' => $out, 'weight' => (float)($question->weight ?? 1)];
    }

    /**
     * The name of a level.
     *
     * @param int $level 0 to 3.
     * @return string
     */
    public static function level_name(int $level): string {
        return get_string('evidence_level' . $level, 'mod_contribution');
    }

    /**
     * The questions a new within-team round starts with: the site's, those with a weight above 0, in order.
     *
     * @return stdClass[] Items {text, anchors, weight}.
     */
    public static function default_questions(): array {
        $out = [];
        for ($i = 1; $i <= self::DEFAULT_COUNT; $i++) {
            $weight = get_config('mod_contribution', 'evidence_q' . $i);
            $weight = $weight === false || $weight === null || $weight === '' || !is_numeric($weight) ? 1.0 : (float)$weight;
            if ($weight <= 0) {
                continue;
            }
            $anchors = [];
            foreach (self::LEVELS as $level) {
                $anchors[] = get_string('evidence_q' . $i . '_a' . $level, 'mod_contribution');
            }
            $out[] = (object)['text' => get_string('evidence_q' . $i, 'mod_contribution'), 'anchors' => $anchors,
                'weight' => min(999.0, $weight)];
        }
        return $out;
    }

    /**
     * Checks questions as the round dialogue, a template or the command line give them.
     *
     * @param array $questions Items {text, anchors, weight}.
     * @return array Errors by "questions[i]".
     */
    public static function validate(array $questions): array {
        $errors = [];
        foreach (array_values($questions) as $i => $question) {
            $question = (object)$question;
            $text = trim((string)($question->text ?? ''));
            if ($text === '') {
                continue;
            }
            $weight = $question->weight ?? 1;
            if (\core_text::strlen($text) > self::MAXTEXT) {
                $errors["questions[{$i}]"] = get_string('err_question_long', 'mod_contribution', self::MAXTEXT);
            } else if (!is_numeric($weight) || (float)$weight < 0 || (float)$weight > 999) {
                $errors["questions[{$i}]"] = get_string('err_question_weight', 'mod_contribution');
            }
        }
        return $errors;
    }

    /**
     * Saves a round's questions by id: listed ones are updated or added in order, the others deleted with their
     * answers. A question without text is left out.
     *
     * @param stdClass $round The round.
     * @param array $questions Items {id (0 or missing for a new one), text, anchors (four lines), weight}, in order.
     * @return void
     */
    public static function save_questions(stdClass $round, array $questions): void {
        global $DB;
        $existing = $DB->get_records('contribution_question', ['roundid' => $round->id]);
        $kept = [];
        $position = 0;
        foreach ($questions as $item) {
            $item = (object)$item;
            $text = trim((string)($item->text ?? ''));
            if ($text === '') {
                continue;
            }
            $anchors = self::shape((object)['text' => $text, 'anchors' => $item->anchors ?? []])->anchors;
            $record = (object)[
                'roundid' => $round->id,
                'sortorder' => $position++,
                'text' => \core_text::substr($text, 0, self::MAXTEXT),
                'anchors' => json_encode($anchors, JSON_UNESCAPED_UNICODE),
                'weight' => round(max(0.0, min(999.0, (float)($item->weight ?? 1))), 3),
            ];
            $id = (int)($item->id ?? 0);
            if ($id && isset($existing[$id])) {
                $record->id = $id;
                $DB->update_record('contribution_question', $record);
                $kept[$id] = true;
            } else {
                $DB->insert_record('contribution_question', $record);
            }
        }
        foreach (array_keys($existing) as $id) {
            if (!isset($kept[$id])) {
                $DB->delete_records('contribution_answer', ['questionid' => $id]);
                $DB->delete_records('contribution_question', ['id' => $id]);
            }
        }
    }

    /**
     * Deletes the questions of a round and every answer to them.
     *
     * @param int $roundid The round.
     * @return void
     */
    public static function delete_questions(int $roundid): void {
        global $DB;
        $DB->delete_records_select(
            'contribution_answer',
            'questionid IN (SELECT id FROM {contribution_question} WHERE roundid = :roundid)',
            ['roundid' => $roundid]
        );
        $DB->delete_records('contribution_question', ['roundid' => $roundid]);
    }

    /**
     * Deletes the answers and nominations of the submissions a condition selects (the one path for deleting them with
     * ratings: a round, an activity, a reset, old drafts, a person's data).
     *
     * @param string $select A condition on contribution_submission (no alias), e.g. "roundid = :roundid".
     * @param array $params Its parameters.
     * @return void
     */
    public static function delete_for_submissions(string $select, array $params): void {
        global $DB;
        foreach (['contribution_answer', 'contribution_nomination'] as $table) {
            $DB->delete_records_select(
                $table,
                "submissionid IN (SELECT id FROM {contribution_submission} WHERE $select)",
                $params
            );
        }
    }

    /**
     * Whether a round asks for the nominations: switched on, in a round whose raters rate their own team, not a
     * self-placement round.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function nominations_on(stdClass $round): bool {
        if (empty($round->nominations)) {
            return false;
        }
        $type = \mod_contribution\local\round\round_manager::get_type((string)$round->roundtype);
        return $type->rates_own_team() && !$type->allows_self();
    }

    /**
     * A person's evidence score: the weighted sum of their levels; a question not answered counts 0.
     *
     * @param stdClass[] $questions The round's questions, by id.
     * @param array $levels questionid => level.
     * @return float
     */
    public static function score(array $questions, array $levels): float {
        $sum = 0.0;
        foreach ($questions as $id => $question) {
            $level = (int)($levels[$id] ?? 0);
            $sum += max(0.0, (float)$question->weight) * max(0, min(3, $level));
        }
        return $sum;
    }

    /**
     * Whole numbers by the largest remainder: each key's share of the total by its weight, rounded down, then the points
     * left go one each to the largest remainders, ties to the key given first. All weights 0 (or none above 0) share
     * equally.
     *
     * @param float[] $weights key => weight, in the order shown.
     * @param int $total The total.
     * @return int[] key => points, adding up to the total.
     */
    public static function largest_remainder(array $weights, int $total): array {
        if (!$weights) {
            return [];
        }
        $weights = array_map(fn($w) => max(0.0, (float)$w), $weights);
        $sum = array_sum($weights);
        if ($sum <= 0) {
            $weights = array_fill_keys(array_keys($weights), 1.0);
            $sum = count($weights);
        }
        $out = [];
        $remainders = [];
        $position = 0;
        foreach ($weights as $key => $weight) {
            $exact = $total * $weight / $sum;
            $out[$key] = (int)floor($exact + 1e-9);
            $remainders[] = ['key' => $key, 'rest' => $exact - $out[$key], 'position' => $position++];
        }
        usort($remainders, fn($a, $b) => (round($b['rest'], 9) <=> round($a['rest'], 9)) ?: $a['position'] <=> $b['position']);
        $left = $total - array_sum($out);
        foreach ($remainders as $item) {
            if ($left <= 0) {
                break;
            }
            $out[$item['key']]++;
            $left--;
        }
        return $out;
    }

    /**
     * The split the answers propose for one card: each observed person's score as a share of the total.
     *
     * @param stdClass[] $questions The round's questions, by id.
     * @param array $answers allocationid => [questionid => level].
     * @param int[] $allocationids The people of the card who are rated (observed), in the order shown.
     * @param int $total The points to share.
     * @return int[] allocationid => points.
     */
    public static function proposal(array $questions, array $answers, array $allocationids, int $total): array {
        $weights = [];
        foreach ($allocationids as $allocationid) {
            $weights[(int)$allocationid] = self::score($questions, $answers[(int)$allocationid] ?? []);
        }
        return self::largest_remainder($weights, $total);
    }

    /**
     * The tolerance in points for a total: the site's points per 100, scaled.
     *
     * @param int $total The points to share.
     * @return float
     */
    public static function tolerance(int $total): float {
        $setting = get_config('mod_contribution', 'evidence_tolerance');
        $per100 = $setting === false || $setting === null || $setting === '' || !is_numeric($setting)
            ? self::TOLERANCE_DEFAULT : max(0.0, min(100.0, (float)$setting));
        return $per100 * $total / 100;
    }

    /**
     * What a submission holds: the answers and the nominations.
     *
     * @param int $submissionid The submission.
     * @return array [answers (allocationid => [questionid => level]), nominations (kind => user id)]
     */
    public static function load(int $submissionid): array {
        global $DB;
        $answers = [];
        foreach ($DB->get_records('contribution_answer', ['submissionid' => $submissionid], 'id') as $row) {
            $answers[(int)$row->allocationid][(int)$row->questionid] = (int)$row->level;
        }
        $nominations = [];
        foreach ($DB->get_records('contribution_nomination', ['submissionid' => $submissionid], 'id') as $row) {
            $nominations[(string)$row->kind] = (int)$row->rateeid;
        }
        return [$answers, $nominations];
    }

    /**
     * Stores the answers and nominations of a submission: answers for the task's pairs and the round's questions only,
     * updated in place; the nominations the round asks for. What is no longer given is removed.
     *
     * @param int $submissionid The submission.
     * @param task $task The rater's task.
     * @param extras $extras What the rater gave.
     * @return void
     */
    public static function store(int $submissionid, task $task, extras $extras): void {
        global $DB;
        $existing = [];
        foreach ($DB->get_records('contribution_answer', ['submissionid' => $submissionid]) as $row) {
            $existing[$row->allocationid . ':' . $row->questionid] = $row;
        }
        $stored = $task->stored_rows();
        foreach ($extras->answers as $allocationid => $levels) {
            if (!isset($stored[$allocationid])) {
                continue;
            }
            foreach ($levels as $questionid => $level) {
                if (!isset($task->questions[$questionid]) || !in_array($level, self::LEVELS, true)) {
                    continue;
                }
                $key = $allocationid . ':' . $questionid;
                if (isset($existing[$key])) {
                    if ((int)$existing[$key]->level !== $level) {
                        $DB->set_field('contribution_answer', 'level', $level, ['id' => $existing[$key]->id]);
                    }
                    unset($existing[$key]);
                } else {
                    $DB->insert_record('contribution_answer', (object)['submissionid' => $submissionid,
                        'allocationid' => $allocationid, 'questionid' => $questionid, 'level' => $level]);
                }
            }
        }
        foreach ($existing as $row) {
            $DB->delete_records('contribution_answer', ['id' => $row->id]);
        }
        $DB->delete_records('contribution_nomination', ['submissionid' => $submissionid]);
        if (self::nominations_on($task->round)) {
            foreach (self::NOMINATIONS as $kind) {
                if (array_key_exists($kind, $extras->nominations)) {
                    $DB->insert_record('contribution_nomination', (object)['submissionid' => $submissionid, 'kind' => $kind,
                        'rateeid' => (int)$extras->nominations[$kind]]);
                }
            }
        }
    }

    /**
     * The team-mates a rater may nominate: the people of their own team's card other than themselves.
     *
     * @param task $task The task.
     * @return string[] user id => label, in the order shown.
     */
    public static function nominees(task $task): array {
        $out = [];
        foreach ($task->cards as $card) {
            if (!$card->own) {
                continue;
            }
            foreach ($card->rows as $row) {
                if (!$row->isself && $row->allocationid) {
                    $out[(int)$row->rateeid] = $row->label;
                }
            }
        }
        return $out;
    }

    /**
     * Counts of nominations per person in some rounds, for teachers (never for students, SPEC 23.4): submitted
     * submissions only.
     *
     * @param int[] $roundids The rounds.
     * @param int[]|null $userids Only these people, or null for everyone named.
     * @return array userid => {most, next}
     */
    public static function counts(array $roundids, ?array $userids = null): array {
        global $DB;
        if (!$roundids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $roundids), SQL_PARAMS_NAMED, 'r');
        $where = "s.roundid $in AND s.status IN ('submitted', 'late', 'lowquality') AND n.rateeid > 0";
        if ($userids !== null) {
            if (!$userids) {
                return [];
            }
            [$uin, $uparams] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED, 'u');
            $where .= " AND n.rateeid $uin";
            $params += $uparams;
        }
        $rows = $DB->get_recordset_sql(
            "SELECT n.id, n.rateeid, n.kind
               FROM {contribution_nomination} n
               JOIN {contribution_submission} s ON s.id = n.submissionid
              WHERE $where",
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $userid = (int)$row->rateeid;
            $out[$userid] = $out[$userid] ?? (object)['most' => 0, 'next' => 0];
            if (in_array((string)$row->kind, self::NOMINATIONS, true)) {
                $out[$userid]->{$row->kind}++;
            }
        }
        $rows->close();
        return $out;
    }

    /**
     * How often the raters of a team said "I would rather not say" (stored as nobody, SPEC 23.4: allowed but counted,
     * G2-17), per question, in some rounds: submitted submissions of raters who rated the team.
     *
     * @param int[] $roundids The rounds.
     * @param int $groupid The team.
     * @return stdClass {most, next}
     */
    public static function abstentions(array $roundids, int $groupid): stdClass {
        global $DB;
        $out = (object)['most' => 0, 'next' => 0];
        if (!$roundids || $groupid <= 0) {
            return $out;
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $roundids), SQL_PARAMS_NAMED, 'r');
        $rows = $DB->get_records_sql(
            "SELECT n.kind, COUNT(1) AS total
               FROM {contribution_nomination} n
               JOIN {contribution_submission} s ON s.id = n.submissionid
              WHERE s.roundid $in AND s.status IN ('submitted', 'late', 'lowquality') AND n.rateeid = 0
                    AND EXISTS (SELECT 1 FROM {contribution_allocation} a
                                 WHERE a.roundid = s.roundid AND a.raterid = s.raterid AND a.rateegroupid = :groupid)
           GROUP BY n.kind",
            $params + ['groupid' => $groupid]
        );
        foreach ($rows as $row) {
            if (in_array((string)$row->kind, self::NOMINATIONS, true)) {
                $out->{$row->kind} = (int)$row->total;
            }
        }
        return $out;
    }
}
