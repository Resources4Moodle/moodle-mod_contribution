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

use mod_contribution\rank\registry as methods;
use stdClass;

/**
 * The quality check of a submission (Section 9.7, fake participation), on submit and when the round closes.
 *
 * Four rules, each adding a reason code; their thresholds, and whether each rule is used, are site
 * settings (Site administration > Plugins > Activity modules > Contribution 360):
 *
 * | code | rule |
 * |---|---|
 * | unchanged | the order shown was never changed, and the list has at least 3 people |
 * | toofast | the rating page was active for less than 8 seconds per person rated |
 * | copypaste | two or more justifications of the rater are nearly the same (character trigrams, similarity 0.9 or more) |
 * | repeatpattern | the same pattern by the position shown in every round of the activity so far (two or more) |
 *
 * Two or more codes mean the check failed. The round's quality mode decides what follows: "flag" keeps the
 * status and stores the reasons for the teacher; "partial" and "treat as missed" set the status to low
 * quality (with the partial penalty, or the missed penalty). Before their cut-off the student sees the
 * reasons and may submit again, whatever the round says about changes after submitting.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class quality {
    /** @var string The order shown was never changed. */
    const UNCHANGED = 'unchanged';
    /** @var string The page was active for too short a time. */
    const TOOFAST = 'toofast';
    /** @var string Justifications nearly the same. */
    const COPYPASTE = 'copypaste';
    /** @var string The same pattern in every round. */
    const REPEATPATTERN = 'repeatpattern';

    /** @var string[] The rules, in order. */
    const CODES = [self::UNCHANGED, self::TOOFAST, self::COPYPASTE, self::REPEATPATTERN];

    /** @var int How many codes make the check fail. */
    const FAILAT = 2;

    /** @var array The shipped site defaults of the rules' settings. */
    const DEFAULTS = [
        'quality_unchanged' => 1, 'quality_unchangedmin' => 3,
        'quality_toofast' => 1, 'quality_toofastseconds' => 8,
        'quality_copypaste' => 1, 'quality_similarity' => 0.9,
        'quality_repeatpattern' => 1,
    ];

    /**
     * A rule's setting, from the site's configuration or the shipped default.
     *
     * @param string $name A key of DEFAULTS.
     * @return float
     */
    public static function setting(string $name): float {
        $value = get_config('mod_contribution', $name);
        return $value === false || $value === null || $value === '' ? (float)self::DEFAULTS[$name] : (float)$value;
    }

    /**
     * The reason codes stored with a submission.
     *
     * @param string|null $json The submission's qualityflags.
     * @return string[]
     */
    public static function decode(?string $json): array {
        $codes = $json ? json_decode($json, true) : null;
        return is_array($codes) ? array_values(array_intersect(self::CODES, $codes)) : [];
    }

    /**
     * Whether reason codes make the check fail.
     *
     * @param string[] $codes The codes.
     * @return bool
     */
    public static function failed(array $codes): bool {
        return count(array_unique($codes)) >= self::FAILAT;
    }

    /**
     * The reason codes of a submission.
     *
     * @param stdClass $round The round.
     * @param stdClass $submission The submission (submitted).
     * @return string[]
     */
    public static function check(stdClass $round, stdClass $submission): array {
        global $DB;
        $pairs = $DB->get_records_sql(
            "SELECT a.id, a.rateeid, a.rateegroupid, a.displayorder
               FROM {contribution_allocation} a
              WHERE a.roundid = :roundid AND a.raterid = :raterid
           ORDER BY a.rateegroupid, a.displayorder, a.id",
            ['roundid' => $round->id, 'raterid' => $submission->raterid]
        );
        $ratings = $DB->get_records('contribution_rating', ['submissionid' => $submission->id], 'id');
        $rated = [];
        $texts = [];
        foreach ($ratings as $rating) {
            if (!isset($pairs[$rating->allocationid])) {
                continue;
            }
            // A person counts as rated with a value in any criterion; a "couldn't observe" mark is not a rating
            // (audit item #56: criteria and scale rounds keep their values per criterion).
            if ($rating->value !== null && empty($rating->notobserved)) {
                $rated[(int)$rating->allocationid] = true;
            }
            if ((int)$rating->criterionid === 0) {
                $text = trim((string)$rating->justification);
                if (\core_text::strlen($text) >= 10) {
                    $texts[] = $text;
                }
            }
        }
        $count = count($rated);
        $codes = [];
        if (
            self::setting('quality_unchanged') && empty($submission->orderchanged)
                && $count >= (int)self::setting('quality_unchangedmin') && self::follows_shown_order($round, $submission)
        ) {
            $codes[] = self::UNCHANGED;
        }
        if (
            self::setting('quality_toofast') && $count
                && (int)$submission->secondsactive < self::setting('quality_toofastseconds') * $count
        ) {
            $codes[] = self::TOOFAST;
        }
        if (self::setting('quality_copypaste') && self::has_copies($texts, self::setting('quality_similarity'))) {
            $codes[] = self::COPYPASTE;
        }
        if (self::setting('quality_repeatpattern') && self::repeats_pattern($round, (int)$submission->raterid)) {
            $codes[] = self::REPEATPATTERN;
        }
        return $codes;
    }

    /**
     * Runs the check on a rater's submission and stores what follows: the reason codes, and the status
     * low quality (or back to submitted or late when it passes now).
     *
     * @param stdClass $round The round.
     * @param int $raterid The rater.
     * @return stdClass|null {codes, failed, status} or null when there is no submission to check.
     */
    public static function apply(stdClass $round, int $raterid): ?stdClass {
        global $DB;
        $submission = $DB->get_record('contribution_submission', ['roundid' => $round->id, 'raterid' => $raterid]);
        if (!$submission || !in_array($submission->status, status::SUBMITTEDLIKE, true)) {
            return null;
        }
        $codes = self::check($round, $submission);
        $failed = self::failed($codes);
        $mode = (string)($round->qualitymode ?? 'flag');
        $plain = (int)$submission->lateminutes > 0 ? status::LATE : status::SUBMITTED;
        $want = $failed && $mode !== 'flag' ? status::LOWQUALITY : $plain;
        $json = $codes ? json_encode($codes) : null;
        if ($want !== $submission->status || $json !== ($submission->qualityflags ?? null)) {
            $DB->update_record('contribution_submission', (object)['id' => $submission->id, 'status' => $want,
                'qualityflags' => $json]);
        }
        return (object)['codes' => $codes, 'failed' => $failed, 'status' => $want];
    }

    /**
     * Brings the stored statuses of a round's submissions in step with its quality mode now, from the reasons
     * stored with each submission (the check is not run again, so today's thresholds change nothing): low quality
     * when the check failed and the mode does more than flag, otherwise submitted or late. The mode can change
     * only while the round has not finished (DECISIONS M5.1-03, audit item #16).
     *
     * @param stdClass $round The round.
     * @return int How many statuses changed.
     */
    public static function restatus(stdClass $round): int {
        global $DB;
        $mode = (string)($round->qualitymode ?? 'flag');
        [$in, $params] = $DB->get_in_or_equal(status::SUBMITTEDLIKE, SQL_PARAMS_NAMED);
        $params['roundid'] = $round->id;
        $changed = 0;
        $subs = $DB->get_records_select(
            'contribution_submission',
            "roundid = :roundid AND status $in",
            $params,
            '',
            'id, status, lateminutes, qualityflags'
        );
        foreach ($subs as $sub) {
            $failed = self::failed(self::decode($sub->qualityflags ?? null));
            $plain = (int)$sub->lateminutes > 0 ? status::LATE : status::SUBMITTED;
            $want = $failed && $mode !== 'flag' ? status::LOWQUALITY : $plain;
            if ($want !== $sub->status) {
                $DB->set_field('contribution_submission', 'status', $want, ['id' => $sub->id]);
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * The reasons in plain words, for the student (when the check failed and the round does more than flag)
     * and for the teacher.
     *
     * @param string[] $codes The codes.
     * @return string[]
     */
    public static function reasons(array $codes): array {
        return array_map(fn($code) => get_string('quality_reason_' . $code, 'mod_contribution'), $codes);
    }

    /**
     * Whether two of the texts are nearly the same.
     *
     * @param string[] $texts The rater's justifications.
     * @param float $threshold The similarity from which two count as copies (0 to 1).
     * @return bool
     */
    public static function has_copies(array $texts, float $threshold): bool {
        $grams = array_map([self::class, 'trigrams'], $texts);
        $n = count($grams);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if (self::jaccard($grams[$i], $grams[$j]) >= $threshold) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The similarity of two texts: the Jaccard index of their character trigrams (0 to 1).
     *
     * @param string $a One text.
     * @param string $b The other.
     * @return float
     */
    public static function similarity(string $a, string $b): float {
        return self::jaccard(self::trigrams($a), self::trigrams($b));
    }

    /**
     * The character trigrams of a text, lower case, spaces collapsed.
     *
     * @param string $text The text.
     * @return array trigram => true
     */
    protected static function trigrams(string $text): array {
        $text = \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $text)));
        $length = \core_text::strlen($text);
        $out = [];
        for ($i = 0; $i + 3 <= $length; $i++) {
            $out[\core_text::substr($text, $i, 3)] = true;
        }
        if (!$out && $text !== '') {
            $out[$text] = true;
        }
        return $out;
    }

    /**
     * The Jaccard index of two sets.
     *
     * @param array $a One set (keys).
     * @param array $b The other.
     * @return float
     */
    protected static function jaccard(array $a, array $b): float {
        if (!$a && !$b) {
            return 0.0;
        }
        $union = count($a + $b);
        return $union ? count(array_intersect_key($a, $b)) / $union : 0.0;
    }

    /**
     * Whether a rater gave the same pattern by the position shown in every round of the activity so far
     * that they submitted (at least two rounds, including this one): for each list, the positions shown,
     * from the highest score down.
     *
     * @param stdClass $round The round.
     * @param int $raterid The rater.
     * @return bool
     */
    public static function repeats_pattern(stdClass $round, int $raterid): bool {
        global $DB;
        $patterns = [];
        foreach (\mod_contribution\local\round\round_manager::get_rounds((int)$round->contributionid) as $other) {
            if ((int)$other->sortorder > (int)$round->sortorder && (int)$other->id !== (int)$round->id) {
                continue;
            }
            $submission = $DB->get_record('contribution_submission', ['roundid' => $other->id, 'raterid' => $raterid]);
            if (!$submission || !in_array($submission->status, status::SUBMITTEDLIKE, true)) {
                continue;
            }
            $pattern = self::pattern($other, $submission);
            if ($pattern !== null) {
                $patterns[] = $pattern;
            }
        }
        return count($patterns) >= 2 && count(array_unique($patterns)) === 1;
    }

    /**
     * The lists of a submission (team card and criterion) with each rated person's score, in the order shown:
     * people with a value, "couldn't observe" marks left out.
     *
     * @param stdClass $round The round.
     * @param stdClass $submission The submission.
     * @return array[] One list each: [{position, score}] in the order shown.
     */
    protected static function scored_lists(stdClass $round, stdClass $submission): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT rt.id, rt.criterionid, rt.value, rt.outof, a.rateeid, a.rateegroupid, a.displayorder
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
              WHERE rt.submissionid = :submissionid AND rt.value IS NOT NULL AND rt.notobserved = 0
           ORDER BY a.rateegroupid, rt.criterionid, a.displayorder, a.id",
            ['submissionid' => $submission->id]
        );
        if (!$rows) {
            return [];
        }
        $name = methods::exists((string)$round->rankmethod) ? (string)$round->rankmethod : methods::DEFAULT;
        $method = methods::get_method($name);
        $config = methods::config($name, $round->rankconfig);
        $lists = [];
        foreach ($rows as $row) {
            $lists[(int)$row->rateegroupid . ':' . (int)$row->criterionid][] = $row;
        }
        $out = [];
        foreach ($lists as $list) {
            $scored = $method->score($config, array_map(fn($r) => (object)['rateeid' => (int)$r->rateeid,
                'criterionid' => (int)$r->criterionid, 'value' => $r->value, 'outof' => (int)$r->outof], $list));
            $shown = [];
            foreach (array_values($list) as $position => $row) {
                $shown[] = ['position' => $position,
                    'score' => round((float)($scored[(int)$row->rateeid][(int)$row->criterionid] ?? 0), 6)];
            }
            $out[] = $shown;
        }
        return $out;
    }

    /**
     * Whether a submission ranks every list exactly in the order it was shown: in every list of two people or
     * more, all scores differ and fall from the first shown to the last (audit item #56: equal ratings are an
     * honest answer, not an unchanged order).
     *
     * @param stdClass $round The round.
     * @param stdClass $submission The submission.
     * @return bool
     */
    public static function follows_shown_order(stdClass $round, stdClass $submission): bool {
        $lists = array_filter(self::scored_lists($round, $submission), fn($list) => count($list) >= 2);
        if (!$lists) {
            return false;
        }
        foreach ($lists as $list) {
            $scores = array_column($list, 'score');
            for ($i = 1; $i < count($scores); $i++) {
                if ($scores[$i] >= $scores[$i - 1]) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * The pattern of a submission: per list (team card and criterion) of two rated people or more whose scores
     * are not all the same, the positions shown from the highest score down, people with equal scores joined by
     * "=" (audit item #56); null when no such list is left.
     *
     * @param stdClass $round The round.
     * @param stdClass $submission The submission.
     * @return string|null
     */
    protected static function pattern(stdClass $round, stdClass $submission): ?string {
        $parts = [];
        foreach (self::scored_lists($round, $submission) as $shown) {
            if (count($shown) < 2 || count(array_unique(array_column($shown, 'score'))) < 2) {
                continue;
            }
            usort($shown, fn($x, $y) => ($y['score'] <=> $x['score']) ?: ($x['position'] <=> $y['position']));
            $part = '';
            foreach ($shown as $i => $item) {
                $tie = $i > 0 && $shown[$i - 1]['score'] === $item['score'];
                $part .= ($i === 0 ? '' : ($tie ? '=' : ',')) . $item['position'];
            }
            $parts[] = $part;
        }
        return $parts ? implode('|', $parts) : null;
    }
}
