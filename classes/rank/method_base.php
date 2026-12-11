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
 * Base of a ranking method, the contract of a contributionrank subplugin (finding C1, decision D8;
 * docs/DECISIONS.md, R1-03 and R1-18).
 *
 * A subplugin contributionrank_<type> provides \contributionrank_<type>\method extending this class.
 * The module owns rounds, criteria, pairs and storage; the method owns:
 *
 * - its name, description and place in the list (get_name(), get_description(), get_sort_order());
 * - its settings, declared once as typed descriptors (whole number, decimal, yes or no, or a choice,
 *   with limits) in get_settings(). From them this class builds, and a method does not override: the
 *   fields of the round form, the site defaults with their "locked" and "advanced" flags (stored in
 *   the subplugin's own configuration, so they go when it is uninstalled), the checks of the limits,
 *   and the stored JSON (contribution_round.rankconfig). A method adds checks of its own in
 *   check_config();
 * - whether it ranks per criterion (uses_criteria(); the criteria stay with the round, because rubrics
 *   map criteria to outcomes);
 * - its part of the rating (milestone M3; docs/DECISIONS.md, M3-05): the kind of widget raters use
 *   (get_widget(): an ordered list, a number or a step on a scale per person), the check of the values
 *   of each list (check_values()) and the score of a value (score_value()). The shapes are fixed so
 *   that no calculator ever branches on the method. A submission is a list of rows {allocationid,
 *   criterionid (0 for a method without criteria), value}, one per pair and criterion; the value is
 *   the method's own number (a position, points, a scale step), stored in contribution_rating.value
 *   with the size of its list (outof()). A score is, per person rated and criterion, a number from 0
 *   to 1, higher meaning more contribution, on a ratio scale: [rateeid => [criterionid => score]].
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
     * The method's settings, by key: descriptors made with int_setting(), float_setting(),
     * bool_setting() or select_setting(). Each has the strings setting_<key> (and, for help,
     * setting_<key>_help) in the method's component.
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
     * A complete, typed configuration: known keys only; missing ones take the site default. A stored
     * value is read as stored, even when the site has locked the setting since (owner's decision F4).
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
     * The configuration to store for a round that has not opened: a setting the site locked takes the
     * site default (owner's decision F4: a lock applies to rounds not yet opened, never to rounds
     * already open or closed, whose values stay as stored).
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
     * @param array $criteria The round's criteria, as items {name, ...}.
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
     * Adds the settings to the round form, shown only while this method is chosen; each field is
     * frozen when the site locked it and put behind "Show more" when the site marked it advanced.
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
    }

    /**
     * The method's own rules between its fields in the round form, such as a field shown only while
     * another is ticked (none by default).
     *
     * @param MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_form_rules(MoodleQuickForm $mform): void {
    }

    /**
     * The site defaults of the settings, as admin settings with "locked" and "advanced" flags, under the
     * subplugin's own configuration; numbers are checked against their limits when saved.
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

    // Rating (milestone M3). The rating task (local\rating\task) gives the method its cards: one per
    // team rated, each with rows {key, allocationid, rateeid, label, isself, displayorder}, and a flag
    // "selfplacement" for the list in which raters place themselves among their team (Section 6.1),
    // where only the rater's own row is stored. Values are keyed by row key, one list per criterion
    // (criterion 0 for a method without criteria). The core checks everything that is the same for
    // every method (whose pairs, completeness, "couldn't observe", justification); the method checks
    // its values.

    /**
     * How raters give their values: in order (WIDGET_LIST: the value is a position, 1 the most), as a
     * number per person (WIDGET_NUMBER), or as a step on a scale per person (WIDGET_SCALE). The rating
     * page, the web service and the command line read values the same way for every method of a kind.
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
     * The template of the method's part of a card on the rating page; the core's template for the
     * method's kind of widget unless the method brings its own.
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
     * The method's own checks of one list: the values a rater gave the observed people of one card for
     * one criterion. A complete check is made on submission; a draft is checked only for values that
     * can never be right (out of range, not a whole number where one is needed).
     *
     * @param array $config The configuration.
     * @param stdClass $card The card {key, rows, selfplacement}.
     * @param array $values Row key => value, the observed rows only (in a self-placement list, the rater's own row).
     * @param bool $complete True on submission.
     * @return string[] Error messages; none when the values are right.
     */
    abstract protected function check_values(array $config, stdClass $card, array $values, bool $complete): array;

    /**
     * A value's score: from 0 to 1, higher meaning more contribution, on a ratio scale. A calculator
     * relates it to the mean score of the people the rater placed in the same list.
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
        }
        return $errors;
    }

    /**
     * The checks of positions in an ordered list, for any method whose widget is a list: positions are
     * whole numbers and form a strict permutation of 1 to k, k being the people observed (Section
     * 8.3); two people in one place are a tie, refused even in a draft (D5). In a self-placement list
     * the rater's own position is 1 to the size of their team.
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
     * The size of the list a stored value belongs to: in a self-placement list every row of the card,
     * otherwise the observed rows of the list; 0 for a method that rates each person on their own.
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
     * The mean score of a full list of a given size, for a list of which only one value is stored: the
     * rater's own place in a self-placement list (Section 6.1). A calculator relates the rater's own
     * score to it as it relates any score to the mean of its list (Section 10.1). For an ordered list the
     * scores (k - p + 1) / k of positions 1 to k average (k + 1) / (2k); for shares of a total the mean
     * share is 1 / k; for a scale, where people are rated one by one, there is no such mean (null).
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
     * The spread of one list: the highest score less the lowest, in points per 100 (SPEC 23.6): for points, the
     * highest share less the lowest in points of 100; for a scale, the steps apart as a share of the scale; an ordered
     * list is never level. Null for a list of fewer than two people (one person cannot be differentiated, R103-B-08).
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
     * Whether the method rates each person on their own (a scale), so that scores of people in teams of different
     * sizes can be compared (the review mark's class pool, R103-B-36). No by default: a method that splits points
     * among a list or orders it scores each person against the others of the list, and its scores depend on the
     * list's length.
     *
     * @return bool
     */
    public function rates_each_alone(): bool {
        return false;
    }

    /**
     * The round's near-equal threshold in points per 100 (SPEC 23.6: the confirm step and the check of flat shares), or
     * null when the method has none of its own (the check then uses the site's).
     *
     * @param array $config The configuration.
     * @return float|null
     */
    public function near_equal(array $config): ?float {
        return null;
    }

    /**
     * Whether a submission whose list is level or nearly so asks the rater to confirm it with a line (SPEC 23.5, C3).
     *
     * @param array $config The configuration.
     * @return bool
     */
    public function confirms_flat(array $config): bool {
        return false;
    }

    /**
     * Whether the method's values are shares of a total that the evidence answers can propose (SPEC 23.3).
     *
     * @return bool
     */
    public function proposes(): bool {
        return false;
    }

    /**
     * The scores a rater's stored values give each person rated, per criterion (contract R1-18).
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
     * Whether the values put the people of any list in another order than they were shown in: the
     * people ranked by value (ties in the order shown) against their display order. Used by the
     * quality check (Section 9.7, "unchanged").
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
     * The rows of one list whose position or value is at an end: the first and last in order, the
     * highest and lowest number, or (on a scale) the lowest and highest step. With the justification
     * rule "top and bottom" these need a justification.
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
