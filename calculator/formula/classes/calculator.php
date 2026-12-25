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

namespace contributioncalc_formula;

use mod_contribution\calc\calculator_base;
use mod_contribution\calc\team_context;
use MoodleQuickForm;

/**
 * The formula calculator: the teacher's formula gives the grade before penalties.
 *
 * @package    contributioncalc_formula
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calculator extends calculator_base {
    /**
     * Second in lists.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 20;
    }

    /**
     * Whether the formula applies the penalties itself (default no).
     *
     * @return \stdClass[]
     */
    public function get_settings(): array {
        return ['appliespenalties' => self::bool_setting(false)];
    }

    /**
     * The formula field, with the variables it may use, then the settings.
     *
     * @param MoodleQuickForm $mform The form.
     * @param string $selectfield The element that chooses the calculator.
     * @return void
     */
    public function add_settings_fields(MoodleQuickForm $mform, string $selectfield = 'calculator'): void {
        $mform->addElement(
            'textarea',
            'calcformula',
            get_string('calcformula', 'contributioncalc_formula'),
            ['rows' => 3, 'cols' => 60]
        );
        $mform->setType('calcformula', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('calcformula', 'calcformula', 'contributioncalc_formula');
        $mform->hideIf('calcformula', $selectfield, 'neq', $this->get_type());
        parent::add_settings_fields($mform, $selectfield);
    }

    /**
     * The formula must be given, name only known variables and give a number for sample values.
     *
     * @param array $config The configuration.
     * @param array $data All submitted values.
     * @param string[] $varnames The rounds' variable names.
     * @return array Errors by form element.
     */
    protected function check(array $config, array $data, array $varnames): array {
        $grade = (float)($data['grade'] ?? 100);
        $max = $grade > 0 ? $grade : 100.0;
        $error = formula::check((string)($data['calcformula'] ?? ''), $varnames, $max, (string)($data['storedformula'] ?? ''));
        return $error === null ? [] : ['calcformula' => $error];
    }

    /**
     * Whether the formula names the combined factor or a round factor, so that a factor cap acts on the grade.
     *
     * @param \stdClass $contribution The activity, with its formula.
     * @return bool
     */
    public function uses_factor(\stdClass $contribution): bool {
        return self::names_factor((string)($contribution->calcformula ?? ''));
    }

    /**
     * Whether a formula names [[factor]] or a round factor [[f_X]].
     *
     * @param string $text The formula.
     * @return bool
     */
    public static function names_factor(string $text): bool {
        foreach (formula::named($text) as $name) {
            if ($name === 'factor' || str_starts_with($name, 'f_')) {
                return true;
            }
        }
        return false;
    }

    /**
     * The configuration and the formula.
     *
     * @param array $data Submitted values.
     * @return array field => value
     */
    public function to_record(array $data): array {
        $out = parent::to_record($data);
        if (array_key_exists('calcformula', $data)) {
            $out['calcformula'] = trim((string)$data['calcformula']);
        }
        return $out;
    }

    /**
     * The grade of every person of the team, from the formula.
     *
     * @param team_context $context The team.
     * @return \mod_contribution\calc\grade_result[] userid => result
     */
    public function calculate(team_context $context): array {
        $applies = !empty($context->config['appliespenalties']);
        $usesteam = in_array('team', formula::named($context->formula), true);
        $out = [];
        foreach ($context->people as $userid => $person) {
            if ($usesteam && $person->teamgrade === null) {
                // The formula needs a team grade that is not there: no grade rather than one worked out from 0.
                $out[$userid] = $this->finish($context, $person, null, [['teamgrade_missing', null]], ['teamgrade_missing']);
                continue;
            }
            $values = self::values($context, $person);
            $result = formula::evaluate($context->formula, $values);
            $lines = [['teamgrade', $person->teamgrade === null ? null : (float)$person->teamgrade],
                ['factor', (float)$person->factor], ['formula', $context->formula]];
            if (is_string($result)) {
                $out[$userid] = $this->finish(
                    $context,
                    $person,
                    null,
                    array_merge($lines, [['formula_error', $result]]),
                    ['formula_error']
                );
                continue;
            }
            $out[$userid] = $this->finish($context, $person, $result, $lines, [], $applies);
        }
        return $out;
    }

    /**
     * The values of the formula's variables for one person.
     *
     * @param team_context $context The team.
     * @param \stdClass $person The person.
     * @return array name => value
     */
    public static function values(team_context $context, \stdClass $person): array {
        $values = [
            'team' => (float)($person->teamgrade ?? 0),
            'max' => $context->maxgrade,
            'factor' => (float)$person->factor,
            'penalty' => (float)($person->penalty ?? 0),
            'teacher' => (float)($person->teacher ?? 0),
        ];
        foreach ($context->rounds as $roundid => $round) {
            $mine = $person->rounds[$roundid] ?? null;
            // How the person took part as a rater: also for someone who rates in a round without being rated.
            $part = $person->participation[$roundid] ?? null;
            $x = (string)$round->varname;
            $values['f_' . $x] = $mine && $mine->f !== null ? (float)$mine->f : 1.0;
            $values['n_' . $x] = $mine ? (float)$mine->nraters : 0.0;
            $values['norm_' . $x] = $mine && $mine->normscore !== null ? (float)$mine->normscore : 0.5;
            $values['self_' . $x] = $mine && $mine->self !== null ? (float)$mine->self : 1.0;
            $values['done_' . $x] = $part ? (float)$part->done : ($mine ? (float)$mine->done : 0.0);
            $values['late_' . $x] = $part ? (float)$part->late : ($mine ? (float)$mine->late : 0.0);
            $values['pen_' . $x] = $part ? (float)$part->penalty : ($mine ? (float)($mine->penalty ?? 0) : 0.0);
        }
        return $values;
    }
}
