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

namespace mod_contribution;

use mod_contribution\local\calculation\result_store;
use mod_contribution\local\curriculum\tags;
use mod_contribution\local\gradebook;
use mod_contribution\local\review\flags;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The evidence of this activity for outcome-based reports (owner's decisions CS1 to CS4): a public,
 * read-only class for reporting plugins such as Activity Downloads, which treat this activity as optional
 * (`class_exists('\mod_contribution\outcome_evidence')`). It reads only this plugin's tables and needs no
 * curriculum plugin: tags keep their keys, revisions and labels.
 *
 * Only released and adjudicated results count, and only for valid tags (status "ok"; an outdated tag is
 * valid in its own revision, which it names). Items are rounds without criteria and the criteria of
 * rounds ranked per criterion; a criterion without tags of its own takes its round's (CS1). Per student
 * and item:
 *
 * - percent: the grade before participation penalties as a percentage of the maximum (CS3): the team
 *   grade times the item's factor (the round's factor, or the criterion's relative score), within the
 *   factor limits, at most the maximum. When a teacher changed the activity's result (an adjusted factor or
 *   a set grade) or the gradebook overrides the grade, that result is the evidence of every item of the
 *   rounds in it: percent is then the activity's grade before penalties, or the gradebook's grade, as a
 *   percentage (source "override" or "gradebook");
 * - relative: the item's relative score (1 is an average contribution), normalised (0 to 1), raters.
 *
 * A student with no result for an item (left out, no team grade, not rated) has no evidence for it, never a
 * neutral value. Nothing says who rated whom.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class outcome_evidence {
    /** @var string The item's own figures. */
    const SOURCE_ITEM = 'item';
    /** @var string A teacher's change of the activity's result. */
    const SOURCE_OVERRIDE = 'override';
    /** @var string The gradebook's overridden grade. */
    const SOURCE_GRADEBOOK = 'gradebook';

    /**
     * The evidence of every Contribution 360 activity of a course.
     *
     * @param int $courseid The course.
     * @return array cmid => for_activity()
     */
    public static function for_course(int $courseid): array {
        $out = [];
        foreach (get_fast_modinfo($courseid)->get_instances_of('contribution') as $cm) {
            if (empty($cm->deletioninprogress)) {
                $out[(int)$cm->id] = self::for_activity((int)$cm->id);
            }
        }
        return $out;
    }

    /**
     * The evidence of one activity.
     *
     * @param int $cmid The course module.
     * @return array {activity: {cmid, idnumber, name, maxgrade, gradetype}, items: [{roundid, varname, round,
     *     criterionid, criterion, weight, tags: [{entrykey, level, share, recordrevisionid, fwrevisionid, label,
     *     inherited}]}], students: userid => [{item (index in items), percent, source, relative, normalised,
     *     raters}]}
     */
    public static function for_activity(int $cmid): array {
        global $DB;
        $cm = get_coursemodule_from_id('contribution', $cmid, 0, false, MUST_EXIST);
        $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
        $max = gradebook::internal_max($contribution);
        $out = ['activity' => ['cmid' => (int)$cm->id, 'idnumber' => (string)$cm->idnumber,
            'name' => format_string($contribution->name, true, ['context' => \context_module::instance($cm->id)]),
            'maxgrade' => $max, 'gradetype' => (int)$contribution->grade > 0 ? 'points'
                : ((int)$contribution->grade < 0 ? 'scale' : 'none')], 'items' => [], 'students' => []];

        // The items and their valid tags.
        $items = [];
        foreach (round_manager::get_rounds((int)$contribution->id) as $roundid => $round) {
            $roundtags = tags::for_round((int)$roundid);
            if (!$roundtags) {
                continue;
            }
            $criteria = $DB->get_records('contribution_criteria', ['roundid' => $roundid], 'sortorder, id', 'id, name, weight');
            $method = \mod_contribution\rank\registry::exists((string)$round->rankmethod)
                ? \mod_contribution\rank\registry::get_method((string)$round->rankmethod) : null;
            $percriterion = $method && $method->uses_criteria() && $criteria;
            foreach ($percriterion ? array_keys($criteria) : [0] as $criterionid) {
                $valid = [];
                foreach (tags::effective($roundtags, (int)$criterionid) as $row) {
                    if ($row->status === tags::OK) {
                        $valid[] = ['entrykey' => (string)$row->entrykey, 'level' => (string)$row->entrylevel,
                            'share' => (float)$row->share, 'recordrevisionid' => (int)$row->recordrevisionid,
                            'fwrevisionid' => (int)$row->fwrevisionid, 'label' => (string)$row->label,
                            'inherited' => (bool)$row->inherited];
                    }
                }
                if (!$valid) {
                    continue;
                }
                $items[] = ['roundid' => (int)$roundid, 'varname' => (string)$round->varname,
                    'round' => format_string($round->name), 'criterionid' => (int)$criterionid,
                    'criterion' => $criterionid ? format_string($criteria[$criterionid]->name) : '',
                    'weight' => $criterionid ? (float)$criteria[$criterionid]->weight : (float)$round->weight,
                    'tags' => $valid];
            }
        }
        $out['items'] = $items;
        if (!$items) {
            return $out;
        }

        // Released and adjudicated results only.
        [$instates, $params] = $DB->get_in_or_equal(result_store::VISIBLE, SQL_PARAMS_NAMED, 'st');
        $params['c'] = $contribution->id;
        $rows = $DB->get_records_select(
            'contribution_result',
            "contributionid = :c AND state $instates",
            $params,
            'id',
            'id, roundid, criterionid, userid, nraters, rawscore, normscore, factor, teamgrade, rawgrade'
        );
        $results = [];
        foreach ($rows as $row) {
            $results[(int)$row->userid][(int)$row->roundid][(int)$row->criterionid] = $row;
        }
        $changed = overrides::effective($contribution);
        $gradebook = flags::gradebook_overrides($contribution, array_keys($results));
        $min = (float)$contribution->factorcapmin;
        $limit = (float)$contribution->factorcapmax;
        foreach ($results as $userid => $byround) {
            $final = $byround[0][0] ?? null;
            if (!$final) {
                continue;
            }
            $override = null;
            $source = self::SOURCE_ITEM;
            if (array_key_exists($userid, $gradebook) && $gradebook[$userid] !== null) {
                [$override, $source] = [$gradebook[$userid] / $max * 100, self::SOURCE_GRADEBOOK];
            } else if (
                isset($changed[$userid]) && ($changed[$userid]->factor !== null || $changed[$userid]->grade !== null)
                    && $final->rawgrade !== null
            ) {
                [$override, $source] = [(float)$final->rawgrade / $max * 100, self::SOURCE_OVERRIDE];
            }
            foreach ($items as $index => $item) {
                $row = $byround[$item['roundid']][$item['criterionid']] ?? null;
                if (!$row || $row->factor === null) {
                    continue;
                }
                if ($override !== null) {
                    $percent = $override;
                } else {
                    if ($final->teamgrade === null) {
                        continue;
                    }
                    $factor = max($min, min($limit, (float)$row->factor));
                    $percent = min($max, (float)$final->teamgrade * $factor) / $max * 100;
                }
                $out['students'][$userid][] = ['item' => $index, 'percent' => round(max(0.0, min(100.0, $percent)), 2),
                    'source' => $source, 'relative' => $row->rawscore === null ? null : round((float)$row->rawscore, 5),
                    'normalised' => $row->normscore === null ? null : round((float)$row->normscore, 5),
                    'raters' => (int)$row->nraters];
            }
        }
        return $out;
    }
}
