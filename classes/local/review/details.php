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

use mod_contribution\local\activity_settings;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\scores;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * What the review page shows of one person: in every finished round where they were rated, each rating they received
 * with its relative score (1 is an average contribution), the justification and the answers, whether a teacher left it
 * out, and the round's factor; for the staff who review results.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class details {
    /** @var string The plugin setting that keeps the site's secret for the handles. */
    const SECRET = 'raterhandlesecret';

    /**
     * How many finished rounds name the raters of a person on their review page: rounds not anonymous to everyone in
     * which someone submitted a rating of the person.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return int
     */
    public static function named_rounds(stdClass $contribution, int $userid): int {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal(engine::FINISHED, SQL_PARAMS_NAMED);
        $params += ['c' => $contribution->id, 'u' => $userid, 'anon' => 'anon_all'];
        return (int)$DB->count_records_sql(
            "SELECT COUNT(DISTINCT r.id)
               FROM {contribution_round} r
               JOIN {contribution_allocation} a ON a.roundid = r.id AND a.rateeid = :u
               JOIN {contribution_submission} s ON s.roundid = r.id AND s.raterid = a.raterid AND s.timesubmitted > 0
              WHERE r.contributionid = :c AND r.enabled = 1 AND r.status $in AND r.anonymity <> :anon",
            $params
        );
    }

    /**
     * The site's secret for the raters' handles, made once (never shown anywhere).
     *
     * @return string
     */
    protected static function secret(): string {
        $secret = (string)get_config('mod_contribution', self::SECRET);
        if (strlen($secret) < 32) {
            $secret = random_string(64);
            set_config(self::SECRET, $secret, 'mod_contribution');
        }
        return $secret;
    }

    /**
     * A rater's handle in a round, for one person rated: 16 hexadecimal characters of a keyed hash, which neither
     * follows the order of user ids nor can be worked out without the site's secret.
     *
     * @param int $roundid The round.
     * @param int $rateeid The person rated.
     * @param int $raterid The rater.
     * @return string
     */
    public static function handle(int $roundid, int $rateeid, int $raterid): string {
        return substr(hash_hmac('sha256', $roundid . ':' . $rateeid . ':' . $raterid, self::secret()), 0, 16);
    }

    /**
     * The handle of a comment in a round that hides its raters from the teachers too: made as a rater's is, for another
     * purpose, so that the two cannot be matched.
     *
     * @param int $roundid The round.
     * @param int $rateeid The person rated.
     * @param int $raterid The rater.
     * @return string
     */
    public static function comment_handle(int $roundid, int $rateeid, int $raterid): string {
        return substr(hash_hmac('sha256', 'comment:' . $roundid . ':' . $rateeid . ':' . $raterid, self::secret()), 0, 16);
    }

    /**
     * The raters of a person in a round whose ratings are listed (itemised:raters()), in the order they are shown: by
     * their handle in a round anonymous to everyone, by name otherwise.
     *
     * @param stdClass $round The round.
     * @param int $rateeid The person rated.
     * @param int[] $raterids The raters to order (who rated the person).
     * @return int[] position (1 to n) => rater id
     */
    public static function numbering(stdClass $round, int $rateeid, array $raterids): array {
        global $DB;
        $raterids = array_values(array_intersect(
            array_unique(array_map('intval', $raterids)),
            itemised::raters($round, $rateeid)
        ));
        if ($round->anonymity === 'anon_all') {
            $keys = [];
            foreach ($raterids as $raterid) {
                $keys[$raterid] = self::handle((int)$round->id, $rateeid, $raterid);
            }
            asort($keys, SORT_STRING);
            $ordered = array_keys($keys);
        } else {
            $names = [];
            if ($raterids) {
                $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
                foreach ($DB->get_records_list('user', 'id', $raterids, '', $fields) as $user) {
                    $names[(int)$user->id] = fullname($user);
                }
            }
            $ordered = $raterids;
            usort($ordered, fn($a, $b) => strcmp($names[$a] ?? '', $names[$b] ?? '') ?: $a <=> $b);
        }
        return $ordered ? array_combine(range(1, count($ordered)), $ordered) : [];
    }

    /**
     * The rater a handle stands for, among the people who rate a person in a round; 0 when none (a handle of another
     * person or round is refused by its caller).
     *
     * @param stdClass $round The round.
     * @param int $rateeid The person rated.
     * @param string $handle The handle from the page.
     * @return int
     */
    public static function rater_of(stdClass $round, int $rateeid, string $handle): int {
        global $DB;
        if ($handle === '') {
            return 0;
        }
        $raterids = $DB->get_fieldset_select(
            'contribution_allocation',
            'DISTINCT raterid',
            'roundid = ? AND rateeid = ?',
            [$round->id, $rateeid]
        );
        foreach ($raterids as $raterid) {
            if (hash_equals(self::handle((int)$round->id, $rateeid, (int)$raterid), $handle)) {
                return (int)$raterid;
            }
        }
        return 0;
    }

    /**
     * How staff see a rater: their name; "Rater 1" in a round hidden from the teachers too whose one rater they know;
     * and no number where such a round has several.
     *
     * @param stdClass $round The round.
     * @param int $rateeid The person rated.
     * @param int $raterid The rater.
     * @return string
     */
    public static function rater_label(stdClass $round, int $rateeid, int $raterid): string {
        global $DB;
        if (itemised::guards($round)) {
            return get_string('review_rater_hidden', 'mod_contribution');
        }
        if ($round->anonymity === 'anon_all') {
            $raterids = $DB->get_fieldset_select(
                'contribution_allocation',
                'DISTINCT raterid',
                'roundid = ? AND rateeid = ?',
                [$round->id, $rateeid]
            );
            $position = array_search($raterid, self::numbering($round, $rateeid, $raterids), true);
            return $position ? get_string('review_rater_number', 'mod_contribution', $position)
                : get_string('review_rater_hidden', 'mod_contribution');
        }
        $rater = \core_user::get_user($raterid);
        return $rater ? fullname($rater) : '-';
    }

    /**
     * The rounds that hide their raters from the teachers too, are open, or open again, and rate a person: a page says
     * that what the person receives there is shown once they have closed.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass[] The rounds, by id.
     */
    public static function still_open(stdClass $contribution, int $userid): array {
        global $DB;
        return array_filter(
            round_manager::get_rounds((int)$contribution->id),
            fn($round) => $round->status === lifecycle::OPEN && !empty($round->enabled) && itemised::guards($round)
                && $DB->record_exists('contribution_allocation', ['roundid' => $round->id, 'rateeid' => $userid])
        );
    }

    /**
     * What a round that hides its raters from the teachers too says of a person instead of the ratings: that the result
     * is all there is, or that it is what one rater gave; and, where the way of rating lets the results tell (24.16),
     * that they can.
     *
     * @param stdClass $detail One item of for_person().
     * @return string
     */
    public static function only_result(stdClass $detail): string {
        if (!$detail->apart) {
            return '';
        }
        $tell = \mod_contribution\local\round\round_settings::results_tell($detail->round);
        return get_string($detail->restsonone ? 'review_onlyresult_one' : 'review_onlyresult', 'mod_contribution')
            . ($tell ? ' ' . get_string('review_results_tell', 'mod_contribution') : '');
    }

    /**
     * The ratings a person received, round by round.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass[] roundid => {round, factor, nraters, nreal, fallbackused, flags, apart (bool: the round hides
     *     its raters from the teachers too, so its ratings are not listed), restsonone (bool: such a round's result that is
     *     what one rater gave), waits (why what was written there is not shown yet, or null), comments: [{justification,
     *     answers: [{label, text}]}] and lines: string[] (only in such a round, by themselves), ratings (empty in such a
     *     round): [{raterid (for the server only, never shown), handle, label, rel, justification, answers: string[],
     *     lines: string[] (what the rater wrote when asked why, local\review\lines), excluded}]}
     */
    public static function for_person(stdClass $contribution, int $userid): array {
        global $DB;
        $effective = overrides::effective($contribution, [$userid])[$userid] ?? null;
        $missing = in_array($contribution->missingrater ?? '', activity_settings::MISSINGRATER, true)
            ? (string)$contribution->missingrater : scores::MISSING_LEAVEOUT;
        // Entries made on a rater's behalf: voided ones are left out as the engine leaves them out (21.10).
        $voided = \mod_contribution\local\onbehalf\entries::voided_raters($contribution);
        $onbehalf = [];
        $rows = $DB->get_records(
            'contribution_onbehalf',
            ['contributionid' => $contribution->id, 'kind' => \mod_contribution\local\onbehalf\entries::RATING],
            'timecreated, id'
        );
        foreach ($rows as $row) {
            $onbehalf[(int)$row->roundid][(int)$row->userid] = $row;
        }
        $out = [];
        foreach (round_manager::get_rounds((int)$contribution->id) as $roundid => $round) {
            if (!engine::finished($round)) {
                continue;
            }
            $groups = array_map('intval', $DB->get_fieldset_select(
                'contribution_allocation',
                'DISTINCT rateegroupid',
                'roundid = ? AND rateeid = ?',
                [$roundid, $userid]
            ));
            $setup = engine::round_setup($round);
            $excluded = ($effective ? ($effective->excluded[$roundid] ?? []) : []) + ($voided[(int)$roundid] ?? []);
            // Hidden from the teachers too: the factor as the result has it, ratings given less weight weighed.
            $apart = itemised::guards($round);
            $weights = $apart && $effective ? overrides::weights_in([$userid => $effective], (int)$roundid) : [];
            // Not rated in this round (no pairs name the person), or the pairs gone meanwhile (another request):
            // nothing.
            $person = !$groups ? null : scores::for_lists(
                $round,
                $setup->type,
                $setup->method,
                $setup->config,
                $setup->criteria,
                $groups,
                $missing,
                [$userid],
                $excluded ? [$userid => $excluded] : [],
                $weights
            )[$userid] ?? null;
            if (!$person) {
                continue;
            }
            $texts = [];
            $rows = $DB->get_records_sql(
                "SELECT rt.id, a.raterid, rt.justification, rt.feedback
                   FROM {contribution_rating} rt
                   JOIN {contribution_allocation} a ON a.id = rt.allocationid
                   JOIN {contribution_submission} s ON s.id = rt.submissionid
                  WHERE a.roundid = :roundid AND a.rateeid = :userid AND rt.criterionid = 0",
                ['roundid' => $roundid, 'userid' => $userid]
            );
            foreach ($rows as $row) {
                $answers = [];
                foreach (json_decode((string)$row->feedback, true) ?: [] as $answer) {
                    if (is_scalar($answer) && trim((string)$answer) !== '') {
                        $answers[] = trim((string)$answer);
                    }
                }
                $texts[(int)$row->raterid] = ['justification' => trim((string)$row->justification), 'answers' => $answers];
            }
            $anonymous = $round->anonymity === 'anon_all';
            $names = [];
            $order = self::numbering($round, $userid, array_map('intval', array_keys($person->byrater)));
            if (!$anonymous && $order) {
                $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
                foreach ($DB->get_records_list('user', 'id', array_values($order), '', $fields) as $user) {
                    $names[(int)$user->id] = fullname($user);
                }
            }
            $ratings = [];
            // Hidden from the teachers too: no rating one by one, and what was written once nobody can submit and two
            // are in.
            $waits = itemised::reason($round, $userid);

            // What the raters wrote when asked why: beside the rating, or every line of the card by itself.
            $lines = new lines($round, $waits === null ? $groups : []);
            foreach ($apart ? [] : $order as $position => $raterid) {
                $label = $anonymous ? get_string('review_rater_number', 'mod_contribution', $position)
                    : ($names[$raterid] ?? get_string('unknownuser', 'mod_contribution', $raterid));
                $entry = $onbehalf[(int)$roundid][$raterid] ?? null;
                $ratings[] = (object)[
                    'raterid' => $raterid,
                    'handle' => self::handle((int)$roundid, $userid, $raterid),
                    'label' => $label,
                    'rel' => $person->byrater[$raterid],
                    'justification' => $texts[$raterid]['justification'] ?? '',
                    'answers' => $texts[$raterid]['answers'] ?? [],
                    'lines' => $lines->beside($raterid, $userid),
                    'excluded' => isset($excluded[$raterid]),
                    // Left out because the entry made on the rater's behalf was voided: no review action counts it
                    // again.
                    'voided' => isset($voided[(int)$roundid][$raterid]),
                    // The mark of an entry made on the rater's behalf, for staff; in a round anonymous to everyone the
                    // rater's label stands for their name.
                    'onbehalf' => $entry ? \mod_contribution\local\onbehalf\entries::mark_text(
                        $entry,
                        false,
                        $anonymous ? $label : null
                    ) . ' (' . \mod_contribution\local\onbehalf\entries::state_text($entry) . ')' : '',
                ];
            }
            if ($apart) {
                // As the result is stored: a mean of 1.125 reads 1.12 or 1.13 with its last digit, which the lists
                // make.
                foreach (['factor', 'rawscore'] as $number) {
                    $person->$number = $person->$number === null ? null : round((float)$person->$number, 5);
                }
            }
            $out[$roundid] = (object)['round' => $round, 'factor' => $person->factor, 'rawscore' => $person->rawscore,
                'nraters' => $person->nraters, 'nreal' => $person->nreal, 'fallbackused' => $person->fallbackused,
                'flags' => $person->flags, 'waits' => $waits, 'ratings' => $ratings, 'apart' => $apart,
                'restsonone' => $apart && (int)$person->nreal === 1 && (string)$person->fallbackused === '',
                'comments' => $apart && $waits === null ? \mod_contribution\local\rating\comments::received($round, $userid) : [],
                'lines' => $lines->alone($groups)];
        }
        return $out;
    }
}
