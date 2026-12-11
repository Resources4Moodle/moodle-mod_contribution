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

namespace mod_contribution\local\round;

use context_module;
use mod_contribution\event\round_created;
use mod_contribution\event\round_deleted;
use mod_contribution\event\round_updated;
use mod_contribution\local\participation\policy;
use mod_contribution\local\rating\evidence;
use mod_contribution\local\refused;
use mod_contribution\local\rules\presets;
use mod_contribution\local\rules\rule;
use moodle_exception;
use stdClass;

/**
 * Rounds of an activity: the round types, and creating, editing, copying, ordering and deleting rounds
 * with their criteria, rules, dependencies and reminders (Sections 5.2 and 6).
 *
 * Every change to rounds goes through this class, so the rules hold whatever the path (round form,
 * generator, web service). Criteria are saved by id: an edited criterion keeps its id, and only a
 * criterion the teacher removes is deleted (docs/ARCHITECTURE-curriculumstore.md, point 1).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class round_manager {
    /** @var string[] Fields that cannot change once a round has opened (Section 5.2). */
    const LOCKED_WHEN_OPEN = ['groupingid', 'opentrigger', 'opentriggerref', 'timeopen', 'rankmethod', 'rankconfig',
        'preset', 'rulesmode', 'nominations'];

    /** @var string[] Fields that only the round's own machinery sets. */
    const SYSTEM_FIELDS = ['id', 'contributionid', 'roundtype', 'status', 'allocationfrozen', 'snapshottime', 'snapshotack',
        'releasedtime', 'leadremindersent', 'timecreated', 'timemodified', 'feedbackseed'];

    /** @var string[] Data keys that are not round fields. */
    const RELATED = ['rules', 'criteria', 'dependencies', 'reminders', 'withpresetrules', 'questions'];

    /**
     * The round types, in display order (local\round\type\registry).
     *
     * @return round_base[] name => type
     */
    public static function get_types(): array {
        return type\registry::get_types();
    }

    /**
     * One round type.
     *
     * @param string $type The type name.
     * @return round_base
     * @throws moodle_exception When there is no such type.
     */
    public static function get_type(string $type): round_base {
        return type\registry::get_type($type);
    }

    /**
     * Forgets the cached list of ranking methods (for tests).
     *
     * @return void
     */
    public static function reset_caches(): void {
        \mod_contribution\rank\registry::reset_caches();
    }

    /**
     * The activity's context.
     *
     * @param stdClass $contribution The activity.
     * @return context_module
     */
    public static function get_context(stdClass $contribution): context_module {
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        return context_module::instance($cm->id);
    }

    /**
     * The rounds of an activity, in order.
     *
     * @param int $contributionid The activity.
     * @return stdClass[] id => round
     */
    public static function get_rounds(int $contributionid): array {
        global $DB;
        return $DB->get_records('contribution_round', ['contributionid' => $contributionid], 'sortorder ASC, id ASC');
    }

    /**
     * One round of an activity.
     *
     * @param int $contributionid The activity.
     * @param int $roundid The round.
     * @return stdClass
     */
    public static function get_round(int $contributionid, int $roundid): stdClass {
        global $DB;
        return $DB->get_record('contribution_round', ['id' => $roundid, 'contributionid' => $contributionid], '*', MUST_EXIST);
    }

    /**
     * The rules of a round, in order.
     *
     * @param int $roundid The round.
     * @return rule[]
     */
    public static function get_rules(int $roundid): array {
        global $DB;
        return array_map(
            [rule::class, 'from_record'],
            array_values($DB->get_records('contribution_rule', ['roundid' => $roundid], 'sortorder ASC, id ASC'))
        );
    }

    /**
     * A free variable name for a new round: the type's letter (a within team, b cross-team, c self,
     * d lead) when free, else the next free letter, else the letter with a number.
     *
     * @param int $contributionid The activity.
     * @param round_base $type The round type.
     * @return string
     */
    public static function suggest_varname(int $contributionid, round_base $type): string {
        global $DB;
        $taken = array_flip($DB->get_fieldset_select('contribution_round', 'varname', 'contributionid = ?', [$contributionid]));
        $base = $type->get_variable_name();
        if (!isset($taken[$base])) {
            return $base;
        }
        foreach (range('a', 'z') as $letter) {
            if (!isset($taken[$letter])) {
                return $letter;
            }
        }
        for ($i = 2;; $i++) {
            if (!isset($taken[$base . $i])) {
                return $base . $i;
            }
        }
    }

    /**
     * Checks round data before create_round() or update_round(), whatever its path (round form,
     * command line, web service): the round's fields and its ranking method's settings
     * (round_settings::validate()), each rule row, the criteria and the dependency penalties. When
     * an existing round is given, fields, rules and criteria not in $data are taken from it; once
     * it has opened, its rules, criteria and method are not checked, since they cannot change.
     *
     * @param stdClass $contribution The activity.
     * @param round_base $type The round's type.
     * @param array $data Round fields, plus optionally 'rules' (rule objects or arrays), 'criteria'
     *     (items {name, description, weight}) and 'dependencies' (dependsonid => {onmissed,
     *     extrapenalty, onlate, latepenalty}).
     * @param stdClass|null $existing The round being edited, or null for a new one.
     * @return array Errors: round fields by name; "rules[i]", "criteria" (the method needs criteria),
     *     "criteria[i]" (a weight), "dependencies[id][extrapenalty]" and "dependencies[id][latepenalty]".
     */
    public static function validate(stdClass $contribution, round_base $type, array $data, ?stdClass $existing = null): array {
        global $DB;
        if ($existing) {
            $data += (array)$existing;
            if (!array_key_exists('rules', $data)) {
                $data['rules'] = self::get_rules((int)$existing->id);
            }
            if (!array_key_exists('criteria', $data)) {
                $data['criteria'] = array_values(array_map(
                    fn($c) => (array)$c,
                    $DB->get_records('contribution_criteria', ['roundid' => $existing->id], 'sortorder, id')
                ));
            }
        }
        $locked = $existing && lifecycle::is_locked($existing);
        $criteria = array_values(array_filter(
            array_map(fn($c) => (array)$c, (array)($data['criteria'] ?? [])),
            fn($c) => trim((string)($c['name'] ?? '')) !== ''
        ));
        $data['criteria'] = $criteria;
        $errors = round_settings::validate($data, $contribution, $existing);
        // An activity that compares review marks across the class needs every round used for them to rate each person on
        // their own (R103-B-36): a cross-team round of another method is left out of the review mark or not saved.
        $reviewmethod = (string)($data['rankmethod'] ?? '');
        if (
            ($contribution->reviewpool ?? '') === \mod_contribution\local\calculation\review_mark::POOL_CLASS
                && $type->rates_other_teams() && (int)($data['reviewmark'] ?? 1) === 1
                && (!\mod_contribution\rank\registry::exists($reviewmethod)
                    || !\mod_contribution\rank\registry::get_method($reviewmethod)->rates_each_alone())
        ) {
            $errors['reviewmark'] = get_string('err_reviewpool_round', 'mod_contribution');
        }
        // A preset the site does not offer for the type is refused, unless the round already uses it (audit item #52).
        $asked = (string)($data['preset'] ?? presets::CUSTOM);
        if (!$locked && ($error = presets::refusal($type, $asked, $existing->preset ?? null))) {
            $errors['preset'] = get_string($error, 'mod_contribution', s((string)($data['preset'] ?? '')));
        }
        if ($locked) {
            // The method, its settings and the criteria are frozen once open.
            unset($errors['criteria'], $errors['rankmethod']);
            $errors = array_filter($errors, fn($key) => !str_starts_with((string)$key, 'rank_'), ARRAY_FILTER_USE_KEY);
        } else {
            $rules = [];
            foreach (array_values((array)($data['rules'] ?? [])) as $i => $rule) {
                $rule = $rule instanceof rule ? $rule : rule::from_record($rule);
                $rules[$i] = $rule;
                $codes = $rule->validate($type->allows_self(), (int)$contribution->course);
                if ($codes) {
                    $errors["rules[{$i}]"] = implode(' ', array_map(fn($c) => get_string($c, 'mod_contribution'), $codes));
                }
            }
            // Without mutual grading (D24), rows that name two groups rating each other are refused; other
            // ways of pairing teams both ways are found by the allocation's check (blocking).
            $allowmutual = array_key_exists('allowmutual', $data) ? !empty($data['allowmutual'])
                : !empty(round_settings::site_default('allowmutual')->value);
            if (!$allowmutual) {
                foreach (self::mutual_rule_rows($rules) as $i => [$a, $b]) {
                    $names = (object)['a' => self::group_name($a), 'b' => self::group_name($b)];
                    $errors["rules[{$i}]"] = trim(($errors["rules[{$i}]"] ?? '') . ' '
                        . get_string('err_rule_mutual', 'mod_contribution', $names));
                }
            }
            foreach ($criteria as $i => $criterion) {
                $weight = (float)($criterion['weight'] ?? 1);
                if ($weight <= 0 || $weight > 1000) {
                    $errors["criteria[{$i}]"] = get_string('err_critweight', 'mod_contribution');
                }
            }
            // The evidence questions (SPEC 23.3), frozen once open as the criteria are.
            $errors += \mod_contribution\local\rating\evidence::validate((array)($data['questions'] ?? []));
        }
        foreach ((array)($data['dependencies'] ?? []) as $id => $dep) {
            $dep = (array)$dep;
            foreach (['extrapenalty', 'latepenalty'] as $field) {
                $value = (float)($dep[$field] ?? 0);
                if ($value < 0 || $value > 100) {
                    $errors["dependencies[{$id}][{$field}]"] = get_string('err_percent', 'mod_contribution');
                }
            }
        }
        return $errors;
    }

    /**
     * Rule rows that make two named groups rate each other both ways (D24): a row in which the members of
     * group A must or may rate the members of group B, after a row in which group B rates group A.
     *
     * @param rule[] $rules The rows, by index.
     * @return array index of the later row => [group a, group b]
     */
    public static function mutual_rule_rows(array $rules): array {
        $seen = [];
        $out = [];
        foreach ($rules as $i => $rule) {
            if (!$rule->adds_pairs() || $rule->ratersettype !== 'group' || $rule->rateesettype !== 'group') {
                continue;
            }
            $from = (int)$rule->raterparam;
            $to = (int)$rule->rateeparam;
            if (!$from || !$to || $from === $to) {
                continue;
            }
            if (isset($seen[$to . ':' . $from])) {
                $out[$i] = [$to, $from];
            }
            $seen[$from . ':' . $to] = true;
        }
        return $out;
    }

    /**
     * A group's name for a message, or "No team" when it is gone.
     *
     * @param int $groupid The group.
     * @return string
     */
    protected static function group_name(int $groupid): string {
        $group = groups_get_group($groupid, 'id, name');
        return $group ? format_string($group->name) : get_string('noteam', 'mod_contribution');
    }

    /**
     * Refuses when validate() found problems, naming them all ("field: message; ...").
     *
     * @param array $errors field => message
     * @return void
     * @throws refused err_roundinvalid
     */
    public static function refuse_errors(array $errors): void {
        if ($errors) {
            $lines = [];
            foreach ($errors as $field => $message) {
                $lines[] = $field . ': ' . $message;
            }
            throw new refused('err_roundinvalid', implode('; ', $lines));
        }
    }

    /**
     * Creates a round with the site, type and policy defaults, plus the values given.
     *
     * @param stdClass $contribution The activity.
     * @param string $type The round type.
     * @param array $data Round fields, plus optionally 'rules' (rule[]), 'criteria', 'dependencies',
     *     'reminders' (see the save_ methods) and 'withpresetrules' (fill the rules from the preset).
     * @param bool $check Check the round with validate() first (true for every caller but test data and
     *     copies of stored rounds).
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused, since a
     *     round acts on every team (DECISIONS M5.1-04, audit item #33).
     * @return stdClass The new round.
     * @throws refused err_roundinvalid with every problem found, when the check fails; err_groupslimited;
     *     err_lockeddefault when the site locks a field to a value no round can have.
     */
    public static function create_round(
        stdClass $contribution,
        string $type,
        array $data = [],
        bool $check = true,
        ?array $allowed = null
    ): stdClass {
        global $DB;

        \mod_contribution\local\group_access::require_whole($allowed);
        $typeobj = self::get_type($type);
        $round = round_settings::defaults($contribution, $typeobj);
        $round->name = $typeobj->get_name();
        $round->varname = self::suggest_varname((int)$contribution->id, $typeobj);
        foreach ($data as $field => $value) {
            if (!in_array($field, self::RELATED, true) && !in_array($field, self::SYSTEM_FIELDS, true)) {
                $round->$field = $value;
            }
        }
        foreach (array_keys(round_settings::SITE_DEFAULTS) as $field) {
            if (property_exists($round, $field) && round_settings::is_locked($field)) {
                $round->$field = round_settings::site_default($field)->value;
                if (!round_settings::within_limits($field, $round->$field)) {
                    // A locked value no round can have, also in a copy saved without the check (audit item #47).
                    throw new refused('err_lockeddefault', s($field));
                }
            }
        }
        // The lead policy's numbers the site locks (DECISIONS M5.1-10), as for the round's own fields.
        $round->leadpolicy = \mod_contribution\local\participation\policy::with_locked_lead_values($round->leadpolicy ?? null);
        if (!isset($data['sortorder'])) {
            $round->sortorder = (int)$DB->get_field_sql(
                'SELECT COALESCE(MAX(sortorder) + 1, 0) FROM {contribution_round} WHERE contributionid = ?',
                [$contribution->id]
            );
        }
        if ($check) {
            self::refuse_errors(self::validate(
                $contribution,
                $typeobj,
                (array)$round + array_intersect_key($data, array_flip(['rules', 'criteria', 'dependencies']))
            ));
        }
        $round->contributionid = $contribution->id;
        $round->roundtype = $type;
        $round->status = lifecycle::DRAFT;
        $round->timecreated = time();
        $round->timemodified = $round->timecreated;
        round_settings::normalise($round);

        $transaction = $DB->start_delegated_transaction();
        $round->id = $DB->insert_record('contribution_round', $round);
        if (isset($data['rules'])) {
            self::save_rules($contribution, $round, $data['rules']);
        } else if (!empty($data['withpresetrules'])) {
            self::save_rules($contribution, $round, presets::rules_for((string)$round->preset, (int)$contribution->course));
        }
        if (isset($data['criteria'])) {
            self::save_criteria($round, $data['criteria']);
        }
        // The evidence questions (SPEC 23.3): as given, or the site's for a new round of a type that asks them.
        $questions = $data['questions'] ?? ($typeobj->asks_evidence() ? evidence::default_questions() : []);
        if ($questions) {
            evidence::save_questions($round, $questions);
        }
        if (isset($data['dependencies'])) {
            self::save_dependencies($round, $data['dependencies']);
        }
        if (isset($data['reminders'])) {
            self::save_reminders($round, $data['reminders']);
        }
        $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
        lifecycle::refresh_planned_status($round);
        self::sync_policy($contribution, $round);
        $transaction->allow_commit();

        // Its dates in the calendar (Section 15.3), before the round's own event, which stays the last one logged.
        \mod_contribution\local\calendar::refresh($contribution);
        round_created::create_from_round($round, self::get_context($contribution))->trigger();
        // A round to come can undo "submit every round"; a cross-team round asks for statements.
        \mod_contribution\local\completion_rules::queue($contribution);
        return $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
    }

    /**
     * Updates a round. Fields locked by the site keep their value, and once the round has opened its
     * opening, grouping, ranking method, rules and criteria list stay as they are. A round that has finished is
     * worked out again after the change (audit item #3, DECISIONS M5.1-02); a change of its "enabled" brings the
     * rounds that depend on it in step (#18); a change of the quality mode while it is open rewrites the stored
     * statuses from the stored reasons (#16).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round as stored.
     * @param array $data Changed fields, plus optionally 'rules', 'criteria', 'dependencies', 'reminders'.
     * @param bool $check Check the changed round with validate() first.
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused, since a
     *     round's settings act on every team (DECISIONS M5.1-04, audit item #33).
     * @return stdClass The updated round.
     * @throws refused err_roundinvalid with every problem found, when the check fails; err_groupslimited.
     */
    public static function update_round(
        stdClass $contribution,
        stdClass $round,
        array $data,
        bool $check = true,
        ?array $allowed = null
    ): stdClass {
        global $DB;

        \mod_contribution\local\group_access::require_whole($allowed);
        if ($check) {
            self::refuse_errors(self::validate($contribution, self::get_type($round->roundtype), $data, $round));
        }
        $before = clone $round;
        $locked = lifecycle::is_locked($round);
        $update = (object)['id' => $round->id];
        foreach ($data as $field => $value) {
            if (in_array($field, self::RELATED, true) || in_array($field, self::SYSTEM_FIELDS, true)) {
                continue;
            }
            if (($locked && in_array($field, self::LOCKED_WHEN_OPEN, true)) || round_settings::is_locked($field)) {
                continue;
            }
            if (property_exists($round, $field)) {
                $update->$field = $value;
            }
        }
        if (!$locked) {
            // A site lock applies to rounds not yet opened, as for the ranking methods' settings (R1-12, audit item
            // #53): such a round takes the locked value when it is saved; an opened round keeps its own.
            foreach (round_settings::locked_values() as $field => $value) {
                if (property_exists($round, $field)) {
                    $update->$field = $value;
                }
            }
            // So do the lead policy's numbers the site locks (DECISIONS M5.1-10).
            $update->leadpolicy = \mod_contribution\local\participation\policy::with_locked_lead_values(
                $update->leadpolicy ?? $round->leadpolicy
            );
        }
        if (isset($update->rankmethod) || isset($update->rankconfig)) {
            // The settings belong to the method: keep the stored ones unless the method changes.
            $update->rankmethod = $update->rankmethod ?? $round->rankmethod;
            if (!isset($update->rankconfig)) {
                $update->rankconfig = $update->rankmethod === $round->rankmethod ? $round->rankconfig : null;
            }
        }
        round_settings::normalise($update);
        $update->timemodified = time();

        $transaction = $DB->start_delegated_transaction();
        $DB->update_record('contribution_round', $update);
        $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
        if (isset($data['rules']) && !$locked) {
            self::save_rules($contribution, $round, $data['rules']);
        }
        if (isset($data['criteria']) && !$locked) {
            self::save_criteria($round, $data['criteria']);
        }
        if (isset($data['questions']) && !$locked) {
            evidence::save_questions($round, $data['questions']);
        }
        if (isset($data['dependencies'])) {
            self::save_dependencies($round, $data['dependencies']);
        }
        if (isset($data['reminders'])) {
            self::save_reminders($round, $data['reminders']);
        }
        $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
        lifecycle::refresh_planned_status($round);
        self::sync_policy($contribution, $round, $before);
        if ($locked) {
            if ((string)$round->qualitymode !== (string)$before->qualitymode) {
                // The mode of an open round changed: the stored statuses follow the stored reasons (#16).
                \mod_contribution\local\participation\quality::restatus($round);
            }
            // Dates extended or dependencies changed: the raters' statuses follow (Section 9.1).
            \mod_contribution\local\participation\status::refresh($round);
            if ((int)$round->enabled !== (int)$before->enabled) {
                // The rounds that depend on this one follow its "enabled" (#18).
                \mod_contribution\local\participation\dependencies::refresh_dependants($round);
            }
        }
        $transaction->allow_commit();

        round_updated::create_from_round($round, self::get_context($contribution))->trigger();
        // Enabling, disabling or completing a round changes what "submit every round" asks.
        \mod_contribution\local\completion_rules::queue($contribution);
        // Its dates in the calendar (Section 15.3).
        \mod_contribution\local\calendar::refresh($contribution);
        if (
            in_array((string)$before->status, \mod_contribution\local\calculation\engine::FINISHED, true)
                || ($locked && (int)$round->enabled !== (int)$before->enabled)
        ) {
            // A finished round's settings take part in the results: they are worked out again (#3, M5.1-02).
            \mod_contribution\task\calculate_activity::queue((int)$contribution->id);
        }
        return $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
    }


    /**
     * Replaces a round's rules and sets its rules mode: preset when the rows are exactly its preset's.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param rule[] $rules The rules, in order.
     * @return void
     */
    public static function save_rules(stdClass $contribution, stdClass $round, array $rules): void {
        global $DB;
        $DB->delete_records('contribution_rule', ['roundid' => $round->id]);
        foreach (array_values($rules) as $i => $rule) {
            $rule->sortorder = $i;
            $rule->id = $DB->insert_record('contribution_rule', $rule->to_record((int)$round->id));
        }
        $mode = presets::matches((string)$round->preset, $rules, (int)$contribution->course)
            ? presets::MODE_PRESET : presets::MODE_CUSTOM;
        $DB->set_field('contribution_round', 'rulesmode', $mode, ['id' => $round->id]);
        $round->rulesmode = $mode;
    }

    /**
     * Applies a rule preset to a round that has not opened: the round takes the preset and its rows
     * replace the rules (Section 7.3; the form's "Fill the rules from the preset" does the same
     * before saving).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param string $preset A preset the round's type may use.
     * @return stdClass The round.
     * @throws refused When the round has opened or the preset is not offered for its type.
     */
    public static function apply_preset(stdClass $contribution, stdClass $round, string $preset): stdClass {
        if (lifecycle::is_locked($round)) {
            throw new refused('err_roundlocked');
        }
        $type = self::get_type($round->roundtype);
        if (!isset(presets::for_type($type->get_type(), $type->get_allowed_presets())[$preset])) {
            throw new refused('err_presetnotallowed', s($preset));
        }
        return self::update_round($contribution, $round, [
            'preset' => $preset,
            'rules' => presets::rules_for($preset, (int)$contribution->course),
        ]);
    }

    /**
     * Saves a round's criteria by id: listed ones are updated or added, the others deleted.
     *
     * @param stdClass $round The round.
     * @param array $criteria Items {id (0 or missing for a new one), name, description, weight}, in order.
     * @return void
     */
    public static function save_criteria(stdClass $round, array $criteria): void {
        global $DB;
        $existing = $DB->get_records('contribution_criteria', ['roundid' => $round->id]);
        $kept = [];
        $position = 0;
        foreach ($criteria as $item) {
            $item = (object)$item;
            $name = trim((string)($item->name ?? ''));
            if ($name === '') {
                continue;
            }
            $record = (object)[
                'roundid' => $round->id,
                'name' => $name,
                'description' => (string)($item->description ?? ''),
                'weight' => (float)($item->weight ?? 1),
                'sortorder' => $position++,
            ];
            $id = (int)($item->id ?? 0);
            if ($id && isset($existing[$id])) {
                $record->id = $id;
                $DB->update_record('contribution_criteria', $record);
                $kept[$id] = true;
            } else {
                $DB->insert_record('contribution_criteria', $record);
            }
        }
        foreach (array_keys($existing) as $id) {
            if (!isset($kept[$id])) {
                self::delete_criterion((int)$id);
            }
        }
    }

    /**
     * Deletes one criterion and what hangs off it (the one delete path for criteria).
     *
     * @param int $criterionid The criterion.
     * @return void
     */
    public static function delete_criterion(int $criterionid): void {
        global $DB;
        $DB->delete_records('contribution_rating', ['criterionid' => $criterionid]);
        // Its outcome tags go with it (docs/ARCHITECTURE-curriculumstore.md, point 1).
        \mod_contribution\local\curriculum\tags::delete(0, $criterionid);
        $DB->delete_records('contribution_criteria', ['id' => $criterionid]);
    }

    /**
     * Saves what a round does to people who missed or were late in earlier rounds (Section 6.4).
     * Only earlier rounds count; "allow normally" for both is the default and is not stored.
     *
     * @param stdClass $round The dependent round.
     * @param array $deps dependsonid => {onmissed, extrapenalty, onlate, latepenalty}
     * @return void
     */
    public static function save_dependencies(stdClass $round, array $deps): void {
        global $DB;
        $earlier = self::earlier_rounds($round);
        $existing = $DB->get_records('contribution_round_dep', ['roundid' => $round->id], '', 'dependsonid, id');
        foreach ($deps as $dependsonid => $dep) {
            $dep = (object)$dep;
            $dependsonid = (int)$dependsonid;
            $onmissed = in_array($dep->onmissed ?? '', round_settings::DEP_ONMISSED, true) ? $dep->onmissed : 'allow';
            $onlate = in_array($dep->onlate ?? '', round_settings::DEP_ONLATE, true) ? $dep->onlate : 'allow';
            $record = (object)[
                'roundid' => $round->id,
                'dependsonid' => $dependsonid,
                'onmissed' => $onmissed,
                'extrapenalty' => $onmissed === 'allowpenalty' ? max(0, min(100, (float)($dep->extrapenalty ?? 0))) : 0,
                'onlate' => $onlate,
                'latepenalty' => $onlate === 'allowpenalty' ? max(0, min(100, (float)($dep->latepenalty ?? 0))) : 0,
            ];
            $isdefault = $onmissed === 'allow' && $onlate === 'allow';
            if (!isset($earlier[$dependsonid]) || $isdefault) {
                if (isset($existing[$dependsonid])) {
                    $DB->delete_records('contribution_round_dep', ['id' => $existing[$dependsonid]->id]);
                }
                continue;
            }
            if (isset($existing[$dependsonid])) {
                $record->id = $existing[$dependsonid]->id;
                $DB->update_record('contribution_round_dep', $record);
            } else {
                $DB->insert_record('contribution_round_dep', $record);
            }
        }
    }

    /**
     * Saves a round's reminders: listed ones are updated or added, unsent ones not listed are deleted.
     *
     * @param stdClass $round The round.
     * @param array $reminders Items {id (optional), relativeto, offsetsecs, audience}.
     * @return void
     */
    public static function save_reminders(stdClass $round, array $reminders): void {
        global $DB;
        $existing = $DB->get_records('contribution_reminder', ['roundid' => $round->id]);
        $kept = [];
        foreach ($reminders as $item) {
            $item = (object)$item;
            $record = (object)[
                'roundid' => $round->id,
                'relativeto' => in_array($item->relativeto ?? '', round_settings::REMINDER_RELATIVETO, true)
                    ? $item->relativeto : 'due',
                'offsetsecs' => (int)($item->offsetsecs ?? 0),
                'audience' => in_array($item->audience ?? '', round_settings::REMINDER_AUDIENCES, true)
                    ? $item->audience : 'pending',
            ];
            $id = (int)($item->id ?? 0);
            if ($id && isset($existing[$id])) {
                $record->id = $id;
                $DB->update_record('contribution_reminder', $record);
                $kept[$id] = true;
            } else {
                $DB->insert_record('contribution_reminder', $record);
            }
        }
        foreach ($existing as $id => $reminder) {
            if (!isset($kept[$id]) && empty($reminder->sent)) {
                $DB->delete_records('contribution_reminder', ['id' => $id]);
            }
        }
    }

    /**
     * The rounds before a round in the activity's order.
     *
     * @param stdClass $round The round.
     * @return stdClass[] id => round
     */
    public static function earlier_rounds(stdClass $round): array {
        $out = [];
        foreach (self::get_rounds((int)$round->contributionid) as $id => $other) {
            if ((int)$id === (int)$round->id) {
                break;
            }
            $out[$id] = $other;
        }
        return $out;
    }

    /**
     * Deletes a round and everything that hangs off it (the one delete path for rounds).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused,
     *     since deleting a round removes every team's pairs (review pass 2, W1).
     * @return void
     * @throws \mod_contribution\local\refused err_delete_adjudicated when results of the round are adjudicated.
     */
    public static function delete_round(stdClass $contribution, stdClass $round, ?array $allowed = null): void {
        global $DB;
        \mod_contribution\local\group_access::require_whole($allowed);
        if (\mod_contribution\local\review\adjudication::round_has_adjudicated($round)) {
            // Adjudicated results are frozen (D31): the ratings behind them stay.
            throw new \mod_contribution\local\refused('err_delete_adjudicated');
        }

        $context = self::get_context($contribution);
        $transaction = $DB->start_delegated_transaction();
        $params = ['roundid' => $round->id];
        $DB->delete_records_select(
            'contribution_rating',
            'submissionid IN (SELECT id FROM {contribution_submission} WHERE roundid = :roundid)',
            $params
        );
        // The evidence answers, the nominations and the questions (SPEC 23.3, 23.4).
        evidence::delete_for_submissions('roundid = :roundid', $params);
        evidence::delete_questions((int)$round->id);
        foreach ($DB->get_fieldset_select('contribution_criteria', 'id', 'roundid = :roundid', $params) as $criterionid) {
            self::delete_criterion((int)$criterionid);
        }
        foreach (
            ['contribution_submission', 'contribution_allocation', 'contribution_snapshot', 'contribution_rule',
                'contribution_reminder', 'contribution_flag', 'contribution_preview', 'contribution_preview_team',
                'contribution_moderation'] as $table
        ) {
            $DB->delete_records($table, $params);
        }
        \mod_contribution\local\curriculum\tags::delete((int)$round->id);
        // Extensions and excusals, with the files of their requests (M5), and the round's overrides (SPEC 22.8).
        \mod_contribution\local\participation\excusals::delete_for_rounds($context, [(int)$round->id]);
        \mod_contribution\local\participation\date_overrides::delete_for_rounds([(int)$round->id]);
        $both = ['a' => $round->id, 'b' => $round->id];
        $DB->delete_records_select('contribution_round_dep', 'roundid = :a OR dependsonid = :b', $both);
        foreach (
            ['contribution_result', 'contribution_override', 'contribution_appeal', 'contribution_ack',
                'contribution_statement'] as $table
        ) {
            $DB->delete_records($table, ['contributionid' => $contribution->id, 'roundid' => $round->id]);
        }
        $DB->execute(
            "UPDATE {contribution_round} SET opentrigger = 'date', opentriggerref = 0
              WHERE contributionid = :contributionid AND opentrigger = 'afterround' AND opentriggerref = :roundid",
            ['contributionid' => $contribution->id, 'roundid' => $round->id]
        );
        $DB->delete_records('contribution_round', ['id' => $round->id]);
        self::resequence((int)$contribution->id);
        // The clusters of the flags left, without the round's (G2-22).
        \mod_contribution\local\integrity\clusters::rebuild($contribution);
        $transaction->allow_commit();

        round_deleted::create_from_round($round, $context)->trigger();
        if (in_array($round->status, \mod_contribution\local\calculation\engine::FINISHED, true)) {
            // A finished round's results took part in the activity's results: work them out again.
            \mod_contribution\task\calculate_activity::queue((int)$contribution->id);
        }
        \mod_contribution\local\completion_rules::queue($contribution);
        // Its events leave the calendar (Section 15.3).
        \mod_contribution\local\calendar::refresh($contribution);
    }

    /**
     * Copies a round, as a new draft at the end of the list: settings, criteria, rules, reminders and
     * its dependencies on earlier rounds. Snapshot, allocation and ratings are not copied.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round to copy.
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused
     *     (DECISIONS M5.1-04, audit item #33).
     * @return stdClass The copy.
     */
    public static function duplicate_round(stdClass $contribution, stdClass $round, ?array $allowed = null): stdClass {
        global $DB;

        \mod_contribution\local\group_access::require_whole($allowed);
        $data = (array)$round;
        foreach (self::SYSTEM_FIELDS as $field) {
            unset($data[$field]);
        }
        unset($data['sortorder']);
        $data['name'] = get_string('copyof', 'mod_contribution', $round->name);
        $type = self::get_type($round->roundtype);
        $data['varname'] = self::suggest_varname((int)$contribution->id, $type);
        $data['rules'] = self::get_rules((int)$round->id);
        foreach ($data['rules'] as $rule) {
            $rule->id = 0;
        }
        $data['criteria'] = array_map(
            fn($c) => ['name' => $c->name, 'description' => $c->description, 'weight' => $c->weight],
            array_values($DB->get_records('contribution_criteria', ['roundid' => $round->id], 'sortorder, id'))
        );
        $data['reminders'] = array_map(
            fn($r) => ['relativeto' => $r->relativeto, 'offsetsecs' => $r->offsetsecs, 'audience' => $r->audience],
            array_values($DB->get_records('contribution_reminder', ['roundid' => $round->id], 'id'))
        );
        // The evidence questions come along (SPEC 23.3), as new rows.
        $data['questions'] = array_map(
            fn($q) => ['text' => $q->text, 'anchors' => $q->anchors, 'weight' => $q->weight],
            array_values(evidence::questions((int)$round->id))
        );
        $deps = [];
        foreach ($DB->get_records('contribution_round_dep', ['roundid' => $round->id]) as $dep) {
            $deps[(int)$dep->dependsonid] = $dep;
        }
        $copy = self::create_round($contribution, $round->roundtype, $data, false);
        if ($deps) {
            self::save_dependencies($copy, $deps);
        }
        // The outcome tags are settings: they come along, criterion by criterion (M4.1).
        \mod_contribution\local\curriculum\tags::copy_round((int)$round->id, $copy);
        return $copy;
    }

    /**
     * Puts the rounds of an activity in a new order. Dependencies of rounds not yet opened that would point at a
     * later round are removed, since only earlier rounds can be depended on (Section 6.4). A new order is refused
     * when it would leave a dependency of a round that has opened pointing at a later round, or change the order of
     * rounds that have opened among themselves: an opened round's rules, statuses and results rest on its place
     * (audit item #15). The check is here, so the page, the drag handle's web service and the command line all
     * apply it.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $roundids Every round of the activity, in the new order.
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused
     *     (DECISIONS M5.1-04, audit item #33).
     * @return int The number of dependencies removed.
     * @throws refused When the list is not exactly the activity's rounds (err_reorder), when it moves opened rounds
     *     (err_reorder_locked, naming them), or for a limited caller (err_groupslimited).
     */
    public static function reorder(stdClass $contribution, array $roundids, ?array $allowed = null): int {
        global $DB;
        \mod_contribution\local\group_access::require_whole($allowed);
        $roundids = array_values(array_map('intval', $roundids));
        $rounds = self::get_rounds((int)$contribution->id);
        $current = array_map('intval', array_keys($rounds));
        $sorted = $roundids;
        sort($sorted);
        $check = $current;
        sort($check);
        if ($sorted !== $check) {
            throw new refused('err_reorder');
        }
        $position = array_flip($roundids);
        $deps = $DB->get_records_list('contribution_round_dep', 'roundid', $roundids);
        $gone = [];
        $names = [];
        foreach ($deps as $dep) {
            if (!isset($position[(int)$dep->dependsonid]) || $position[(int)$dep->dependsonid] >= $position[(int)$dep->roundid]) {
                $gone[] = $dep;
                $dependant = $rounds[(int)$dep->roundid] ?? null;
                if ($dependant && lifecycle::is_locked($dependant)) {
                    $names[(int)$dependant->id] = format_string($dependant->name);
                }
            }
        }
        // Opened rounds keep their order among themselves.
        $opened = array_values(array_filter($current, fn($id) => lifecycle::is_locked($rounds[$id])));
        $openednew = array_values(array_filter($roundids, fn($id) => lifecycle::is_locked($rounds[$id])));
        if ($opened !== $openednew) {
            foreach ($opened as $index => $id) {
                if (($openednew[$index] ?? 0) !== $id) {
                    $names[$id] = format_string($rounds[$id]->name);
                }
            }
        }
        if ($names) {
            throw new refused('err_reorder_locked', implode(', ', $names));
        }
        $transaction = $DB->start_delegated_transaction();
        foreach ($roundids as $order => $roundid) {
            $DB->set_field('contribution_round', 'sortorder', $order, ['id' => $roundid]);
        }
        foreach ($gone as $dep) {
            $DB->delete_records('contribution_round_dep', ['id' => $dep->id]);
        }
        $transaction->allow_commit();
        return count($gone);
    }

    /**
     * Moves one round up or down by one place.
     *
     * @param stdClass $contribution The activity.
     * @param int $roundid The round.
     * @param int $direction -1 (up) or 1 (down).
     * @param int[]|null $allowed The caller's groups when limited to them, or null (refused, as reorder()).
     * @return int The number of dependencies removed.
     */
    public static function move_round(stdClass $contribution, int $roundid, int $direction, ?array $allowed = null): int {
        // Refused for a limited caller even when there is nowhere to move (DECISIONS M5.1-04).
        \mod_contribution\local\group_access::require_whole($allowed);
        $ids = array_map('intval', array_keys(self::get_rounds((int)$contribution->id)));
        $index = array_search($roundid, $ids, true);
        $target = $index === false ? false : $index + ($direction < 0 ? -1 : 1);
        if ($target === false || $target < 0 || $target >= count($ids)) {
            return 0;
        }
        [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
        return self::reorder($contribution, $ids, $allowed);
    }

    /**
     * Numbers the rounds 0, 1, 2 ... in their current order.
     *
     * @param int $contributionid The activity.
     * @return void
     */
    protected static function resequence(int $contributionid): void {
        global $DB;
        $position = 0;
        foreach (self::get_rounds($contributionid) as $round) {
            if ((int)$round->sortorder !== $position) {
                $DB->set_field('contribution_round', 'sortorder', $position, ['id' => $round->id]);
            }
            $position++;
        }
    }

    /**
     * Copies the activity's participation policy into its rounds that have not closed yet (Section 5.1:
     * choosing a policy fills in every round's participation fields). Custom changes nothing.
     *
     * @param stdClass $contribution The activity.
     * @return int The number of rounds changed.
     */
    public static function apply_policy(stdClass $contribution): int {
        global $DB;
        if (!isset(policy::PRESETS[$contribution->policypreset])) {
            return 0;
        }
        $values = policy::values($contribution->policypreset);
        $changed = 0;
        $context = self::get_context($contribution);
        foreach (self::get_rounds((int)$contribution->id) as $round) {
            if (!in_array($round->status, [lifecycle::DRAFT, lifecycle::SCHEDULED, lifecycle::OPEN], true)) {
                continue;
            }
            if (!policy::matches($round, $values)) {
                $DB->update_record('contribution_round', (object)(['id' => $round->id, 'timemodified' => time()] + $values));
                $round = $DB->get_record('contribution_round', ['id' => $round->id], '*', MUST_EXIST);
                if (lifecycle::is_locked($round)) {
                    // An open round's raters follow its new quality mode and dates (Section 9.1).
                    \mod_contribution\local\participation\quality::restatus($round);
                    \mod_contribution\local\participation\status::refresh($round);
                }
                round_updated::create_from_round($round, $context)->trigger();
                $changed++;
            }
        }
        if ($changed) {
            // The rounds' gates and penalties changed what completion asks (audit item #46).
            \mod_contribution\local\completion_rules::queue($contribution);
        }
        return $changed;
    }

    /**
     * Makes the activity's policy Custom when a teacher's change to a round's participation fields leaves them
     * different from the activity's policy. Only such a change does: a site administrator's later change to a
     * preset's values never relabels an activity (DECISIONS M5.1-08, audit item #46).
     *
     * @param stdClass $contribution The activity; its policypreset is updated in place too.
     * @param stdClass $round The round as saved.
     * @param stdClass|null $before The round before the change, or null for a new round.
     * @return void
     */
    public static function sync_policy(stdClass $contribution, stdClass $round, ?stdClass $before = null): void {
        global $DB;
        if (!isset(policy::PRESETS[$contribution->policypreset])) {
            return;
        }
        if ($before !== null && policy::matches($round, round_settings::policy_fields_of($before))) {
            // No participation field changed.
            return;
        }
        if (!policy::matches($round, round_settings::activity_policy_values($contribution, (int)$round->id))) {
            $DB->set_field('contribution', 'policypreset', policy::CUSTOM, ['id' => $contribution->id]);
            $contribution->policypreset = policy::CUSTOM;
        }
    }
}
