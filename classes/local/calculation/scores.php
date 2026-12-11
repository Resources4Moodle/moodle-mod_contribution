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

namespace mod_contribution\local\calculation;

use mod_contribution\local\participation\status;
use mod_contribution\local\round\round_base;
use mod_contribution\local\round\snapshot;
use mod_contribution\local\rules\validator;
use mod_contribution\rank\method_base;
use stdClass;

/**
 * From ratings to a round factor (Section 10.1): relative scores per rater list, per criterion, the
 * mean over raters, the minimum number of raters and the fallback (Section 9.5).
 *
 * A list is what one rater gave the people of one team card for one criterion (criterion 0 for a
 * method without criteria). Each value scores from 0 to 1 by the round's method; a person's relative
 * score from that rater is their score divided by the mean score of the list, so 1 is an average
 * contribution. A rater's own row in a self-placement list is related to the mean of a full list of
 * the team's size, as given by the method. People marked "couldn't observe" are not in the list.
 *
 * A person's factor in the round is the mean of their relative scores over the raters who submitted
 * and observed them, per criterion, then the weighted mean over criteria with the criteria's weights.
 * A rater who did not submit is left out, or, when the activity counts missing raters as having given
 * equal shares (open item M4-OI-1), gives everyone in their list a relative score of 1 (P13). Optional
 * pairs ("may" rules) count when they were rated and are never missing. With fewer raters than the
 * round's minimum, the round's fallback applies: factor 1 ("teamgrade" and "teacher", the latter
 * flagged for a decision) or the round is left out for the person ("otherrounds"). When nobody in a team
 * submitted a round rated within the team, everyone in it gets factor 1 and the flag
 * team_nonparticipation (Section 9.5).
 *
 * The normalised score of a person in a list of k is (k - p) / (k - 1), p being their place (equal
 * scores share the mean of their places); its mean over raters is the round's normscore (0 to 1).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scores {
    /** @var string A rater who does not submit is left out (Section 10.1). */
    const MISSING_LEAVEOUT = 'leaveout';
    /** @var string A rater who does not submit counts as having given equal shares (P13). */
    const MISSING_EQUAL = 'equal';

    /** @var string Too few raters; the round's fallback applied. */
    const FLAG_FEWRATERS = 'fewraters';
    /** @var string Nobody in the team submitted a round rated within the team. */
    const FLAG_TEAM_NONPARTICIPATION = 'team_nonparticipation';
    /** @var string The fallback asks the teacher to decide (the review queue arrives in M4.1). */
    const FLAG_NEEDSDECISION = 'needsdecision';
    /** @var string Some raters who did not submit were counted as having given equal shares. */
    const FLAG_IMPUTED = 'imputed';
    /** @var string Some of the person's required raters did not submit (review flag, M4.1). */
    const FLAG_MISSINGRATERS = 'missing_raters';
    /** @var string A teacher left some of the person's ratings out (M4.1). */
    const FLAG_RATINGEXCLUDED = 'rating_excluded';

    /**
     * The round results of the people rated in some lists of a round.
     *
     * Ratings a teacher left out (M4.1) are not in the person's mean: the person's factor is worked out
     * from the other raters, and with too few left the round's fallback applies. The rater's list is
     * scored as it was given, so nobody else's factor changes.
     *
     * @param stdClass $round The round.
     * @param round_base $type Its type.
     * @param method_base $method Its ranking method.
     * @param array $config The method's configuration for the round.
     * @param float[] $criteria criterionid => weight (0 => 1 for a method without criteria).
     * @param int[] $listgroups The teams whose cards to read (the people rated's teams in the round).
     * @param string $missingrater MISSING_LEAVEOUT or MISSING_EQUAL.
     * @param int[]|null $only The people to return; null for everyone rated in the lists.
     * @param array $excluded Ratings left out: rateeid => [raterid => true].
     * @param array $weights Ratings given less weight (SPEC 23.8): rateeid => [raterid => weight]; the others weigh 1.
     * @return stdClass[] userid => {userid, groupid, rawscore, factor, nraters, normscore, fallbackused,
     *     excluded, self, flags, criteria: [criterionid => {rawscore, nraters, normscore}], byrater: [raterid =>
     *     relative score, the weighted mean over criteria, ratings left out included], leftout (int), weighted (int)}
     */
    public static function for_lists(
        stdClass $round,
        round_base $type,
        method_base $method,
        array $config,
        array $criteria,
        array $listgroups,
        string $missingrater,
        ?array $only = null,
        array $excluded = [],
        array $weights = []
    ): array {
        global $DB;
        $listgroups = array_values(array_unique(array_map('intval', $listgroups)));
        if (!$listgroups) {
            return [];
        }
        // One query for the lists: every pair, its rater's submission and the ratings stored for it.
        [$insql, $params] = $DB->get_in_or_equal($listgroups, SQL_PARAMS_NAMED);
        $params['roundid'] = $round->id;
        $rs = $DB->get_recordset_sql(
            "SELECT a.id AS allocationid, a.raterid, a.rateeid, a.rateegroupid, a.optional, s.status,
                    rt.criterionid, rt.value, rt.outof, rt.notobserved
               FROM {contribution_allocation} a
          LEFT JOIN {contribution_submission} s ON s.roundid = a.roundid AND s.raterid = a.raterid
          LEFT JOIN {contribution_rating} rt ON rt.submissionid = s.id AND rt.allocationid = a.id
              WHERE a.roundid = :roundid AND a.rateegroupid $insql
           ORDER BY a.id, rt.criterionid",
            $params
        );
        $pairs = [];
        $ratings = [];
        $submitted = [];
        $stored = [];
        foreach ($rs as $row) {
            $id = (int)$row->allocationid;
            $pairs[$id] = $pairs[$id] ?? (object)['id' => $id, 'raterid' => (int)$row->raterid, 'rateeid' => (int)$row->rateeid,
                'groupid' => (int)$row->rateegroupid, 'optional' => !empty($row->optional)];
            // Ratings count when submitted (on time or late), or low quality with only a partial penalty (M5).
            $done = $row->status !== null && status::ratings_count((string)$row->status, $round);
            $submitted[(int)$row->raterid] = $done;
            $stored[(int)$row->raterid] = (string)$row->status;
            if ($done && $row->criterionid !== null) {
                $ratings[$id][(int)$row->criterionid] = (object)['value' => $row->value, 'outof' => (int)$row->outof,
                    'notobserved' => !empty($row->notobserved)];
            }
        }
        $rs->close();
        if (!$pairs) {
            return [];
        }

        // Who takes part as a rater: active in the round's snapshot (late joiners do not rate).
        $raterids = array_values(array_unique(array_map(fn($p) => $p->raterid, $pairs)));
        [$insql, $params] = $DB->get_in_or_equal($raterids, SQL_PARAMS_NAMED);
        $params += ['roundid' => $round->id, 'active' => snapshot::ACTIVE];
        $activeraters = array_flip(array_map('intval', $DB->get_fieldset_select(
            'contribution_snapshot',
            'DISTINCT userid',
            "roundid = :roundid AND state = :active AND israter = 1 AND userid $insql",
            $params
        )));
        // People no longer in the round (withdrawn when a teacher re-allocated, or excluded) neither rate
        // nor are rated: what they gave or received before does not count (DECISIONS M4-31).
        $gone = array_flip(array_map('intval', $DB->get_fieldset_select(
            'contribution_snapshot',
            'DISTINCT userid',
            'roundid = :roundid AND state IN (:withdrawn, :excluded)',
            ['roundid' => $round->id, 'withdrawn' => snapshot::WITHDRAWN, 'excluded' => snapshot::EXCLUDED]
        )));

        // Relative and normalised scores, per person rated, criterion and rater.
        $rel = [];
        $cardsof = [];
        foreach ($pairs as $pair) {
            if (!isset($gone[$pair->rateeid])) {
                $cardsof[$pair->raterid][$pair->groupid][] = $pair;
            }
        }
        foreach ($cardsof as $raterid => $cards) {
            if (empty($submitted[$raterid]) || isset($gone[$raterid])) {
                continue;
            }
            foreach ($cards as $cardpairs) {
                foreach (array_keys($criteria) as $criterionid) {
                    $rows = [];
                    foreach ($cardpairs as $pair) {
                        $whole = $ratings[$pair->id][0] ?? null;
                        $value = $ratings[$pair->id][$criterionid] ?? null;
                        if (($whole && $whole->notobserved) || !$value || $value->value === null) {
                            continue;
                        }
                        $rows[] = (object)['rateeid' => $pair->rateeid, 'criterionid' => $criterionid,
                            'value' => $value->value, 'outof' => $value->outof];
                    }
                    if (!$rows) {
                        continue;
                    }
                    $scored = $method->score($config, $rows);
                    $values = [];
                    foreach ($rows as $row) {
                        $values[$row->rateeid] = (float)($scored[$row->rateeid][$criterionid] ?? 0);
                    }
                    $selfplacement = count($rows) === 1 && (int)$rows[0]->rateeid === (int)$raterid && $type->allows_self();
                    if ($selfplacement) {
                        $mean = $method->list_mean($config, (int)$rows[0]->outof);
                        $norms = [(int)$raterid => self::self_norm($method, $rows[0])];
                    } else {
                        $mean = array_sum($values) / count($values);
                        $norms = self::norms($values);
                    }
                    if ($mean === null || $mean <= 0) {
                        // Everyone in the list scored 0: the list says nothing about anybody.
                        continue;
                    }
                    foreach ($values as $rateeid => $score) {
                        $rel[$rateeid][$criterionid][$raterid] = ['rel' => $score / $mean, 'norm' => $norms[$rateeid] ?? null,
                            'abs' => $score];
                    }
                }
            }
        }

        // A rater excused after a submission that failed the quality check keeps that stored status: the approved
        // excusal decides (audit item #24).
        $excusedafter = [];
        $lowquality = array_keys(array_filter($stored, fn($s) => $s === status::LOWQUALITY));
        if ($lowquality) {
            $alldates = \mod_contribution\local\participation\dates::for_round($round);
            foreach ($lowquality as $raterid) {
                if (!empty(\mod_contribution\local\participation\dates::pick($alldates, (int)$raterid)->excused)) {
                    $excusedafter[(int)$raterid] = true;
                }
            }
        }
        // Required raters of each person, who submitted in each team, and missing raters counted as equal.
        $required = [];
        $teamsubmitted = [];
        $teamrequired = [];
        foreach ($pairs as $pair) {
            // An excused rater, or one a dependency blocks, is not missing (Section 9.5, M5).
            $excused = in_array($stored[$pair->raterid] ?? '', [status::EXCUSED, status::NOTREQUIRED], true)
                || isset($excusedafter[$pair->raterid]);
            if (!$pair->optional && isset($activeraters[$pair->raterid]) && $pair->raterid !== $pair->rateeid && !$excused) {
                $required[$pair->rateeid][$pair->raterid] = true;
                $teamrequired[$pair->groupid] = true;
            }
            if (!empty($submitted[$pair->raterid])) {
                $teamsubmitted[$pair->groupid] = true;
            }
        }
        $imputed = [];
        if ($missingrater === self::MISSING_EQUAL) {
            foreach ($required as $rateeid => $raters) {
                foreach (array_keys($raters) as $raterid) {
                    if (empty($submitted[$raterid])) {
                        foreach (array_keys($criteria) as $criterionid) {
                            $rel[$rateeid][$criterionid][$raterid] = ['rel' => 1.0, 'norm' => 0.5];
                        }
                        $imputed[$rateeid] = true;
                    }
                }
            }
        }

        $minimum = validator::minimum_raters($round, $type);
        $out = [];
        $wanted = $only === null ? null : array_flip(array_map('intval', $only));
        foreach ($pairs as $pair) {
            $userid = $pair->rateeid;
            if (isset($out[$userid]) || ($wanted !== null && !isset($wanted[$userid]))) {
                continue;
            }
            $person = (object)['userid' => $userid, 'groupid' => $pair->groupid, 'rawscore' => null, 'factor' => null,
                'nraters' => 0, 'normscore' => null, 'fallbackused' => null, 'excluded' => false, 'self' => null,
                'flags' => [], 'criteria' => [], 'byrater' => [], 'levels' => [], 'leftout' => 0, 'weighted' => 0];
            // Each rater's view of the person, ratings left out included (the review page shows them all); and the
            // method's own score of it, from 0 to 1 (the checks' flat lists, SPEC 23.6).
            $perrater = [];
            $levels = [];
            foreach ($criteria as $criterionid => $weight) {
                foreach ($rel[$userid][$criterionid] ?? [] as $raterid => $value) {
                    $perrater[$raterid][$criterionid] = $value['rel'];
                    if (isset($value['abs'])) {
                        $levels[$raterid][$criterionid] = $value['abs'];
                    }
                }
            }
            foreach ($perrater as $raterid => $values) {
                $person->byrater[$raterid] = self::weighted($values, $criteria);
            }
            foreach ($levels as $raterid => $values) {
                $person->levels[$raterid] = self::weighted($values, $criteria);
            }
            $leftout = $excluded[$userid] ?? [];
            $person->leftout = count(array_intersect_key($perrater, $leftout));
            if ($person->leftout) {
                $person->flags[] = self::FLAG_RATINGEXCLUDED;
            }
            $raters = [];
            $fs = [];
            $ns = [];
            // Ratings given less weight (SPEC 23.8): the mean over raters is weighted; without any, the plain mean.
            $lighter = array_intersect_key($weights[$userid] ?? [], $perrater);
            $person->weighted = count(array_diff_key($lighter, $leftout));
            foreach ($criteria as $criterionid => $weight) {
                $given = array_diff_key($rel[$userid][$criterionid] ?? [], $leftout);
                $f = self::weighted_mean(array_map(fn($g) => $g['rel'], $given), $lighter);
                $n = self::weighted_mean(
                    array_filter(array_map(fn($g) => $g['norm'], $given), fn($v) => $v !== null),
                    $lighter
                );
                if ($criterionid) {
                    $person->criteria[$criterionid] = (object)['rawscore' => $f, 'nraters' => count($given), 'normscore' => $n];
                }
                if ($f !== null) {
                    $fs[$criterionid] = $f;
                }
                if ($n !== null) {
                    $ns[$criterionid] = $n;
                }
                $raters += $given;
            }
            $person->rawscore = self::weighted($fs, $criteria);
            $person->normscore = self::weighted($ns, $criteria);
            $person->nraters = count($raters);
            if (isset($imputed[$userid])) {
                $person->flags[] = self::FLAG_IMPUTED;
            }
            foreach (array_keys($required[$userid] ?? []) as $raterid) {
                if (empty($submitted[$raterid])) {
                    $person->flags[] = self::FLAG_MISSINGRATERS;
                    break;
                }
            }
            if ($type->allows_self() && isset($raters[$userid])) {
                $person->self = $person->rawscore;
            }

            $allocated = count($required[$userid] ?? []);
            $needed = max($minimum, (int)ceil((int)$round->minraterspct / 100 * $allocated));
            if ($type->rates_own_team() && !empty($teamrequired[$pair->groupid]) && empty($teamsubmitted[$pair->groupid])) {
                // Nobody in the team submitted (Section 9.5): factor 1 for everyone, and a flag.
                $person->factor = 1.0;
                $person->fallbackused = 'teamgrade';
                $person->flags[] = self::FLAG_TEAM_NONPARTICIPATION;
            } else if ($person->rawscore === null || $person->nraters < $needed) {
                $person->flags[] = self::FLAG_FEWRATERS;
                $person->fallbackused = (string)$round->fallback;
                if ($round->fallback === 'otherrounds') {
                    $person->excluded = true;
                } else {
                    $person->factor = 1.0;
                    if ($round->fallback === 'teacher') {
                        $person->flags[] = self::FLAG_NEEDSDECISION;
                    }
                }
            } else {
                $person->factor = $person->rawscore;
            }
            $out[$userid] = $person;
        }
        return $out;
    }

    /**
     * The mean of the raters' values, each rater weighing 1 unless given less weight (SPEC 23.8); null without values.
     * With every weight 1 it is exactly the plain mean.
     *
     * @param float[] $values raterid => value
     * @param float[] $weights raterid => weight, for the raters given less weight
     * @return float|null
     */
    public static function weighted_mean(array $values, array $weights): ?float {
        if (!$values) {
            return null;
        }
        if (!$weights) {
            return array_sum($values) / count($values);
        }
        $sum = 0.0;
        $total = 0.0;
        foreach ($values as $raterid => $value) {
            $weight = (float)($weights[$raterid] ?? 1.0);
            $sum += $weight * $value;
            $total += $weight;
        }
        return $sum / $total;
    }

    /**
     * The weighted mean of values by criterion, with the criteria's weights; all weights 0 give the plain
     * mean.
     *
     * @param float[] $values criterionid => value
     * @param float[] $weights criterionid => weight
     * @return float|null Null when there are no values.
     */
    public static function weighted(array $values, array $weights): ?float {
        if (!$values) {
            return null;
        }
        $sum = 0.0;
        $total = 0.0;
        foreach ($values as $criterionid => $value) {
            $weight = max(0.0, (float)($weights[$criterionid] ?? 1));
            $sum += $weight * $value;
            $total += $weight;
        }
        return $total > 0 ? $sum / $total : array_sum($values) / count($values);
    }

    /**
     * Normalised scores of a list: (k - p) / (k - 1) by place p among k, equal scores sharing the mean
     * of their places; none for a list of one.
     *
     * @param float[] $values rateeid => score
     * @return array rateeid => normalised score or null
     */
    public static function norms(array $values): array {
        $k = count($values);
        $out = [];
        foreach ($values as $rateeid => $score) {
            if ($k < 2) {
                $out[$rateeid] = null;
                continue;
            }
            $higher = count(array_filter($values, fn($v) => $v > $score + 1e-9));
            $equal = count(array_filter($values, fn($v) => abs($v - $score) <= 1e-9));
            $place = $higher + ($equal + 1) / 2;
            $out[$rateeid] = ($k - $place) / ($k - 1);
        }
        return $out;
    }

    /**
     * The normalised score of a rater's own place in a self-placement list: (k - p) / (k - 1) for a place p
     * of k in an ordered list; none for other kinds of method.
     *
     * @param method_base $method The method.
     * @param stdClass $row The stored row {value, outof}.
     * @return float|null
     */
    protected static function self_norm(method_base $method, stdClass $row): ?float {
        $k = (int)$row->outof;
        if ($method->get_widget() !== method_base::WIDGET_LIST || $k < 2) {
            return null;
        }
        return ($k - (float)$row->value) / ($k - 1);
    }
}
