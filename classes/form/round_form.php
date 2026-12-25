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

namespace mod_contribution\form;

use context;
use context_module;
use core_form\dynamic_form;
use mod_contribution\local\participation\policy;
use mod_contribution\rank\registry as methods;
use mod_contribution\local\rating\alias_manager;
use mod_contribution\local\rating\anonymity;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_base;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\round_settings;
use mod_contribution\local\rules\presets;
use mod_contribution\local\rules\rule;
use moodle_url;
use stdClass;

/**
 * The round form, shown in a dialogue from the rounds page.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class round_form extends dynamic_form {
    /** @var string[] The sections, in order: section name => method that adds it. */
    const SECTIONS = [
        'basics' => 'add_basics',
        'rules' => 'add_rules',
        'ranking' => 'add_ranking',
        'evidence' => 'add_evidence',
        'feedback' => 'add_feedback',
        'participation' => 'add_participation',
        'dependencies' => 'add_dependencies',
        'reminders' => 'add_reminders',
    ];

    /** @var string[] The late penalty's fields, carried hidden when Moodle's core grade penalties take the late part. */
    const LATE_FIELDS = ['latetype' => PARAM_ALPHA, 'latevalue' => PARAM_FLOAT, 'latecap' => PARAM_FLOAT];

    /** @var string[] Fields of a rule row. */
    const RULE_FIELDS = ['rule_id', 'rule_raterset', 'rule_ratergroup', 'rule_ratergrouping', 'rule_raterrole', 'rule_effect',
        'rule_rateeset', 'rule_rateegroup', 'rule_rateegrouping', 'rule_rateerole', 'rule_scope', 'rule_scopen', 'rule_enabled',
        'rule_remove'];

    /** @var int[] The gates, by name. */
    const GATES = ['feedback' => policy::GATE_FEEDBACK, 'results' => policy::GATE_RESULTS, 'grade' => policy::GATE_GRADE];

    /** @var stdClass|null The activity. */
    protected $contribution = null;
    /** @var \cm_info|stdClass|null The course module. */
    protected $cm = null;
    /** @var stdClass|null The round being edited; null for a new one. */
    protected $round = null;
    /** @var round_base|null The round's type. */
    protected $type = null;

    /**
     * Reads the activity, the round and its type from the form's arguments (cmid, roundid, roundtype).
     *
     * @return void
     */
    protected function load(): void {
        global $DB;
        if ($this->contribution) {
            return;
        }
        $cmid = $this->optional_param('cmid', 0, PARAM_INT);
        [$course, $this->cm] = get_course_and_cm_from_cmid($cmid, 'contribution');
        $this->contribution = $DB->get_record('contribution', ['id' => $this->cm->instance], '*', MUST_EXIST);
        $roundid = $this->optional_param('roundid', 0, PARAM_INT);
        if ($roundid) {
            $this->round = round_manager::get_round((int)$this->contribution->id, $roundid);
            $this->type = round_manager::get_type($this->round->roundtype);
        } else {
            $this->type = round_manager::get_type($this->optional_param('roundtype', 'inteam', PARAM_PLUGIN));
        }
    }

    /**
     * The activity's context.
     *
     * @return context
     */
    protected function get_context_for_dynamic_submission(): context {
        $this->load();
        return context_module::instance($this->cm->id);
    }

    /**
     * Who may add or edit rounds is local\features' round_add and round_edit: mod/contribution:managerounds, seeing
     * every group.
     *
     * @return void
     */
    protected function check_access_for_dynamic_submission(): void {
        global $USER;
        $context = $this->get_context_for_dynamic_submission();
        require_capability('mod/contribution:managerounds', $context);
        $feature = $this->round ? 'round_edit' : 'round_add';
        \mod_contribution\local\features::require_feature(
            $feature,
            $this->contribution,
            $this->cm,
            $context,
            (int)$USER->id,
            $this->round
        );
    }

    /**
     * Whether the person editing may change the round's release date: mod/contribution:release and every group;
     * otherwise the date is shown and kept.
     *
     * @return bool
     */
    protected function can_set_release_date(): bool {
        global $USER;
        return \mod_contribution\local\features::can_release(
            $this->cm,
            context_module::instance($this->cm->id),
            (int)$USER->id
        );
    }

    /**
     * The rounds page.
     *
     * @return moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): moodle_url {
        $this->load();
        return new moodle_url('/mod/contribution/view.php', ['id' => $this->cm->id, 'action' => 'rounds']);
    }

    /**
     * Fills the form from the round, or with the defaults for a new one.
     *
     * @return void
     */
    public function set_data_for_dynamic_submission(): void {
        $this->load();
        $this->set_data(self::to_formdata($this->contribution, $this->type, $this->round, (int)$this->cm->id));
    }

    /**
     * Saves the round.
     *
     * @return array {roundid, name}
     */
    public function process_dynamic_submission() {
        global $USER;
        $this->load();
        $data = self::from_formdata($this->get_data(), $this->contribution, $this->round);
        if (!$this->can_set_release_date()) {
            // The release date needs the release capability: it stays as it was.
            $data['timerelease'] = $this->round ? (int)$this->round->timerelease : 0;
        }
        $allowed = \mod_contribution\local\group_access::allowed_groups($this->cm, (int)$USER->id);
        if ($this->round) {
            $round = round_manager::update_round($this->contribution, $this->round, $data, true, $allowed);
        } else {
            $round = round_manager::create_round($this->contribution, $this->type->get_type(), $data, true, $allowed);
        }
        return ['roundid' => (int)$round->id, 'name' => format_string($round->name)];
    }

    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $this->load();
        $mform = $this->_form;
        $mform->addElement('hidden', 'cmid', $this->cm->id);
        $mform->setType('cmid', PARAM_INT);
        $mform->addElement('hidden', 'roundid', $this->round->id ?? 0);
        $mform->setType('roundid', PARAM_INT);
        $mform->addElement('hidden', 'roundtype', $this->type->get_type());
        $mform->setType('roundtype', PARAM_PLUGIN);

        $this->fill_preset_if_asked();
        foreach (self::SECTIONS as $method) {
            $this->$method($mform);
        }
        $this->apply_site_defaults($mform);
    }

    /**
     * Adds a field as a hidden value, so the stored value (or a new round's default) is saved unchanged and nothing is
     * shown: the late penalty's fields while core grade penalties take the late part.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param string $name The element's name.
     * @param string $type Its PARAM_ type.
     * @return void
     */
    protected function carry(\MoodleQuickForm $mform, string $name, string $type): void {
        $mform->addElement('hidden', $name);
        $mform->setType($name, $type);
    }

    /**
     * Whether the round has opened (its rules and opening are then locked).
     *
     * @return bool
     */
    protected function is_locked(): bool {
        return $this->round && lifecycle::is_locked($this->round);
    }

    /**
     * Adds a section header and, for a locked round, the lock notice where it applies.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param string $name The section.
     * @param bool $expanded Whether it starts open.
     * @param bool $locknotice Whether to show the lock notice in it.
     * @return void
     */
    protected function header(\MoodleQuickForm $mform, string $name, bool $expanded, bool $locknotice = false): void {
        global $OUTPUT;
        $mform->addElement('header', 'section_' . $name, get_string('roundsection_' . $name, 'mod_contribution'));
        $mform->setExpanded('section_' . $name, $expanded);
        if ($locknotice && $this->is_locked()) {
            $mform->addElement(
                'static',
                'locknotice_' . $name,
                '',
                $OUTPUT->pix_icon('t/locked', '') . ' ' . get_string('roundlocked_' . $name, 'mod_contribution')
            );
        }
    }

    /**
     * The link to the preview of the stricter count, for who may use it; empty for anyone else.
     *
     * @return string HTML.
     */
    protected function stricter_count_link(): string {
        global $USER;
        $can = \mod_contribution\local\features::can(
            'stricter_count',
            $this->contribution,
            $this->cm,
            context_module::instance($this->cm->id),
            (int)$USER->id,
            $this->round
        );
        return $can ? ' ' . \html_writer::link(new moodle_url('/mod/contribution/results.php', ['id' => $this->cm->id,
            'roundid' => $this->round->id, 'do' => 'strictercount']), get_string('strictercount_use', 'mod_contribution')) : '';
    }

    /**
     * For a round made before release 1.0.5 that has not opened: the newer rules it does not have, and the way to give
     * it all of them at once.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_older_note(\MoodleQuickForm $mform): void {
        global $USER;
        if (
            !$this->round || !\mod_contribution\local\features::can(
                'round_rules',
                $this->contribution,
                $this->cm,
                context_module::instance($this->cm->id),
                (int)$USER->id,
                $this->round
            )
        ) {
            return;
        }
        $url = new moodle_url('/mod/contribution/view.php', ['id' => $this->cm->id, 'action' => 'rounds', 'do' => 'newrules',
            'roundid' => $this->round->id]);
        $mform->addElement('static', 'olderrules', '', \html_writer::div(
            get_string('newrules_note', 'mod_contribution')
                . \html_writer::alist(\mod_contribution\local\round\current_rules::missing($this->round), ['class' => 'mb-1'])
                . \html_writer::link($url, get_string('newrules_use', 'mod_contribution')),
            'alert alert-info'
        ));
    }

    /**
     * Basics: type, name, variable name, grade weight, grouping, dates.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_basics(\MoodleQuickForm $mform): void {
        $this->header($mform, 'basics', true, true);
        if ($this->round && in_array($this->round->status, \mod_contribution\local\calculation\engine::FINISHED, true)) {
            // Saving a finished round works its results out again.
            $mform->addElement('static', 'finishednotice', '', \html_writer::div(
                get_string('roundfinished_notice', 'mod_contribution'),
                'alert alert-info'
            ));
        }
        $this->add_older_note($mform);
        $mform->addElement(
            'static',
            'typename',
            get_string('roundtype', 'mod_contribution'),
            $this->type->get_name() . ' <div class="text-muted small">' . s($this->type->get_description()) . '</div>'
        );
        $mform->addHelpButton('typename', 'roundtype', 'mod_contribution');

        $mform->addElement('text', 'name', get_string('roundname', 'mod_contribution'), ['size' => 40]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $mform->addHelpButton('name', 'roundname', 'mod_contribution');

        $mform->addElement('text', 'varname', get_string('varname', 'mod_contribution'), ['size' => 12]);
        $mform->setType('varname', PARAM_RAW_TRIMMED);
        $mform->addRule('varname', null, 'required', null, 'client');
        $mform->addHelpButton('varname', 'varname', 'mod_contribution');

        $mform->addElement('advcheckbox', 'enabled', get_string('roundenabled', 'mod_contribution'));
        $mform->addHelpButton('enabled', 'roundenabled', 'mod_contribution');

        $mform->addElement('selectyesno', 'countsforgrade', get_string('countsforgrade', 'mod_contribution'));
        $mform->addHelpButton('countsforgrade', 'countsforgrade', 'mod_contribution');

        $mform->addElement('float', 'weight', get_string('roundweight', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('weight', 'roundweight', 'mod_contribution');
        $mform->hideIf('weight', 'countsforgrade', 'eq', 0);
        // The cross-team review mark: whether this round's reviews go into it; "counts for the grade" governs the
        // round's factor only.
        if ($this->type->rates_other_teams()) {
            $mform->addElement('advcheckbox', 'reviewmark', get_string('roundreviewmark', 'mod_contribution'));
            $mform->addHelpButton('reviewmark', 'roundreviewmark', 'mod_contribution');
            $mform->setDefault('reviewmark', 1);
        } else {
            $this->carry($mform, 'reviewmark', PARAM_INT);
        }

        $groupings = [0 => get_string('groupingfromactivity', 'mod_contribution')];
        foreach (groups_get_all_groupings((int)$this->contribution->course) as $grouping) {
            $groupings[$grouping->id] = format_string($grouping->name);
        }
        $mform->addElement('select', 'groupingid', get_string('roundgrouping', 'mod_contribution'), $groupings);
        $mform->addHelpButton('groupingid', 'roundgrouping', 'mod_contribution');

        $triggers = [];
        foreach (round_settings::OPENTRIGGERS as $trigger) {
            $triggers[$trigger] = get_string('opentrigger_' . $trigger, 'mod_contribution');
        }
        $mform->addElement('select', 'opentrigger', get_string('opentrigger', 'mod_contribution'), $triggers);
        $mform->addHelpButton('opentrigger', 'opentrigger', 'mod_contribution');

        $others = [0 => get_string('choosedots')];
        foreach (round_manager::get_rounds((int)$this->contribution->id) as $other) {
            if (!$this->round || (int)$other->id !== (int)$this->round->id) {
                $others[$other->id] = format_string($other->name);
            }
        }
        $mform->addElement('select', 'opentriggerround', get_string('opentriggerround', 'mod_contribution'), $others);
        $mform->addHelpButton('opentriggerround', 'opentriggerround', 'mod_contribution');
        $mform->hideIf('opentriggerround', 'opentrigger', 'neq', 'afterround');

        $cms = [0 => get_string('choosedots')] + round_settings::due_activities((int)$this->contribution->course);
        $mform->addElement('select', 'opentriggercm', get_string('opentriggercm', 'mod_contribution'), $cms);
        $mform->addHelpButton('opentriggercm', 'opentriggercm', 'mod_contribution');
        $mform->hideIf('opentriggercm', 'opentrigger', 'neq', 'aftercmdue');

        $mform->addElement('date_time_selector', 'timeopen', get_string('timeopen', 'mod_contribution'));
        $mform->addHelpButton('timeopen', 'timeopen', 'mod_contribution');
        $mform->hideIf('timeopen', 'opentrigger', 'neq', 'date');
        $mform->addElement('date_time_selector', 'timedue', get_string('timedue', 'mod_contribution'));
        $mform->addHelpButton('timedue', 'timedue', 'mod_contribution');
        $mform->addElement('date_time_selector', 'timecutoff', get_string('timecutoff', 'mod_contribution'));
        $mform->addHelpButton('timecutoff', 'timecutoff', 'mod_contribution');
        $mform->addElement(
            'date_time_selector',
            'timerelease',
            get_string('timerelease', 'mod_contribution'),
            ['optional' => true]
        );
        $mform->addHelpButton('timerelease', 'timerelease', 'mod_contribution');
        if ($this->contribution->releasemode === \mod_contribution\local\activity_settings::RELEASE_FINAL) {
            // In final mode the date is kept, as the mode may change back, but does nothing.
            $mform->addElement('static', 'timereleasefinal', '', get_string('timerelease_finalnote', 'mod_contribution'));
        }
        if (!$this->can_set_release_date()) {
            // Only someone who releases, seeing every group, changes the release date.
            $mform->freeze('timerelease');
            $mform->addElement('static', 'timereleasenote', '', get_string('timerelease_needsrelease', 'mod_contribution'));
        }
        // The required network address, as quiz's "Require network address".
        $mform->addElement('text', 'subnet', get_string('subnet', 'mod_contribution'), ['size' => 50]);
        $mform->setType('subnet', PARAM_TEXT);
        $mform->addHelpButton('subnet', 'subnet', 'mod_contribution');
        // The round's overrides: how many, and the way to them.
        if ($this->round) {
            global $USER;
            $context = context_module::instance($this->cm->id);
            if (\mod_contribution\local\features::can('dateoverrides', $this->contribution, $this->cm, $context, (int)$USER->id)) {
                $allowed = \mod_contribution\local\group_access::allowed_groups($this->cm, (int)$USER->id);
                $url = new moodle_url('/mod/contribution/overrides.php', ['id' => $this->cm->id, 'roundid' => $this->round->id]);
                $count = \mod_contribution\local\participation\date_overrides::count_for_round($this->round, $allowed);
                $mform->addElement('static', 'overridesnote', get_string('overrides', 'mod_contribution'), \html_writer::link(
                    $url,
                    get_string('round_overrides', 'mod_contribution', $count)
                ));
            }
        }

        if ($this->is_locked()) {
            foreach (['groupingid', 'opentrigger', 'opentriggerround', 'opentriggercm', 'timeopen'] as $field) {
                $mform->freeze($field);
            }
            if (!empty($this->round->enabled) && in_array($this->round->status, [lifecycle::OPEN, lifecycle::RELEASED], true)) {
                // An open round cannot be switched off, nor a released one.
                $mform->freeze('enabled');
            }
        }
        if ($this->round && \mod_contribution\local\calculation\engine::finished($this->round)) {
            // A finished round's dates are shown, not changed, with the way to more time beside them.
            $mform->freeze('timedue');
            $mform->freeze('timecutoff');
            global $USER;
            $note = $this->round->status === lifecycle::CLOSED ? get_string('rounddates_finished_closed', 'mod_contribution')
                : get_string('rounddates_finished_done', 'mod_contribution');
            $context = context_module::instance($this->cm->id);
            $features = \mod_contribution\local\features::class;
            if ($features::can('round_reopen', $this->contribution, $this->cm, $context, (int)$USER->id, $this->round)) {
                $note .= ' ' . \html_writer::link(new moodle_url('/mod/contribution/view.php', ['id' => $this->cm->id,
                    'action' => 'rounds', 'do' => 'reopen', 'roundid' => $this->round->id]), get_string(
                        'rounddates_reopen',
                        'mod_contribution',
                        format_string($this->round->name)
                    ));
            }
            $mform->insertElementBefore($mform->createElement('static', 'finisheddates', '', $note), 'timedue');
        }
        $this->type->extend_settings_form($mform);
    }

    /**
     * Who rates whom: the preset and the rule rows.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_rules(\MoodleQuickForm $mform): void {
        $this->header($mform, 'rules', true, true);
        $courseid = (int)$this->contribution->course;
        $presetoptions = presets::for_type($this->type->get_type(), $this->type->get_allowed_presets());
        $stored = $this->round ? (string)$this->round->preset : '';
        if ($stored !== '' && $stored !== presets::CUSTOM && !isset($presetoptions[$stored])) {
            // A preset switched off since keeps its place in the rounds that use it.
            $presetoptions[$stored] = presets::all(false)[$stored]['name'] ?? $stored;
        }
        $presetoptions[presets::CUSTOM] = get_string('preset_custom', 'mod_contribution');
        $mform->addElement('select', 'preset', get_string('preset', 'mod_contribution'), $presetoptions);
        $mform->addHelpButton('preset', 'preset', 'mod_contribution');

        if (!$this->is_locked()) {
            $mform->registerNoSubmitButton('rule_fillpreset');
            $mform->addElement(
                'submit',
                'rule_fillpreset',
                get_string('fillpreset', 'mod_contribution'),
                ['data-skip-validation' => 1, 'data-no-submit' => 1]
            );
        }

        // Groups grow with the course: a type-to-search box over every group of the course, which starts with the
        // groups the round's rules name so that their names show, also when frozen.
        $groups = $this->named_groups();
        $groupsearch = [
            'ajax' => 'mod_contribution/form_search',
            'data-search' => 'teams',
            'data-scope' => \mod_contribution\local\search::SCOPE_COURSE,
            'data-cmid' => (int)$this->cm->id,
            'data-roundid' => 0,
            'noselectionstring' => get_string('searchgroup_none', 'mod_contribution'),
            'valuehtmlcallback' => [pair_form::class, 'team_label'],
        ];
        // Groupings, roles and the other choices are short lists of the course or the site: plain selects.
        $groupings = [0 => get_string('choosedots')];
        foreach (groups_get_all_groupings($courseid) as $grouping) {
            $groupings[$grouping->id] = format_string($grouping->name);
        }
        $roles = [0 => get_string('choosedots')] + role_get_names(\context_course::instance($courseid), ROLENAME_ALIAS, true);
        $raterset = [];
        foreach (rule::RATER_SETS as $set) {
            $raterset[$set] = get_string('setoption_rater_' . $set, 'mod_contribution');
        }
        $rateeset = [];
        foreach (rule::RATEE_SETS as $set) {
            if ($set !== 'self' || $this->type->allows_self()) {
                $rateeset[$set] = get_string('setoption_ratee_' . $set, 'mod_contribution');
            }
        }
        $effects = [];
        foreach (rule::EFFECTS as $effect) {
            $effects[$effect] = get_string('effect_' . $effect, 'mod_contribution');
        }
        $scopes = [];
        foreach (rule::SCOPES as $scope) {
            $scopes[$scope] = get_string('rulescope_' . $scope, 'mod_contribution');
        }

        // One line per rule, in words, with an "Edit" switch that shows its fields.
        $elements = [
            $mform->createElement('static', 'rule_heading', get_string('rulenumber', 'mod_contribution', '{no}'), ''),
            // The number goes in the label: repeat_elements() fills {no} in labels only.
            $mform->createElement('advcheckbox', 'rule_edit', get_string('rule_edit', 'mod_contribution', '{no}')),
            $mform->createElement('hidden', 'rule_id', 0),
            $mform->createElement('select', 'rule_raterset', get_string('rule_raterset', 'mod_contribution', '{no}'), $raterset),
            $mform->createElement(
                'autocomplete',
                'rule_ratergroup',
                get_string('rule_ratergroup', 'mod_contribution', '{no}'),
                $groups,
                $groupsearch
            ),
            $mform->createElement(
                'select',
                'rule_ratergrouping',
                get_string('rule_ratergrouping', 'mod_contribution', '{no}'),
                $groupings
            ),
            $mform->createElement('select', 'rule_raterrole', get_string('rule_raterrole', 'mod_contribution', '{no}'), $roles),
            $mform->createElement('select', 'rule_effect', get_string('rule_effect', 'mod_contribution', '{no}'), $effects),
            $mform->createElement('select', 'rule_rateeset', get_string('rule_rateeset', 'mod_contribution', '{no}'), $rateeset),
            $mform->createElement(
                'autocomplete',
                'rule_rateegroup',
                get_string('rule_rateegroup', 'mod_contribution', '{no}'),
                $groups,
                $groupsearch
            ),
            $mform->createElement(
                'select',
                'rule_rateegrouping',
                get_string('rule_rateegrouping', 'mod_contribution', '{no}'),
                $groupings
            ),
            $mform->createElement('select', 'rule_rateerole', get_string('rule_rateerole', 'mod_contribution', '{no}'), $roles),
            $mform->createElement('select', 'rule_scope', get_string('rule_scope', 'mod_contribution', '{no}'), $scopes),
            $mform->createElement('text', 'rule_scopen', get_string('rule_scopen', 'mod_contribution', '{no}'), ['size' => 4]),
            $mform->createElement('advcheckbox', 'rule_enabled', get_string('rule_enabled', 'mod_contribution', '{no}')),
            $mform->createElement('advcheckbox', 'rule_remove', get_string('rule_remove', 'mod_contribution', '{no}')),
        ];
        $options = [
            'rule_id' => ['type' => PARAM_INT],
            'rule_ratergroup' => ['type' => PARAM_INT, 'hideif' => ['rule_raterset', 'neq', 'group']],
            'rule_ratergrouping' => ['hideif' => ['rule_raterset', 'neq', 'grouping']],
            'rule_raterrole' => ['hideif' => ['rule_raterset', 'neq', 'role']],
            'rule_rateegroup' => ['type' => PARAM_INT, 'hideif' => ['rule_rateeset', 'neq', 'group']],
            'rule_rateegrouping' => ['hideif' => ['rule_rateeset', 'neq', 'grouping']],
            'rule_rateerole' => ['hideif' => ['rule_rateeset', 'neq', 'role']],
            'rule_scopen' => ['type' => PARAM_INT, 'hideif' => ['rule_scope', 'neq', 'randomn']],
            'rule_raterset' => ['helpbutton' => ['rulehelp_raters', 'mod_contribution']],
            'rule_effect' => ['helpbutton' => ['rulehelp_effect', 'mod_contribution']],
            'rule_rateeset' => ['helpbutton' => ['rulehelp_ratees', 'mod_contribution']],
            'rule_scope' => ['helpbutton' => ['rulehelp_scope', 'mod_contribution']],
            'rule_enabled' => ['default' => 1, 'helpbutton' => ['rulehelp_enabled', 'mod_contribution']],
        ];
        $count = $this->round ? count(round_manager::get_rules((int)$this->round->id)) : 0;
        if (!$this->round) {
            $count = count(presets::default_rules($this->type, $courseid));
        }
        $repeats = $this->repeat_elements(
            $elements,
            max(1, $count),
            $options,
            'rule_repeats',
            'rule_add',
            1,
            get_string('addrule', 'mod_contribution'),
            true
        );
        $this->unique_repeat_ids($elements, $repeats);
        for ($i = 0; $i < $repeats; $i++) {
            foreach (self::RULE_FIELDS as $field) {
                if ($field !== 'rule_id') {
                    $mform->hideIf("{$field}[{$i}]", "rule_edit[{$i}]", 'notchecked');
                }
            }
            // A row added with "Add rule", or the empty row of a round without rules, opens for editing.
            if ($i >= $count) {
                $mform->setDefault("rule_edit[{$i}]", 1);
            }
        }

        // The mutual grading switch, for rounds in which people rate other teams; within-team and self rounds do not
        // show it, since team-mates always rate each other there.
        if ($this->shows_mutual_switch()) {
            $mform->addElement('advcheckbox', 'allowmutual', get_string('allowmutual', 'mod_contribution'));
            $mform->addHelpButton('allowmutual', 'allowmutual', 'mod_contribution');
        }

        // Notices of new people to rate when a teacher changes the pairs of the open round.
        $mform->addElement('advcheckbox', 'notifynewpairs', get_string('notifynewpairs', 'mod_contribution'));
        $mform->addHelpButton('notifynewpairs', 'notifynewpairs', 'mod_contribution');

        if ($this->round) {
            $url = new moodle_url('/mod/contribution/allocation.php', ['id' => $this->cm->id, 'roundid' => $this->round->id]);
            $mform->addElement('static', 'previewlink', '', \html_writer::link(
                $url,
                get_string('previewallocation', 'mod_contribution')
            ));
        } else {
            $mform->addElement('static', 'previewlink', '', get_string('previewaftersave', 'mod_contribution'));
        }

        if ($this->is_locked()) {
            $mform->freeze('preset');
            $mform->removeElement('rule_add');
            for ($i = 0; $i < $repeats; $i++) {
                // Locked: the rule's line in words only.
                $mform->setDefault("rule_edit[{$i}]", 0);
                foreach (array_merge(self::RULE_FIELDS, ['rule_edit']) as $field) {
                    if ($field !== 'rule_id' && $mform->elementExists("{$field}[{$i}]")) {
                        $mform->freeze("{$field}[{$i}]");
                    }
                }
            }
        }
    }

    /**
     * Writes each rule's line in words beside its number, from the values the form holds (the stored rules, or the rows
     * sent back), so the editor reads one line per rule; and beside a ranking method's settings how long a list they
     * allow.
     *
     * @return void
     */
    public function definition_after_data() {
        parent::definition_after_data();
        $mform = $this->_form;
        $courseid = (int)$this->contribution->course;
        $groupings = [];
        foreach (groups_get_all_groupings($courseid) as $grouping) {
            $groupings[(int)$grouping->id] = format_string($grouping->name);
        }
        $names = ['group' => $this->named_groups(), 'grouping' => $groupings,
            'role' => role_get_names(\context_course::instance($courseid), ROLENAME_ALIAS, true)];
        for ($i = 0; $mform->elementExists("rule_heading[{$i}]"); $i++) {
            $row = [];
            foreach (self::RULE_FIELDS as $field) {
                if ($mform->elementExists("{$field}[{$i}]")) {
                    $value = $mform->getElementValue("{$field}[{$i}]");
                    $row[$field] = [$i => is_array($value) ? reset($value) : $value];
                }
            }
            $rules = self::rules_from_formdata($row);
            $sentence = $rules ? reset($rules)->to_sentence($names) : get_string('rule_removed', 'mod_contribution');
            $mform->getElement("rule_heading[{$i}]")->setText(s($sentence));
        }
        foreach (methods::get_methods() as $method) {
            $method->show_list_limit($mform, (int)context_module::instance($this->cm->id)->id);
        }
    }

    /**
     * Whether the round shows the mutual grading switch: its type has people rate other teams, or its rules (for a new
     * round, its default preset's) add pairs with people outside the rater's team.
     *
     * @return bool
     */
    public function shows_mutual_switch(): bool {
        $this->load();
        if ($this->type->rates_other_teams()) {
            return true;
        }
        $rules = $this->round ? round_manager::get_rules((int)$this->round->id)
            : presets::default_rules($this->type, (int)$this->contribution->course);
        foreach ($rules as $rule) {
            if ($rule->adds_pairs() && !in_array($rule->rateesettype, rule::OWN_TEAM_SETS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The groups named by the round's rules (or for a new round, its default preset's) and by the rule rows sent back
     * with the form, as id => name: the type-to-search boxes of the rules start with them, so a chosen group shows its
     * name, also when the round has opened and the rules are frozen.
     *
     * @return array groupid => name
     */
    protected function named_groups(): array {
        global $DB;
        $courseid = (int)$this->contribution->course;
        $rules = $this->round ? round_manager::get_rules((int)$this->round->id)
            : presets::default_rules($this->type, $courseid);
        $ids = [];
        foreach ($rules as $rule) {
            foreach ([[$rule->ratersettype, $rule->raterparam], [$rule->rateesettype, $rule->rateeparam]] as [$type, $param]) {
                if ($type === 'group' && $param) {
                    $ids[] = (int)$param;
                }
            }
        }
        foreach (['rule_ratergroup', 'rule_rateegroup'] as $field) {
            $sent = $this->_ajaxformdata[$field] ?? [];
            foreach (is_array($sent) ? $sent : [] as $id) {
                if ((int)$id > 0) {
                    $ids[] = (int)$id;
                }
            }
        }
        $out = [];
        if ($ids) {
            foreach ($DB->get_records_list('groups', 'id', array_unique($ids), '', 'id, courseid, name') as $group) {
                if ((int)$group->courseid === $courseid) {
                    $out[(int)$group->id] = format_string($group->name);
                }
            }
        }
        return $out;
    }

    /**
     * When "Fill the rules from the preset" was pressed, replaces the submitted rule rows with the chosen preset's rows
     * before the form reads them.
     *
     * @return void
     */
    protected function fill_preset_if_asked(): void {
        if ($this->is_locked() || $this->optional_param('rule_fillpreset', '', PARAM_RAW) === '' || $this->_ajaxformdata === null) {
            return;
        }
        $preset = $this->optional_param('preset', '', PARAM_ALPHANUMEXT);
        $rules = presets::rules_for($preset, (int)$this->contribution->course);
        foreach (self::RULE_FIELDS as $field) {
            unset($this->_ajaxformdata[$field]);
        }
        $this->_ajaxformdata['rule_repeats'] = max(1, count($rules));
        foreach (self::rules_to_formdata($rules) as $field => $values) {
            $this->_ajaxformdata[$field] = $values;
        }
    }

    /**
     * Ranking: method, points, criteria, "couldn't observe", editing after submission.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_ranking(\MoodleQuickForm $mform): void {
        $this->header($mform, 'ranking', false, true);
        // The methods are subplugins: each adds its own settings, shown while it is chosen.
        $methods = [];
        $nocriteria = [];
        foreach (methods::get_methods() as $name => $method) {
            $methods[$name] = $method->get_name();
            if (!$method->uses_criteria()) {
                $nocriteria[] = $name;
            }
        }
        $mform->addElement('select', 'rankmethod', get_string('rankmethod', 'mod_contribution'), $methods);
        $mform->addHelpButton('rankmethod', 'rankmethod', 'mod_contribution');
        // Each method describes itself, so a method added later explains itself too.
        $mform->addElement('static', 'rankmethods', '', methods::descriptions_html());
        foreach (methods::get_methods() as $method) {
            $method->add_settings_fields($mform, 'rankmethod');
        }

        $elements = [
            $mform->createElement('hidden', 'crit_id', 0),
            $mform->createElement('text', 'crit_name', get_string('critname', 'mod_contribution', '{no}'), ['size' => 40]),
            $mform->createElement(
                'textarea',
                'crit_description',
                get_string('critdescription', 'mod_contribution', '{no}'),
                ['rows' => 2, 'cols' => 40]
            ),
            $mform->createElement('float', 'crit_weight', get_string('critweight', 'mod_contribution', '{no}'), ['size' => 6]),
            $mform->createElement('advcheckbox', 'crit_remove', get_string('critremove', 'mod_contribution', '{no}')),
        ];
        $hideif = ['rankmethod', 'in', $nocriteria];
        $options = [
            'crit_id' => ['type' => PARAM_INT],
            'crit_name' => ['type' => PARAM_TEXT, 'hideif' => $hideif, 'helpbutton' => ['crithelp_name', 'mod_contribution']],
            'crit_description' => ['type' => PARAM_TEXT, 'hideif' => $hideif],
            'crit_weight' => ['default' => 1, 'hideif' => $hideif, 'helpbutton' => ['crithelp_weight', 'mod_contribution']],
            'crit_remove' => ['hideif' => $hideif],
        ];
        $count = $this->round ? $this->count_rows('contribution_criteria') : 0;
        $repeats = $this->repeat_elements(
            $elements,
            max(1, $count),
            $options,
            'crit_repeats',
            'crit_add',
            1,
            get_string('addcriterion', 'mod_contribution'),
            true
        );
        $this->unique_repeat_ids($elements, $repeats);
        $mform->hideIf('crit_add', 'rankmethod', 'in', $nocriteria);

        // Weighting raters by reliability has no effect: carried hidden, not offered.
        $this->carry($mform, 'reliabilityweight', PARAM_INT);

        $mform->addElement('advcheckbox', 'allownotobserved', get_string('allownotobserved', 'mod_contribution'));
        $mform->addHelpButton('allownotobserved', 'allownotobserved', 'mod_contribution');
        $mform->addElement('text', 'notobservedcap', get_string('notobservedcap', 'mod_contribution'), ['size' => 4]);
        $mform->setType('notobservedcap', PARAM_INT);
        $mform->addHelpButton('notobservedcap', 'notobservedcap', 'mod_contribution');
        $mform->hideIf('notobservedcap', 'allownotobserved', 'notchecked');

        $editafter = [];
        foreach (round_settings::EDITAFTER as $option) {
            $editafter[$option] = get_string('editafter_' . $option, 'mod_contribution');
        }
        $mform->addElement('select', 'editafter', get_string('editafter', 'mod_contribution'), $editafter);
        $mform->addHelpButton('editafter', 'editafter', 'mod_contribution');

        if ($this->is_locked()) {
            $mform->freeze('rankmethod');
            foreach (methods::get_methods() as $method) {
                foreach (array_keys($method->get_settings()) as $key) {
                    $mform->freeze($method->element_name($key));
                }
            }
            $mform->removeElement('crit_add');
            for ($i = 0; $i < max(1, $count); $i++) {
                foreach (['crit_name', 'crit_description', 'crit_weight', 'crit_remove'] as $field) {
                    if ($mform->elementExists("{$field}[{$i}]")) {
                        $mform->freeze("{$field}[{$i}]");
                    }
                }
            }
        }
    }

    /**
     * Evidence first: the nominations (rounds rated within the team) and the evidence questions, each with its text,
     * four anchors and weight; locked once the round has opened, as the criteria are.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_evidence(\MoodleQuickForm $mform): void {
        $this->header($mform, 'evidence', false, true);
        $mform->addElement('static', 'evidencenote', '', get_string('evidence_note', 'mod_contribution'));
        if ($this->type->rates_own_team() && !$this->type->allows_self()) {
            $mform->addElement('advcheckbox', 'nominations', get_string('nominations', 'mod_contribution'));
            $mform->addHelpButton('nominations', 'nominations', 'mod_contribution');
        } else {
            $this->carry($mform, 'nominations', PARAM_INT);
        }
        $elements = [
            $mform->createElement('hidden', 'q_id', 0),
            $mform->createElement('text', 'q_text', get_string('question_text', 'mod_contribution', '{no}'), ['size' => 60]),
        ];
        $options = [
            'q_id' => ['type' => PARAM_INT],
            'q_text' => ['type' => PARAM_TEXT, 'helpbutton' => ['question_text', 'mod_contribution']],
        ];
        foreach (\mod_contribution\local\rating\evidence::LEVELS as $level) {
            $elements[] = $mform->createElement('text', 'q_a' . $level, get_string(
                'question_anchor',
                'mod_contribution',
                \mod_contribution\local\rating\evidence::level_name($level)
            ), ['size' => 60]);
            $options['q_a' . $level] = ['type' => PARAM_TEXT];
        }
        $elements[] = $mform->createElement(
            'float',
            'q_weight',
            get_string('question_weight', 'mod_contribution', '{no}'),
            ['size' => 6]
        );
        $elements[] = $mform->createElement('advcheckbox', 'q_remove', get_string('question_remove', 'mod_contribution', '{no}'));
        $options['q_weight'] = ['default' => 1, 'helpbutton' => ['question_weight', 'mod_contribution']];
        $count = $this->round ? $this->count_rows('contribution_question')
            : ($this->type->asks_evidence() ? count(\mod_contribution\local\rating\evidence::default_questions()) : 0);
        $repeats = $this->repeat_elements(
            $elements,
            max(1, $count),
            $options,
            'q_repeats',
            'q_add',
            1,
            get_string('question_add', 'mod_contribution'),
            true
        );
        $this->unique_repeat_ids($elements, $repeats);
        if ($this->is_locked()) {
            $mform->removeElement('q_add');
            $mform->freeze('nominations');
            for ($i = 0; $i < $repeats; $i++) {
                foreach (['q_text', 'q_a0', 'q_a1', 'q_a2', 'q_a3', 'q_weight', 'q_remove'] as $field) {
                    if ($mform->elementExists("{$field}[{$i}]")) {
                        $mform->freeze("{$field}[{$i}]");
                    }
                }
            }
        }
    }

    /**
     * Feedback: anonymity, aliases, justification, prompts, calibration text.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_feedback(\MoodleQuickForm $mform): void {
        $this->header($mform, 'feedback', false);
        // Once the round has opened, only a stricter level.
        $this->add_select($mform, 'anonymity', round_settings::anonymity_choices($this->round));
        // Who sees the comments about a person: without the rater's name by default; once the round has opened, only
        // its own choice and the stricter ones.
        $this->add_select($mform, 'commentvisibility', round_settings::comment_choices($this->round));
        $this->add_select($mform, 'aliasstyle', alias_manager::STYLES);
        $this->add_select($mform, 'justify', round_settings::JUSTIFY);
        $mform->addElement('text', 'justifymin', get_string('justifymin', 'mod_contribution'), ['size' => 6]);
        $mform->setType('justifymin', PARAM_INT);
        $mform->addHelpButton('justifymin', 'justifymin', 'mod_contribution');
        $mform->hideIf('justifymin', 'justify', 'eq', 'none');
        // Justifications private to teachers: on for new rounds.
        $mform->addElement('advcheckbox', 'justifyprivate', get_string('justifyprivate', 'mod_contribution'));
        $mform->addHelpButton('justifyprivate', 'justifyprivate', 'mod_contribution');
        $mform->hideIf('justifyprivate', 'justify', 'eq', 'none');

        $prompts = [];
        foreach (round_settings::PROMPTS as $prompt) {
            $label = get_string('prompt_' . $prompt, 'mod_contribution');
            $prompts[] = $mform->createElement('advcheckbox', 'prompt_' . $prompt, '', $label);
        }
        $mform->addGroup($prompts, 'promptsgroup', get_string('prompts', 'mod_contribution'), '<br>', false);
        $mform->addHelpButton('promptsgroup', 'prompts', 'mod_contribution');
        // The privacy minimum of the consolidated feedback: the teacher's decision, 1 to 10.
        $mform->addElement('text', 'feedbackmin', get_string('feedbackmin', 'mod_contribution'), ['size' => 4]);
        $mform->setType('feedbackmin', PARAM_INT);
        $mform->addHelpButton('feedbackmin', 'feedbackmin', 'mod_contribution');
        if ($this->is_locked()) {
            // What the raters were told stays true: these settings only become stricter now.
            $mform->addElement('static', 'promisesnote', '', get_string('promises_note', 'mod_contribution'));
        }

        // A second text per person, required when asked.
        $mform->addElement('advcheckbox', 'askwelldone', get_string('askwelldone', 'mod_contribution'));
        $mform->addHelpButton('askwelldone', 'askwelldone', 'mod_contribution');
        $mform->addElement('text', 'welldonemin', get_string('welldonemin', 'mod_contribution'), ['size' => 6]);
        $mform->setType('welldonemin', PARAM_INT);
        $mform->addHelpButton('welldonemin', 'welldonemin', 'mod_contribution');
        $mform->hideIf('welldonemin', 'askwelldone', 'notchecked');

        // Showing a position with comments has no effect: carried hidden, not offered.
        $this->carry($mform, 'showposition', PARAM_INT);

        $mform->addElement(
            'editor',
            'calibration',
            get_string('calibration', 'mod_contribution'),
            ['rows' => 4],
            ['maxfiles' => 0, 'noclean' => false, 'context' => context_module::instance($this->cm->id)]
        );
        $mform->setType('calibration', PARAM_RAW);
        $mform->addHelpButton('calibration', 'calibration', 'mod_contribution');
    }

    /**
     * Participation: penalties (late, missed, the factor cap), gates, quality check, minimum raters, fallback and the
     * lead policy.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_participation(\MoodleQuickForm $mform): void {
        $this->header($mform, 'participation', false);
        $preset = (string)$this->contribution->policypreset;
        $mform->addElement('static', 'policynote', '', get_string(
            'policynote',
            'mod_contribution',
            get_string('policy_' . (isset(policy::PRESETS[$preset]) ? $preset : policy::CUSTOM), 'mod_contribution')
        ));

        if (\mod_contribution\local\participation\core_penalty::active($this->contribution)) {
            foreach (self::LATE_FIELDS as $field => $type) {
                $this->carry($mform, $field, $type);
            }
            $mform->addElement(
                'static',
                'latecorenote',
                get_string('latetype', 'mod_contribution'),
                get_string('latecorenote', 'mod_contribution')
            );
            $mform->addHelpButton('latecorenote', 'latecorenote', 'mod_contribution');
        } else {
            $this->add_select($mform, 'latetype', round_settings::LATETYPES);
            foreach (['latevalue', 'latecap'] as $field) {
                $mform->addElement('float', $field, get_string($field, 'mod_contribution'), ['size' => 6]);
                $mform->addHelpButton($field, $field, 'mod_contribution');
                $mform->hideIf($field, 'latetype', 'eq', 'none');
            }
        }
        $this->add_select($mform, 'missedtype', round_settings::MISSEDTYPES);
        $mform->addElement('float', 'missedvalue', get_string('missedvalue', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('missedvalue', 'missedvalue', 'mod_contribution');
        $mform->hideIf('missedvalue', 'missedtype', 'eq', 'none');

        // The factor cap: a person who misses (or is late) has their own factor capped.
        $mform->addElement('float', 'capfactor', get_string('capfactor', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('capfactor', 'capfactor', 'mod_contribution');
        // The activity's factor limits, so a cap outside them is understood.
        $mform->addElement('static', 'capfactorlimits', '', get_string('capfactor_limits', 'mod_contribution', (object)[
            'min' => format_float((float)$this->contribution->factorcapmin, 2),
            'max' => format_float((float)$this->contribution->factorcapmax, 2)]));
        $mform->hideIf('capfactorlimits', 'capfactor', 'eq', 0);
        $mform->addElement('advcheckbox', 'capfactorlate', get_string('capfactorlate', 'mod_contribution'));
        $mform->addHelpButton('capfactorlate', 'capfactorlate', 'mod_contribution');
        $mform->hideIf('capfactorlate', 'capfactor', 'eq', 0);

        $gates = [];
        foreach (array_keys(self::GATES) as $gate) {
            $gates[] = $mform->createElement('advcheckbox', 'gate_' . $gate, '', get_string('gate_' . $gate, 'mod_contribution'));
        }
        $mform->addGroup($gates, 'gatesgroup', get_string('gates', 'mod_contribution'), '<br>', false);
        $mform->addHelpButton('gatesgroup', 'gates', 'mod_contribution');

        $this->add_select($mform, 'qualitymode', round_settings::QUALITYMODES);
        $mform->addElement('float', 'qualitypenalty', get_string('qualitypenalty', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('qualitypenalty', 'qualitypenalty', 'mod_contribution');
        $mform->hideIf('qualitypenalty', 'qualitymode', 'neq', 'partial');
        if ($this->round && in_array($this->round->status, \mod_contribution\local\calculation\engine::FINISHED, true)) {
            // Frozen once the round has finished.
            $mform->freeze('qualitymode');
            $mform->addElement('static', 'qualitymodenote', '', get_string('qualitymode_frozennote', 'mod_contribution'));
        }

        foreach (['minraters', 'minraterspct'] as $field) {
            $mform->addElement('text', $field, get_string($field, 'mod_contribution'), ['size' => 4]);
            $mform->setType($field, PARAM_INT);
            $mform->addHelpButton($field, $field, 'mod_contribution');
            if ($field === 'minraters' && $this->type->default_raters() !== 1) {
                $this->add_one_rater_warning($mform);
            }
        }
        if ($this->is_locked() && round_settings::hides_raters($this->round)) {
            $mform->addElement('static', 'minratersnote', '', get_string(
                'promises_note_minraters' . (round_settings::rests_on_one($this->type, $this->round) ? '_one' : ''),
                'mod_contribution'
            ));
        }
        if ($this->round && \mod_contribution\local\calculation\stricter_count::offered($this->round)) {
            // Released before release 1.0.5 counting silent raters towards the minimum, and the way out of it.
            $mform->addElement('static', 'strictercount', '', get_string('strictercount_note', 'mod_contribution')
                . $this->stricter_count_link());
        }
        $this->add_select($mform, 'fallback', round_settings::FALLBACKS);

        // The lead policy: stricter by default, editable here.
        $mform->addElement('static', 'leadpolicyheading', '', \html_writer::tag(
            'strong',
            get_string('leadpolicy', 'mod_contribution')
        ));
        $mform->addElement('static', 'leadpolicynote', '', get_string('leadpolicynote', 'mod_contribution'));
        foreach (['missedmultiplier', 'latemultiplier', 'justifyminmultiplier'] as $field) {
            $mform->addElement('float', 'lead_' . $field, get_string('lead_' . $field, 'mod_contribution'), ['size' => 4]);
            $mform->addHelpButton('lead_' . $field, 'lead_' . $field, 'mod_contribution');
        }
        foreach (['justifyall', 'allownotobserved', 'notifyteacher'] as $field) {
            $mform->addElement('advcheckbox', 'lead_' . $field, get_string('lead_' . $field, 'mod_contribution'));
            $mform->addHelpButton('lead_' . $field, 'lead_' . $field, 'mod_contribution');
        }
        $leadgates = [];
        foreach (array_keys(self::GATES) as $gate) {
            $leadgates[] = $mform->createElement(
                'advcheckbox',
                'lead_gate_' . $gate,
                '',
                get_string('gate_' . $gate, 'mod_contribution')
            );
        }
        $mform->addGroup($leadgates, 'leadgatesgroup', get_string('lead_gates', 'mod_contribution'), '<br>', false);
        $mform->addHelpButton('leadgatesgroup', 'lead_gates', 'mod_contribution');
        $mform->addElement('text', 'lead_reminderhours', get_string('lead_reminderhours', 'mod_contribution'), ['size' => 4]);
        $mform->setType('lead_reminderhours', PARAM_INT);
        $mform->addHelpButton('lead_reminderhours', 'lead_reminderhours', 'mod_contribution');
    }

    /**
     * What a minimum below two means in a round that hides its raters: for the person rated, for the rater and, where
     * the round hides them from the teachers too, for what teachers can tell.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_one_rater_warning(\MoodleQuickForm $mform): void {
        $enough = array_map('strval', range(round_settings::MINRATERS_HIDDEN, round_settings::LIMITS['minraters'][1]));
        foreach (['minraters_one', 'minraters_one_teachers'] as $note) {
            $mform->addElement('static', $note, '', \html_writer::div(
                get_string($note, 'mod_contribution'),
                'alert alert-warning mb-0',
                ['role' => 'note']
            ));
            $mform->hideIf($note, 'minraters', 'in', $enough);
        }
        $mform->hideIf('minraters_one', 'anonymity', 'eq', anonymity::VISIBLE);
        $mform->hideIf('minraters_one_teachers', 'anonymity', 'neq', anonymity::ANON_ALL);
    }

    /**
     * Dependencies on earlier rounds: for each earlier round, what happens here to a student who missed it or was late
     * in it, with the plain summary line.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_dependencies(\MoodleQuickForm $mform): void {
        global $DB;
        $this->header($mform, 'dependencies', false);
        $earlier = $this->round ? round_manager::earlier_rounds($this->round)
            : round_manager::get_rounds((int)$this->contribution->id);
        if (!$earlier) {
            $mform->addElement('static', 'nodependencies', '', get_string('nodependencies', 'mod_contribution'));
            return;
        }
        $onmissed = [];
        foreach (round_settings::DEP_ONMISSED as $option) {
            $onmissed[$option] = get_string('dep_onmissed_' . $option, 'mod_contribution');
        }
        $onlate = [];
        foreach (round_settings::DEP_ONLATE as $option) {
            $onlate[$option] = get_string('dep_onlate_' . $option, 'mod_contribution');
        }
        $saved = $this->round ? $DB->get_records(
            'contribution_round_dep',
            ['roundid' => $this->round->id],
            '',
            'dependsonid, id, onmissed, extrapenalty, onlate, latepenalty'
        ) : [];
        $thisname = $this->round ? format_string($this->round->name) : get_string('thisround', 'mod_contribution');
        foreach ($earlier as $id => $other) {
            $a = (object)['round' => format_string($other->name)];
            $mform->addElement('select', "dep_onmissed[{$id}]", get_string('dep_onmissed', 'mod_contribution', $a), $onmissed);
            $mform->addHelpButton("dep_onmissed[{$id}]", 'dephelp_onmissed', 'mod_contribution');
            $mform->addElement(
                'float',
                "dep_extrapenalty[{$id}]",
                get_string('dep_extrapenalty', 'mod_contribution', $a),
                ['size' => 4]
            );
            $mform->addHelpButton("dep_extrapenalty[{$id}]", 'dephelp_extrapenalty', 'mod_contribution');
            $mform->hideIf("dep_extrapenalty[{$id}]", "dep_onmissed[{$id}]", 'neq', 'allowpenalty');
            $mform->addElement('select', "dep_onlate[{$id}]", get_string('dep_onlate', 'mod_contribution', $a), $onlate);
            $mform->addHelpButton("dep_onlate[{$id}]", 'dephelp_onlate', 'mod_contribution');
            $mform->addElement(
                'float',
                "dep_latepenalty[{$id}]",
                get_string('dep_latepenalty', 'mod_contribution', $a),
                ['size' => 4]
            );
            $mform->addHelpButton("dep_latepenalty[{$id}]", 'dephelp_latepenalty', 'mod_contribution');
            $mform->hideIf("dep_latepenalty[{$id}]", "dep_onlate[{$id}]", 'neq', 'allowpenalty');
            $mform->addElement('static', "dep_summary[{$id}]", '', \html_writer::tag(
                'em',
                self::dependency_summary($saved[$id] ?? null, $a->round, $thisname)
            ));
            if (empty($other->enabled)) {
                // A disabled earlier round is ignored: it blocks, penalises and hides nothing.
                $mform->addElement('static', "dep_disabled[{$id}]", '', get_string('dep_disabled', 'mod_contribution', $a));
            }
        }
    }

    /**
     * Reminders: when (before or after the opening, due date or cut-off) and to whom.
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function add_reminders(\MoodleQuickForm $mform): void {
        $this->header($mform, 'reminders', false);
        $relativeto = [];
        foreach (round_settings::REMINDER_RELATIVETO as $option) {
            $relativeto[$option] = get_string('reminder_relativeto_' . $option, 'mod_contribution');
        }
        $audiences = [];
        foreach (round_settings::REMINDER_AUDIENCES as $option) {
            $audiences[$option] = get_string('reminder_audience_' . $option, 'mod_contribution');
        }
        $when = ['before' => get_string('reminder_before', 'mod_contribution'),
            'after' => get_string('reminder_after', 'mod_contribution')];
        $elements = [
            $mform->createElement('hidden', 'rem_id', 0),
            $mform->createElement(
                'duration',
                'rem_offset',
                get_string('reminder_offset', 'mod_contribution', '{no}'),
                ['units' => [MINSECS, HOURSECS, DAYSECS], 'optional' => false]
            ),
            $mform->createElement('select', 'rem_when', get_string('reminder_when', 'mod_contribution', '{no}'), $when),
            $mform->createElement(
                'select',
                'rem_relativeto',
                get_string('reminder_relativeto', 'mod_contribution', '{no}'),
                $relativeto
            ),
            $mform->createElement(
                'select',
                'rem_audience',
                get_string('reminder_audience', 'mod_contribution', '{no}'),
                $audiences
            ),
            $mform->createElement('advcheckbox', 'rem_remove', get_string('reminder_remove', 'mod_contribution', '{no}')),
        ];
        $options = [
            'rem_id' => ['type' => PARAM_INT],
            'rem_offset' => ['helpbutton' => ['reminderhelp_offset', 'mod_contribution']],
            'rem_audience' => ['helpbutton' => ['reminderhelp_audience', 'mod_contribution']],
        ];
        // A round whose reminders were all removed shows none (not an empty row that saving would add back).
        $count = $this->round ? $this->count_rows('contribution_reminder') : count(round_settings::DEFAULT_REMINDERS);
        $repeats = $this->repeat_elements(
            $elements,
            $count,
            $options,
            'rem_repeats',
            'rem_add',
            1,
            get_string('addreminder', 'mod_contribution'),
            true
        );
        $this->unique_repeat_ids($elements, $repeats);
    }

    /**
     * Gives each repeated element its own id.
     *
     * @param \HTML_QuickForm_element[] $elements The elements repeated.
     * @param int $repeats How many rows repeat_elements() made.
     * @return void
     */
    protected function unique_repeat_ids(array $elements, int $repeats): void {
        $mform = $this->_form;
        $names = [];
        foreach ($elements as $element) {
            $name = (string)$element->getName();
            if ($name !== '') {
                $names[] = $name;
            }
        }
        for ($i = 0; $i < $repeats; $i++) {
            foreach ($names as $name) {
                $key = $name . '[' . $i . ']';
                if (!$mform->elementExists($key)) {
                    continue;
                }
                $clone = $mform->getElement($key);
                $id = (string)$clone->getAttribute('id');
                if ($id !== '') {
                    $clone->updateAttributes(['id' => $id . '_' . $i]);
                }
            }
        }
    }

    /**
     * The plain sentence under a dependency, e.g. "Students who missed Within team can still take part in Cross-team
     * but lose an extra 5%."
     *
     * @param stdClass|null $dep The stored dependency, or null for "allow normally".
     * @param string $earlier The earlier round's name.
     * @param string $thisname The dependent round's name.
     * @return string
     */
    public static function dependency_summary(?stdClass $dep, string $earlier, string $thisname): string {
        $a = (object)['earlier' => $earlier, 'this' => $thisname, 'penalty' => format_float((float)($dep->extrapenalty ?? 0), -1),
            'latepenalty' => format_float((float)($dep->latepenalty ?? 0), -1)];
        $missed = get_string('depsummary_missed_' . ($dep->onmissed ?? 'allow'), 'mod_contribution', $a);
        if (($dep->onlate ?? 'allow') === 'allowpenalty') {
            $missed .= ' ' . get_string('depsummary_late_allowpenalty', 'mod_contribution', $a);
        }
        return $missed;
    }

    /**
     * Adds a select of round options with its help.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param string $field The field; options use the strings <field>_<value>.
     * @param string[] $values The allowed values.
     * @return void
     */
    protected function add_select(\MoodleQuickForm $mform, string $field, array $values): void {
        $options = [];
        foreach ($values as $value) {
            $options[$value] = get_string($field . '_' . $value, 'mod_contribution');
        }
        $mform->addElement('select', $field, get_string($field, 'mod_contribution'), $options);
        $mform->addHelpButton($field, $field, 'mod_contribution');
    }

    /**
     * Freezes the fields the site locked and puts the advanced ones behind "Show more".
     *
     * @param \MoodleQuickForm $mform The form.
     * @return void
     */
    protected function apply_site_defaults(\MoodleQuickForm $mform): void {
        $elements = ['prompts' => 'promptsgroup'];
        foreach (array_keys(round_settings::site_default_fields()) as $field) {
            $element = $elements[$field] ?? $field;
            if (!$mform->elementExists($element) || $mform->getElement($element)->getType() === 'hidden') {
                continue;
            }
            $default = round_settings::site_default($field);
            if ($default->locked) {
                $mform->freeze($element);
            }
            if ($default->advanced) {
                $mform->setAdvanced($element);
            }
        }
        // The lead policy's penalty multipliers have site defaults with the same flags.
        foreach (policy::LEAD_SITE_DEFAULTS as $key) {
            if (!$mform->elementExists('lead_' . $key)) {
                continue;
            }
            $default = policy::lead_site_default($key);
            if ($default->locked) {
                $mform->freeze('lead_' . $key);
            }
            if ($default->advanced) {
                $mform->setAdvanced('lead_' . $key);
            }
        }
    }

    /**
     * Number of rows a round has in one of its tables.
     *
     * @param string $table The table.
     * @return int
     */
    protected function count_rows(string $table): int {
        global $DB;
        return $DB->count_records($table, ['roundid' => $this->round->id]);
    }

    /**
     * Checks the submitted round.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $this->load();
        $errors = parent::validation($data, $files);
        // The checks live in the round API (round_manager:validate), shared with the command line; the form only turns
        // its rows into round data and the errors back into its element names.
        $rules = self::rules_from_formdata($data);
        $criteria = self::criteria_from_formdata($data);
        $check = $data;
        $check['opentriggerref'] = self::trigger_ref($data);
        $check['rules'] = array_values($rules);
        $check['criteria'] = array_values($criteria);
        $questions = self::questions_from_formdata($data);
        $check['questions'] = array_values($questions);
        $check['dependencies'] = self::dependencies_from_formdata($data);
        // The lead policy and the reminders as they would be stored, checked by the round API.
        $lead = [];
        foreach (array_keys(policy::LEAD_LIMITS) as $key) {
            if (isset($data['lead_' . $key])) {
                $lead[$key] = $data['lead_' . $key];
            }
        }
        $check['leadpolicy'] = $lead + policy::LEAD_DEFAULTS;
        $check['reminders'] = self::reminders_from_formdata($data);
        $methodname = (string)($data['rankmethod'] ?? '');
        if (methods::exists($methodname)) {
            $check['rankconfig'] = methods::get_method($methodname)->config_from_formdata($data);
        }
        $rulerows = array_keys($rules);
        $criterionrows = array_keys($criteria);
        $questionrows = array_keys($questions);
        foreach (round_manager::validate($this->contribution, $this->type, $check, $this->round) as $key => $message) {
            if (preg_match('/^questions\[(\d+)\]$/', $key, $m)) {
                $errors['q_text[' . $questionrows[(int)$m[1]] . ']'] = $message;
            } else if (preg_match('/^rules\[(\d+)\]$/', $key, $m)) {
                $errors['rule_raterset[' . $rulerows[(int)$m[1]] . ']'] = $message;
            } else if (preg_match('/^criteria\[(\d+)\]$/', $key, $m)) {
                $errors['crit_weight[' . $criterionrows[(int)$m[1]] . ']'] = $message;
            } else if ($key === 'criteria') {
                $errors['crit_name[0]'] = $message;
            } else if (preg_match('/^dependencies\[(\d+)\]\[(\w+)\]$/', $key, $m)) {
                $errors["dep_{$m[2]}[{$m[1]}]"] = $message;
            } else if (preg_match('/^reminders\[(\d+)\]$/', $key, $m)) {
                $errors["rem_when[{$m[1]}]"] = $message;
            } else if ($key === 'opentriggerref') {
                $errors[($data['opentrigger'] ?? '') === 'aftercmdue' ? 'opentriggercm' : 'opentriggerround'] = $message;
            } else {
                $errors[$key] = $message;
            }
        }
        return $errors;
    }


    /**
     * Dependencies from submitted values.
     *
     * @param array $data Submitted values.
     * @return array dependsonid => {onmissed, extrapenalty, onlate, latepenalty}
     */
    public static function dependencies_from_formdata(array $data): array {
        $deps = [];
        foreach ((array)($data['dep_onmissed'] ?? []) as $id => $onmissed) {
            $deps[(int)$id] = [
                'onmissed' => $onmissed,
                'extrapenalty' => (float)($data['dep_extrapenalty'][$id] ?? 0),
                'onlate' => $data['dep_onlate'][$id] ?? 'allow',
                'latepenalty' => (float)($data['dep_latepenalty'][$id] ?? 0),
            ];
        }
        return $deps;
    }

    /**
     * The round as form values.
     *
     * @param stdClass $contribution The activity.
     * @param round_base $type The round's type.
     * @param stdClass|null $round The round, or null for the defaults of a new one.
     * @param int $cmid The course module.
     * @return array
     */
    public static function to_formdata(stdClass $contribution, round_base $type, ?stdClass $round, int $cmid): array {
        global $DB;
        if ($round) {
            $values = (array)$round;
            if (!lifecycle::is_locked($round)) {
                // A frozen field shows the value saving will store: the site's locked value.
                $values = round_settings::locked_values() + $values;
                $values['leadpolicy'] = policy::with_locked_lead_values($values['leadpolicy'] ?? null);
                $method = (string)$values['rankmethod'];
                if (methods::exists($method)) {
                    $values['rankconfig'] = json_encode(methods::get_method($method)->apply_site_locks(
                        methods::config($method, $values['rankconfig'] ?? null)
                    ));
                }
            }
            $rules = round_manager::get_rules((int)$round->id);
            $criteria = array_values($DB->get_records('contribution_criteria', ['roundid' => $round->id], 'sortorder, id'));
            $reminders = array_values($DB->get_records('contribution_reminder', ['roundid' => $round->id], 'id'));
            $deps = $DB->get_records('contribution_round_dep', ['roundid' => $round->id]);
            $questions = array_values(\mod_contribution\local\rating\evidence::questions((int)$round->id));
        } else {
            $values = (array)round_settings::defaults($contribution, $type);
            $values['name'] = $type->get_name();
            $values['varname'] = round_manager::suggest_varname((int)$contribution->id, $type);
            $rules = presets::default_rules($type, (int)$contribution->course);
            $criteria = [];
            // A new within-team round starts with the site's evidence questions.
            $questions = $type->asks_evidence() ? \mod_contribution\local\rating\evidence::default_questions() : [];
            $reminders = array_map(
                fn($r) => (object)['id' => 0, 'relativeto' => $r[0], 'offsetsecs' => $r[1], 'audience' => $r[2]],
                round_settings::DEFAULT_REMINDERS
            );
            $deps = [];
        }
        $values['cmid'] = $cmid;
        $values['roundid'] = $round->id ?? 0;
        $values['roundtype'] = $type->get_type();
        unset($values['id']);
        $values['opentriggerround'] = ($values['opentrigger'] ?? '') === 'afterround' ? (int)$values['opentriggerref'] : 0;
        $values['opentriggercm'] = ($values['opentrigger'] ?? '') === 'aftercmdue' ? (int)$values['opentriggerref'] : 0;
        $values['calibration'] = ['text' => (string)($values['calibration'] ?? ''),
            'format' => (int)($values['calibrationformat'] ?? FORMAT_HTML)];
        $prompts = explode(',', (string)($values['prompts'] ?? ''));
        foreach (round_settings::PROMPTS as $prompt) {
            $values['prompt_' . $prompt] = in_array($prompt, $prompts, true) ? 1 : 0;
        }
        foreach (self::GATES as $gate => $bit) {
            $values['gate_' . $gate] = ((int)($values['gates'] ?? 0) & $bit) ? 1 : 0;
        }
        $lead = policy::lead_policy($values['leadpolicy'] ?? null);
        foreach (
            ['missedmultiplier', 'latemultiplier', 'justifyminmultiplier', 'justifyall', 'allownotobserved', 'notifyteacher',
                'reminderhours'] as $key
        ) {
            $values['lead_' . $key] = $lead[$key];
        }
        foreach (self::GATES as $gate => $bit) {
            $values['lead_gate_' . $gate] = ((int)$lead['gates'] & $bit) ? 1 : 0;
        }
        // Every method's settings: the round's own for its method, the defaults for the others.
        foreach (methods::get_methods() as $name => $method) {
            $config = $name === ($values['rankmethod'] ?? '') ? methods::config($name, $values['rankconfig'] ?? null) : [];
            $values += $method->config_to_formdata($config);
        }
        unset($values['rankconfig']);
        $values += self::rules_to_formdata($rules);
        foreach ($criteria as $i => $criterion) {
            $values['crit_id'][$i] = (int)$criterion->id;
            $values['crit_name'][$i] = $criterion->name;
            $values['crit_description'][$i] = (string)$criterion->description;
            $values['crit_weight'][$i] = (float)$criterion->weight;
        }
        foreach ($questions as $i => $question) {
            $values['q_id'][$i] = (int)($question->id ?? 0);
            $values['q_text'][$i] = $question->text;
            foreach (\mod_contribution\local\rating\evidence::LEVELS as $level) {
                $values['q_a' . $level][$i] = (string)($question->anchors[$level] ?? '');
            }
            $values['q_weight'][$i] = (float)$question->weight;
        }
        foreach ($reminders as $i => $reminder) {
            $values['rem_id'][$i] = (int)$reminder->id;
            $values['rem_offset'][$i] = abs((int)$reminder->offsetsecs);
            $values['rem_when'][$i] = (int)$reminder->offsetsecs < 0 ? 'before' : 'after';
            $values['rem_relativeto'][$i] = $reminder->relativeto;
            $values['rem_audience'][$i] = $reminder->audience;
        }
        // Every earlier round starts at "allow normally" (a default set per element by its name with brackets would
        // hide the stored value: the form reads such a name before the nested values).
        $earlier = $round ? round_manager::earlier_rounds($round) : round_manager::get_rounds((int)$contribution->id);
        foreach (array_keys($earlier) as $id) {
            $values['dep_onmissed'][(int)$id] = 'allow';
            $values['dep_extrapenalty'][(int)$id] = 0.0;
            $values['dep_onlate'][(int)$id] = 'allow';
            $values['dep_latepenalty'][(int)$id] = 0.0;
        }
        foreach ($deps as $dep) {
            $id = (int)$dep->dependsonid;
            $values['dep_onmissed'][$id] = $dep->onmissed;
            $values['dep_extrapenalty'][$id] = (float)$dep->extrapenalty;
            $values['dep_onlate'][$id] = $dep->onlate;
            $values['dep_latepenalty'][$id] = (float)$dep->latepenalty;
        }
        return $values;
    }

    /**
     * Rule rows as form values.
     *
     * @param rule[] $rules The rules.
     * @return array field => [index => value]
     */
    public static function rules_to_formdata(array $rules): array {
        $values = [];
        foreach (array_values($rules) as $i => $rule) {
            $values['rule_id'][$i] = $rule->id;
            $values['rule_raterset'][$i] = $rule->ratersettype;
            $values['rule_effect'][$i] = $rule->effect;
            $values['rule_rateeset'][$i] = $rule->rateesettype;
            $values['rule_scope'][$i] = $rule->scope;
            $values['rule_scopen'][$i] = $rule->scopen;
            $values['rule_enabled'][$i] = $rule->enabled ? 1 : 0;
            $values['rule_remove'][$i] = 0;
            foreach (['rater' => 'raterparam', 'ratee' => 'rateeparam'] as $side => $param) {
                foreach (rule::PARAM_KINDS as $set => $kind) {
                    $setfield = $side === 'rater' ? $rule->ratersettype : $rule->rateesettype;
                    $value = $setfield === $set ? (int)$rule->$param : 0;
                    // A group box searches as you type: no group is an empty value, not 0.
                    $values["rule_{$side}{$kind}"][$i] = $kind === 'group' && !$value ? '' : $value;
                }
            }
        }
        return $values;
    }

    /**
     * Rule rows from submitted values (rows marked "Remove" are left out).
     *
     * @param array $data Submitted values.
     * @return rule[] By row index.
     */
    public static function rules_from_formdata(array $data): array {
        $rules = [];
        foreach ((array)($data['rule_raterset'] ?? []) as $i => $raterset) {
            if (!empty($data['rule_remove'][$i])) {
                continue;
            }
            $rateeset = (string)($data['rule_rateeset'][$i] ?? '');
            $rules[$i] = rule::from_record([
                'id' => (int)($data['rule_id'][$i] ?? 0),
                'ratersettype' => (string)$raterset,
                'raterparam' => self::param_from($data, 'rater', (string)$raterset, $i),
                'effect' => (string)($data['rule_effect'][$i] ?? rule::MUST),
                'rateesettype' => $rateeset,
                'rateeparam' => self::param_from($data, 'ratee', $rateeset, $i),
                'scope' => (string)($data['rule_scope'][$i] ?? 'all'),
                'scopen' => (int)($data['rule_scopen'][$i] ?? 0),
                'enabled' => !empty($data['rule_enabled'][$i]),
            ]);
        }
        return $rules;
    }

    /**
     * The parameter of a rule set from the matching select.
     *
     * @param array $data Submitted values.
     * @param string $side rater or ratee.
     * @param string $set The set type.
     * @param int $i The row.
     * @return int|null
     */
    protected static function param_from(array $data, string $side, string $set, int $i): ?int {
        $kind = rule::PARAM_KINDS[$set] ?? null;
        if ($kind === null) {
            return null;
        }
        $value = (int)($data["rule_{$side}{$kind}"][$i] ?? 0);
        return $value ?: null;
    }

    /**
     * Criteria from submitted values (rows marked "Remove" or without a name are left out).
     *
     * @param array $data Submitted values.
     * @return array By row index: {id, name, description, weight}.
     */
    public static function criteria_from_formdata(array $data): array {
        $out = [];
        foreach ((array)($data['crit_name'] ?? []) as $i => $name) {
            if (!empty($data['crit_remove'][$i]) || trim((string)$name) === '') {
                continue;
            }
            $out[$i] = [
                'id' => (int)($data['crit_id'][$i] ?? 0),
                'name' => trim((string)$name),
                'description' => (string)($data['crit_description'][$i] ?? ''),
                'weight' => (float)($data['crit_weight'][$i] ?? 1),
            ];
        }
        return $out;
    }

    /**
     * Evidence questions from submitted values (rows marked "Remove" or without a text are left out).
     *
     * @param array $data Submitted values.
     * @return array By row index: {id, text, anchors, weight}.
     */
    public static function questions_from_formdata(array $data): array {
        $out = [];
        foreach ((array)($data['q_text'] ?? []) as $i => $text) {
            if (!empty($data['q_remove'][$i]) || trim((string)$text) === '') {
                continue;
            }
            $anchors = [];
            foreach (\mod_contribution\local\rating\evidence::LEVELS as $level) {
                $anchors[] = trim((string)($data['q_a' . $level][$i] ?? ''));
            }
            $out[$i] = ['id' => (int)($data['q_id'][$i] ?? 0), 'text' => trim((string)$text), 'anchors' => $anchors,
                'weight' => $data['q_weight'][$i] ?? 1];
        }
        return $out;
    }

    /**
     * The open-trigger reference from the two selects.
     *
     * @param array $data Submitted values.
     * @return int
     */
    protected static function trigger_ref(array $data): int {
        return match ($data['opentrigger'] ?? 'date') {
            'afterround' => (int)($data['opentriggerround'] ?? 0),
            'aftercmdue' => (int)($data['opentriggercm'] ?? 0),
            default => 0,
        };
    }

    /**
     * Round data for round_manager from the submitted form.
     *
     * @param stdClass $formdata The form's data.
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round being edited.
     * @return array Round fields plus rules, criteria, dependencies and reminders.
     */
    public static function from_formdata(stdClass $formdata, stdClass $contribution, ?stdClass $round): array {
        $data = (array)$formdata;
        $out = [];
        $fields = ['name', 'varname', 'enabled', 'countsforgrade', 'weight', 'groupingid', 'opentrigger', 'timeopen', 'timedue',
            'timecutoff', 'timerelease', 'preset', 'rankmethod', 'allownotobserved', 'notobservedcap', 'editafter',
            'reliabilityweight', 'anonymity', 'commentvisibility', 'aliasstyle', 'justify', 'justifymin',
            'showposition', 'latetype', 'latevalue', 'latecap', 'missedtype', 'missedvalue', 'qualitymode', 'qualitypenalty',
            'minraters', 'minraterspct', 'fallback', 'notifynewpairs', 'allowmutual', 'askwelldone', 'welldonemin', 'capfactor',
            'capfactorlate', 'subnet', 'justifyprivate', 'feedbackmin', 'nominations', 'reviewmark'];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $out[$field] = $data[$field];
            }
        }
        $out['timerelease'] = (int)($data['timerelease'] ?? 0);
        $out['opentriggerref'] = self::trigger_ref($data);
        if (isset($out['rankmethod']) && methods::exists((string)$out['rankmethod'])) {
            $out['rankconfig'] = methods::get_method((string)$out['rankmethod'])->config_from_formdata($data);
        }
        if (isset($data['calibration']) && is_array($data['calibration'])) {
            $out['calibration'] = (string)$data['calibration']['text'];
            $out['calibrationformat'] = (int)$data['calibration']['format'];
        }
        $prompts = [];
        foreach (round_settings::PROMPTS as $prompt) {
            if (!empty($data['prompt_' . $prompt])) {
                $prompts[] = $prompt;
            }
        }
        $out['prompts'] = implode(',', $prompts);
        $gates = 0;
        $leadgates = 0;
        foreach (self::GATES as $gate => $bit) {
            $gates |= !empty($data['gate_' . $gate]) ? $bit : 0;
            $leadgates |= !empty($data['lead_gate_' . $gate]) ? $bit : 0;
        }
        $out['gates'] = $gates;
        $lead = ['gates' => $leadgates];
        foreach (
            ['missedmultiplier', 'latemultiplier', 'justifyminmultiplier', 'justifyall', 'allownotobserved', 'notifyteacher',
                'reminderhours'] as $key
        ) {
            if (isset($data['lead_' . $key])) {
                $lead[$key] = $data['lead_' . $key];
            }
        }
        $out['leadpolicy'] = policy::encode_lead_policy($lead);

        if (!$round || !lifecycle::is_locked($round)) {
            $out['rules'] = array_values(self::rules_from_formdata($data));
            $out['criteria'] = array_values(self::criteria_from_formdata($data));
            $out['questions'] = array_values(self::questions_from_formdata($data));
        }
        $out['dependencies'] = self::dependencies_from_formdata($data);
        $out['reminders'] = array_values(self::reminders_from_formdata($data));
        return $out;
    }

    /**
     * Reminders from submitted values (rows marked "Remove" are left out), by row.
     *
     * @param array $data Submitted values.
     * @return array By row index: {id, relativeto, offsetsecs, audience}.
     */
    public static function reminders_from_formdata(array $data): array {
        $reminders = [];
        foreach ((array)($data['rem_relativeto'] ?? []) as $i => $relativeto) {
            if (!empty($data['rem_remove'][$i])) {
                continue;
            }
            $offset = (int)($data['rem_offset'][$i] ?? 0);
            $reminders[$i] = [
                'id' => (int)($data['rem_id'][$i] ?? 0),
                'relativeto' => $relativeto,
                'offsetsecs' => ($data['rem_when'][$i] ?? 'after') === 'before' ? -$offset : $offset,
                'audience' => $data['rem_audience'][$i] ?? 'pending',
            ];
        }
        return $reminders;
    }
}
