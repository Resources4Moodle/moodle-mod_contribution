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
use mod_contribution\local\rating\form_data;
use mod_contribution\local\rating\submission;
use mod_contribution\local\rating\task;
use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;

/**
 * Saves the current user's ratings in a round as a draft, or submits them (Section 18.3,
 * mod_contribution_save_ratings), with the same server check as the rating page: a tie is refused
 * here as there. The rating page's automatic saves use it.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class save_ratings extends external_api {
    /**
     * One rating: a value or a "couldn't observe" mark for a pair and criterion.
     *
     * @return external_single_structure
     */
    public static function rating_structure(): external_single_structure {
        return new external_single_structure([
            'allocationid' => new external_value(PARAM_INT, 'The pair'),
            'criterionid' => new external_value(PARAM_INT, 'The criterion, 0 without criteria', VALUE_DEFAULT, 0),
            'value' => new external_value(
                PARAM_FLOAT,
                'The method\'s value (position, points, step)',
                VALUE_DEFAULT,
                null,
                NULL_ALLOWED
            ),
            'notobserved' => new external_value(PARAM_BOOL, 'Couldn\'t observe this person', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * The texts about one person: justification and prompt answers.
     *
     * @return external_single_structure
     */
    public static function comment_structure(): external_single_structure {
        return new external_single_structure([
            'allocationid' => new external_value(PARAM_INT, 'The pair'),
            'justification' => new external_value(PARAM_RAW, 'The justification, plain text', VALUE_DEFAULT, ''),
            'feedback' => new external_multiple_structure(new external_single_structure([
                'prompt' => new external_value(PARAM_ALPHA, 'A prompt key'),
                'text' => new external_value(PARAM_RAW, 'The answer, plain text'),
            ]), 'Prompt answers', VALUE_DEFAULT, []),
        ]);
    }

    /**
     * The parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module id'),
            'roundid' => new external_value(PARAM_INT, 'The round'),
            'ratings' => new external_multiple_structure(self::rating_structure(), 'Values and marks'),
            'comments' => new external_multiple_structure(self::comment_structure(), 'Texts', VALUE_DEFAULT, []),
            'submit' => new external_value(PARAM_BOOL, 'Submit (true) or save a draft (false)', VALUE_DEFAULT, false),
            'activeseconds' => new external_value(PARAM_INT, 'Seconds of activity since the last save', VALUE_DEFAULT, 0),
            'auto' => new external_value(PARAM_BOOL, 'An automatic draft save of the rating page', VALUE_DEFAULT, false),
            'withextras' => new external_value(
                PARAM_BOOL,
                'True when answers, nominations, reasons and confirmations are sent (they then replace the stored ones); '
                    . 'false keeps the stored ones',
                VALUE_DEFAULT,
                false
            ),
            'answers' => new external_multiple_structure(new external_single_structure([
                'allocationid' => new external_value(PARAM_INT, 'The pair'),
                'questionid' => new external_value(PARAM_INT, 'The evidence question'),
                'level' => new external_value(PARAM_INT, '0 never, 1 sometimes, 2 mostly, 3 always'),
            ]), 'Evidence answers (SPEC 23.3)', VALUE_DEFAULT, []),
            'nominations' => new external_multiple_structure(new external_single_structure([
                'kind' => new external_value(PARAM_ALPHA, 'most or next'),
                'userid' => new external_value(PARAM_INT, 'The team-mate named; 0 for "I would rather not say"'),
            ]), 'The two confidential nominations (SPEC 23.4)', VALUE_DEFAULT, []),
            'reasons' => new external_multiple_structure(new external_single_structure([
                'allocationid' => new external_value(PARAM_INT, 'The pair'),
                'text' => new external_value(PARAM_RAW, 'Why the points differ from the proposal, plain text'),
            ]), 'Reasons (SPEC 23.3)', VALUE_DEFAULT, []),
            'flatreasons' => new external_multiple_structure(new external_single_structure([
                'card' => new external_value(PARAM_ALPHANUMEXT, 'The card key'),
                'text' => new external_value(PARAM_RAW, 'The line confirming a level split, plain text'),
            ]), 'Confirmations of a level split (SPEC 23.5)', VALUE_DEFAULT, []),
        ]);
    }

    /**
     * Saves or submits.
     *
     * @param int $cmid The course module id.
     * @param int $roundid The round.
     * @param array $ratings Values and marks.
     * @param array $comments Texts.
     * @param bool $submit Submit or save a draft.
     * @param int $activeseconds Seconds of activity since the last save.
     * @param bool $auto An automatic save.
     * @param bool $withextras Whether the answers, nominations, reasons and confirmations are sent.
     * @param array $answers Items {allocationid, questionid, level}.
     * @param array $nominations Items {kind, userid}.
     * @param array $reasons Items {allocationid, text}.
     * @param array $flatreasons Items {card, text}.
     * @return array {saved, submitted, status, errors}
     */
    public static function execute(
        int $cmid,
        int $roundid,
        array $ratings,
        array $comments = [],
        bool $submit = false,
        int $activeseconds = 0,
        bool $auto = false,
        bool $withextras = false,
        array $answers = [],
        array $nominations = [],
        array $reasons = [],
        array $flatreasons = []
    ): array {
        global $DB, $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['cmid' => $cmid, 'roundid' => $roundid,
            'ratings' => $ratings, 'comments' => $comments, 'submit' => $submit, 'activeseconds' => $activeseconds,
            'auto' => $auto, 'withextras' => $withextras, 'answers' => $answers, 'nominations' => $nominations,
            'reasons' => $reasons, 'flatreasons' => $flatreasons]);
        [, $cm] = get_course_and_cm_from_cmid($params['cmid'], 'contribution');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/contribution:rate', $context);
        $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
        $round = round_manager::get_round((int)$contribution->id, $params['roundid']);
        $task = task::for_rater($contribution, $round, $context, (int)$USER->id);
        [$values, $notobserved, $texts] = form_data::from_rows($task, $params['ratings'], $params['comments']);
        $extras = $params['withextras'] ? form_data::extras_from_rows(
            $params['answers'],
            $params['nominations'],
            $params['reasons'],
            $params['flatreasons']
        ) : null;
        try {
            // As the rating page: the round open, the person with people to rate (docs/FEATURES.md).
            \mod_contribution\local\features::require_feature('rate', $contribution, $cm, $context, (int)$USER->id, $round);
            $result = submission::save(
                $task,
                $values,
                $notobserved,
                $texts,
                $params['submit'],
                $params['activeseconds'],
                $params['auto'] && !$params['submit'],
                null,
                $extras
            );
        } catch (refused $e) {
            return ['saved' => false, 'submitted' => false,
                'status' => submission::get((int)$round->id, (int)$USER->id)->status ?? submission::NOTSTARTED,
                'errors' => [['key' => 'general', 'message' => $e->getMessage()]]];
        }
        return [
            'saved' => $result->saved,
            'submitted' => $result->submitted,
            'status' => $result->status,
            'errors' => array_map(fn($e) => ['key' => $e->key, 'message' => $e->message], $result->errors),
        ];
    }

    /**
     * The result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'saved' => new external_value(PARAM_BOOL, 'Whether anything was stored'),
            'submitted' => new external_value(PARAM_BOOL, 'Whether the ratings are now submitted'),
            'status' => new external_value(PARAM_ALPHA, 'The submission status'),
            'errors' => new external_multiple_structure(new external_single_structure([
                'key' => new external_value(PARAM_RAW, 'Where: general, card:<key>, row:<allocation id>, flat:<card key> or '
                    . 'nominations'),
                'message' => new external_value(PARAM_TEXT, 'What to put right'),
            ])),
        ]);
    }
}
