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

namespace mod_contribution\local\templates;

use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\rules\rule;
use stdClass;

/**
 * The shape of a template (Section 17.2): the JSON of an activity's setup, with "schema": 1.
 *
 * A template holds the activity's settings (without its name and description unless the teacher chose to keep them;
 * without dates, the final release date and the completion rules, which belong to one run of a course), its rounds
 * in order with their settings, criteria, rules, dependencies on earlier rounds and reminders, and the policy and
 * calculator settings these carry. Groups, groupings and roles are stored by name (a role by its short name) and
 * matched by name when the template is applied; a round that opens after another names that round by its place in
 * the list. Outcome tags are not part of a template: they belong to a course's curriculum (DECISIONS M7-05).
 *
 * build() makes the data from an activity; validate() checks data read from a file before it is stored: the schema
 * number, the shape, the round types, and the ranking methods and calculators, which must be installed on this site.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class template_schema {
    /** @var int The schema number every template carries. */
    const SCHEMA = 1;

    /** @var int The most rounds a template may hold. */
    const MAX_ROUNDS = 20;

    /** @var int The most bytes of a template's JSON (an imported file, or a saved setup). */
    const MAX_BYTES = 500000;

    /** @var string[] The activity's settings a template carries (Section 5.1), apart from the named ones. */
    const ACTIVITY_FIELDS = ['grade', 'teamgradesource', 'calculator', 'calcformula', 'calcconfig', 'missingrater',
        'factorcapmin', 'factorcapmax', 'gradefloor', 'reviewbelow', 'policypreset', 'totalpenaltycap', 'leadsource',
        'releasemode', 'appealdays', 'showbreakdown', 'positionshow', 'show360', 'askack', 'reviewweight', 'showdistribution',
        'reviewpool', 'reviewmin', 'reviewsdk', 'reviewfloor', 'reviewfloormark'];

    /** @var string[] A round's settings a template carries (Section 5.2), apart from its type and the named ones. */
    const ROUND_FIELDS = ['name', 'varname', 'enabled', 'countsforgrade', 'weight', 'preset', 'rulesmode', 'rankmethod',
        'rankconfig', 'allownotobserved', 'notobservedcap', 'anonymity', 'aliasstyle', 'justify', 'justifymin', 'prompts',
        'showposition', 'calibration', 'calibrationformat', 'editafter', 'latetype', 'latevalue', 'latecap', 'missedtype',
        'missedvalue', 'gates', 'qualitymode', 'qualitypenalty', 'minraters', 'minraterspct', 'fallback', 'reliabilityweight',
        'leadpolicy', 'allowmutual', 'notifynewpairs', 'askwelldone', 'welldonemin', 'showoutcomes', 'capfactor',
        'capfactorlate', 'commentvisibility', 'subnet', 'justifyprivate', 'feedbackmin', 'nominations', 'reviewmark'];

    /** @var string[] A criterion's fields. */
    const CRITERION_FIELDS = ['name', 'description', 'weight'];

    /** @var string[] A rule's fields, apart from its two parameters, which are stored by name. */
    const RULE_FIELDS = ['ratersettype', 'effect', 'rateesettype', 'scope', 'scopen', 'enabled'];

    /** @var string[] A dependency's fields, apart from the earlier round it names by place. */
    const DEP_FIELDS = ['onmissed', 'extrapenalty', 'onlate', 'latepenalty'];

    /** @var string[] A reminder's fields. */
    const REMINDER_FIELDS = ['relativeto', 'offsetsecs', 'audience'];

    /** @var string[] An evidence question's fields (SPEC 23.3): its anchors as the JSON list they are stored as. */
    const QUESTION_FIELDS = ['text', 'anchors', 'weight'];

    /**
     * Makes a template's data from an activity's setup.
     *
     * @param stdClass $contribution The activity.
     * @param bool $withname Keep the activity's name and description (Section 17.2: "no name or intro unless chosen").
     * @return array The data, with "schema": 1.
     */
    public static function build(stdClass $contribution, bool $withname = false): array {
        global $DB;
        $activity = [];
        foreach (self::ACTIVITY_FIELDS as $field) {
            if (property_exists($contribution, $field)) {
                $activity[$field] = $contribution->$field;
            }
        }
        if ((int)($activity['grade'] ?? 0) <= 0) {
            // A scale belongs to a site or course and does not travel: the receiving form keeps its own grade.
            unset($activity['grade']);
        }
        if (!empty($contribution->teamgrouping)) {
            $activity['teamgrouping'] = self::name_of('grouping', (int)$contribution->teamgrouping);
        }
        if (!empty($contribution->leadroleid)) {
            $activity['leadrole'] = self::name_of('role', (int)$contribution->leadroleid);
        }
        if ($withname) {
            $activity['name'] = (string)$contribution->name;
            $activity['intro'] = (string)($contribution->intro ?? '');
            $activity['introformat'] = (int)($contribution->introformat ?? FORMAT_HTML);
        }
        $rounds = [];
        $places = [];
        $all = round_manager::get_rounds((int)$contribution->id);
        foreach (array_values($all) as $i => $round) {
            $places[(int)$round->id] = $i;
        }
        foreach ($all as $round) {
            $item = ['type' => (string)$round->roundtype];
            foreach (self::ROUND_FIELDS as $field) {
                if (property_exists($round, $field)) {
                    $item[$field] = $round->$field;
                }
            }
            if (!empty($round->groupingid)) {
                $item['grouping'] = self::name_of('grouping', (int)$round->groupingid);
            }
            if ($round->opentrigger === 'afterround' && isset($places[(int)$round->opentriggerref])) {
                $item['opensafter'] = $places[(int)$round->opentriggerref];
            }
            $item['criteria'] = [];
            foreach ($DB->get_records('contribution_criteria', ['roundid' => $round->id], 'sortorder, id') as $criterion) {
                $item['criteria'][] = array_intersect_key((array)$criterion, array_flip(self::CRITERION_FIELDS));
            }
            $item['rules'] = [];
            foreach (round_manager::get_rules((int)$round->id) as $rule) {
                $row = array_intersect_key((array)$rule, array_flip(self::RULE_FIELDS));
                $row['enabled'] = $rule->enabled ? 1 : 0;
                foreach (['ratersettype' => 'raterparam', 'rateesettype' => 'rateeparam'] as $typefield => $paramfield) {
                    $kind = rule::PARAM_KINDS[$rule->$typefield] ?? null;
                    if ($kind !== null && $rule->$paramfield) {
                        $row[$paramfield] = self::name_of($kind, (int)$rule->$paramfield);
                    }
                }
                $item['rules'][] = $row;
            }
            $item['dependencies'] = [];
            foreach ($DB->get_records('contribution_round_dep', ['roundid' => $round->id], 'id') as $dep) {
                if (isset($places[(int)$dep->dependsonid])) {
                    $item['dependencies'][] = ['after' => $places[(int)$dep->dependsonid]]
                        + array_intersect_key((array)$dep, array_flip(self::DEP_FIELDS));
                }
            }
            $item['reminders'] = [];
            foreach ($DB->get_records('contribution_reminder', ['roundid' => $round->id], 'id') as $reminder) {
                $item['reminders'][] = array_intersect_key((array)$reminder, array_flip(self::REMINDER_FIELDS));
            }
            $item['questions'] = [];
            foreach ($DB->get_records('contribution_question', ['roundid' => $round->id], 'sortorder, id') as $question) {
                $item['questions'][] = array_intersect_key((array)$question, array_flip(self::QUESTION_FIELDS));
            }
            $rounds[] = $item;
        }
        return ['schema' => self::SCHEMA, 'activity' => $activity, 'rounds' => $rounds];
    }

    /**
     * The name of a group, grouping or role (its short name), or an empty string when it is gone.
     *
     * @param string $kind group, grouping or role.
     * @param int $id The id.
     * @return string
     */
    protected static function name_of(string $kind, int $id): string {
        global $DB;
        return match ($kind) {
            'group' => (string)$DB->get_field('groups', 'name', ['id' => $id]),
            'grouping' => (string)$DB->get_field('groupings', 'name', ['id' => $id]),
            default => (string)$DB->get_field('role', 'shortname', ['id' => $id]),
        };
    }

    /**
     * Reads a template's JSON.
     *
     * @param string $json The text.
     * @return array The data, checked with validate().
     * @throws refused err_template_json when it is not JSON, or validate()'s refusals.
     */
    public static function decode(string $json): array {
        if (strlen($json) > self::MAX_BYTES) {
            throw new refused('err_template_toolarge', display_size(self::MAX_BYTES));
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new refused('err_template_json');
        }
        self::validate($data);
        return $data;
    }

    /**
     * Checks a template's data against the schema: the schema number, the shape of the activity and of each round,
     * a known round type, and a ranking method and a calculator installed on this site (Section 17.2: "reject unknown
     * subplugins with a clear message"). Values are checked again when the template is applied, by the same checks a
     * round saved in its dialogue passes.
     *
     * @param array $data The data.
     * @return void
     * @throws refused err_template_schema (the schema number), err_template_shape (with where), err_template_roundtype,
     *     err_template_rankmethod, err_template_calculator.
     */
    public static function validate(array $data): void {
        if ((int)($data['schema'] ?? 0) !== self::SCHEMA) {
            throw new refused('err_template_schema', self::SCHEMA);
        }
        $activity = $data['activity'] ?? [];
        if (!is_array($activity)) {
            throw new refused('err_template_shape', 'activity');
        }
        foreach ($activity as $field => $value) {
            $known = in_array($field, self::ACTIVITY_FIELDS, true)
                || in_array($field, ['teamgrouping', 'leadrole', 'name', 'intro', 'introformat'], true);
            if (!$known || (!is_scalar($value) && $value !== null)) {
                throw new refused('err_template_shape', 'activity.' . s((string)$field));
            }
        }
        if (isset($activity['calculator']) && !\mod_contribution\calc\registry::exists((string)$activity['calculator'])) {
            throw new refused('err_template_calculator', s((string)$activity['calculator']));
        }
        $rounds = $data['rounds'] ?? [];
        if (!is_array($rounds) || !array_is_list($rounds) || count($rounds) > self::MAX_ROUNDS) {
            throw new refused('err_template_shape', 'rounds');
        }
        $types = round_manager::get_types();
        foreach ($rounds as $i => $round) {
            $where = 'rounds[' . $i . ']';
            if (!is_array($round)) {
                throw new refused('err_template_shape', $where);
            }
            if (!isset($types[(string)($round['type'] ?? '')])) {
                throw new refused('err_template_roundtype', s((string)($round['type'] ?? '')));
            }
            if (isset($round['rankmethod']) && !\mod_contribution\rank\registry::exists((string)$round['rankmethod'])) {
                throw new refused('err_template_rankmethod', s((string)$round['rankmethod']));
            }
            foreach ($round as $field => $value) {
                $lists = ['criteria', 'rules', 'dependencies', 'reminders', 'questions'];
                $named = ['type', 'grouping', 'opensafter'];
                if (in_array($field, $lists, true)) {
                    self::validate_list($value, $where . '.' . $field, $field, $i);
                } else if (!in_array($field, self::ROUND_FIELDS, true) && !in_array($field, $named, true)) {
                    throw new refused('err_template_shape', $where . '.' . s((string)$field));
                } else if (!is_scalar($value) && $value !== null) {
                    throw new refused('err_template_shape', $where . '.' . s((string)$field));
                }
            }
            if (isset($round['opensafter'])) {
                $after = $round['opensafter'];
                if (!is_int($after) || $after < 0 || $after >= $i) {
                    throw new refused('err_template_shape', $where . '.opensafter');
                }
            }
        }
    }

    /**
     * Checks one list of a round: criteria, rules, dependencies or reminders, each a list of objects of known fields.
     *
     * @param mixed $list The list.
     * @param string $where Where it is, for the message.
     * @param string $kind criteria, rules, dependencies or reminders.
     * @param int $place The round's place in the list.
     * @return void
     * @throws refused err_template_shape
     */
    protected static function validate_list($list, string $where, string $kind, int $place): void {
        if (!is_array($list) || !array_is_list($list)) {
            throw new refused('err_template_shape', $where);
        }
        $fields = [
            'criteria' => self::CRITERION_FIELDS,
            'rules' => array_merge(self::RULE_FIELDS, ['raterparam', 'rateeparam']),
            'dependencies' => array_merge(self::DEP_FIELDS, ['after']),
            'reminders' => self::REMINDER_FIELDS,
            'questions' => self::QUESTION_FIELDS,
        ][$kind];
        foreach ($list as $j => $item) {
            if (!is_array($item)) {
                throw new refused('err_template_shape', $where . '[' . $j . ']');
            }
            foreach ($item as $field => $value) {
                if (!in_array($field, $fields, true) || (!is_scalar($value) && $value !== null)) {
                    throw new refused('err_template_shape', $where . '[' . $j . '].' . s((string)$field));
                }
            }
            if ($kind === 'dependencies') {
                $after = $item['after'] ?? null;
                if (!is_int($after) || $after < 0 || $after >= $place) {
                    throw new refused('err_template_shape', $where . '[' . $j . '].after');
                }
            }
        }
    }
}
