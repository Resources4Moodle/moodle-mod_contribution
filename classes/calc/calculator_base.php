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

namespace mod_contribution\calc;

use MoodleQuickForm;
use stdClass;

/**
 * Base of a calculator, the contract of a contributioncalc subplugin (Section 10.3).
 *
 * A subplugin contributioncalc_<type> provides \contributioncalc_<type>\calculator extending this class.
 * The module works out the relative scores, the round factors and the combined factor of every person
 * (Sections 10.1 and 10.2) and the team grades; the calculator turns them into a grade before
 * penalties. The module then applies the penalties for not taking part (Section 9.4), the grade floor and
 * the limits 0 and the maximum, through finish(), so no calculator can give a grade outside them (owner's
 * decision D30).
 *
 * A calculator declares its settings once, as typed descriptors (whole number, decimal, yes or no, with
 * limits); this class builds from them the fields of the activity form (shown while the calculator is
 * chosen), their checks, and the stored JSON (contribution.calcconfig). A calculator adds checks of its
 * own in check(); one with more than settings (the formula) adds its own fields and storage.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class calculator_base {
    /** @var string A whole number setting. */
    const INT = 'int';
    /** @var string A decimal setting. */
    const FLOAT = 'float';
    /** @var string A yes or no setting. */
    const BOOL = 'bool';

    /**
     * The calculator's type: the subplugin name, e.g. "webpa", as stored in contribution.calculator.
     *
     * @return string
     */
    final public function get_type(): string {
        $namespace = strstr(static::class, '\\', true);
        return substr((string)$namespace, strlen('contributioncalc_'));
    }

    /**
     * The component whose strings belong to the calculator.
     *
     * @return string
     */
    final public function get_component(): string {
        return 'contributioncalc_' . $this->get_type();
    }

    /**
     * The calculator's display name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('pluginname', $this->get_component());
    }

    /**
     * One sentence describing the calculator, for the help.
     *
     * @return string
     */
    public function get_description(): string {
        return get_string('description', $this->get_component());
    }

    /**
     * The calculator's place in lists: lower first.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 100;
    }

    /**
     * The calculator's settings, by key: descriptors made with int_setting(), float_setting() or
     * bool_setting(). Each has the strings setting_<key> and setting_<key>_help in the component.
     *
     * @return stdClass[]
     */
    public function get_settings(): array {
        return [];
    }

    /**
     * A whole number setting.
     *
     * @param int $default The default.
     * @param int $min The smallest value allowed.
     * @param int $max The largest value allowed.
     * @return stdClass
     */
    final protected static function int_setting(int $default, int $min, int $max): stdClass {
        return (object)['type' => self::INT, 'default' => $default, 'min' => $min, 'max' => $max];
    }

    /**
     * A decimal setting.
     *
     * @param float $default The default.
     * @param float $min The smallest value allowed.
     * @param float $max The largest value allowed.
     * @return stdClass
     */
    final protected static function float_setting(float $default, float $min, float $max): stdClass {
        return (object)['type' => self::FLOAT, 'default' => $default, 'min' => $min, 'max' => $max];
    }

    /**
     * A yes or no setting.
     *
     * @param bool $default The default.
     * @return stdClass
     */
    final protected static function bool_setting(bool $default): stdClass {
        return (object)['type' => self::BOOL, 'default' => $default ? 1 : 0, 'min' => 0, 'max' => 1];
    }

    /**
     * The form element name of a setting: calc_<type>_<key>.
     *
     * @param string $key The setting.
     * @return string
     */
    final public function element_name(string $key): string {
        return 'calc_' . $this->get_type() . '_' . $key;
    }

    /**
     * A complete, typed configuration: known keys only; missing ones take the default.
     *
     * @param array $config Key => value, possibly partial.
     * @return array Key => value.
     */
    final public function normalise_config(array $config): array {
        $out = [];
        foreach ($this->get_settings() as $key => $setting) {
            $value = array_key_exists($key, $config) ? $config[$key] : $setting->default;
            if ($setting->type === self::INT) {
                $out[$key] = (int)clean_param($value, PARAM_INT);
            } else if ($setting->type === self::FLOAT) {
                $out[$key] = (float)clean_param($value, PARAM_FLOAT);
            } else {
                $out[$key] = empty($value) ? 0 : 1;
            }
        }
        return $out;
    }

    /**
     * The configuration stored with an activity, decoded and completed.
     *
     * @param string|array|null $stored The stored JSON, an array, or null.
     * @return array Key => value.
     */
    final public function decode($stored): array {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        return $this->normalise_config(is_array($stored) ? $stored : []);
    }

    /**
     * A configuration from submitted form values, as typed (not yet checked).
     *
     * @param array $data Submitted values.
     * @return array Key => value.
     */
    final public function config_from_formdata(array $data): array {
        $config = [];
        foreach (array_keys($this->get_settings()) as $key) {
            if (array_key_exists($this->element_name($key), $data)) {
                $config[$key] = $data[$this->element_name($key)];
            }
        }
        return $this->normalise_config($config);
    }

    /**
     * Form values for a configuration.
     *
     * @param array $config Key => value.
     * @return array element => value
     */
    final public function config_to_formdata(array $config): array {
        $out = [];
        foreach ($this->normalise_config($config) as $key => $value) {
            $out[$this->element_name($key)] = $value;
        }
        return $out;
    }

    /**
     * Adds the settings to the activity form, shown only while this calculator is chosen.
     *
     * @param MoodleQuickForm $mform The form.
     * @param string $selectfield The element that chooses the calculator.
     * @return void
     */
    public function add_settings_fields(MoodleQuickForm $mform, string $selectfield = 'calculator'): void {
        foreach ($this->get_settings() as $key => $setting) {
            $element = $this->element_name($key);
            $label = get_string('setting_' . $key, $this->get_component());
            if ($setting->type === self::BOOL) {
                $mform->addElement('advcheckbox', $element, $label);
            } else {
                $mform->addElement('text', $element, $label, ['size' => 6]);
                $mform->setType($element, $setting->type === self::INT ? PARAM_INT : PARAM_FLOAT);
            }
            $mform->setDefault($element, $setting->default);
            $mform->addHelpButton($element, 'setting_' . $key, $this->get_component());
            $mform->hideIf($element, $selectfield, 'neq', $this->get_type());
        }
    }

    /**
     * Checks the calculator's part of submitted activity settings: the limits of each setting, then
     * the calculator's own checks.
     *
     * @param array $data Submitted values (form elements, or calcconfig as JSON or an array).
     * @param string[] $varnames The variable names of the activity's rounds.
     * @return array Errors by form element.
     */
    final public function validate(array $data, array $varnames): array {
        $errors = [];
        $raw = $this->raw_config($data);
        foreach ($this->get_settings() as $key => $setting) {
            $value = $raw[$key] ?? $setting->default;
            if (!is_numeric($value) || $value < $setting->min || $value > $setting->max) {
                $errors[$this->element_name($key)] = get_string(
                    'err_rank_range',
                    'mod_contribution',
                    (object)['min' => $setting->min, 'max' => $setting->max]
                );
            }
        }
        return $errors + $this->check($this->normalise_config($raw), $data, $varnames);
    }

    /**
     * The settings as sent, before typing: from the form's elements, or from calcconfig.
     *
     * @param array $data Submitted values.
     * @return array Key => value.
     */
    final protected function raw_config(array $data): array {
        if (isset($data['calcconfig'])) {
            $stored = is_string($data['calcconfig']) ? json_decode($data['calcconfig'], true) : $data['calcconfig'];
            return is_array($stored) ? $stored : [];
        }
        $out = [];
        foreach (array_keys($this->get_settings()) as $key) {
            if (array_key_exists($this->element_name($key), $data)) {
                $out[$key] = $data[$this->element_name($key)];
            }
        }
        return $out;
    }

    /**
     * The calculator's own checks beyond the limits of its settings (none by default).
     *
     * @param array $config The complete configuration.
     * @param array $data All submitted values.
     * @param string[] $varnames The variable names of the activity's rounds.
     * @return array Errors by form element.
     */
    protected function check(array $config, array $data, array $varnames): array {
        return [];
    }

    /**
     * The activity fields to store for submitted settings: the configuration as JSON (calcconfig); a
     * calculator with more to store adds it.
     *
     * @param array $data Submitted values (form elements, or calcconfig as JSON or an array).
     * @return array field => value
     */
    public function to_record(array $data): array {
        return ['calcconfig' => json_encode($this->normalise_config($this->raw_config($data)))];
    }

    /**
     * Whether the calculator's grade follows the person's contribution factor, so that a factor cap (P12) can
     * act on it (audit item #5). Yes by default; a formula says so only when it names a factor.
     *
     * @param stdClass $contribution The activity, with its calculator settings.
     * @return bool
     */
    public function uses_factor(stdClass $contribution): bool {
        return true;
    }

    /**
     * Works out the grade before penalties of everyone in one team, from their combined factors and
     * team grades (Section 10.3), and finishes it with finish().
     *
     * @param team_context $context The team: its people with their factors, team grades and round results.
     * @return grade_result[] userid => result
     */
    abstract public function calculate(team_context $context): array;

    /**
     * Finishes a grade before penalties: the penalties for not taking part (the person's total, capped,
     * Section 9.4) unless the calculator applied them itself, the grade floor (a share of the team grade
     * below which no grade falls), and the limits 0 and the maximum. The lines of each penalty follow the
     * grade before penalties. A grade that cannot be worked out stays empty.
     *
     * @param team_context $context The team.
     * @param stdClass $person The person.
     * @param float|null $rawgrade The grade before penalties, or null when there is none.
     * @param array $lines Breakdown lines so far, items [key, value].
     * @param string[] $flags Review flags so far.
     * @param bool $penaltiesapplied True when the calculator applied the penalties itself.
     * @return grade_result
     */
    final protected function finish(
        team_context $context,
        stdClass $person,
        ?float $rawgrade,
        array $lines = [],
        array $flags = [],
        bool $penaltiesapplied = false
    ): grade_result {
        $result = new grade_result();
        $result->flags = array_values(array_unique(array_merge($person->flags ?? [], $flags)));
        if ($rawgrade === null || !is_finite($rawgrade)) {
            $result->lines = array_merge($lines, [['nograde', null]]);
            return $result;
        }
        $max = $context->maxgrade;
        $rawgrade = max(0.0, min($max, $rawgrade));
        $lines[] = ['beforepenalties', $rawgrade];
        // What each penalty is for, in plain words (Section 12.4: "Missed Cross-team round: -10%"); an excusal
        // or an extension is said too (Section 9.8).
        foreach ($person->penaltylines ?? [] as $line) {
            $lines[] = $line;
        }
        $grade = $rawgrade;
        $penalty = (float)($person->penalty ?? 0);
        if (!$penaltiesapplied && $penalty > 0) {
            $grade = $grade * (1 - $penalty / 100);
            $lines[] = ['penalty', $penalty];
        }
        $floor = $person->teamgrade !== null ? $context->floorpct / 100 * (float)$person->teamgrade : 0.0;
        if ($floor > 0 && $grade < $floor) {
            $grade = $floor;
            $lines[] = ['floor', $floor];
        }
        $grade = max(0.0, min($max, $grade));
        $lines[] = ['final', $grade];
        $result->rawgrade = round($rawgrade, 5);
        $result->grade = round($grade, 5);
        $result->lines = $lines;
        $result->contribution = $result->rawgrade;
        $result->penaltiesapplied = $penaltiesapplied;
        return $result;
    }
}
