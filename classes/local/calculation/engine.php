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

use mod_contribution\calc\registry as calculators;
use mod_contribution\calc\team_context;
use mod_contribution\local\activity_settings;
use mod_contribution\local\gradebook;
use mod_contribution\local\participation\core_penalty;
use mod_contribution\local\participation\penalties;
use mod_contribution\local\participation\status;
use mod_contribution\local\review\flags;
use mod_contribution\local\review\itemised;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\activity_lock;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\rules\membership;
use mod_contribution\rank\registry as methods;
use stdClass;

/**
 * The calculation of an activity, one team at a time, so a large course never holds more than one team's ratings in
 * memory.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class engine {
    /** @var string[] The states of a finished round. */
    const FINISHED = [lifecycle::CLOSED, lifecycle::REVIEW, lifecycle::RELEASED];

    /** @var int Seconds a calculation waits for the activity's lock (other changes wait two). */
    const LOCKWAIT = 60;

    /** @var string No round counted for the person: the factor is 1. */
    const FLAG_NOROUND = 'noround';

    /**
     * Whether a round is finished: enabled, and closed, in review or released.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function finished(stdClass $round): bool {
        return !empty($round->enabled) && in_array((string)$round->status, self::FINISHED, true);
    }

    /**
     * The rounds whose results may enter the activity's grade.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The activity's rounds.
     * @return stdClass[] id => round
     */
    public static function rounds_in_grade(stdClass $contribution, array $rounds): array {
        $finished = array_filter($rounds, [self::class, 'finished']);
        $released = array_filter($finished, fn($r) => $r->status === lifecycle::RELEASED);
        if ($contribution->releasemode !== activity_settings::RELEASE_FINAL) {
            return $released;
        }
        return $released ?: $finished;
    }

    /**
     * With one final release, the finished rounds that are not in the released grade yet: the rounds finished after the
     * release, which wait for the next Release.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The activity's rounds.
     * @return stdClass[] id => round
     */
    public static function rounds_waiting_release(stdClass $contribution, array $rounds): array {
        if ($contribution->releasemode !== activity_settings::RELEASE_FINAL || !self::final_released($contribution, $rounds)) {
            return [];
        }
        return array_filter($rounds, fn($r) => self::finished($r) && $r->status !== lifecycle::RELEASED);
    }

    /**
     * Whether the activity's results are released: round by round, once a round that counts is released; with one final
     * release, once it has been made (every finished round released).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The activity's rounds.
     * @return bool
     */
    public static function final_released(stdClass $contribution, array $rounds): bool {
        foreach ($rounds as $round) {
            if (
                !empty($round->enabled) && $round->status === lifecycle::RELEASED
                    && ($contribution->releasemode === activity_settings::RELEASE_FINAL || !empty($round->countsforgrade))
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Who gets results, and in which team: people in the snapshots of finished rounds (their team in the last of them),
     * then the participants of the activity's team grouping now.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $finished The finished rounds, in order.
     * @param \context_module $context The activity's context.
     * @return int[] userid => groupid
     */
    public static function people(stdClass $contribution, array $finished, \context_module $context): array {
        global $DB;
        $out = [];
        if ($contribution->teamgrouping) {
            $current = membership::current($contribution, (object)['id' => 0, 'groupingid' => 0], $context);
            foreach ($current->get_participants() as $userid => $participant) {
                $out[(int)$userid] = (int)$participant->groupid;
            }
            foreach ($current->get_multigroup() as $userid => $groupids) {
                $out[(int)$userid] = (int)reset($groupids);
            }
        }
        if ($finished) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($finished), SQL_PARAMS_NAMED);
            $rs = $DB->get_recordset_sql(
                "SELECT s.id, s.userid, s.groupid, r.sortorder, r.id AS roundid
                   FROM {contribution_snapshot} s
                   JOIN {contribution_round} r ON r.id = s.roundid
                  WHERE s.roundid $insql AND s.groupid > 0 AND s.state IN ('active', 'latejoin')
               ORDER BY r.sortorder, r.id, s.id",
                $params
            );
            foreach ($rs as $row) {
                $out[(int)$row->userid] = (int)$row->groupid;
            }
            $rs->close();
        }
        // People who no longer have an account are never given a result.
        if ($out) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($out), SQL_PARAMS_NAMED);
            foreach ($DB->get_fieldset_select('user', 'id', "id $insql AND deleted = 1", $params) as $userid) {
                unset($out[(int)$userid]);
            }
        }
        return $out;
    }

    /**
     * Calculates an activity's results.
     *
     * @param stdClass $contribution The activity.
     * @param bool $apply True to store the results; false for a dry run.
     * @param int $actorid Who calculates (0 for a task).
     * @param int[]|null $teamids Only these teams (a dry run of some teams); null for all.
     * @param int $strict A round to work out as if its minimum counted only the raters who really submitted (the
     *     preview of the stricter count), or 0.
     * @return stdClass {people: userid => summary, teams: int, rounds: roundid => name, stored: int, removed: int,
     *     changed: int[] (stored only: the people whose released result changed)}
     */
    public static function calculate(
        stdClass $contribution,
        bool $apply = false,
        int $actorid = 0,
        ?array $teamids = null,
        int $strict = 0
    ): stdClass {
        global $DB;
        $context = round_manager::get_context($contribution);
        $rounds = round_manager::get_rounds((int)$contribution->id);
        if (isset($rounds[$strict])) {
            $rounds[$strict]->minreal = 1;
        }
        $finished = array_filter($rounds, [self::class, 'finished']);
        $ingrade = self::rounds_in_grade($contribution, $rounds);
        $released = self::final_released($contribution, $rounds);
        $calculator = calculators::for_activity($contribution);
        $config = $calculator->decode($contribution->calcconfig ?? null);
        $max = gradebook::internal_max($contribution);
        $missing = in_array($contribution->missingrater ?? '', activity_settings::MISSINGRATER, true)
            ? (string)$contribution->missingrater : scores::MISSING_LEAVEOUT;
        $now = time();
        // Moodle 5.0+ core grade penalties may take the late part; 4.5 never.
        $corelate = core_penalty::active($contribution);

        // What each finished round needs, once: its type, method, criteria, who is rated in which list, and its raters'
        // statuses (for the penalties and the formula's done_X and late_X).
        $setup = [];
        foreach ($finished as $roundid => $round) {
            $setup[$roundid] = self::round_setup($round);
            $setup[$roundid]->statuses = status::for_round($round, null, $now);
            $lists = [];
            $rs = $DB->get_recordset_sql(
                'SELECT DISTINCT rateeid, rateegroupid FROM {contribution_allocation} WHERE roundid = ?',
                [$roundid]
            );
            foreach ($rs as $row) {
                $lists[(int)$row->rateeid][] = (int)$row->rateegroupid;
            }
            $rs->close();
            $setup[$roundid]->lists = $lists;
        }
        // The teachers' overrides in effect, read once; and the entries made on a student's behalf that were voided
        // after the student's dispute, whose ratings are left out as the review's are.
        $effective = overrides::effective($contribution);
        $voided = \mod_contribution\local\onbehalf\entries::voided_raters($contribution);

        $people = self::people($contribution, $finished, $context);
        // Who is held back from a release, and in which rounds; empty when the activity holds nobody.
        $held = hold::people($contribution);
        // The cross-team review mark, worked out once for the whole activity (a class pool compares people of every
        // team) when the activity weighs it or a teacher decided it for some people.
        $reviewsettings = review_mark::settings($contribution, $max);
        $marksof = fn(array $ingrade) => [];
        if ($reviewsettings->weight > 0 || array_filter($effective, fn($p) => !empty($p->reviewfactor))) {
            $excluded = [];
            $weights = [];
            foreach (array_keys($setup) as $roundid) {
                $excluded[$roundid] = \mod_contribution\local\onbehalf\entries::with_voided(
                    overrides::excluded_in($effective, (int)$roundid),
                    $voided[(int)$roundid] ?? [],
                    array_keys($people)
                );
                $weights[$roundid] = overrides::weights_in($effective, (int)$roundid);
            }
            $marksof = fn(array $ingrade) => review_mark::marks(
                review_mark::reviews($setup, $ingrade, $excluded, $weights),
                $reviewsettings,
                $max
            );
        }
        // The rounds as they stand for the people held in the same ones; for everyone else as they are.
        $views = ['' => (object)['setup' => $setup, 'ingrade' => $ingrade, 'released' => $released,
            'marks' => $marksof($ingrade)]];
        $viewof = function (int $userid) use ($held, $contribution, $rounds, $setup, $marksof, &$views): string {
            $mine = array_intersect_key($held[$userid] ?? [], $setup);
            ksort($mine);
            $key = implode(',', array_keys($mine));
            if (!isset($views[$key])) {
                $stand = hold::as_closed($rounds, $mine);
                $ingrade = self::rounds_in_grade($contribution, $stand);
                $views[$key] = (object)['ingrade' => $ingrade, 'released' => self::final_released($contribution, $stand),
                    'marks' => $marksof($ingrade), 'setup' => array_map(function (stdClass $s) use ($stand): stdClass {
                        $s = clone $s;
                        $s->round = $stand[(int)$s->round->id];
                        return $s;
                    }, $setup)];
            }
            return $key;
        };
        $teams = [];
        foreach ($people as $userid => $groupid) {
            $teams[$groupid][] = $userid;
        }
        ksort($teams);
        $out = (object)['people' => [], 'teams' => 0, 'rounds' => array_map(fn($r) => (string)$r->name, $finished),
            'stored' => 0, 'removed' => 0, 'changed' => []];
        $kept = [];
        foreach ($teams as $groupid => $userids) {
            if ($teamids !== null && !in_array($groupid, $teamids)) {
                continue;
            }
            sort($userids);
            $out->teams++;
            // The whole team is worked out for each view of the rounds some of its people have, since a calculator may
            // relate the team's people to each other; each person takes the result of their own view, so a team-mate
            // held in another team changes nobody's result.
            $byview = [];
            foreach ($userids as $userid) {
                $byview[$viewof((int)$userid)][(int)$userid] = true;
            }
            $rows = [];
            foreach ($byview as $key => $mine) {
                $view = $views[$key];
                $results = self::team(
                    $contribution,
                    $groupid,
                    $userids,
                    $view->setup,
                    $view->ingrade,
                    $view->released,
                    $calculator,
                    $config,
                    $max,
                    $missing,
                    array_intersect_key($effective, array_flip($userids)),
                    $corelate,
                    $voided,
                    $reviewsettings,
                    array_intersect_key($view->marks, array_flip($userids))
                );
                foreach (array_intersect_key($results->summaries, $mine) as $userid => $summary) {
                    $out->people[$userid] = $summary;
                }
                foreach ($results->rows as $row) {
                    if (isset($mine[(int)$row->userid])) {
                        $rows[] = $row;
                    }
                }
            }
            if ($apply) {
                $ids = result_store::save($contribution, $userids, $rows, $actorid, null, $out->changed);
                $kept = array_merge($kept, $ids);
                $out->stored += count($ids);
            }
        }
        if ($apply && $teamids === null) {
            $out->removed = result_store::remove_others($contribution, $kept);
        }
        return $out;
    }

    /**
     * What a finished round's scores need: its type, ranking method, the method's configuration and the criteria with
     * their weights (criterion 0 with weight 1 for a method without criteria).
     *
     * @param stdClass $round The round.
     * @return stdClass {round, type, method, config, criteria}
     */
    public static function round_setup(stdClass $round): stdClass {
        global $DB;
        $method = methods::get_method(methods::exists((string)$round->rankmethod) ? (string)$round->rankmethod
            : methods::DEFAULT);
        $criteria = [0 => 1.0];
        if ($method->uses_criteria()) {
            $criteria = array_map('floatval', $DB->get_records_menu(
                'contribution_criteria',
                ['roundid' => $round->id],
                'sortorder, id',
                'id, weight'
            ));
        }
        return (object)['round' => $round, 'type' => round_manager::get_type((string)$round->roundtype),
            'method' => $method, 'config' => methods::config($method->get_type(), $round->rankconfig),
            'criteria' => $criteria];
    }

    /**
     * The results of one team: its people's round results in every finished round, their combined factors, team grades
     * and grades, with the teachers' overrides in effect: ratings left out of the round factors, an adjusted combined
     * factor (within the factor limits, the worked-out factor kept in rawscore) and a set grade; each is a plain line
     * of the breakdown, so the student is told on release.
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team.
     * @param int[] $userids Its people.
     * @param stdClass[] $setup What each finished round needs, by round id.
     * @param stdClass[] $ingrade The rounds whose results may enter the grade, by id.
     * @param bool $released Whether the activity's results are released.
     * @param \mod_contribution\calc\calculator_base $calculator The calculator.
     * @param array $config Its configuration.
     * @param float $max The maximum grade.
     * @param string $missing What a missing rater counts as.
     * @param stdClass[] $effective The overrides in effect for the team's people (overrides:effective()).
     * @param bool $corelate Whether Moodle's core grade penalties take the late part.
     * @param array $voided The raters whose entry made on their behalf was voided, by round: their ratings in that
     *     round are left out.
     * @param stdClass|null $reviewsettings The review mark's settings (review_mark:settings()), or null for none.
     * @param stdClass[] $reviewmarks The team's people's review marks (review_mark:marks()).
     * @return stdClass {rows: stdClass[] (for result_store), summaries: userid => stdClass}
     */
    protected static function team(
        stdClass $contribution,
        int $groupid,
        array $userids,
        array $setup,
        array $ingrade,
        bool $released,
        \mod_contribution\calc\calculator_base $calculator,
        array $config,
        float $max,
        string $missing,
        array $effective = [],
        bool $corelate = false,
        array $voided = [],
        ?stdClass $reviewsettings = null,
        array $reviewmarks = []
    ): stdClass {
        $rows = [];
        $byround = [];
        // Each person's penalties in each finished round they rate in, worked out once.
        $pens = [];
        foreach ($setup as $roundid => $s) {
            foreach ($userids as $userid) {
                $info = $s->statuses[$userid] ?? null;
                if ($info) {
                    $pens[$roundid][$userid] = penalties::for_round($s->round, $info, $max, $corelate);
                }
            }
        }
        foreach ($setup as $roundid => $s) {
            $listgroups = [];
            foreach ($userids as $userid) {
                foreach ($s->lists[$userid] ?? [] as $listgroup) {
                    $listgroups[$listgroup] = $listgroup;
                }
            }
            $byround[$roundid] = $listgroups ? scores::for_lists(
                $s->round,
                $s->type,
                $s->method,
                $s->config,
                $s->criteria,
                array_values($listgroups),
                $missing,
                $userids,
                \mod_contribution\local\onbehalf\entries::with_voided(
                    overrides::excluded_in($effective, (int)$roundid),
                    $voided[(int)$roundid] ?? [],
                    $userids
                ),
                // Ratings a teacher's decision gave less weight.
                overrides::weights_in($effective, (int)$roundid)
            ) : [];
            // Whether and when each person did their part as a rater (formula variables done_X, late_X, pen_X), from
            // their effective status.
            $roundstate = $s->round->status === lifecycle::RELEASED ? result_store::RELEASED : result_store::CALCULATED;
            foreach ($byround[$roundid] as $userid => $person) {
                $info = $s->statuses[$userid] ?? null;
                $pen = $pens[$roundid][$userid] ?? null;
                $person->done = $info && status::is_done($info->status, $s->round) ? 1 : 0;
                $person->late = $info ? round((int)$info->lateminutes / 60, 5) : 0.0;
                $person->penalty = $pen ? (float)$pen->total : 0.0;
                $person->f = $person->excluded ? null : $person->factor;
                // The round's factor before the fallback is below the review threshold.
                $untold = $person->fallbackused && $person->nreal < itemised::LEAST && itemised::guards($s->round);
                if (!empty($s->round->countsforgrade) && !$untold && flags::below_threshold($contribution, $person->rawscore)) {
                    $person->flags[] = flags::BELOW_THRESHOLD;
                }
                if ($info && $info->qualityflags && \mod_contribution\local\participation\quality::failed($info->qualityflags)) {
                    // The person's own submission failed the quality check: the teacher is told.
                    $person->flags[] = flags::QUALITY;
                }
                $rows[] = (object)['roundid' => $roundid, 'criterionid' => 0, 'userid' => $userid, 'groupid' => $person->groupid,
                    'nraters' => $person->nraters, 'nreal' => $person->nreal, 'rawscore' => $person->rawscore,
                    'normscore' => $person->normscore,
                    'factor' => $person->f, 'teamgrade' => null, 'rawgrade' => null, 'grade' => null,
                    'latepenalty' => $pen->late ?? 0.0, 'missedpenalty' => $pen->missed ?? 0.0,
                    'qualitypenalty' => $pen->quality ?? 0.0, 'deppenalty' => $pen->dep ?? 0.0,
                    'totalpenalty' => $pen->total ?? 0.0, 'factorcap' => $pen->cap ?? null,
                    'fallbackused' => $person->fallbackused, 'breakdown' => null,
                    'flags' => $person->flags ? implode(',', array_unique($person->flags)) : null, 'isfinal' => 0,
                    'state' => $roundstate];
                foreach ($person->criteria as $criterionid => $criterion) {
                    $rows[] = (object)['roundid' => $roundid, 'criterionid' => $criterionid, 'userid' => $userid,
                        'groupid' => $person->groupid, 'nraters' => $criterion->nraters, 'nreal' => $criterion->nreal,
                        'rawscore' => $criterion->rawscore, 'normscore' => $criterion->normscore,
                        'factor' => $criterion->rawscore, 'isfinal' => 0,
                        'state' => $roundstate];
                }
            }
        }

        // The combined factor of each person, then the calculator.
        $context = team_context::make($contribution, $groupid, $max, $config, array_intersect_key(
            array_map(fn($s) => $s->round, $setup),
            $ingrade
        ));
        $teamgrades = team_grades::for_team($contribution, $groupid, $userids);
        foreach ($userids as $userid) {
            $person = (object)['userid' => $userid, 'groupid' => $groupid, 'rounds' => [], 'flags' => [],
                'teamgrade' => $teamgrades[$userid]->grade ?? null, 'penalty' => 0.0, 'teacher' => 0.0, 'nraters' => 0,
                'nreal' => 0];
            $person->flags = $teamgrades[$userid]->flags ?? [];
            $sum = 0.0;
            $weights = 0.0;
            foreach ($ingrade as $roundid => $round) {
                $result = $byround[$roundid][$userid] ?? null;
                if (!$result) {
                    continue;
                }
                $person->rounds[$roundid] = $result;
                $person->flags = array_merge($person->flags, $result->flags);
                if (!empty($round->countsforgrade) && $result->f !== null) {
                    $weight = max(0.0, (float)$round->weight);
                    $sum += $weight * (float)$result->f;
                    $weights += $weight;
                    $person->nraters += $result->nraters;
                    $person->nreal += $result->nreal;
                }
            }
            // The flags of finished rounds not in the activity's result yet (released round by round, before their
            // release) ask for a review too.
            foreach ($byround as $roundid => $results) {
                if (!isset($ingrade[$roundid]) && isset($results[$userid])) {
                    $person->flags = array_merge($person->flags, $results[$userid]->flags);
                }
            }
            if ($weights > 0) {
                $person->rawfactor = $sum / $weights;
                if (flags::below_threshold($contribution, $person->rawfactor)) {
                    $person->flags[] = flags::BELOW_THRESHOLD;
                }
            } else {
                $person->rawfactor = 1.0;
                $person->flags[] = self::FLAG_NOROUND;
            }
            $own = $effective[$userid] ?? null;
            $person->workedout = $person->rawfactor;
            $person->factor = max($context->factormin, min($context->factormax, $person->rawfactor));
            if ($own && $own->factor !== null) {
                // An adjusted factor replaces F, within the limits; the calculator sees it as the factor before and
                // after the limits, and the worked-out factor stays in rawscore.
                $person->factor = max($context->factormin, min($context->factormax, (float)$own->factor));
                $person->rawfactor = $person->factor;
            }
            // Penalties for not taking part over the rounds in the grade, capped; a lead's cap is 1.5 times the total
            // cap; the factor cap from the rounds that apply.
            $mine = [];
            $lead = false;
            $person->participation = [];
            foreach ($ingrade as $roundid => $round) {
                $info = $setup[$roundid]->statuses[$userid] ?? null;
                if (!$info) {
                    continue;
                }
                $mine[$roundid] = $pens[$roundid][$userid] ?? penalties::for_round($round, $info, $max, $corelate);
                $lead = $lead || !empty($info->islead);
                if ($info->qualityflags && \mod_contribution\local\participation\quality::failed($info->qualityflags)) {
                    $person->flags[] = flags::QUALITY;
                }
                if (status::counts_as_missed($info->status, $round)) {
                    $person->flags[] = flags::MISSED;
                }
                $person->participation[$roundid] = (object)['penalty' => (float)$mine[$roundid]->total,
                    'done' => status::is_done($info->status, $round) ? 1 : 0, 'late' => round((int)$info->lateminutes / 60, 5),
                    'status' => $info->status];
            }
            $total = penalties::total($mine, $contribution, $lead);
            $person->penalty = $total->total;
            $person->penaltylines = $total->lines;
            $person->penaltyparts = $mine;
            $person->factorcap = null;
            // A cap below the activity's minimum factor works as the minimum: nobody gets less.
            $cap = $total->factorcap === null ? null : max((float)$total->factorcap, (float)$context->factormin);
            if ($cap !== null && $cap < $person->factor - 0.000005) {
                $person->factorcap = (object)['cap' => $cap, 'rounds' => $total->capfrom];
            }
            $context->people[$userid] = $person;
        }
        $grades = $calculator->calculate($context);
        $grades = self::apply_factor_caps($calculator, $context, $grades);

        $summaries = [];
        foreach ($context->people as $userid => $person) {
            $grade = $grades[$userid] ?? null;
            $own = $effective[$userid] ?? null;
            if ($grade && $reviewsettings && isset($reviewmarks[$userid])) {
                // The cross-team review mark blended in, before the teachers' overrides act on it.
                review_mark::blend(
                    $grade,
                    $person,
                    review_mark::share($reviewsettings, $own),
                    $reviewmarks[$userid],
                    $max,
                    (float)$context->floorpct
                );
            }
            if ($own && $grade) {
                $grade = self::apply_overrides($grade, $own, $person, $max);
            }
            $flags = array_values(array_unique(array_merge($person->flags, $grade ? $grade->flags : [])));
            // A grade a teacher set replaces the grade with every penalty in it: none is stored with it.
            $setgrade = $own && $own->grade !== null;
            if ($setgrade) {
                $person->penalty = 0.0;
            }
            $parts = $setgrade ? [] : $person->penaltyparts;
            $sum = fn(string $field) => round(array_sum(array_map(fn($p) => (float)$p->$field, $parts)), 5);
            $capped = !$setgrade && $person->factorcap !== null && $grade && $grade->rawgrade !== null;
            $rows[] = (object)['roundid' => 0, 'criterionid' => 0, 'userid' => $userid, 'groupid' => $groupid,
                'nraters' => $person->nraters, 'nreal' => $person->nreal, 'rawscore' => $person->workedout, 'normscore' => null,
                'factor' => $capped ? $person->factorcap->cap : $person->factor, 'teamgrade' => $person->teamgrade,
                'rawgrade' => $grade ? $grade->rawgrade : null, 'grade' => $grade ? $grade->grade : null,
                'latepenalty' => $sum('late'), 'missedpenalty' => $sum('missed'), 'qualitypenalty' => $sum('quality'),
                'deppenalty' => $sum('dep'), 'totalpenalty' => (float)$person->penalty,
                'factorcap' => $capped ? $person->factorcap->cap : null,
                'fallbackused' => null, 'breakdown' => $grade ? $grade->breakdown_json() : null,
                'flags' => $flags ? implode(',', $flags) : null, 'isfinal' => 1,
                'state' => $released ? result_store::RELEASED : result_store::CALCULATED];
            $roundsummary = [];
            foreach (array_keys($setup) as $roundid) {
                $result = $byround[$roundid][$userid] ?? null;
                if ($result) {
                    $roundsummary[$roundid] = (object)['f' => $result->f, 'rawscore' => $result->rawscore,
                        'nraters' => $result->nraters, 'nreal' => $result->nreal, 'normscore' => $result->normscore,
                        'fallbackused' => $result->fallbackused, 'ingrade' => isset($ingrade[$roundid])];
                }
            }
            $summaries[$userid] = (object)['userid' => $userid, 'groupid' => $groupid, 'rounds' => $roundsummary,
                'rawfactor' => $person->workedout, 'factor' => $person->factor, 'teamgrade' => $person->teamgrade,
                'rawgrade' => $grade ? $grade->rawgrade : null, 'grade' => $grade ? $grade->grade : null, 'flags' => $flags,
                'lines' => $grade ? $grade->lines : [], 'penalty' => (float)$person->penalty,
                'factorcap' => $capped ? $person->factorcap->cap : null];
        }
        return (object)['rows' => $rows, 'summaries' => $summaries];
    }

    /**
     * The factor cap ("cap the factor at x"): the people whose own factor is capped are worked out a second time by the
     * calculator with the capped factor, so any calculator (WebPA's share, a formula) gives the grade it would give at
     * that factor.
     *
     * @param \mod_contribution\calc\calculator_base $calculator The calculator.
     * @param team_context $context The team, with each person's factorcap (null or {cap, rounds}).
     * @param \mod_contribution\calc\grade_result[] $grades The first pass.
     * @return \mod_contribution\calc\grade_result[] userid => result
     */
    protected static function apply_factor_caps(
        \mod_contribution\calc\calculator_base $calculator,
        team_context $context,
        array $grades
    ): array {
        $capped = array_filter($context->people, fn($p) => $p->factorcap !== null);
        if (!$capped) {
            return $grades;
        }
        $second = clone $context;
        $second->people = [];
        foreach ($context->people as $userid => $person) {
            $copy = clone $person;
            if ($person->factorcap !== null) {
                $cap = (float)$person->factorcap->cap;
                $copy->factor = $cap;
                $copy->rawfactor = $copy->factor;
                // A formula built on the round factors [[f_X]] sees them capped too; the raters, normalised and self
                // scores stay as they are.
                $copy->rounds = [];
                foreach ($person->rounds as $roundid => $round) {
                    $roundcopy = clone $round;
                    if ($roundcopy->f !== null && isset($context->rounds[$roundid])) {
                        $roundcopy->f = min((float)$roundcopy->f, $cap);
                    }
                    $copy->rounds[$roundid] = $roundcopy;
                }
            }
            $second->people[$userid] = $copy;
        }
        $again = $calculator->calculate($second);
        foreach ($capped as $userid => $person) {
            $first = $grades[$userid] ?? null;
            $then = $again[$userid] ?? null;
            if (!$first || !$then || $first->rawgrade === null || $then->rawgrade === null) {
                continue;
            }
            $lines = [];
            foreach ($first->lines as $line) {
                $lines[] = $line;
                if ($line[0] === 'beforepenalties') {
                    break;
                }
            }
            $lines[] = ['factorcap', ['cap' => (float)$person->factorcap->cap, 'rounds' => $person->factorcap->rounds,
                'grade' => (float)$then->rawgrade]];
            $after = false;
            foreach ($then->lines as $line) {
                if ($after) {
                    $lines[] = $line;
                }
                $after = $after || $line[0] === 'beforepenalties';
            }
            $then->lines = $lines;
            $then->rawgrade = $first->rawgrade;
            $grades[$userid] = $then;
        }
        return $grades;
    }

    /**
     * Works out again the results of the teams of some people and stores them (task recalculate_user); the caller holds
     * the activity's lock.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people.
     * @return int[] The people of those teams, whose results were written.
     */
    public static function recalculate_people(stdClass $contribution, array $userids): array {
        $context = round_manager::get_context($contribution);
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $people = self::people($contribution, array_filter($rounds, [self::class, 'finished']), $context);
        $teams = [];
        foreach ($userids as $userid) {
            if (isset($people[(int)$userid])) {
                $teams[$people[(int)$userid]] = true;
            }
        }
        if (!$teams) {
            return [];
        }
        $teamids = array_keys($teams);
        $done = self::calculate($contribution, true, 0, $teamids);
        self::notify_changed($contribution, $done->changed);
        return array_map('intval', array_keys(array_filter($people, fn($g) => in_array($g, $teamids, true))));
    }

    /**
     * Tells the people whose released result a calculation changed (message provider "resultchanged"): a settings
     * change, a finished round edited, ratings that arrived after the release, an extension or excusal decided late.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people.
     * @return int How many were told.
     */
    public static function notify_changed(stdClass $contribution, array $userids): int {
        $sent = 0;
        foreach (array_unique(array_map('intval', $userids)) as $userid) {
            $sent += \mod_contribution\local\review\notices::result_changed(
                $contribution,
                $userid,
                \mod_contribution\local\review\notices::RECALCULATED
            ) ? 1 : 0;
        }
        return $sent;
    }

    /**
     * A person's grade with the teachers' overrides in effect, as plain lines for the student: a set grade replaces the
     * grade before penalties and the grade; an adjusted factor and ratings left out are said in words.
     *
     * @param \mod_contribution\calc\grade_result $grade The calculator's result.
     * @param stdClass $own The person's overrides (overrides:effective()).
     * @param stdClass $person The person as the calculator saw them (rounds with their ratings left out).
     * @param float $max The maximum grade.
     * @return \mod_contribution\calc\grade_result
     */
    protected static function apply_overrides(
        \mod_contribution\calc\grade_result $grade,
        stdClass $own,
        stdClass $person,
        float $max
    ): \mod_contribution\calc\grade_result {
        $first = [];
        if ($own->factor !== null) {
            $first[] = ['factoradjusted', (float)$person->factor];
        }
        $leftout = 0;
        $weighted = 0;
        foreach ($person->rounds as $round) {
            $leftout += (int)($round->leftout ?? 0);
            $weighted += (int)($round->weighted ?? 0);
        }
        if ($leftout) {
            $first[] = ['ratingsleftout', $leftout];
        }
        if ($weighted) {
            // Ratings a teacher's decision gave less weight.
            $first[] = ['ratersweighted', $weighted];
        }
        $lines = array_merge($first, $grade->lines);
        if ($own->grade !== null) {
            $set = round(max(0.0, min($max, (float)$own->grade)), 5);
            // A set grade replaces the grade and every penalty in it (the lines of penalties go with them).
            $lines = array_values(array_filter(
                $lines,
                fn($line) => !in_array($line[0], ['beforepenalties', 'penalty', 'floor', 'final', 'nograde', 'factorcap',
                    'factorcapblend', 'penaltyreview'], true)
                    && !str_starts_with((string)$line[0], 'pen_')
            ));
            $lines[] = ['gradeset', $set];
            $lines[] = ['final', $set];
            $grade->rawgrade = $set;
            $grade->grade = $set;
        }
        $grade->lines = $lines;
        $grade->flags = array_values(array_unique(array_merge($grade->flags, [overrides::FLAG_OVERRIDDEN])));
        return $grade;
    }

    /**
     * Calculates and stores an activity's results under the activity's lock, waiting longer than other changes do.
     *
     * @param stdClass $contribution The activity.
     * @param int $actorid Who calculates (0 for a task).
     * @param int $wait Seconds to wait for the lock.
     * @return stdClass As calculate().
     * @throws \mod_contribution\local\refused err_busy when the lock stays taken.
     */
    public static function run(stdClass $contribution, int $actorid = 0, int $wait = self::LOCKWAIT): stdClass {
        return activity_lock::run($contribution, function () use ($contribution, $actorid): stdClass {
            global $DB;
            // Read the activity again inside the lock: its settings may have changed while this waited.
            $contribution = $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
            $done = self::calculate($contribution, true, $actorid);
            self::notify_changed($contribution, $done->changed);
            return $done;
        }, $wait);
    }
}
