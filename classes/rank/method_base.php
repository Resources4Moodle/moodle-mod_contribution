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

namespace mod_contribution\rank;

use admin_setting;
use admin_setting_configcheckbox;
use admin_setting_configselect;
use MoodleQuickForm;
use stdClass;

/**
 * Base of a ranking method, the contract of a contributionrank subplugin.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class method_base {
    /** @var string A whole number setting. */
    const INT = 'int';
    /** @var string A decimal setting. */
    const FLOAT = 'float';
    /** @var string A yes or no setting. */
    const BOOL = 'bool';
    /** @var string A choice among options. */
    const SELECT = 'select';

    /** @var string The key of the line in the round form that says how long a list the settings allow (list_limit()). */
    const LIMIT = 'listlimit';

    /**
     * The method's type: the subplugin name, e.g. "points", as stored in contribution_round.rankmethod.
     *
     * @return string
     */
    final public function get_type(): string {
        $namespace = strstr(static::class, '\\', true);
        return substr((string)$namespace, strlen('contributionrank_'));
    }

    /**
     * The component whose strings and configuration belong to the method.
     *
     * @return string
     */
    final public function get_component(): string {
        return 'contributionrank_' . $this->get_type();
    }

    /**
     * The method's display name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('pluginname', $this->get_component());
    }

    /**
     * One sentence describing the method, for the help.
     *
     * @return string
     */
    public function get_description(): string {
        return get_string('description', $this->get_component());
    }

    /**
     * The method's place in lists: lower first; methods with the same place by type.
     *
     * @return int
     */
    public function get_sort_order(): int {
        return 100;
    }

    /**
     * Whether the method ranks per criterion, so a round using it needs a list of criteria.
     *
     * @return bool
     */
    public function uses_criteria(): bool {
        return false;
    }

    /**
     * The method's settings, by key: descriptors made with int_setting(), float_setting(), bool_setting() or
     * select_setting().
     *
     * @return stdClass[]
     */
    public function get_settings(): array {
        return [];
    }

    /**
     * A whole number setting.
     *
     * @param int $default The shipped default.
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
     * @param float $default The shipped default.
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
     * @param bool $default The shipped default.
     * @return stdClass
     */
    final protected static function bool_setting(bool $default): stdClass {
        return (object)['type' => self::BOOL, 'default' => $default ? 1 : 0, 'min' => 0, 'max' => 1];
    }

    /**
     * A choice among options.
     *
     * @param string $default The shipped default, one of the options.
     * @param string[] $options The values allowed (their labels are the strings setting_<key>_<value>).
     * @return stdClass
     */
    final protected static function select_setting(string $default, array $options): stdClass {
        return (object)['type' => self::SELECT, 'default' => $default, 'options' => array_values($options)];
    }

    /**
     * The label of a setting.
     *
     * @param string $key The setting.
     * @return string
     */
    public function setting_label(string $key): string {
        return get_string('setting_' . $key, $this->get_component());
    }

    /**
     * The form element name of a setting: rank_<type>_<key>.
     *
     * @param string $key The setting.
     * @return string
     */
    final public function element_name(string $key): string {
        return 'rank_' . $this->get_type() . '_' . $key;
    }

    /**
     * A setting's site default and its flags, from the subplugin's own configuration.
     *
     * @param string $key The setting.
     * @return stdClass {value, locked, advanced}
     */
    final public function site_default(string $key): stdClass {
        $setting = $this->get_settings()[$key];
        $config = get_config($this->get_component());
        $value = isset($config->$key) ? $this->typed($setting, $config->$key) : $setting->default;
        return (object)[
            'value' => $value,
            'locked' => !empty($config->{$key . '_locked'}),
            'advanced' => !empty($config->{$key . '_adv'}),
        ];
    }

    /**
     * A value in a setting's type.
     *
     * @param stdClass $setting The descriptor.
     * @param mixed $value The value.
     * @return int|float|string
     */
    final protected function typed(stdClass $setting, $value) {
        switch ($setting->type) {
            case self::INT:
                return (int)clean_param($value, PARAM_INT);
            case self::FLOAT:
                return (float)clean_param($value, PARAM_FLOAT);
            case self::BOOL:
                return empty($value) ? 0 : 1;
            default:
                return (string)$value;
        }
    }

    /**
     * A complete, typed configuration: known keys only; missing ones take the site default.
     *
     * @param array $config Key => value, possibly partial.
     * @return array Key => value.
     */
    final public function normalise_config(array $config): array {
        $config = $this->read_older_config($config);
        $out = [];
        foreach ($this->get_settings() as $key => $setting) {
            $out[$key] = array_key_exists($key, $config) ? $this->typed($setting, $config[$key]) : $this->site_default($key)->value;
        }
        return $out;
    }

    /**
     * A configuration stored by an earlier release, read in today's settings with the same meaning (a backup or a
     * template made before a setting was replaced); nothing to do by default.
     *
     * @param array $config Key => value, as stored.
     * @return array Key => value.
     */
    protected function read_older_config(array $config): array {
        return $config;
    }

    /**
     * The configuration to store for a round that has not opened: a setting the site locked takes the site default
     * (never to rounds already open or closed, whose values stay as stored).
     *
     * @param array $config Key => value.
     * @return array Key => value.
     */
    final public function apply_site_locks(array $config): array {
        $config = $this->normalise_config($config);
        foreach (array_keys($this->get_settings()) as $key) {
            $default = $this->site_default($key);
            if ($default->locked) {
                $config[$key] = $default->value;
            }
        }
        return $config;
    }

    /**
     * Checks a configuration: the limits of each setting, then the method's own checks.
     *
     * @param array $config Key => value, as from config_from_formdata() or a command line.
     * @param array $criteria The round's criteria, as items {name...}.
     * @return array Errors by setting key; "criteria" for the criteria list.
     */
    final public function validate_config(array $config, array $criteria): array {
        $errors = [];
        foreach ($this->get_settings() as $key => $setting) {
            // A setting not given takes its default (a configuration stored before the setting existed).
            $value = $config[$key] ?? $setting->default;
            if ($setting->type === self::SELECT) {
                if (!in_array((string)$value, $setting->options, true)) {
                    $errors[$key] = get_string('err_rank_option', 'mod_contribution');
                }
            } else if (!is_numeric($value) || $value < $setting->min || $value > $setting->max) {
                $errors[$key] = get_string('err_rank_range', 'mod_contribution', (object)['min' => $setting->min,
                    'max' => $setting->max]);
            }
        }
        return $errors + $this->check_config($this->normalise_config($config), $criteria);
    }

    /**
     * The method's own checks beyond each setting's limits (none by default).
     *
     * @param array $config The complete configuration.
     * @param array $criteria The round's criteria.
     * @return array Errors by setting key; "criteria" for the criteria list.
     */
    protected function check_config(array $config, array $criteria): array {
        return [];
    }

    /**
     * Adds the settings to the round form, shown only while this method is chosen; each field is frozen when the site
     * locked it and put behind "Show more" when the site marked it advanced.
     *
     * @param MoodleQuickForm $mform The form.
     * @param string $methodfield The element that chooses the method.
     * @return void
     */
    final public function add_settings_fields(MoodleQuickForm $mform, string $methodfield = 'rankmethod'): void {
        $strings = get_string_manager();
        foreach ($this->get_settings() as $key => $setting) {
            $element = $this->element_name($key);
            $label = $this->setting_label($key);
            if ($setting->type === self::BOOL) {
                $mform->addElement('advcheckbox', $element, $label);
            } else if ($setting->type === self::SELECT) {
                $options = [];
                foreach ($setting->options as $option) {
                    $options[$option] = get_string('setting_' . $key . '_' . $option, $this->get_component());
                }
                $mform->addElement('select', $element, $label, $options);
            } else {
                $mform->addElement('text', $element, $label, ['size' => 6]);
                $mform->setType($element, $setting->type === self::INT ? PARAM_INT : PARAM_FLOAT);
            }
            if ($strings->string_exists('setting_' . $key . '_help', $this->get_component())) {
                $mform->addHelpButton($element, 'setting_' . $key, $this->get_component());
            }
            $mform->hideIf($element, $methodfield, 'neq', $this->get_type());
            $default = $this->site_default($key);
            if ($default->locked) {
                $mform->freeze($element);
            }
            if ($default->advanced) {
                $mform->setAdvanced($element);
            }
        }
        $this->add_form_rules($mform);
        if ($mform->elementExists($this->element_name(self::LIMIT))) {
            $mform->hideIf($this->element_name(self::LIMIT), $methodfield, 'neq', $this->get_type());
        }
    }

    /**
     * Writes the line that says how long a list the settings allow, for a method that has one (list_limit()), from the
     * values the form holds; the script of the form keeps it up to date while the teacher types
     * (mod_contribution/list_limit).
     *
     * @param MoodleQuickForm $mform The form, with its data.
     * @param int $contextid The activity's context, for the script.
     * @return void
     */
    final public function show_list_limit(MoodleQuickForm $mform, int $contextid): void {
        if (!$mform->elementExists($this->element_name(self::LIMIT))) {
            return;
        }
        $data = [];
        foreach (array_keys($this->get_settings()) as $key) {
            $value = $mform->getElementValue($this->element_name($key));
            $data[$this->element_name($key)] = is_array($value) ? reset($value) : $value;
        }
        $mform->getElement($this->element_name(self::LIMIT))->setText(\html_writer::div(
            s($this->list_limit($this->config_from_formdata($data))),
            'small',
            ['data-region' => 'mod_contribution-listlimit', 'data-method' => $this->get_type(), 'data-contextid' => $contextid,
                'aria-live' => 'polite']
        ));
    }

    /**
     * The method's own rules between its fields in the round form, such as a field shown only while another is ticked
     * (none by default).
     *
     * @param MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_form_rules(MoodleQuickForm $mform): void {
    }

    /**
     * The site defaults of the settings, as admin settings with "locked" and "advanced" flags, under the subplugin's
     * own configuration; numbers are checked against their limits when saved.
     *
     * @return admin_setting[]
     */
    final public function get_admin_settings(): array {
        $out = [];
        foreach ($this->get_settings() as $key => $setting) {
            $name = $this->get_component() . '/' . $key;
            $label = $this->setting_label($key);
            $help = get_string_manager()->string_exists('setting_' . $key . '_help', $this->get_component())
                ? get_string('setting_' . $key . '_help', $this->get_component()) : '';
            if ($setting->type === self::BOOL) {
                $admin = new admin_setting_configcheckbox($name, $label, $help, $setting->default);
            } else if ($setting->type === self::SELECT) {
                $options = [];
                foreach ($setting->options as $option) {
                    $options[$option] = get_string('setting_' . $key . '_' . $option, $this->get_component());
                }
                $admin = new admin_setting_configselect($name, $label, $help, $setting->default, $options);
            } else {
                $admin = new \mod_contribution\admin\setting_rankvalue(
                    $name,
                    $label,
                    $help,
                    $setting->default,
                    $setting->type === self::INT ? PARAM_INT : PARAM_FLOAT,
                    6
                );
                $admin->set_limits($setting->min, $setting->max);
            }
            $admin->set_advanced_flag_options(\admin_setting_flag::ENABLED, false);
            $admin->set_locked_flag_options(\admin_setting_flag::ENABLED, false);
            $out[] = $admin;
        }
        return $out;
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

    // Rating.

    /**
     * How raters give their values: in order (WIDGET_LIST: the value is a position, 1 the most), as a number per person
     * (WIDGET_NUMBER), or as a step on a scale per person (WIDGET_SCALE).
     *
     * @return string One of the WIDGET_ constants.
     */
    abstract public function get_widget(): string;

    /** @var string The rater orders the people; the value is a position, 1 the most. */
    const WIDGET_LIST = 'list';
    /** @var string A number per person, such as points. */
    const WIDGET_NUMBER = 'number';
    /** @var string A step on a scale per person, 1 the lowest. */
    const WIDGET_SCALE = 'scale';

    /**
     * Whether a higher value means more contribution (false for positions, where 1 is the most).
     *
     * @return bool
     */
    final public function higher_is_more(): bool {
        return $this->get_widget() !== self::WIDGET_LIST;
    }

    /**
     * The template of the method's part of a card on the rating page; the core's template for the method's kind of
     * widget unless the method brings its own.
     *
     * @return string
     */
    public function get_card_template(): string {
        return 'mod_contribution/rate_' . $this->get_widget();
    }

    /**
     * What the rating page's script needs to know of the configuration (totals, steps), as plain values.
     *
     * @param array $config The configuration.
     * @return array name => value
     */
    public function export_for_page(array $config): array {
        return [];
    }

    /**
     * The method's own checks of one list: the values a rater gave the observed people of one card for one criterion.
     *
     * @param array $config The configuration.
     * @param stdClass $card The card {key, rows, selfplacement}.
     * @param array $values Row key => value, the observed rows only (in a self-placement list, the rater's own row).
     * @param bool $complete True on submission.
     * @return string[] Error messages; none when the values are right.
     */
    abstract protected function check_values(array $config, stdClass $card, array $values, bool $complete): array;

    /**
     * A value's score: from 0 to 1, higher meaning more contribution, on a ratio scale.
     *
     * @param array $config The configuration.
     * @param float $value The value.
     * @param int $outof The size of the list it belongs to (see outof()); 0 for a method that rates each person alone.
     * @return float
     */
    abstract protected function score_value(array $config, float $value, int $outof): float;

    /**
     * Checks the values of one rater: every list of every card, by the method's rules.
     *
     * @param array $config The configuration.
     * @param stdClass[] $cards The task's cards.
     * @param int[] $criteria The criteria rated (criterion ids; [0] without criteria).
     * @param array $values criterionid => [row key => value], observed rows only.
     * @param bool $complete True on submission.
     * @return array Errors: items {card, criterionid, message}.
     */
    final public function validate_values(array $config, array $cards, array $criteria, array $values, bool $complete): array {
        $errors = [];
        foreach ($cards as $card) {
            foreach ($criteria as $criterionid) {
                $mine = array_intersect_key($values[$criterionid] ?? [], self::stored_keys($card));
                foreach ($mine as $key => $value) {
                    if (!is_numeric($value) || !is_finite((float)$value) || abs((float)$value) > 1e7) {
                        $errors[] = (object)['card' => $card->key, 'criterionid' => $criterionid,
                            'message' => get_string('err_rate_number', 'mod_contribution')];
                        continue 2;
                    }
                }
                foreach ($this->check_values($config, $card, $mine, $complete) as $message) {
                    $errors[] = (object)['card' => $card->key, 'criterionid' => $criterionid, 'message' => $message];
                }
            }
            $wrong = array_filter($errors, fn($error) => $error->card === $card->key);
            if ($complete && !$wrong && empty($card->selfplacement)) {
                $lists = [];
                foreach ($criteria as $criterionid) {
                    $lists[$criterionid] = array_intersect_key($values[$criterionid] ?? [], self::stored_keys($card));
                }
                foreach ($this->check_card($config, $card, $lists) as $message) {
                    $errors[] = (object)['card' => $card->key, 'criterionid' => 0, 'message' => $message];
                }
            }
        }
        return $errors;
    }

    /**
     * The checks of positions in an ordered list, for any method whose widget is a list: positions are whole numbers
     * and form a strict permutation of 1 to k, k being the people observed; two people in one place are a tie, refused
     * even in a draft.
     *
     * @param stdClass $card The card.
     * @param array $values Row key => position.
     * @param bool $complete True on submission (a draft may still have gaps).
     * @return string[] Errors.
     */
    final protected static function check_positions(stdClass $card, array $values, bool $complete): array {
        $positions = [];
        foreach ($values as $value) {
            if ((float)$value !== floor((float)$value)) {
                return [get_string('err_rate_position', 'mod_contribution')];
            }
            $positions[] = (int)$value;
        }
        if (!empty($card->selfplacement)) {
            $size = count($card->rows);
            foreach ($positions as $position) {
                if ($position < 1 || $position > $size) {
                    return [get_string('err_rate_selfposition', 'mod_contribution', $size)];
                }
            }
            return [];
        }
        if (count(array_unique($positions)) !== count($positions)) {
            return [get_string('err_rate_tie', 'mod_contribution')];
        }
        $k = count($positions);
        foreach ($positions as $position) {
            if ($position < 1 || ($complete && $position > $k)) {
                return [get_string('err_rate_permutation', 'mod_contribution', $k)];
            }
        }
        return [];
    }

    /**
     * The rows of a card that are stored: every row, or in a self-placement list the rater's own.
     *
     * @param stdClass $card The card.
     * @return array row key => row
     */
    final public static function stored_keys(stdClass $card): array {
        $out = [];
        foreach ($card->rows as $row) {
            if (empty($card->selfplacement) || !empty($row->isself)) {
                $out[$row->key] = $row;
            }
        }
        return $out;
    }

    /**
     * The size of the list a stored value belongs to: in a self-placement list every row of the card, otherwise the
     * observed rows of the list; 0 for a method that rates each person on their own.
     *
     * @param stdClass $card The card.
     * @param int $observed How many rows of the list have a value.
     * @return int
     */
    final public function outof(stdClass $card, int $observed): int {
        if ($this->get_widget() === self::WIDGET_SCALE) {
            return 0;
        }
        return !empty($card->selfplacement) ? count($card->rows) : $observed;
    }

    /**
     * The mean score of a full list of a given size, for a list of which only one value is stored: the rater's own
     * place in a self-placement list.
     *
     * @param array $config The configuration.
     * @param int $outof The size of the list (see outof()).
     * @return float|null
     */
    public function list_mean(array $config, int $outof): ?float {
        if ($outof < 1) {
            return null;
        }
        switch ($this->get_widget()) {
            case self::WIDGET_LIST:
                return ($outof + 1) / (2 * $outof);
            case self::WIDGET_NUMBER:
                return 1 / $outof;
            default:
                return null;
        }
    }

    /**
     * The spread of one list: the highest score less the lowest, in points per 100: for points, the highest share less
     * the lowest in points of 100; for a scale, the steps apart as a share of the scale; an ordered list is never
     * level.
     *
     * @param array $config The configuration.
     * @param array $values Row key => value, the observed rows of one list.
     * @param int $outof The size of the list (see outof()).
     * @return float|null
     */
    final public function spread(array $config, array $values, int $outof): ?float {
        if (count($values) < 2) {
            return null;
        }
        $scores = array_map(fn($value) => $this->score_value($config, (float)$value, $outof), $values);
        return round(100 * (max($scores) - min($scores)), 6);
    }

    /**
     * The rules a new round of this method has and a configuration does not: what a teacher may give an older round
     * before it opens.
     *
     * @param array $config The configuration, complete.
     * @return stdClass[] key => {set: the settings that give it (key => value), text: what it does, in words}
     */
    public function newer_rules(array $config): array {
        return [];
    }

    /**
     * How far apart the highest and the lowest value of a list must be at least, in the method's own unit; 0 when the
     * method or the round asks for no spread.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list.
     * @return int
     */
    public function least_apart(array $config, int $count): int {
        return 0;
    }

    /**
     * How far apart any two values of a list must be at least, in the method's own unit (points under "no ties"): the
     * gap the round asks for, or the largest one with which a list of so many people can be filled in; 0 where not even
     * 1 fits, and the list then only may not give everyone the same.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list.
     * @return int|null
     */
    public function least_gap(array $config, int $count): ?int {
        return null;
    }

    /**
     * What a rater reads about the gap that applies to a list of so many people; empty when none does.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list.
     * @return string
     */
    public function gap_text(array $config, int $count): string {
        return '';
    }

    /**
     * How long a list can be with these settings, in words, for the teacher who sets the round up; empty when any
     * length does.
     *
     * @param array $config The configuration, as typed: it may hold values the settings do not take.
     * @return string
     */
    public function list_limit(array $config): string {
        return '';
    }

    /**
     * What a list of so many people would need to be filled in as the round asks, in words; null when it can be.
     *
     * @param array $config The configuration.
     * @param int $count The people of the list.
     * @return string|null
     */
    public function list_needs(array $config, int $count): ?string {
        return null;
    }

    /**
     * The spread of one card over all its criteria, in points per 100: each person's scores weighed by the criteria's
     * weights, the highest person less the lowest; for a method without criteria exactly spread() of its one list.
     *
     * @param array $config The configuration.
     * @param array $lists criterionid => [row key => value], the observed rows.
     * @param float[] $weights criterionid => weight.
     * @param int $outof The size of the list (see outof()).
     * @return float|null
     */
    final public function card_spread(array $config, array $lists, array $weights, int $outof): ?float {
        $scores = [];
        foreach ($lists as $criterionid => $list) {
            foreach ($list as $key => $value) {
                $scores[$key][$criterionid] = $this->score_value($config, (float)$value, $outof);
            }
        }
        $people = [];
        foreach ($scores as $key => $given) {
            if (count($given) < count($lists)) {
                return null;
            }
            $people[$key] = \mod_contribution\local\calculation\scores::weighted($given, $weights);
        }
        return count($people) < 2 ? null : round(100 * (max($people) - min($people)), 6);
    }

    /**
     * The method's own checks of a whole card on submission, over all its criteria (none by default): a rule no single
     * list can break, such as "not everyone the same on every criterion".
     *
     * @param array $config The configuration.
     * @param stdClass $card The card {key, rows, selfplacement}.
     * @param array $lists criterionid => [row key => value], the observed rows only.
     * @return string[] Error messages; none when the card is right.
     */
    protected function check_card(array $config, stdClass $card, array $lists): array {
        return [];
    }

    /**
     * Whether the results this method gives keep what a single rater gave unknown to somebody who sees the result of
     * every member of a team: whether for every rating there are other lists that give everyone the same result and
     * hold another value for it.
     *
     * @return bool
     */
    public function results_hide_ratings(): bool {
        return false;
    }

    /**
     * Whether the method rates each person on their own (a scale), so that scores of people in teams of different sizes
     * can be compared (the review mark's class pool).
     *
     * @return bool
     */
    public function rates_each_alone(): bool {
        return false;
    }

    /**
     * The round's near-equal threshold in points per 100, or null when the method has none of its own (the check then
     * uses the site's).
     *
     * @param array $config The configuration.
     * @return float|null
     */
    public function near_equal(array $config): ?float {
        return null;
    }

    /**
     * Whether a submission whose list is level or nearly so asks the rater to confirm it with a line.
     *
     * @param array $config The configuration.
     * @return bool
     */
    public function confirms_flat(array $config): bool {
        return false;
    }

    /**
     * Whether the method's values are shares of a total that the evidence answers can propose.
     *
     * @return bool
     */
    public function proposes(): bool {
        return false;
    }

    /**
     * The scores a rater's stored values give each person rated, per criterion.
     *
     * @param array $config The configuration.
     * @param array $rows Items {rateeid, criterionid, value, outof}; rows without a value are left out.
     * @return array rateeid => [criterionid => score from 0 to 1]
     */
    final public function score(array $config, array $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $row = (object)$row;
            if ($row->value === null || $row->value === '') {
                continue;
            }
            $out[(int)$row->rateeid][(int)$row->criterionid] = max(0.0, min(
                1.0,
                $this->score_value($config, (float)$row->value, (int)$row->outof)
            ));
        }
        return $out;
    }

    /**
     * Whether the values put the people of any list in another order than they were shown in: the people ranked by
     * value (ties in the order shown) against their display order.
     *
     * @param stdClass[] $cards The task's cards.
     * @param array $values criterionid => [row key => value], observed rows only.
     * @return bool
     */
    final public function order_changed(array $cards, array $values): bool {
        foreach ($cards as $card) {
            $rows = self::stored_keys($card);
            foreach ($values as $list) {
                $mine = array_intersect_key($list, $rows);
                if (!empty($card->selfplacement)) {
                    // The rater placed themselves: a change when they are not where they were shown.
                    if ($this->get_widget() === self::WIDGET_LIST) {
                        $keys = array_column($card->rows, 'key');
                        foreach ($mine as $key => $value) {
                            if ((int)$value !== array_search($key, $keys, true) + 1) {
                                return true;
                            }
                        }
                    }
                    continue;
                }
                if (count($mine) < 2) {
                    continue;
                }
                $shown = array_keys($mine);
                usort($shown, fn($a, $b) => $rows[$a]->displayorder <=> $rows[$b]->displayorder);
                $ranked = $shown;
                $sign = $this->higher_is_more() ? -1 : 1;
                usort($ranked, fn($a, $b) => $sign * ((float)$mine[$a] <=> (float)$mine[$b])
                    ?: $rows[$a]->displayorder <=> $rows[$b]->displayorder);
                if ($ranked !== $shown) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The rows of one list whose position or value is at an end: the first and last in order, the highest and lowest
     * number, or (on a scale) the lowest and highest step.
     *
     * @param array $config The configuration.
     * @param stdClass $card The card.
     * @param array $values Row key => value, observed rows only.
     * @return string[] Row keys.
     */
    public function extreme_keys(array $config, stdClass $card, array $values): array {
        if (!$values) {
            return [];
        }
        if (!empty($card->selfplacement)) {
            // Raters placed themselves: at an end when first or last of their team.
            if ($this->get_widget() !== self::WIDGET_LIST) {
                return [];
            }
            $count = count($card->rows);
            return array_keys(array_filter($values, fn($v) => (int)$v === 1 || (int)$v === $count));
        }
        $min = min(array_map('floatval', $values));
        $max = max(array_map('floatval', $values));
        return array_keys(array_filter($values, fn($v) => (float)$v === $min || (float)$v === $max));
    }
}
