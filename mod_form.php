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

/**
 * Activity settings form for mod_contribution (Section 5.1).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

use mod_contribution\calc\registry as calculators;
use mod_contribution\local\activity_settings;
use mod_contribution\local\calculation\team_grades;
use mod_contribution\local\gradebook;

/**
 * The activity form: activity-wide settings only. Rounds have their own page (M2).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_contribution_mod_form extends moodleform_mod {
    /**
     * Defines the form elements.
     *
     * @return void
     */
    public function definition() {
        global $PAGE;
        $mform = $this->_form;
        $courseid = (int)$this->get_course()->id;

        // General.
        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $this->standard_intro_elements();

        // The rounds' dates and network addresses, right after General (SPEC 22.5, DT-1): on the edit form; the add form
        // says rounds come after saving.
        \mod_contribution\local\round_dates::add_to_form($mform, $this->stored_activity(), $this->_cm ?: null);

        // Start from a template (Sections 5.1 and 17.2): its settings fill this form, and saving makes its rounds. Only an
        // activity without rounds starts from a template.
        if (!$this->_instance || !$this->has_rounds()) {
            $mform->addElement('header', 'templatehdr', get_string('templatestart', 'mod_contribution'));
            $options = [0 => get_string('template_none', 'mod_contribution')];
            foreach (\mod_contribution\local\templates\templates::for_course($courseid) as $template) {
                $level = \mod_contribution\local\templates\templates::level($template);
                $options[(int)$template->id] = get_string('template_option_' . $level, 'mod_contribution', format_string(
                    $template->name,
                    true,
                    ['context' => context_course::instance($courseid)]
                ));
            }
            $mform->addElement('select', 'templateid', get_string('templateid', 'mod_contribution'), $options);
            $mform->addHelpButton('templateid', 'templateid', 'mod_contribution');
            $mform->setType('templateid', PARAM_INT);
            $mform->addElement('submit', 'applytemplate', get_string('templateapply', 'mod_contribution'));
            $mform->registerNoSubmitButton('applytemplate');
            $mform->disabledIf('applytemplate', 'templateid', 'eq', 0);
        }

        // Teams.
        $mform->addElement('header', 'teamshdr', get_string('teams', 'mod_contribution'));
        // A grouping must be chosen: "all groups" would make section and tutorial groups teams (C6, D13).
        $groupings = [0 => get_string('choosedots')];
        foreach (groups_get_all_groupings($courseid) as $grouping) {
            $groupings[$grouping->id] = format_string($grouping->name);
        }
        $mform->addElement('select', 'teamgrouping', get_string('teamgrouping', 'mod_contribution'), $groupings);
        $mform->addHelpButton('teamgrouping', 'teamgrouping', 'mod_contribution');
        $mform->addRule('teamgrouping', null, 'required', null, 'client');
        $mform->setDefault('teamgrouping', 0);
        $managegroups = has_capability('moodle/course:managegroups', context_course::instance($courseid));
        if (count($groupings) === 1) {
            // Teachers who cannot make groups are not sent to a button they do not have (audit item #39).
            $mform->addElement('static', 'teamgroupingnone', '', get_string(
                $managegroups ? 'teamgrouping_none' : 'teamgrouping_none_nomanage',
                'mod_contribution'
            ));
        }
        if ($managegroups) {
            // The "Create teams..." dialogue makes a grouping with its groups and selects it (Section 5.1).
            $mform->addElement(
                'button',
                'createteams',
                get_string('createteams', 'mod_contribution'),
                ['data-action' => 'mod_contribution-createteams']
            );
            $PAGE->requires->js_call_amd('mod_contribution/create_teams', 'init', [$courseid]);
        }

        $mform->addElement('select', 'leadsource', get_string('leadsource', 'mod_contribution'), [
            activity_settings::LEADS_MANUAL => get_string('leadsource_manual', 'mod_contribution'),
            activity_settings::LEADS_ROLE => get_string('leadsource_role', 'mod_contribution'),
        ]);
        $mform->addHelpButton('leadsource', 'leadsource', 'mod_contribution');
        $mform->setDefault('leadsource', activity_settings::LEADS_MANUAL);

        $mform->addElement('select', 'leadroleid', get_string('leadroleid', 'mod_contribution'), $this->get_role_options());
        $mform->addHelpButton('leadroleid', 'leadroleid', 'mod_contribution');
        $mform->hideIf('leadroleid', 'leadsource', 'neq', activity_settings::LEADS_ROLE);

        // Team grade.
        $mform->addElement('header', 'teamgradehdr', get_string('teamgrade', 'mod_contribution'));
        $sources = [];
        foreach (team_grades::SOURCES as $source) {
            $sources[$source] = get_string('teamgradesource_' . $source, 'mod_contribution');
        }
        $mform->addElement('select', 'teamgradesource', get_string('teamgradesource', 'mod_contribution'), $sources);
        $mform->addHelpButton('teamgradesource', 'teamgradesource', 'mod_contribution');
        $mform->setDefault('teamgradesource', activity_settings::TEAMGRADE_MANUAL);

        // Any activity of the course with a grade can supply the team grades (D26); a course has few, so a
        // plain select (D22).
        $activities = [0 => get_string('choosedots')] + gradebook::graded_activities($courseid);
        $mform->addElement('select', 'linkedcmid', get_string('linkedcmid', 'mod_contribution'), $activities);
        $mform->addHelpButton('linkedcmid', 'linkedcmid', 'mod_contribution');
        $mform->hideIf('linkedcmid', 'teamgradesource', 'in', [team_grades::MANUAL, team_grades::FULL]);

        // Grade: core's elements, with the site's "Grade point default" as the maximum of a new activity (QA-02).
        $this->standard_grading_coursemodule_elements();

        // Calculation.
        $mform->addElement('header', 'calculationhdr', get_string('calculation', 'mod_contribution'));
        $mform->addElement('select', 'calculator', get_string('calculator', 'mod_contribution'), calculators::options());
        $mform->addHelpButton('calculator', 'calculator', 'mod_contribution');
        $mform->setDefault('calculator', calculators::DEFAULT);
        foreach (calculators::get_calculators() as $calculator) {
            $calculator->add_settings_fields($mform, 'calculator');
        }

        $missing = [];
        foreach (activity_settings::MISSINGRATER as $option) {
            $missing[$option] = get_string('missingrater_' . $option, 'mod_contribution');
        }
        $mform->addElement('select', 'missingrater', get_string('missingrater', 'mod_contribution'), $missing);
        $mform->addHelpButton('missingrater', 'missingrater', 'mod_contribution');

        $mform->addElement('float', 'factorcapmin', get_string('factorcapmin', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('factorcapmin', 'factorcapmin', 'mod_contribution');
        $mform->setDefault('factorcapmin', activity_settings::FACTOR_MIN_DEFAULT);

        $mform->addElement('float', 'factorcapmax', get_string('factorcapmax', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('factorcapmax', 'factorcapmax', 'mod_contribution');
        $mform->setDefault('factorcapmax', activity_settings::FACTOR_MAX_DEFAULT);

        $mform->addElement('float', 'gradefloor', get_string('gradefloor', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('gradefloor', 'gradefloor', 'mod_contribution');
        $mform->setDefault('gradefloor', 0);
        // The review threshold (M4.1): a factor below it, before the limits, is flagged for a teacher's look.
        $mform->addElement('float', 'reviewbelow', get_string('reviewbelow', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('reviewbelow', 'reviewbelow', 'mod_contribution');
        $mform->setDefault('reviewbelow', activity_settings::REVIEWBELOW_DEFAULT);
        foreach (['factorcapmin', 'factorcapmax', 'gradefloor', 'reviewbelow'] as $field) {
            $mform->addRule($field, null, 'required', null, 'client');
        }
        // The cross-team review mark (SPEC 23.9, RB-11b): its share of every grade, 0 per cent by default, and how it is
        // worked out; each setting's help leads to the page "How the marks are calculated".
        $mform->addElement('float', 'reviewweight', get_string('reviewweight', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('reviewweight', 'reviewweight', 'mod_contribution');
        $mform->setDefault('reviewweight', 0);
        $review = \mod_contribution\local\calculation\review_mark::class;
        $pools = [];
        foreach ($review::POOLS as $pool) {
            $pools[$pool] = get_string('reviewpool_' . $pool, 'mod_contribution');
        }
        $mform->addElement('select', 'reviewpool', get_string('reviewpool', 'mod_contribution'), $pools);
        $mform->addHelpButton('reviewpool', 'reviewpool', 'mod_contribution');
        $mform->setDefault('reviewpool', $review::POOL_TEAM);
        $mform->addElement('text', 'reviewmin', get_string('reviewmin', 'mod_contribution'), ['size' => 4]);
        $mform->setType('reviewmin', PARAM_INT);
        $mform->addHelpButton('reviewmin', 'reviewmin', 'mod_contribution');
        $mform->setDefault('reviewmin', $review::MIN_DEFAULT);
        $mform->addElement('float', 'reviewsdk', get_string('reviewsdk', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('reviewsdk', 'reviewsdk', 'mod_contribution');
        $mform->setDefault('reviewsdk', $review::K_DEFAULT);
        $mform->addElement('advcheckbox', 'reviewfloor', get_string('reviewfloor', 'mod_contribution'));
        $mform->addHelpButton('reviewfloor', 'reviewfloor', 'mod_contribution');
        $mform->setDefault('reviewfloor', 0);
        $mform->addElement('float', 'reviewfloormark', get_string('reviewfloormark', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('reviewfloormark', 'reviewfloormark', 'mod_contribution');
        $mform->setDefault('reviewfloormark', 0);
        $mform->hideIf('reviewfloormark', 'reviewfloor', 'notchecked');
        if (!empty($this->_cm)) {
            $howmarks = new moodle_url('/mod/contribution/results.php', ['id' => $this->_cm->id, 'do' => 'howmarks']);
            $mform->addElement('static', 'howmarks', '', html_writer::link($howmarks, get_string('howmarks', 'mod_contribution')));
        }

        // Participation.
        $mform->addElement('header', 'participationhdr', get_string('participation', 'mod_contribution'));
        $presets = [];
        foreach (activity_settings::POLICY_PRESETS as $preset) {
            $presets[$preset] = get_string('policy_' . $preset, 'mod_contribution');
        }
        $mform->addElement('select', 'policypreset', get_string('policypreset', 'mod_contribution'), $presets);
        $mform->addHelpButton('policypreset', 'policypreset', 'mod_contribution');
        $mform->setDefault('policypreset', activity_settings::POLICY_DEFAULT);

        $mform->addElement('float', 'totalpenaltycap', get_string('totalpenaltycap', 'mod_contribution'), ['size' => 6]);
        $mform->addHelpButton('totalpenaltycap', 'totalpenaltycap', 'mod_contribution');
        $mform->setDefault('totalpenaltycap', activity_settings::PENALTY_CAP_DEFAULT);
        $mform->addRule('totalpenaltycap', null, 'required', null, 'client');

        // Release.
        $mform->addElement('header', 'releasehdr', get_string('release', 'mod_contribution'));
        $mform->addElement('select', 'releasemode', get_string('releasemode', 'mod_contribution'), [
            activity_settings::RELEASE_PERROUND => get_string('releasemode_perround', 'mod_contribution'),
            activity_settings::RELEASE_FINAL => get_string('releasemode_final', 'mod_contribution'),
        ]);
        $mform->addHelpButton('releasemode', 'releasemode', 'mod_contribution');
        $mform->setDefault('releasemode', activity_settings::RELEASE_PERROUND);

        $mform->addElement('date_time_selector', 'hardreleasedate', get_string('hardreleasedate', 'mod_contribution'));
        $mform->addHelpButton('hardreleasedate', 'hardreleasedate', 'mod_contribution');

        // The days for appeals after a release, which also delay adjudication (Section 13.4: 7 by default, 0 turns
        // appeals off; M4.1, D31). A new activity starts at 7; an existing one keeps its own value.
        $mform->addElement('text', 'appealdays', get_string('appealdays', 'mod_contribution'), ['size' => 4]);
        $mform->setType('appealdays', PARAM_INT);
        $mform->addHelpButton('appealdays', 'appealdays', 'mod_contribution');
        $mform->setDefault('appealdays', \mod_contribution\local\appeals\window::DEFAULT_DAYS);

        // The results page (Section 12.4): the sections students see once the round's gates let them.
        $mform->addElement('header', 'resultspagehdr', get_string('resultspage', 'mod_contribution'));
        $mform->addElement('advcheckbox', 'showbreakdown', get_string('showbreakdown', 'mod_contribution'));
        $mform->addHelpButton('showbreakdown', 'showbreakdown', 'mod_contribution');
        $mform->setDefault('showbreakdown', 1);
        $positions = [];
        foreach (activity_settings::POSITIONSHOW as $value) {
            $positions[$value] = get_string('positionshow_' . $value, 'mod_contribution');
        }
        $mform->addElement('select', 'positionshow', get_string('positionshow', 'mod_contribution'), $positions);
        $mform->addHelpButton('positionshow', 'positionshow', 'mod_contribution');
        $mform->setDefault('positionshow', activity_settings::POSITIONSHOW[0]);
        $mform->addElement('advcheckbox', 'show360', get_string('show360', 'mod_contribution'));
        $mform->addHelpButton('show360', 'show360', 'mod_contribution');
        $mform->setDefault('show360', 1);
        // The student's own factor on the class histogram after release (SPEC 23.10): off by default.
        $mform->addElement('advcheckbox', 'showdistribution', get_string('showdistribution', 'mod_contribution'));
        $mform->addHelpButton('showdistribution', 'showdistribution', 'mod_contribution');
        $mform->setDefault('showdistribution', 0);
        // The acknowledgement with an optional action plan (12.4 item 5, M7): off by default.
        $mform->addElement('advcheckbox', 'askack', get_string('askack', 'mod_contribution'));
        $mform->addHelpButton('askack', 'askack', 'mod_contribution');
        $mform->setDefault('askack', 0);

        // Once results are released, a change that works them out again asks for confirmation (DECISIONS M5.1-02).
        if ($this->_instance && activity_settings::has_released_results((int)$this->_instance)) {
            $mform->addElement('header', 'recalculatehdr', get_string('recalculatehdr', 'mod_contribution'));
            $mform->setExpanded('recalculatehdr');
            $mform->addElement('advcheckbox', 'confirmrecalculate', get_string('confirmrecalculate', 'mod_contribution'));
            $mform->addHelpButton('confirmrecalculate', 'confirmrecalculate', 'mod_contribution');
        }

        // The site's defaults, advanced and locked fields (QA-01).
        $this->apply_site_defaults();

        // Standard elements.
        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * The activity being edited as stored, or null when adding one.
     *
     * @return stdClass|null
     */
    protected function stored_activity(): ?stdClass {
        global $DB;
        return $this->_instance ? ($DB->get_record('contribution', ['id' => $this->_instance]) ?: null) : null;
    }

    /**
     * Whether the activity being edited has rounds.
     *
     * @return bool
     */
    protected function has_rounds(): bool {
        global $DB;
        return $this->_instance && $DB->record_exists('contribution_round', ['contributionid' => $this->_instance]);
    }

    /**
     * Fills the form from the chosen template when the teacher pressed "Fill the form from this template" (Section
     * 17.2): its activity settings, the team grouping and the lead role found by name in the course, and the name and
     * description when the template keeps them. The teacher still checks and saves the form; saving makes the rounds.
     *
     * @return void
     */
    public function definition_after_data() {
        parent::definition_after_data();
        $mform = $this->_form;
        if (!$mform->elementExists('applytemplate') || !$mform->getSubmitValue('applytemplate')) {
            return;
        }
        $templateid = (int)$mform->getSubmitValue('templateid');
        $template = $templateid ? \mod_contribution\local\templates\templates::get_if_offered(
            $templateid,
            (int)$this->get_course()->id
        ) : null;
        if (!$template) {
            return;
        }
        $values = \mod_contribution\local\templates\templates::form_values($template, (int)$this->get_course()->id);
        if (isset($values['intro'])) {
            $values['introeditor'] = ['text' => $values['intro'], 'format' => (int)($values['introformat'] ?? FORMAT_HTML)];
        }
        foreach ($values as $field => $value) {
            // A field the site locks keeps the value in force (QA-01).
            if (activity_settings::is_locked($field)) {
                continue;
            }
            if ($mform->elementExists($field) && !in_array($field, ['intro', 'introformat'], true)) {
                $mform->getElement($field)->setValue($field === 'introeditor' ? $value : (string)$value);
            }
        }
    }

    /**
     * Fills the calculators' fields from the stored settings: the activity's own calculator with its
     * settings, the others with their defaults.
     *
     * @param array $defaultvalues The values, by reference.
     * @return void
     */
    public function data_preprocessing(&$defaultvalues) {
        parent::data_preprocessing($defaultvalues);
        foreach (calculators::get_calculators() as $type => $calculator) {
            $stored = ($defaultvalues['calculator'] ?? '') === $type ? ($defaultvalues['calcconfig'] ?? null) : null;
            $defaultvalues += $calculator->config_to_formdata($calculator->decode($stored));
        }
        if ($this->_instance) {
            // The section "Round dates" (SPEC 22.5).
            $defaultvalues += \mod_contribution\local\round_dates::defaults((int)$this->_instance);
        }
    }

    /**
     * The activity's own completion rules (Section 15.1, D28): submit every round one rates in, on time
     * if asked, and, when the activity has a cross-team round, write a contribution statement.
     *
     * @return string[] The names of the elements added.
     */
    public function add_completion_rules() {
        global $DB;
        $mform = $this->_form;
        $suffix = $this->get_suffix();
        $submitall = 'completionsubmitall' . $suffix;
        $ontime = 'completionontime' . $suffix;
        $mform->addElement('checkbox', $submitall, '', get_string('completionsubmitall', 'mod_contribution'));
        $mform->addHelpButton($submitall, 'completionsubmitall', 'mod_contribution');
        $mform->addElement('checkbox', $ontime, '', get_string('completionontime', 'mod_contribution'));
        $mform->addHelpButton($ontime, 'completionontime', 'mod_contribution');
        $mform->disabledIf($ontime, $submitall, 'notchecked');
        $names = [$submitall, $ontime];
        $contribution = $this->_instance ? $DB->get_record('contribution', ['id' => $this->_instance]) : false;
        if ($contribution && \mod_contribution\local\rating\statement::in_use($contribution)) {
            $statement = 'completionstatement' . $suffix;
            $mform->addElement('checkbox', $statement, '', get_string('completionstatement', 'mod_contribution'));
            $mform->addHelpButton($statement, 'completionstatement', 'mod_contribution');
            $names[] = $statement;
        }
        // Acknowledge the results (Section 15.1, M7): only while the activity asks students to acknowledge them.
        $ack = 'completionack' . $suffix;
        $mform->addElement('checkbox', $ack, '', get_string('completionack', 'mod_contribution'));
        $mform->addHelpButton($ack, 'completionack', 'mod_contribution');
        if ($mform->elementExists('askack')) {
            $mform->disabledIf($ack, 'askack', 'notchecked');
        }
        $names[] = $ack;
        return $names;
    }

    /**
     * Whether one of the activity's own completion rules is ticked.
     *
     * @param array $data Submitted values.
     * @return bool
     */
    public function completion_rule_enabled($data) {
        $suffix = $this->get_suffix();
        foreach (activity_settings::COMPLETION_RULES as $rule) {
            if (!empty($data[$rule . $suffix])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Turns the completion rules off when they are not ticked, or completion is not automatic.
     *
     * @param stdClass $data The form's data.
     * @return void
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);
        // A locked field is shown frozen and not submitted: the value in force fills it (QA-01).
        foreach ($this->values_in_force((array)$data) as $field => $value) {
            $data->$field = $value;
        }
        if (empty($data->completionunlocked)) {
            return;
        }
        $suffix = $this->get_suffix();
        $automatic = (int)($data->{'completion' . $suffix} ?? 0) === COMPLETION_TRACKING_AUTOMATIC;
        foreach (activity_settings::COMPLETION_RULES as $rule) {
            if (!$automatic || empty($data->{$rule . $suffix})) {
                $data->{$rule . $suffix} = 0;
            }
        }
        if (empty($data->askack)) {
            // Without the acknowledgement there is nothing to acknowledge (M7).
            $data->{'completionack' . $suffix} = 0;
        }
    }

    /**
     * Validates the submitted settings.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors keyed by element name.
     */
    public function validation($data, $files) {
        global $USER;
        $errors = parent::validation($data, $files);
        $instanceid = empty($data['instance']) ? 0 : (int)$data['instance'];
        // The values in force: a locked field is not in the submitted data (QA-01).
        $data = $this->values_in_force($data) + $data;
        $errors = array_merge($errors, activity_settings::validate($data, (int)$this->get_course()->id, $instanceid));
        $stored = $this->stored_activity();
        if ($stored && $this->_cm) {
            // The rounds' changed dates and network addresses, with the round dialogue's checks, against the final release
            // date this form sets (SPEC 22.5): each error at its field.
            $stored->hardreleasedate = (int)($data['hardreleasedate'] ?? $stored->hardreleasedate);
            $changes = \mod_contribution\local\round_dates::changes($stored, $this->_cm, $data, (int)$USER->id);
            $errors = array_merge($errors, \mod_contribution\local\round_dates::validate($stored, $changes));
        }
        return $errors;
    }

    /**
     * The values of the fields the site locks (QA-01): the site's for a new activity, the stored ones for an existing
     * activity.
     *
     * @param array $data The submitted data (instance).
     * @return array Field => value.
     */
    protected function values_in_force(array $data): array {
        global $DB;
        $locked = activity_settings::locked_values();
        unset($locked['finalreleasedays']);
        $instanceid = (int)($data['instance'] ?? $this->_instance);
        $stored = ($locked && $instanceid) ? $DB->get_record('contribution', ['id' => $instanceid]) : null;
        if ($stored) {
            foreach (array_keys($locked) as $field) {
                $locked[$field] = $stored->$field ?? $locked[$field];
            }
        }
        return $locked;
    }

    /**
     * The site defaults of the activity form (QA-01), as the round dialogue takes the round's: a new activity starts
     * from the site's values, an advanced one is set advanced, a locked one is shown frozen with the value in force
     * (the site's for a new activity, the stored one for an existing activity).
     *
     * @return void
     */
    protected function apply_site_defaults(): void {
        $mform = $this->_form;
        foreach (array_keys(activity_settings::SITE_DEFAULTS) as $field) {
            if (!$mform->elementExists($field)) {
                continue;
            }
            $default = activity_settings::site_default($field);
            $mform->setDefault($field, $default->value);
            if ($default->advanced) {
                $mform->setAdvanced($field);
            }
            if ($default->locked) {
                $mform->freeze($field);
            }
        }
        $mform->setDefault('hardreleasedate', activity_settings::default_final_release());
    }

    /**
     * Lists the roles that can be assigned in a course, for the lead role setting.
     *
     * @return array Role names keyed by role id, led by a "Choose..." entry.
     */
    protected function get_role_options(): array {
        $context = context_course::instance($this->get_course()->id);
        $courseroles = get_roles_for_contextlevels(CONTEXT_COURSE);
        $names = role_get_names($context, ROLENAME_ALIAS, true);
        $options = [0 => get_string('choosedots')];
        foreach ($names as $roleid => $name) {
            if (in_array($roleid, $courseroles)) {
                $options[$roleid] = $name;
            }
        }
        return $options;
    }
}
