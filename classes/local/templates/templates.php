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

use context_course;
use context_system;
use mod_contribution\event\template_saved;
use mod_contribution\local\activity_settings;
use mod_contribution\local\refused;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\rules\rule;
use stdClass;

/**
 * The templates of an activity's setup: saving an activity as a template of its course or of the site, the templates a
 * course offers, renaming, deleting, sharing a course's template with the site, export to and import from a.json file,
 * and applying a template: its settings fill the activity form and its rounds are made in the activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class templates {
    /** @var string A template of one course. */
    const COURSE = 'course';
    /** @var string A template of the site, offered in every course. */
    const SITE = 'site';
    /** @var string[] The levels, in the order the pages show them. */
    const LEVELS = [self::COURSE, self::SITE];

    /** @var int The longest name. */
    const NAME_MAX = 255;

    /**
     * One template.
     *
     * @param int $id The template.
     * @return stdClass
     * @throws refused err_template_missing
     */
    public static function get(int $id): stdClass {
        global $DB;
        $template = $DB->get_record('contribution_template', ['id' => $id]);
        if (!$template) {
            throw new refused('err_template_missing');
        }
        return $template;
    }

    /**
     * One template a course offers (its own, or the site's), or null.
     *
     * @param int $id The template.
     * @param int $courseid The course.
     * @return stdClass|null
     */
    public static function get_if_offered(int $id, int $courseid): ?stdClass {
        global $DB;
        $template = $DB->get_record('contribution_template', ['id' => $id]);
        return $template && self::offered_in($template, $courseid) ? $template : null;
    }

    /**
     * The level of a template: the site's (system context) or a course's.
     *
     * @param stdClass $template The template.
     * @return string COURSE or SITE.
     */
    public static function level(stdClass $template): string {
        return (int)$template->contextid === (int)context_system::instance()->id ? self::SITE : self::COURSE;
    }

    /**
     * The context a level of templates lives in for a course.
     *
     * @param string $level COURSE or SITE.
     * @param int $courseid The course.
     * @return \context
     */
    public static function context_of(string $level, int $courseid): \context {
        return $level === self::SITE ? context_system::instance() : context_course::instance($courseid);
    }

    /**
     * The templates a course offers: its own, then the site's, each by name.
     *
     * @param int $courseid The course.
     * @return stdClass[] id => template
     */
    public static function for_course(int $courseid): array {
        global $DB;
        $course = context_course::instance($courseid)->id;
        $site = context_system::instance()->id;
        $rows = $DB->get_records_select(
            'contribution_template',
            'contextid = :course OR contextid = :site',
            ['course' => $course, 'site' => $site],
            'name ASC, id ASC'
        );
        $own = array_filter($rows, fn($row) => (int)$row->contextid === (int)$course);
        $shared = array_filter($rows, fn($row) => (int)$row->contextid !== (int)$course);
        return $own + $shared;
    }

    /**
     * The templates a course offers in two parts: the recommended set-ups the plugin ships, in their order, and the
     * others.
     *
     * @param int $courseid The course.
     * @return array [stdClass[], stdClass[]]
     */
    public static function by_kind(int $courseid): array {
        $all = self::for_course($courseid);
        $setups = [];
        foreach (array_keys(shipped::SETUPS) as $key) {
            $setups += array_filter($all, fn($row) => $row->shipkey === $key && self::level($row) === self::SITE);
        }
        return [$setups, array_diff_key($all, $setups)];
    }

    /**
     * Whether a course offers a template: one of its own, or the site's.
     *
     * @param stdClass $template The template.
     * @param int $courseid The course.
     * @return bool
     */
    public static function offered_in(stdClass $template, int $courseid): bool {
        return self::level($template) === self::SITE
            || (int)$template->contextid === (int)context_course::instance($courseid)->id;
    }

    /**
     * Whether someone may save, rename, delete or import templates of a level in a course.
     *
     * @param string $level COURSE or SITE.
     * @param int $courseid The course.
     * @param int $userid The person.
     * @return bool
     */
    public static function can_manage_level(string $level, int $courseid, int $userid): bool {
        if ($level === self::SITE) {
            return has_capability('mod/contribution:managesitetemplates', context_system::instance(), $userid);
        }
        return has_capability('mod/contribution:managetemplates', context_course::instance($courseid), $userid);
    }

    /**
     * Whether someone may rename, delete or export one template of a course's list.
     *
     * @param stdClass $template The template.
     * @param int $courseid The course whose page shows it.
     * @param int $userid The person.
     * @return bool
     */
    public static function can_manage(stdClass $template, int $courseid, int $userid): bool {
        return self::offered_in($template, $courseid) && self::can_manage_level(self::level($template), $courseid, $userid);
    }

    /**
     * The levels someone may save templates at in a course.
     *
     * @param int $courseid The course.
     * @param int $userid The person.
     * @return string[]
     */
    public static function levels_for(int $courseid, int $userid): array {
        return array_values(array_filter(self::LEVELS, fn($level) => self::can_manage_level($level, $courseid, $userid)));
    }

    /**
     * Checks a template's name.
     *
     * @param string $name The name.
     * @return string The name, trimmed.
     * @throws refused err_template_name
     */
    protected static function clean_name(string $name): string {
        $name = trim(clean_param($name, PARAM_TEXT));
        if ($name === '' || \core_text::strlen($name) > self::NAME_MAX) {
            throw new refused('err_template_name', self::NAME_MAX);
        }
        return $name;
    }

    /**
     * Saves an activity's setup as a template ("Save as template").
     *
     * @param stdClass $contribution The activity.
     * @param string $level COURSE or SITE.
     * @param string $name The template's name.
     * @param string $description What it is for (plain text).
     * @param bool $withname Keep the activity's name and description in the template.
     * @param int $userid Who saves it.
     * @return stdClass The template.
     * @throws refused err_template_level (not allowed at the level), err_template_name.
     */
    public static function save_from_activity(
        stdClass $contribution,
        string $level,
        string $name,
        string $description,
        bool $withname,
        int $userid
    ): stdClass {
        $courseid = (int)$contribution->course;
        if (!in_array($level, self::LEVELS, true) || !self::can_manage_level($level, $courseid, $userid)) {
            throw new refused('err_template_level');
        }
        $data = template_schema::build($contribution, $withname);
        return self::insert(self::context_of($level, $courseid), $name, $description, $data, $userid, (int)$contribution->id);
    }

    /**
     * Stores a template.
     *
     * @param \context $context Its context.
     * @param string $name Its name.
     * @param string $description Its description.
     * @param array $data Its data, valid.
     * @param int $userid Who stores it (0 for a shipped one).
     * @param int $contributionid The activity it was saved from, or 0.
     * @param string|null $shipkey The key of a shipped template.
     * @return stdClass
     */
    protected static function insert(
        \context $context,
        string $name,
        string $description,
        array $data,
        int $userid,
        int $contributionid = 0,
        ?string $shipkey = null
    ): stdClass {
        global $DB;
        $now = time();
        $data['schema'] = template_schema::SCHEMA;
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > template_schema::MAX_BYTES) {
            throw new refused('err_template_toolarge', display_size(template_schema::MAX_BYTES));
        }
        $template = (object)[
            'contextid' => $context->id,
            'name' => self::clean_name($name),
            'description' => trim(clean_param($description, PARAM_TEXT)),
            'data' => $json,
            'shipkey' => $shipkey,
            'createdby' => $userid,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $template->id = $DB->insert_record('contribution_template', $template);
        if ($shipkey === null) {
            template_saved::create_from_template($template, $context, $contributionid)->trigger();
        }
        return $template;
    }

    /**
     * Renames a template and changes its description.
     *
     * @param stdClass $template The template.
     * @param int $courseid The course whose page shows it.
     * @param string $name The new name.
     * @param string $description The new description.
     * @param int $userid Who renames it.
     * @return stdClass The template.
     * @throws refused err_template_level, err_template_name.
     */
    public static function rename(stdClass $template, int $courseid, string $name, string $description, int $userid): stdClass {
        global $DB;
        if (!self::can_manage($template, $courseid, $userid)) {
            throw new refused('err_template_level');
        }
        $template->name = self::clean_name($name);
        $template->description = trim(clean_param($description, PARAM_TEXT));
        $template->timemodified = time();
        $DB->update_record('contribution_template', (object)['id' => $template->id, 'name' => $template->name,
            'description' => $template->description, 'timemodified' => $template->timemodified]);
        return $template;
    }

    /**
     * Deletes a template.
     *
     * @param stdClass $template The template.
     * @param int $courseid The course whose page shows it.
     * @param int $userid Who deletes it.
     * @return void
     * @throws refused err_template_level
     */
    public static function delete(stdClass $template, int $courseid, int $userid): void {
        global $DB;
        if (!self::can_manage($template, $courseid, $userid)) {
            throw new refused('err_template_level');
        }
        $DB->delete_records('contribution_template', ['id' => $template->id]);
    }

    /**
     * Shares a course's template with the site: a copy becomes a site template, offered in every course; the course's
     * own stays.
     *
     * @param stdClass $template A course template.
     * @param int $courseid The course whose page shows it.
     * @param int $userid Who shares it (mod/contribution:managesitetemplates).
     * @return stdClass The site template.
     * @throws refused err_template_level, err_template_shared (already a site template).
     */
    public static function share(stdClass $template, int $courseid, int $userid): stdClass {
        if (self::level($template) === self::SITE) {
            throw new refused('err_template_shared');
        }
        if (!self::offered_in($template, $courseid) || !self::can_manage_level(self::SITE, $courseid, $userid)) {
            throw new refused('err_template_level');
        }
        return self::insert(
            context_system::instance(),
            $template->name,
            (string)$template->description,
            self::data($template),
            $userid
        );
    }

    /**
     * A template's data.
     *
     * @param stdClass $template The template.
     * @return array
     */
    public static function data(stdClass $template): array {
        $data = json_decode((string)$template->data, true);
        return is_array($data) ? $data : ['schema' => template_schema::SCHEMA, 'activity' => [], 'rounds' => []];
    }

    /**
     * A template as the.json file other sites import: its name, description and data.
     *
     * @param stdClass $template The template.
     * @return string
     */
    public static function export(stdClass $template): string {
        $data = self::data($template);
        $out = ['schema' => template_schema::SCHEMA, 'plugin' => 'mod_contribution', 'name' => (string)$template->name,
            'description' => (string)$template->description, 'activity' => $data['activity'] ?? [],
            'rounds' => $data['rounds'] ?? []];
        return json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The file name of a template's export.
     *
     * @param stdClass $template The template.
     * @return string
     */
    public static function export_filename(stdClass $template): string {
        $base = clean_filename(str_replace(' ', '_', \core_text::strtolower((string)$template->name)));
        return ($base !== '' ? $base : 'template') . '.json';
    }

    /**
     * Imports a template from a.json file: checked against the schema, with every ranking method and calculator it
     * names installed on this site.
     *
     * @param string $level COURSE or SITE.
     * @param int $courseid The course whose page imports it.
     * @param string $json The file's text.
     * @param int $userid Who imports it.
     * @param string $name A name for it; empty to keep the file's.
     * @return stdClass The template.
     * @throws refused err_template_level and template_schema:decode()'s refusals.
     */
    public static function import(string $level, int $courseid, string $json, int $userid, string $name = ''): stdClass {
        if (!in_array($level, self::LEVELS, true) || !self::can_manage_level($level, $courseid, $userid)) {
            throw new refused('err_template_level');
        }
        $data = template_schema::decode($json);
        $name = trim($name) !== '' ? $name : (string)($data['name'] ?? '');
        $description = (string)($data['description'] ?? '');
        $clean = ['schema' => template_schema::SCHEMA, 'activity' => $data['activity'] ?? [], 'rounds' => $data['rounds'] ?? []];
        return self::insert(self::context_of($level, $courseid), $name, $description, $clean, $userid);
    }

    /**
     * The values a template gives the activity form ("Applying a template fills the form"): its activity settings, the
     * team grouping and the lead role found by name in the course (left as they are when not found), and the name and
     * description when the template keeps them.
     *
     * @param stdClass $template The template.
     * @param int $courseid The course of the form.
     * @return array field => value
     */
    public static function form_values(stdClass $template, int $courseid): array {
        $activity = self::data($template)['activity'] ?? [];
        $out = array_intersect_key($activity, array_flip(template_schema::ACTIVITY_FIELDS));
        if (!empty($activity['teamgrouping'])) {
            $id = self::find('grouping', (string)$activity['teamgrouping'], $courseid);
            if ($id) {
                $out['teamgrouping'] = $id;
            }
        }
        if (!empty($activity['leadrole'])) {
            $id = self::find('role', (string)$activity['leadrole'], $courseid);
            if ($id) {
                $out['leadroleid'] = $id;
            } else {
                $out['leadsource'] = activity_settings::LEADS_MANUAL;
            }
        }
        foreach (['name', 'intro', 'introformat'] as $field) {
            if (isset($activity[$field])) {
                $out[$field] = $activity[$field];
            }
        }
        if (isset($out['calcconfig'])) {
            // The calculator's form fields come from its stored settings.
            $type = (string)($out['calculator'] ?? activity_settings::CALCULATOR_DEFAULT);
            if (\mod_contribution\calc\registry::exists($type)) {
                $calculator = \mod_contribution\calc\registry::get($type);
                $out += $calculator->config_to_formdata($calculator->decode((string)$out['calcconfig']));
            }
        }
        return $out;
    }

    /**
     * The id of a group, grouping (by name, in the course) or role (by short name).
     *
     * @param string $kind group, grouping or role.
     * @param string $name The name.
     * @param int $courseid The course.
     * @return int 0 when none has the name.
     */
    public static function find(string $kind, string $name, int $courseid): int {
        global $DB;
        if ($name === '') {
            return 0;
        }
        $id = match ($kind) {
            'group' => $DB->get_field('groups', 'id', ['courseid' => $courseid, 'name' => $name], IGNORE_MULTIPLE),
            'grouping' => $DB->get_field('groupings', 'id', ['courseid' => $courseid, 'name' => $name], IGNORE_MULTIPLE),
            default => $DB->get_field('role', 'id', ['shortname' => $name]),
        };
        return (int)$id;
    }

    /**
     * Why a round of a template cannot be made: it would hide its raters from the teachers while its results tell.
     *
     * @param stdClass $template The template.
     * @return string|null
     */
    public static function hiding_error(stdClass $template): ?string {
        $activity = (object)['id' => 0, 'policypreset' => ''];
        foreach (self::data($template)['rounds'] ?? [] as $item) {
            $type = round_manager::get_type((string)$item['type']);
            $values = array_intersect_key($item, array_flip(template_schema::ROUND_FIELDS));
            $settings = \mod_contribution\local\round\round_settings::class;
            $error = $settings::hiding_errors($type, $values + (array)$settings::defaults($activity, $type));
            if ($error) {
                return reset($error);
            }
        }
        return null;
    }

    /**
     * Applies a template's activity settings to an activity that has no rounds yet (the setup step of the activity
     * page): every setting of the template except the maximum grade, which the gradebook holds, and the name and
     * description.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $template The template.
     * @return stdClass The activity, updated.
     * @throws refused err_template_hiding when a round of the template could not be made (hiding_error()).
     */
    public static function apply_settings(stdClass $contribution, stdClass $template): stdClass {
        global $DB;
        if ($error = self::hiding_error($template)) {
            throw new refused('err_template_hiding', $error);
        }
        $values = self::form_values($template, (int)$contribution->course);
        unset($values['grade'], $values['name'], $values['intro'], $values['introformat']);
        $record = clone $contribution;
        foreach ($values as $field => $value) {
            $record->$field = $value;
        }
        // A field the site locks keeps the activity's value.
        activity_settings::apply_locks($record, $contribution);
        activity_settings::normalise($record);
        $update = (object)['id' => $contribution->id, 'timemodified' => time()];
        $fields = array_diff(template_schema::ACTIVITY_FIELDS, ['grade']);
        $fields = array_merge($fields, ['teamgrouping', 'leadroleid', 'linkedcmid', 'calcconfig', 'calcformula']);
        foreach ($fields as $field) {
            if (property_exists($record, $field)) {
                $update->$field = $record->$field;
            }
        }
        $DB->update_record('contribution', $update);
        return $DB->get_record('contribution', ['id' => $contribution->id], '*', MUST_EXIST);
    }

    /**
     * Makes a template's rounds in an activity that has none: each round with its type's and the site's defaults for
     * what the template leaves out (its dates too: a template carries none), its criteria, its rules (those of its
     * preset when the template names no rule; groups, groupings and roles found by name, a rule whose name is not found
     * kept but not in use, as after a restore), its dependencies on earlier rounds, its reminders (the default ones
     * when the template names none) and its opening after an earlier round.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $template The template.
     * @return stdClass {rounds: int, rulesoff: int, groupingsmissing: int}
     * @throws refused err_template_hasrounds when the activity has rounds; err_roundinvalid from the round checks.
     */
    public static function apply_rounds(stdClass $contribution, stdClass $template): stdClass {
        global $DB;
        if (round_manager::get_rounds((int)$contribution->id)) {
            throw new refused('err_template_hasrounds');
        }
        $courseid = (int)$contribution->course;
        $out = (object)['rounds' => 0, 'rulesoff' => 0, 'groupingsmissing' => 0];
        $rounds = self::data($template)['rounds'] ?? [];
        $transaction = $DB->start_delegated_transaction();
        $made = [];
        foreach (array_values($rounds) as $i => $item) {
            $type = (string)$item['type'];
            $data = array_intersect_key($item, array_flip(template_schema::ROUND_FIELDS));
            if (!empty($item['grouping'])) {
                $data['groupingid'] = self::find('grouping', (string)$item['grouping'], $courseid);
                if (!$data['groupingid']) {
                    // The round takes its teams from the activity's team grouping instead.
                    $out->groupingsmissing++;
                }
            }
            if (!empty($item['criteria'])) {
                $data['criteria'] = array_map(fn($c) => array_intersect_key(
                    (array)$c,
                    array_flip(template_schema::CRITERION_FIELDS)
                ), $item['criteria']);
            }
            if (array_key_exists('questions', $item)) {
                // The evidence questions; a template made before 1.0.3 has none, and the round takes the site's.
                $data['questions'] = array_map(fn($q) => [
                    'text' => (string)($q['text'] ?? ''),
                    'anchors' => is_string($q['anchors'] ?? null) ? (json_decode($q['anchors'], true) ?: [])
                        : (array)($q['anchors'] ?? []),
                    'weight' => (float)($q['weight'] ?? 1),
                ], $item['questions']);
            }
            $data['reminders'] = array_key_exists('reminders', $item) ? $item['reminders'] : array_map(
                fn($row) => ['relativeto' => $row[0], 'offsetsecs' => $row[1], 'audience' => $row[2]],
                \mod_contribution\local\round\round_settings::DEFAULT_REMINDERS
            );
            $rules = null;
            if (!empty($item['rules'])) {
                $rules = [];
                foreach (array_values($item['rules']) as $j => $row) {
                    $rule = self::rule_from($row, $courseid);
                    $rule->sortorder = $j;
                    if (!$rule->enabled) {
                        $out->rulesoff++;
                    }
                    $rules[] = $rule;
                }
            } else {
                $data['withpresetrules'] = 1;
                unset($data['rulesmode']);
            }

            $round = round_manager::create_round($contribution, $type, $data);
            if ($rules !== null) {
                // The rules are saved apart from the round's check: a rule whose group, grouping or role is not in this
                // course is kept but not in use, so the teacher sees and mends it (as after a restore).
                round_manager::save_rules($contribution, $round, $rules);
            }
            $made[$i] = $round;
            $out->rounds++;
        }
        foreach (array_values($rounds) as $i => $item) {
            $round = $made[$i];
            if (isset($item['opensafter']) && isset($made[(int)$item['opensafter']])) {
                $DB->update_record('contribution_round', (object)['id' => $round->id, 'opentrigger' => 'afterround',
                    'opentriggerref' => $made[(int)$item['opensafter']]->id]);
            }
            $deps = [];
            foreach ((array)($item['dependencies'] ?? []) as $dep) {
                if (isset($made[(int)$dep['after']])) {
                    $deps[(int)$made[(int)$dep['after']]->id] = array_intersect_key(
                        $dep,
                        array_flip(template_schema::DEP_FIELDS)
                    );
                }
            }
            if ($deps) {
                round_manager::save_dependencies($round, $deps);
            }
            lifecycle::refresh_planned_status(round_manager::get_round((int)$contribution->id, (int)$round->id));
        }
        $transaction->allow_commit();
        \mod_contribution\local\calendar::refresh($contribution);
        return $out;
    }

    /**
     * A rule of a template with its named groups, groupings and roles found in the course; a name not found leaves the
     * rule not in use.
     *
     * @param array $row The template's row.
     * @param int $courseid The course.
     * @return rule
     */
    protected static function rule_from(array $row, int $courseid): rule {
        $record = array_intersect_key($row, array_flip(template_schema::RULE_FIELDS));
        $enabled = !isset($row['enabled']) || !empty($row['enabled']);
        foreach (['ratersettype' => 'raterparam', 'rateesettype' => 'rateeparam'] as $typefield => $paramfield) {
            $kind = rule::PARAM_KINDS[(string)($row[$typefield] ?? '')] ?? null;
            if ($kind === null) {
                continue;
            }
            $id = self::find($kind, (string)($row[$paramfield] ?? ''), $courseid);
            $record[$paramfield] = $id ?: null;
            if (!$id) {
                $enabled = false;
            }
        }
        $record['enabled'] = $enabled ? 1 : 0;
        return rule::from_record($record);
    }
}
