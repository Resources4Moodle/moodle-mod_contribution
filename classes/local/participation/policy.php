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

namespace mod_contribution\local\participation;

use stdClass;

/**
 * Participation policy presets (Section 9.2) and the stricter lead policy (Section 9.6).
 *
 * A preset is a set of values for a round's participation fields. Choosing a preset on the activity
 * copies its values into every round; editing any of them in a round makes the activity's policy
 * Custom. The shipped values are constants; a site administrator can change each preset's values in the
 * site settings (Section 9.2). The penalties, gates and checks that use them are local\participation's.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy {
    /** @var string The gentle preset. */
    const GENTLE = 'gentle';
    /** @var string The standard preset, the default for new activities (D6). */
    const STANDARD = 'standard';
    /** @var string The strict preset. */
    const STRICT = 'strict';
    /** @var string Any other combination of values. */
    const CUSTOM = 'custom';

    /** @var int Gate bit: comments received are hidden until the user rates (9.3). */
    const GATE_FEEDBACK = 1;
    /** @var int Gate bit: rank, factor and breakdown are hidden until the user rates. */
    const GATE_RESULTS = 2;
    /** @var int Gate bit: the grade is hidden until the user rates. */
    const GATE_GRADE = 4;

    /** @var string[] The round fields a preset fills in. */
    const FIELDS = [
        'gates', 'latetype', 'latevalue', 'latecap', 'missedtype', 'missedvalue',
        'qualitymode', 'qualitypenalty', 'minraters', 'minraterspct', 'fallback', 'capfactor', 'capfactorlate',
    ];

    /** @var array[] Preset values, Section 9.2, as shipped; a site administrator can change them (site settings). */
    const PRESETS = [
        self::GENTLE => [
            'gates' => self::GATE_FEEDBACK,
            'latetype' => 'none', 'latevalue' => 0, 'latecap' => 0,
            'missedtype' => 'none', 'missedvalue' => 0,
            'qualitymode' => 'flag', 'qualitypenalty' => 0,
            'minraters' => 2, 'minraterspct' => 50,
            'fallback' => 'teamgrade',
            'capfactor' => 0, 'capfactorlate' => 1,
        ],
        self::STANDARD => [
            'gates' => self::GATE_FEEDBACK | self::GATE_RESULTS,
            'latetype' => 'perday', 'latevalue' => 1, 'latecap' => 5,
            'missedtype' => 'percent', 'missedvalue' => 10,
            'qualitymode' => 'flag', 'qualitypenalty' => 0,
            'minraters' => 2, 'minraterspct' => 50,
            'fallback' => 'teamgrade',
            'capfactor' => 0, 'capfactorlate' => 1,
        ],
        self::STRICT => [
            'gates' => self::GATE_FEEDBACK | self::GATE_RESULTS | self::GATE_GRADE,
            'latetype' => 'perday', 'latevalue' => 2, 'latecap' => 10,
            'missedtype' => 'proportional', 'missedvalue' => 15,
            'qualitymode' => 'partial', 'qualitypenalty' => 5,
            'minraters' => 3, 'minraterspct' => 60,
            'fallback' => 'teacher',
            'capfactor' => 0, 'capfactorlate' => 1,
        ],
    ];

    /** @var string[] The preset fields whose values are words (the others are numbers). */
    const CHOICES = ['latetype' => 'LATETYPES', 'missedtype' => 'MISSEDTYPES', 'qualitymode' => 'QUALITYMODES',
        'fallback' => 'FALLBACKS'];

    /** @var array Lead policy defaults (Section 9.6), stored as JSON in contribution_round.leadpolicy. */
    const LEAD_DEFAULTS = [
        'missedmultiplier' => 2,
        'latemultiplier' => 2,
        'justifyall' => 1,
        'justifyminmultiplier' => 2,
        'allownotobserved' => 0,
        'gates' => self::GATE_FEEDBACK | self::GATE_RESULTS | self::GATE_GRADE,
        'reminderhours' => 48,
        'notifyteacher' => 1,
    ];

    /**
     * @var array The limits [lowest, highest] of the lead policy's numbers (audit item #49): a lead's penalty multipliers
     *     go from 0 (no penalty for the lead) to 10, since a penalty remains the teacher's decision (the owner's answer,
     *     DECISIONS M5.1-10); a lead's minimum justification is never shorter than a member's, and the extra reminder
     *     comes at most 30 days before the due date.
     */
    const LEAD_LIMITS = [
        'missedmultiplier' => [0, 10],
        'latemultiplier' => [0, 10],
        'justifyminmultiplier' => [1, 10],
        'reminderhours' => [0, 720],
    ];

    /**
     * @var string[] The lead policy's numbers with a site default (DECISIONS M5.1-10): the setting lead_<key>, with
     *     "Locked" and "Advanced" flags as the round's own fields have them.
     */
    const LEAD_SITE_DEFAULTS = ['missedmultiplier', 'latemultiplier'];

    /**
     * A lead policy number's site default and its flags: the administrator's value when it lies within LEAD_LIMITS,
     * otherwise the shipped one.
     *
     * @param string $key One of LEAD_SITE_DEFAULTS.
     * @return stdClass {value, locked, advanced}
     */
    public static function lead_site_default(string $key): stdClass {
        $config = get_config('mod_contribution');
        $name = 'lead_' . $key;
        $value = self::LEAD_DEFAULTS[$key];
        if (isset($config->$name) && is_numeric($config->$name)) {
            [$min, $max] = self::LEAD_LIMITS[$key];
            if ((float)$config->$name >= $min && (float)$config->$name <= $max) {
                $value = $config->$name + 0;
            }
        }
        return (object)['value' => $value, 'locked' => !empty($config->{$name . '_locked'}),
            'advanced' => !empty($config->{$name . '_adv'})];
    }

    /**
     * The lead policy a new round starts with: the shipped defaults, with the site's values of LEAD_SITE_DEFAULTS.
     *
     * @return array Setting => value, the keys of LEAD_DEFAULTS.
     */
    public static function lead_defaults(): array {
        $out = self::LEAD_DEFAULTS;
        foreach (self::LEAD_SITE_DEFAULTS as $key) {
            $out[$key] = self::lead_site_default($key)->value;
        }
        return $out;
    }

    /**
     * A lead policy with the values the site locks put in, for a round not yet opened (as round_settings::locked_values()
     * for the round's own fields).
     *
     * @param string|array|null $policy The policy: JSON, an array of settings, or null for the defaults.
     * @return string JSON.
     */
    public static function with_locked_lead_values($policy): string {
        $values = is_array($policy) ? $policy + self::lead_defaults() : self::lead_policy(is_string($policy) ? $policy : null);
        foreach (self::LEAD_SITE_DEFAULTS as $key) {
            $default = self::lead_site_default($key);
            if ($default->locked) {
                $values[$key] = $default->value;
            }
        }
        return self::encode_lead_policy($values);
    }

    /**
     * The problems of a lead policy as it would be stored: each number within LEAD_LIMITS, and the lead's
     * minimum justification (the round's minimum times the multiplier) no longer than a text may be.
     *
     * @param array $lead The policy, keys of LEAD_DEFAULTS.
     * @param int $justifymin The round's minimum justification length.
     * @return array Errors keyed by the form element (lead_<key>).
     */
    public static function lead_policy_errors(array $lead, int $justifymin): array {
        $errors = [];
        foreach (self::LEAD_LIMITS as $key => [$min, $max]) {
            $value = $lead[$key] ?? self::LEAD_DEFAULTS[$key];
            if (!is_numeric($value) || (float)$value < $min || (float)$value > $max) {
                $errors['lead_' . $key] = get_string('err_lead_range', 'mod_contribution', (object)['min' => $min, 'max' => $max]);
            }
        }
        $multiplier = (float)($lead['justifyminmultiplier'] ?? self::LEAD_DEFAULTS['justifyminmultiplier']);
        $most = \mod_contribution\local\rating\ranking_validator::MAXTEXT;
        if (!isset($errors['lead_justifyminmultiplier']) && $justifymin * $multiplier > $most) {
            $errors['lead_justifyminmultiplier'] = get_string('err_lead_justifylength', 'mod_contribution', $most);
        }
        return $errors;
    }

    /**
     * The participation values of a preset; Custom (or anything unknown) gives the Standard values. A site value
     * outside the round's limits (round_settings::LIMITS) is not used: the shipped value stays (audit item #46).
     *
     * @param string $preset gentle, standard, strict or custom.
     * @return array Field => value.
     */
    public static function values(string $preset): array {
        $preset = isset(self::PRESETS[$preset]) ? $preset : self::STANDARD;
        $values = self::PRESETS[$preset];
        // The site's values for the preset (Section 9.2: "Admins can change the preset values in site settings").
        $config = get_config('mod_contribution');
        foreach ($values as $field => $shipped) {
            $name = self::setting_name($preset, $field);
            if (!isset($config->$name)) {
                continue;
            }
            $value = $config->$name;
            if ($field === 'gates' && !is_numeric($value)) {
                // A list of gate names (the settings page's tick boxes); none ticked is no gate.
                $bits = 0;
                foreach (array_filter(explode(',', (string)$value)) as $gate) {
                    $bits |= gates::BITS[$gate] ?? 0;
                }
                $values[$field] = $bits;
                continue;
            }
            if ($value === '') {
                continue;
            }
            if (isset(self::CHOICES[$field])) {
                $allowed = constant(\mod_contribution\local\round\round_settings::class . '::' . self::CHOICES[$field]);
                $values[$field] = in_array($value, $allowed, true) ? (string)$value : $shipped;
            } else if (
                !\mod_contribution\local\round\round_settings::within_limits($field, $value)
                    || ($field === 'gates' && ((int)$value < 0 || (int)$value > 7))
                    || ($field === 'capfactorlate' && !in_array((int)$value, [0, 1], true))
            ) {
                // A value no round could be saved with: the shipped value stays (audit item #46).
                continue;
            } else if (is_numeric($value) && abs((float)$value - (float)$shipped) > 0.0000001) {
                // A value changed by the site; one equal to the shipped value keeps the shipped value and its type.
                $integral = in_array($field, ['gates', 'minraters', 'minraterspct', 'capfactorlate'], true)
                    || (is_int($shipped) && (float)$value == (int)$value);
                $values[$field] = $integral ? (int)$value : (float)$value;
            }
        }
        return $values;
    }

    /**
     * The name of the site setting that holds a preset's value of a field: policy_<preset>_<field>.
     *
     * @param string $preset gentle, standard or strict.
     * @param string $field One of FIELDS.
     * @return string
     */
    public static function setting_name(string $preset, string $field): string {
        return 'policy_' . $preset . '_' . $field;
    }

    /**
     * Tells which preset a round's participation fields match.
     *
     * @param stdClass $round A round record (or form data with the same fields).
     * @return string gentle, standard, strict or custom.
     */
    public static function preset_of(stdClass $round): string {
        foreach (array_keys(self::PRESETS) as $name) {
            if (self::matches($round, self::values($name))) {
                return $name;
            }
        }
        return self::CUSTOM;
    }

    /**
     * Tells whether a round's participation fields hold the given values.
     *
     * @param stdClass $round The round.
     * @param array $values Field => value, as in PRESETS.
     * @return bool True when every field matches (numbers compared as numbers).
     */
    public static function matches(stdClass $round, array $values): bool {
        foreach ($values as $field => $value) {
            if (!isset($round->$field)) {
                return false;
            }
            if (is_string($value) ? (string)$round->$field !== $value : abs((float)$round->$field - $value) > 0.0005) {
                return false;
            }
        }
        return true;
    }

    /**
     * The lead policy of a round, with the defaults for anything not stored.
     *
     * @param string|null $json The round's leadpolicy column.
     * @return array Setting => value, the keys of LEAD_DEFAULTS.
     */
    public static function lead_policy(?string $json): array {
        $stored = $json ? json_decode($json, true) : null;
        $policy = self::LEAD_DEFAULTS;
        if (is_array($stored)) {
            foreach ($policy as $key => $default) {
                if (isset($stored[$key]) && is_numeric($stored[$key])) {
                    $policy[$key] = $stored[$key] + 0;
                }
            }
        }
        return $policy;
    }

    /**
     * Encodes a lead policy for storage, keeping only known keys.
     *
     * @param array $policy Setting => value.
     * @return string JSON.
     */
    public static function encode_lead_policy(array $policy): string {
        $out = [];
        foreach (self::LEAD_DEFAULTS as $key => $default) {
            $out[$key] = isset($policy[$key]) && is_numeric($policy[$key]) ? $policy[$key] + 0 : $default;
        }
        return json_encode($out);
    }
}
