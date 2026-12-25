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

namespace mod_contribution\external;

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_contribution\local\rating\submission;
use mod_contribution\local\rating\task;
use mod_contribution\local\round\round_manager;

/**
 * The current user's rating task in a round (mod_contribution_get_rating_task): what they rate, as names within their
 * own team and aliases across teams, the method and its settings, their policy, and what they have saved.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_rating_task extends external_api {
    /**
     * The parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'roundid' => new external_value(PARAM_INT, 'The round'),
        ]);
    }

    /**
     * The task.
     *
     * @param int $cmid The course module id.
     * @param int $roundid The round.
     * @return array
     */
    public static function execute(int $cmid, int $roundid): array {
        global $DB, $USER;
        ['cmid' => $cmid, 'roundid' => $roundid] = self::validate_parameters(
            self::execute_parameters(),
            ['cmid' => $cmid, 'roundid' => $roundid]
        );
        [, $cm] = get_course_and_cm_from_cmid($cmid, 'contribution');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/contribution:rate', $context);
        $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
        $round = round_manager::get_round((int)$contribution->id, $roundid);
        // As the rating page: the round open, the person with people to rate.
        \mod_contribution\local\features::require_feature('rate', $contribution, $cm, $context, (int)$USER->id, $round);
        $task = task::for_rater($contribution, $round, $context, (int)$USER->id);
        return $task->export(submission::view($task));
    }

    /**
     * The result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'roundid' => new external_value(PARAM_INT, 'The round'),
            'name' => new external_value(PARAM_TEXT, 'The round\'s name'),
            'roundstatus' => new external_value(PARAM_ALPHA, 'The round\'s state'),
            'timedue' => new external_value(PARAM_INT, 'The due date'),
            'timecutoff' => new external_value(PARAM_INT, 'The cut-off'),
            'method' => new external_value(PARAM_ALPHANUMEXT, 'The ranking method'),
            'widget' => new external_value(PARAM_ALPHA, 'How values are given: list, number or scale'),
            'settings' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_ALPHANUMEXT, 'Setting'),
                'value' => new external_value(PARAM_RAW, 'Value'),
            ]), 'The method\'s settings raters need (total, steps, the rules on equal and level ratings, the spread)'),
            'nearequal' => new external_value(PARAM_FLOAT, 'The highest less the lowest score of a card, in points per 100, at '
                . 'or below which a rater is asked to confirm it, when the method\'s settings ask for that'),
            'anonymity' => new external_value(PARAM_TEXT, 'Who will see the ratings, in one sentence'),
            'justify' => new external_value(PARAM_ALPHA, 'Justification rule: none, extremes or all'),
            'justifymin' => new external_value(PARAM_INT, 'Shortest justification, in characters'),
            'prompts' => new external_multiple_structure(new external_value(PARAM_ALPHA, 'A prompt key'), 'Prompts asked'),
            'welldonemin' => new external_value(PARAM_INT, 'Shortest text on what a person did well (prompt "welldone", '
                . 'required when asked); 0 when not asked'),
            'allownotobserved' => new external_value(PARAM_BOOL, 'Whether "couldn\'t observe" is allowed'),
            'notobservedcap' => new external_value(PARAM_INT, 'Most people that may be marked "couldn\'t observe"'),
            'criteria' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Criterion id, 0 without criteria'),
                'name' => new external_value(PARAM_TEXT, 'Criterion name'),
            ])),
            'cards' => new external_multiple_structure(new external_single_structure([
                'key' => new external_value(PARAM_ALPHANUMEXT, 'Card key'),
                'label' => new external_value(PARAM_TEXT, 'The team\'s name (own team) or alias'),
                'own' => new external_value(PARAM_BOOL, 'Whether it is the rater\'s own team'),
                'selfplacement' => new external_value(PARAM_BOOL, 'Whether the rater places themselves among their team'),
                'leastapart' => new external_value(PARAM_INT, 'How many points apart the highest and lowest must be; 0: no rule'),
                'gaps' => new external_multiple_structure(new external_single_structure([
                    'people' => new external_value(PARAM_INT, 'People observed on the list'),
                    'gap' => new external_value(PARAM_INT, 'How far apart any two must be; 0: not everyone the same'),
                    'text' => new external_value(PARAM_TEXT, 'The rule in words'),
                ]), 'Under "no ties": the gap that applies, by how many people are observed'),
                'rows' => new external_multiple_structure(new external_single_structure([
                    'key' => new external_value(PARAM_ALPHANUMEXT, 'Row key'),
                    'allocationid' => new external_value(PARAM_INT, 'The pair, 0 for a team-mate shown for placement'),
                    'label' => new external_value(PARAM_TEXT, 'Name within one\'s own team, alias across teams'),
                    'isself' => new external_value(PARAM_BOOL, 'Whether it is the rater'),
                    'statement' => new external_value(PARAM_RAW, 'The person\'s statement (HTML) in cross-team rounds, or empty'),
                ])),
            ])),
            'status' => new external_value(PARAM_ALPHA, 'The rater\'s submission status'),
            'timesubmitted' => new external_value(PARAM_INT, 'When it was submitted, 0 if not'),
            'canedit' => new external_value(PARAM_BOOL, 'Whether the rater can save now'),
            'reason' => new external_value(PARAM_TEXT, 'Why not, when they cannot'),
            'ratings' => new external_multiple_structure(save_ratings::rating_structure(), 'What is stored'),
            'comments' => new external_multiple_structure(save_ratings::comment_structure(), 'Texts stored'),
            // Release 1.0.3, part B.
            'whoseeswhat' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'One line'),
                'Who sees what, from the round\'s settings'
            ),
            'questions' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'The question'),
                'text' => new external_value(PARAM_TEXT, 'The question\'s text'),
                'weight' => new external_value(PARAM_FLOAT, 'Its weight in the proposed split'),
                'levels' => new external_multiple_structure(new external_single_structure([
                    'level' => new external_value(PARAM_INT, '0 never, 1 sometimes, 2 mostly, 3 always'),
                    'label' => new external_value(PARAM_TEXT, 'The level\'s name'),
                    'anchor' => new external_value(PARAM_TEXT, 'What it means for this question'),
                ])),
            ]), 'The evidence questions, asked about everyone rated but oneself'),
            'answers' => new external_multiple_structure(new external_single_structure([
                'allocationid' => new external_value(PARAM_INT, 'The pair'),
                'questionid' => new external_value(PARAM_INT, 'The question'),
                'level' => new external_value(PARAM_INT, 'The level'),
            ]), 'The answers stored'),
            'proposal' => new external_multiple_structure(new external_single_structure([
                'allocationid' => new external_value(PARAM_INT, 'The pair'),
                'points' => new external_value(PARAM_INT, 'The points the answers propose'),
            ]), 'The split the stored answers propose (points rounds)'),
            'tolerance' => new external_value(PARAM_FLOAT, 'Points that may differ from the proposal without a reason'),
            'reasons' => new external_multiple_structure(new external_single_structure([
                'allocationid' => new external_value(PARAM_INT, 'The pair'),
                'text' => new external_value(PARAM_TEXT, 'The reason stored'),
            ]), 'Reasons stored for points that differ from the proposal'),
            'flatreasons' => new external_multiple_structure(new external_single_structure([
                'card' => new external_value(PARAM_ALPHANUMEXT, 'The card key'),
                'text' => new external_value(PARAM_TEXT, 'The line stored'),
            ]), 'Lines stored confirming a level split'),
            'nominations' => new external_value(PARAM_BOOL, 'Whether the round asks the two nominations'),
            'nominees' => new external_multiple_structure(new external_single_structure([
                'userid' => new external_value(PARAM_INT, 'A team-mate who may be named'),
                'label' => new external_value(PARAM_TEXT, 'Their name'),
            ]), 'Who may be named; 0 is "I would rather not say"'),
            'nominated' => new external_multiple_structure(new external_single_structure([
                'kind' => new external_value(PARAM_ALPHA, 'most or next'),
                'userid' => new external_value(PARAM_INT, 'Who was named; 0 for "I would rather not say"'),
            ]), 'The nominations stored'),
        ]);
    }
}
