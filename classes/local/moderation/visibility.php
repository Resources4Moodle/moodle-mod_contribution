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

namespace mod_contribution\local\moderation;

use mod_contribution\local\participation\dates;
use mod_contribution\local\participation\gates;
use mod_contribution\local\rating\anonymity;
use mod_contribution\local\review\moderation;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\round_settings;
use stdClass;

/**
 * What the people of a comment see of it (the owner's M6-D1 and M6-D2).
 *
 * The person rated sees the comments about them once the round is released, as the round's setting "Comments seen by
 * the person rated" says: without the rater's name (the default), not at all, or with the rater's name. The rater's
 * name is shown only in a round whose raters were told that other students see who wrote their ratings (anonymity
 * "visible", Section 12.1): in any other round the rating page promised anonymity, so the comments are shown without
 * the rater's name whatever the setting says, even when it is changed after raters wrote. The give-to-get feedback gate
 * (Section 9.3) can keep them hidden.
 *
 * The comments come grouped by prompt (Section 12.4, item 4): the justifications, then the answers to each prompt, each
 * group in no order that follows the raters (by the text, or by the rater's name when the round shows it), so one
 * writer's answers are never seen side by side. A withheld comment is never shown: "A comment was withheld by your
 * teacher" and the teacher's note are listed after the groups, never naming the rater.
 *
 * The rater sees which of their comments a teacher withheld, with the note, at any time after it happened: their own
 * text, and the person rated as the rating page named them (by name in their own team, by alias across teams).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class visibility {
    /** @var string The comments are seen by the teachers only. */
    const HIDDEN = 'hidden';
    /** @var string The comments are shown without the rater's name (the default, M6-D1). */
    const ANONYMOUS = 'anonymous';
    /** @var string The comments are shown with the rater's name. */
    const NAMED = 'named';

    /** @var string The person sees the comments. */
    const SHOWN = 'shown';
    /** @var string The round is not released yet. */
    const NOTRELEASED = 'notreleased';
    /** @var string The give-to-get feedback gate hides them from the person. */
    const GATED = 'gated';
    /** @var string Fewer raters wrote than the round's privacy minimum (SPEC 23.1): nothing is shown. */
    const TOOFEW = 'toofew';

    /**
     * Who sees the comments of a round: the round's setting (an unknown or missing value counts as the default, without
     * the rater's name); with the rater's name only in a round whose raters were told they are not anonymous.
     *
     * @param stdClass $round The round.
     * @return string HIDDEN, ANONYMOUS or NAMED.
     */
    public static function of(stdClass $round): string {
        $value = (string)($round->commentvisibility ?? '');
        if (!in_array($value, round_settings::COMMENTVISIBILITY, true)) {
            return self::ANONYMOUS;
        }
        if ($value === self::NAMED && ($round->anonymity ?? '') !== anonymity::VISIBLE) {
            // The rating page told the raters their ratings are anonymous to other students (anonymity::sentence()).
            return self::ANONYMOUS;
        }
        return $value;
    }

    /**
     * The comments a person received in a round, as they see them.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int $userid The person rated.
     * @param stdClass|null $closed What gates::closed_for() gives for the person, when the caller read it already.
     * @return stdClass {state (SHOWN, HIDDEN, NOTRELEASED, GATED or TOOFEW), visibility (of()), groups: [{prompt ('' for
     *     the justifications), label (the prompt's, '' for the justifications), items: [{name (the rater's, or null),
     *     text}]}, items (the consolidated list the person reads, consolidated()), withheld: [{note}]}; groups, items and
     *     withheld only when shown (withheld also with TOOFEW).
     */
    public static function received(stdClass $contribution, stdClass $round, int $userid, ?stdClass $closed = null): stdClass {
        global $DB;
        $out = (object)['state' => self::SHOWN, 'visibility' => self::of($round), 'groups' => [], 'withheld' => [],
            'items' => []];
        if (empty($round->enabled) || $round->status !== lifecycle::RELEASED) {
            $out->state = self::NOTRELEASED;
            return $out;
        }
        if ($out->visibility === self::HIDDEN) {
            $out->state = self::HIDDEN;
            return $out;
        }
        $closed = $closed ?? gates::closed_for($contribution, $userid);
        if (!empty($closed->rounds[(int)$round->id][gates::FEEDBACK])) {
            $out->state = self::GATED;
            return $out;
        }
        // The texts kept at the round's last release (G2-21, A-5, R103-B-43, R103-B-56): a comment shown stays shown in its
        // shown text until the next release, and a comment written or edited after it waits for the next one, so the
        // list never changes between two visits to point at a late writer. A round released before release 1.0.3 (no
        // stored seed) keeps showing the texts as they are.
        $kept = !empty($round->feedbackseed);
        $rows = $DB->get_records_sql(
            "SELECT rt.id, a.raterid, rt.justification, rt.feedback, rt.showntext
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
               JOIN {contribution_submission} s ON s.id = rt.submissionid
              WHERE a.roundid = :roundid AND a.rateeid = :userid AND rt.criterionid = 0
                    AND s.status IN ('submitted', 'late') AND a.raterid <> a.rateeid",
            ['roundid' => $round->id, 'userid' => $userid]
        );
        $withheld = moderation::withheld(array_keys($rows));
        $names = $out->visibility === self::NAMED ? self::names(array_map(fn($r) => (int)$r->raterid, $rows)) : [];
        // Justifications read by teachers only (SPEC 23.1, R103-B-01): the person sees the feedback alone.
        $private = !empty($round->justifyprivate);
        $groups = [];
        $writers = [];
        foreach ($rows as $row) {
            if ($kept) {
                $shown = self::shown($row);
                if (!$shown) {
                    continue;
                }
                [$row->justification, $row->feedback] = $shown;
            }
            $answers = moderation::answers((string)$row->feedback);
            $justification = $private ? '' : trim((string)$row->justification);
            if ($justification === '' && !$answers) {
                continue;
            }
            if (array_key_exists((int)$row->id, $withheld)) {
                // Withheld: the notice and the note instead, never the rater's name (M6-D2).
                $out->withheld[] = (object)['note' => $withheld[(int)$row->id]];
                continue;
            }
            $writers[(int)$row->raterid] = true;
            $name = $names[(int)$row->raterid] ?? null;
            if ($justification !== '') {
                $groups[''] = $groups[''] ?? (object)['prompt' => '', 'label' => '', 'items' => []];
                $groups['']->items[] = (object)['name' => $name, 'text' => $justification];
            }
            foreach ($answers as $answer) {
                $prompt = (string)$answer['prompt'];
                $groups[$prompt] = $groups[$prompt] ?? (object)['prompt' => $prompt, 'label' => $answer['label'], 'items' => []];
                $groups[$prompt]->items[] = (object)['name' => $name, 'text' => trim((string)$answer['text'])];
            }
        }
        // No order that hints at who wrote what: by the text, or by the rater's name when the round shows it.
        $key = fn(stdClass $item) => ($item->name ?? '') . "\n" . $item->text;
        foreach ($groups as $group) {
            usort($group->items, fn($a, $b) => strcmp($key($a), $key($b)));
        }
        $out->groups = self::in_prompt_order($groups);
        usort($out->withheld, fn($a, $b) => strcmp($a->note, $b->note));
        // The privacy minimum (SPEC 23.1, R103-B-03): too few writers and nothing is shown, unless the round names them.
        if ($out->visibility !== self::NAMED && $writers && count($writers) < max(1, (int)($round->feedbackmin ?? 1))) {
            $out->state = self::TOOFEW;
            $out->groups = [];
            return $out;
        }
        $out->items = self::consolidated($round, $userid, $out->groups, $out->visibility === self::NAMED);
        return $out;
    }

    /**
     * How many comments the people rated would see that were written or edited after their round's last release and
     * wait for its next release (G2-21, A-5, R103-B-43, R103-B-56), in the rounds released since release 1.0.3, for the
     * teachers' note on the review list: within a teacher's groups when limited to them (B-4).
     *
     * @param stdClass $contribution The activity.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int
     */
    public static function held(stdClass $contribution, ?array $allowed = null): int {
        global $DB;
        if ($allowed !== null && !$allowed) {
            return 0;
        }
        $params = ['contributionid' => $contribution->id, 'released' => lifecycle::RELEASED, 'hidden' => self::HIDDEN];
        $groups = '';
        if ($allowed !== null) {
            [$in, $gparams] = $DB->get_in_or_equal(array_map('intval', $allowed), SQL_PARAMS_NAMED, 'hg');
            $groups = " AND a.rateegroupid $in";
            $params += $gparams;
        }
        $rows = $DB->get_recordset_sql(
            "SELECT rt.id, rt.justification, rt.feedback, rt.showntext, r.justifyprivate
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
               JOIN {contribution_submission} s ON s.id = rt.submissionid
               JOIN {contribution_round} r ON r.id = a.roundid
              WHERE r.contributionid = :contributionid AND r.status = :released AND r.releasedtime > 0 AND r.feedbackseed > 0
                    AND r.commentvisibility <> :hidden
                    AND s.status IN ('submitted', 'late') AND rt.criterionid = 0 AND a.raterid <> a.rateeid$groups",
            $params
        );
        $count = 0;
        foreach ($rows as $row) {
            $now = self::visible_text($row->justification, $row->feedback, !empty($row->justifyprivate));
            $shown = self::shown($row);
            $then = $shown ? self::visible_text($shown[0], $shown[1], !empty($row->justifyprivate)) : '';
            $count += ($now !== '' && $now !== $then) ? 1 : 0;
        }
        $rows->close();
        return $count;
    }

    /**
     * Keeps, at a round's release, the comment texts each person rated is shown from then until the next release
     * (R103-B-56): the justification and the prompt answers of every submitted rating of the round, as they are now.
     *
     * @param int $roundid The round released.
     * @return void
     */
    public static function keep_shown(int $roundid): void {
        global $DB;
        $rows = $DB->get_recordset_sql(
            "SELECT rt.id, rt.justification, rt.feedback, rt.showntext
               FROM {contribution_rating} rt
               JOIN {contribution_submission} s ON s.id = rt.submissionid
              WHERE s.roundid = :roundid AND rt.criterionid = 0 AND s.status IN ('submitted', 'late')",
            ['roundid' => $roundid]
        );
        foreach ($rows as $row) {
            $text = json_encode(
                ['justification' => (string)$row->justification, 'feedback' => (string)$row->feedback],
                JSON_UNESCAPED_UNICODE
            );
            if ($text !== $row->showntext) {
                $DB->set_field('contribution_rating', 'showntext', $text, ['id' => $row->id]);
            }
        }
        $rows->close();
    }

    /**
     * The texts kept for a rating at its round's last release, or null when none was shown (written after it).
     *
     * @param stdClass $row The rating (showntext).
     * @return string[]|null [justification, feedback]
     */
    protected static function shown(stdClass $row): ?array {
        $kept = json_decode((string)($row->showntext ?? ''), true);
        if (!is_array($kept)) {
            return null;
        }
        return [(string)($kept['justification'] ?? ''), (string)($kept['feedback'] ?? '')];
    }

    /**
     * What a person rated would read of a rating's texts, as one string to compare (empty when nothing).
     *
     * @param string|null $justification The justification.
     * @param string|null $feedback The prompt answers (JSON).
     * @param bool $private Justifications read by teachers only.
     * @return string
     */
    protected static function visible_text(?string $justification, ?string $feedback, bool $private): string {
        $justification = $private ? '' : trim((string)$justification);
        $answers = moderation::answers((string)$feedback);
        return $justification === '' && !$answers ? '' : json_encode([$justification, $answers]);
    }

    /**
     * The consolidated list a person reads (SPEC 23.1, the owner's A1b): every comment of every group as one list, each
     * with what it answers, in an order drawn from the round's stored seed and the person, so it is the same at every
     * visit and says nothing of who wrote what; in a round that names its raters, in the order of the groups.
     *
     * @param stdClass $round The round.
     * @param int $userid The person rated.
     * @param stdClass[] $groups The groups, in order.
     * @param bool $named Whether the round names its raters.
     * @return stdClass[] Items {label, name, text}.
     */
    public static function consolidated(stdClass $round, int $userid, array $groups, bool $named): array {
        $items = [];
        foreach ($groups as $group) {
            $label = $group->prompt === '' ? get_string('moderation_received_justifications', 'mod_contribution')
                : $group->label;
            foreach ($group->items as $item) {
                $items[] = (object)['label' => $label, 'name' => $item->name, 'text' => $item->text];
            }
        }
        if ($named) {
            return $items;
        }
        $seed = (int)($round->feedbackseed ?? 0) ?: (int)crc32($round->id . ':' . (int)($round->releasedtime ?? 0));
        return (new \mod_contribution\local\rules\seeded_random($seed + $userid))->shuffle($items);
    }

    /**
     * The comments a rater wrote that a teacher withholds now, with the teacher's note (M6-D2).
     *
     * @param stdClass $contribution The activity.
     * @param int $raterid The rater.
     * @return stdClass[] [{ratingid, roundid, roundname, about (the person rated as the rating page named them),
     *     justification, answers: [{label, text}], note, timewithheld}], by round and then by the person rated.
     */
    public static function written(stdClass $contribution, int $raterid): array {
        global $DB;
        $rounds = round_manager::get_rounds((int)$contribution->id);
        if (!$rounds) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($rounds), SQL_PARAMS_NAMED, 'r');
        $rows = $DB->get_records_sql(
            "SELECT rt.id, a.roundid, a.rateeid, a.rateegroupid, a.alias, a.teamalias, rt.justification, rt.feedback
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
              WHERE a.roundid $in AND a.raterid = :raterid AND rt.criterionid = 0 AND a.raterid <> a.rateeid
           ORDER BY a.roundid, a.rateeid, rt.id",
            $params + ['raterid' => $raterid]
        );
        $out = [];
        $groups = [];
        $history = moderation::history_of(array_keys($rows));
        $names = self::names(array_map(fn($r) => (int)$r->rateeid, $rows));
        $context = round_manager::get_context($contribution);
        foreach ($rows as $row) {
            $steps = $history[(int)$row->id] ?? [];
            $latest = $steps ? end($steps) : null;
            if (!$latest || $latest->action !== moderation::WITHHOLD) {
                continue;
            }
            $round = $rounds[(int)$row->roundid];
            if (!array_key_exists((int)$round->id, $groups)) {
                $groups[(int)$round->id] = dates::group_of($round, $raterid);
            }
            // Names within one's own team, aliases across teams (decision D11), as the rating page showed them.
            $own = $groups[(int)$round->id] && (int)$row->rateegroupid === $groups[(int)$round->id];
            if ($own || (string)$row->alias === '') {
                $about = $names[(int)$row->rateeid] ?? '-';
            } else if ((string)$row->teamalias !== '') {
                $about = get_string('moderation_written_alias', 'mod_contribution', (object)['alias' => (string)$row->alias,
                    'team' => (string)$row->teamalias]);
            } else {
                $about = (string)$row->alias;
            }
            $out[] = (object)['ratingid' => (int)$row->id, 'roundid' => (int)$round->id,
                'roundname' => format_string($round->name, true, ['context' => $context, 'escape' => false]),
                'about' => $about, 'justification' => trim((string)$row->justification),
                'answers' => array_map(fn($a) => ['label' => $a['label'], 'text' => $a['text']], moderation::answers(
                    (string)$row->feedback
                )), 'note' => (string)$latest->note, 'timewithheld' => (int)$latest->timecreated];
        }
        return $out;
    }

    /**
     * The groups of the comments received in their order: the justifications first, then the round's prompts in the
     * order the round's settings list them, then any other prompt by its name.
     *
     * @param stdClass[] $groups prompt => group.
     * @return stdClass[] The groups, in order.
     */
    protected static function in_prompt_order(array $groups): array {
        $order = array_flip(array_merge([''], round_settings::PROMPTS));
        uksort($groups, fn($a, $b) => [$order[$a] ?? PHP_INT_MAX, (string)$a] <=> [$order[$b] ?? PHP_INT_MAX, (string)$b]);
        return array_values($groups);
    }

    /**
     * Full names of some people.
     *
     * @param int[] $userids The people.
     * @return string[] userid => full name.
     */
    protected static function names(array $userids): array {
        global $DB;
        $userids = array_values(array_unique(array_filter($userids)));
        if (!$userids) {
            return [];
        }
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $out = [];
        foreach ($DB->get_records_list('user', 'id', $userids, '', $fields) as $user) {
            $out[(int)$user->id] = fullname($user);
        }
        return $out;
    }
}
