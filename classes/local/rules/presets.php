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

namespace mod_contribution\local\rules;

/**
 * Rule presets (Section 7.3): the built-in ones, the site's own (JSON in an admin setting) and which are on.
 *
 * Presets speak in relative terms (own team, other teams, leads), so they work in any course. A set
 * that needs a group, grouping or role names it ("grouping:Reviewers", "role:editingteacher") and the
 * name is looked up in the course when the preset fills a round's rules.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class presets {
    /** @var string The rulesmode of a round whose rules are its preset's rows. */
    const MODE_PRESET = 'preset';
    /** @var string The rulesmode of a round whose rules were edited. */
    const MODE_CUSTOM = 'custom';

    /** @var string The preset value of a round with hand-made rules from the start. */
    const CUSTOM = 'custom';

    /**
     * @var array[] Built-in presets: key => [round types, rows]. A row is
     *     [rater set, effect, person-rated set, scope, N]; a set may be "kind:name".
     */
    const BUILTIN = [
        'inteam' => ['types' => ['inteam'], 'rules' => [['all', 'must', 'samegroup', 'all', null]]],
        'inteam_leadsprotected' => ['types' => ['inteam'], 'rules' => [
            ['all', 'must', 'samegroup', 'all', null],
            ['nonlead', 'cannot', 'lead', 'all', null],
        ]],
        'leadsonly' => ['types' => ['lead'], 'rules' => [
            ['lead', 'must', 'samegroup', 'all', null],
            ['nonlead', 'cannot', 'all', 'all', null],
        ]],
        'cross_all' => ['types' => ['crossteam'], 'rules' => [['all', 'must', 'othergroups_grouping', 'all', null]]],
        'cross_paired' => ['types' => ['crossteam'], 'rules' => [['all', 'must', 'othergroups_grouping', 'paired', null]]],
        'cross_roundrobin' => ['types' => ['crossteam'], 'rules' => [
            ['all', 'must', 'othergroups_grouping', 'roundrobin', null],
        ]],
        'cross_randomn' => ['types' => ['crossteam'], 'rules' => [['all', 'must', 'othergroups_grouping', 'randomn', 2]]],
        'panel' => ['types' => ['inteam', 'crossteam'], 'rules' => [['grouping:Reviewers', 'must', 'all', 'all', null]]],
        'selfonly' => ['types' => ['self'], 'rules' => [['all', 'must', 'self', 'all', null]]],
    ];

    /**
     * Every preset the site knows, built-in first, then the site's own, with their display names.
     *
     * @param bool $enabledonly Leave out the presets an administrator switched off.
     * @return array key => ['key', 'name', 'types', 'rules', 'builtin']
     */
    public static function all(bool $enabledonly = true): array {
        $out = [];
        $enabled = self::enabled_builtin();
        foreach (self::BUILTIN as $key => $preset) {
            if ($enabledonly && !in_array($key, $enabled, true)) {
                continue;
            }
            $out[$key] = [
                'key' => $key,
                'name' => get_string('preset_' . $key, 'mod_contribution'),
                'types' => $preset['types'],
                'rules' => $preset['rules'],
                'builtin' => true,
            ];
        }
        [$custom] = self::parse_custom((string)get_config('mod_contribution', 'custompresets'));
        foreach ($custom as $key => $preset) {
            if (!isset($out[$key]) && !isset(self::BUILTIN[$key])) {
                $out[$key] = $preset + ['builtin' => false];
            }
        }
        return $out;
    }

    /**
     * The built-in presets switched on (all of them until an administrator changes the setting).
     *
     * @return string[]
     */
    public static function enabled_builtin(): array {
        $setting = get_config('mod_contribution', 'presetsenabled');
        if ($setting === false || $setting === null) {
            return array_keys(self::BUILTIN);
        }
        return array_values(array_intersect(array_keys(self::BUILTIN), explode(',', (string)$setting)));
    }

    /**
     * The presets a round type may use, as key => name.
     *
     * @param string $type The round type.
     * @param string[] $allowed The type's own list (round_base::get_allowed_presets()); site presets naming the type join it.
     * @return array
     */
    public static function for_type(string $type, array $allowed): array {
        $out = [];
        foreach (self::all() as $key => $preset) {
            $builtinallowed = $preset['builtin'] && in_array($key, $allowed, true);
            $customallowed = !$preset['builtin'] && in_array($type, $preset['types'], true);
            if ($builtinallowed || $customallowed) {
                $out[$key] = $preset['name'];
            }
        }
        return $out;
    }

    /**
     * The preset a new round of a type starts with (audit item #52): the type's own default when the site offers
     * it, else the first preset the site offers for the type, else none (CUSTOM). A round type whose only preset
     * the site switched off then starts with its own default rules, marked Custom, so it still works (DECISIONS
     * M5.1-09); see default_rules().
     *
     * @param \mod_contribution\local\round\round_base $type The round type.
     * @return string A preset key, or CUSTOM.
     */
    public static function default_for(\mod_contribution\local\round\round_base $type): string {
        $offered = self::for_type($type->get_type(), $type->get_allowed_presets());
        $default = $type->get_default_preset();
        if (isset($offered[$default])) {
            return $default;
        }
        return $offered ? (string)array_key_first($offered) : self::CUSTOM;
    }

    /**
     * The rules a new round of a type starts with: those of default_for(), or, when the site offers no preset for
     * the type, the rows of the type's own default preset (DECISIONS M5.1-09: the round works, its rules marked Custom).
     *
     * @param \mod_contribution\local\round\round_base $type The round type.
     * @param int $courseid The course.
     * @return rule[]
     */
    public static function default_rules(\mod_contribution\local\round\round_base $type, int $courseid): array {
        $preset = self::default_for($type);
        return self::rules_for($preset === self::CUSTOM ? $type->get_default_preset() : $preset, $courseid);
    }

    /**
     * Why a round cannot take a preset (audit item #52): it must be offered for its type, unless the round already
     * uses it (a preset switched off later stays on the rounds that use it); CUSTOM is always allowed.
     *
     * @param \mod_contribution\local\round\round_base $type The round type.
     * @param string $preset The preset asked for.
     * @param string|null $current The round's stored preset, or null for a new round.
     * @return string|null An error string identifier, or null.
     */
    public static function refusal(\mod_contribution\local\round\round_base $type, string $preset, ?string $current): ?string {
        if ($preset === self::CUSTOM || $preset === $current) {
            return null;
        }
        return isset(self::for_type($type->get_type(), $type->get_allowed_presets())[$preset]) ? null : 'err_presetnotallowed';
    }

    /**
     * The rule rows of a preset, with named groups, groupings and roles looked up in a course.
     *
     * A name that cannot be found leaves the parameter empty, so the round form asks for it.
     *
     * @param string $key The preset.
     * @param int $courseid The course.
     * @return rule[] Rules in order; empty for an unknown preset.
     */
    public static function rules_for(string $key, int $courseid): array {
        $preset = self::all(false)[$key] ?? null;
        if (!$preset) {
            return [];
        }
        $rules = [];
        foreach ($preset['rules'] as $i => $row) {
            [$raters, $effect, $ratees, $scope, $n] = array_pad($row, 5, null);
            [$ratertype, $raterparam] = self::resolve_set((string)$raters, $courseid);
            [$rateetype, $rateeparam] = self::resolve_set((string)$ratees, $courseid);
            $rules[] = rule::from_record([
                'sortorder' => $i,
                'ratersettype' => $ratertype,
                'raterparam' => $raterparam,
                'effect' => $effect,
                'rateesettype' => $rateetype,
                'rateeparam' => $rateeparam,
                'scope' => $scope ?: 'all',
                'scopen' => $n,
            ]);
        }
        return $rules;
    }

    /**
     * Tells whether a list of rules is exactly a preset's rows (so the round is in preset mode).
     *
     * @param string $key The preset.
     * @param rule[] $rules The round's rules.
     * @param int $courseid The course.
     * @return bool
     */
    public static function matches(string $key, array $rules, int $courseid): bool {
        $expected = array_map(fn(rule $r) => $r->signature(), self::rules_for($key, $courseid));
        $actual = array_map(fn(rule $r) => $r->signature(), array_values(array_filter($rules, fn(rule $r) => $r->enabled)));
        return $expected && $expected === $actual && count($rules) === count($actual);
    }

    /**
     * Splits "kind:name" and looks the name up in the course.
     *
     * @param string $set A set type, or "group:Name", "grouping:Name", "role:shortname".
     * @param int $courseid The course.
     * @return array [set type, parameter id or null]
     */
    protected static function resolve_set(string $set, int $courseid): array {
        global $DB;
        if (!str_contains($set, ':')) {
            return [$set, null];
        }
        [$kind, $name] = explode(':', $set, 2);
        $id = null;
        if ($kind === 'group') {
            $id = $DB->get_field('groups', 'id', ['courseid' => $courseid, 'name' => $name], IGNORE_MULTIPLE);
        } else if ($kind === 'grouping') {
            $id = $DB->get_field('groupings', 'id', ['courseid' => $courseid, 'name' => $name], IGNORE_MULTIPLE);
        } else if ($kind === 'role') {
            $id = $DB->get_field('role', 'id', ['shortname' => $name]);
        }
        return [$kind, $id ? (int)$id : null];
    }

    /**
     * Reads the site's own presets from the admin setting's JSON.
     *
     * Format: a list of {"key", "name", "types": [round types], "rules": [{"raters", "effect", "ratees",
     * "scope", "n"}]}; "raters" and "ratees" are set types or "group:Name", "grouping:Name", "role:shortname".
     *
     * @param string $json The setting.
     * @return array [presets keyed by key (as in all()), error messages]
     */
    public static function parse_custom(string $json): array {
        $json = trim($json);
        if ($json === '') {
            return [[], []];
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !array_is_list($data)) {
            return [[], [get_string('err_presets_json', 'mod_contribution')]];
        }
        $presets = [];
        $errors = [];
        foreach ($data as $i => $item) {
            $where = (object)['n' => $i + 1, 'key' => is_array($item) ? (string)($item['key'] ?? '') : ''];
            $error = self::check_custom($item, $presets);
            if ($error !== null) {
                $errors[] = get_string('err_presets_item', 'mod_contribution', (object)[
                    'n' => $where->n, 'key' => $where->key, 'error' => get_string($error, 'mod_contribution'),
                ]);
                continue;
            }
            $rules = [];
            foreach ($item['rules'] as $row) {
                $rules[] = [(string)$row['raters'], (string)$row['effect'], (string)$row['ratees'],
                    (string)($row['scope'] ?? 'all'), isset($row['n']) ? (int)$row['n'] : null];
            }
            $presets[$item['key']] = [
                'key' => (string)$item['key'],
                'name' => format_string((string)$item['name']),
                'types' => array_values(array_map('strval', $item['types'])),
                'rules' => $rules,
            ];
        }
        return [$presets, $errors];
    }

    /**
     * Checks one site preset.
     *
     * @param mixed $item The decoded item.
     * @param array $seen Presets already accepted, by key.
     * @return string|null An error string identifier, or null when the item is valid.
     */
    protected static function check_custom($item, array $seen): ?string {
        if (!is_array($item) || empty($item['key']) || empty($item['name']) || empty($item['types']) || empty($item['rules'])) {
            return 'err_presets_fields';
        }
        if (!is_string($item['key']) || !preg_match('/^[a-z][a-z0-9_]{0,48}$/', $item['key'])) {
            return 'err_presets_key';
        }
        if (isset(self::BUILTIN[$item['key']]) || isset($seen[$item['key']]) || $item['key'] === self::CUSTOM) {
            return 'err_presets_duplicate';
        }
        if (!is_array($item['types']) || !is_array($item['rules'])) {
            return 'err_presets_fields';
        }
        foreach ($item['rules'] as $row) {
            if (!is_array($row) || !isset($row['raters'], $row['effect'], $row['ratees'])) {
                return 'err_presets_rule';
            }
            [$ratertype] = explode(':', (string)$row['raters'], 2);
            [$rateetype] = explode(':', (string)$row['ratees'], 2);
            $scope = (string)($row['scope'] ?? 'all');
            $named = str_contains((string)$row['raters'], ':') !== isset(rule::PARAM_KINDS[$ratertype])
                || str_contains((string)$row['ratees'], ':') !== isset(rule::PARAM_KINDS[$rateetype]);
            if (
                !in_array($ratertype, rule::RATER_SETS, true) || !in_array($rateetype, rule::RATEE_SETS, true)
                || !in_array($row['effect'], rule::EFFECTS, true) || !in_array($scope, rule::SCOPES, true)
                || $named || ($scope === 'randomn' && (int)($row['n'] ?? 0) < 1)
            ) {
                return 'err_presets_rule';
            }
        }
        return null;
    }
}
