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
use context_course;
use core_form\dynamic_form;
use mod_contribution\local\teams_creator;
use moodle_url;

/**
 * The "Create teams..." dialogue of the activity form: makes a grouping with its groups, at random, from a list, or
 * empty for self-selection.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class create_teams_form extends dynamic_form {
    /** @var string Random teams. */
    const METHOD_RANDOM = 'random';
    /** @var string Teams from a list. */
    const METHOD_LIST = 'list';
    /** @var string Empty teams. */
    const METHOD_EMPTY = 'empty';

    /**
     * The course's context.
     *
     * @return context
     */
    protected function get_context_for_dynamic_submission(): context {
        return context_course::instance($this->optional_param('courseid', 0, PARAM_INT));
    }

    /**
     * Only users who can manage the course's groups.
     *
     * @return void
     */
    protected function check_access_for_dynamic_submission(): void {
        require_capability('moodle/course:managegroups', $this->get_context_for_dynamic_submission());
    }

    /**
     * The course's groups page.
     *
     * @return moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): moodle_url {
        return new moodle_url('/group/index.php', ['id' => $this->optional_param('courseid', 0, PARAM_INT)]);
    }

    /**
     * The defaults.
     *
     * @return void
     */
    public function set_data_for_dynamic_submission(): void {
        $this->set_data([
            'courseid' => $this->optional_param('courseid', 0, PARAM_INT),
            'groupingname' => self::free_grouping_name($this->optional_param('courseid', 0, PARAM_INT)),
            'method' => self::METHOD_RANDOM,
            'by' => teams_creator::BY_MEMBERS,
            'number' => 4,
            'pattern' => get_string('createteams_defaultpattern', 'mod_contribution'),
            'emptycount' => 5,
            'onexisting' => teams_creator::EXISTING_REFUSE,
        ]);
    }

    /**
     * A grouping name not yet used in the course: "Project teams", "Project teams 2"...
     *
     * @param int $courseid The course.
     * @return string
     */
    public static function free_grouping_name(int $courseid): string {
        global $DB;
        $base = get_string('createteams_defaultgrouping', 'mod_contribution');
        $name = $base;
        for ($i = 2; $DB->record_exists('groupings', ['courseid' => $courseid, 'name' => $name]); $i++) {
            $name = $base . ' ' . $i;
        }
        return $name;
    }

    /**
     * Makes the teams.
     *
     * @return array {groupingid, groupingname (plain, for the list), teams, members, message (markup), skipped}
     */
    public function process_dynamic_submission() {
        $data = $this->get_data();
        $courseid = (int)$data->courseid;
        $onexisting = (string)($data->onexisting ?? teams_creator::EXISTING_REFUSE);
        if ($data->method === self::METHOD_LIST) {
            $result = teams_creator::from_list($courseid, $data->groupingname, (string)$data->list);
        } else if ($data->method === self::METHOD_EMPTY) {
            $result = teams_creator::empty_teams(
                $courseid,
                $data->groupingname,
                (int)$data->emptycount,
                (string)$data->pattern,
                $onexisting
            );
        } else {
            $result = teams_creator::random(
                $courseid,
                $data->groupingname,
                (string)$data->by,
                (int)$data->number,
                (string)$data->pattern,
                null,
                $onexisting
            );
        }
        $message = get_string('createteams_done', 'mod_contribution', (object)[
            'grouping' => format_string($result->groupingname), 'teams' => count($result->groups), 'members' => $result->members,
        ]);
        if ($result->reused) {
            $message .= ' ' . get_string('createteams_reused', 'mod_contribution', (object)['count' => count($result->reused),
                'names' => s(implode(', ', $result->reused))]);
        }
        if ($result->errors) {
            // Every skipped line with its reason; the lines are escaped where they are made.
            $message .= ' ' . get_string('createteams_skipped', 'mod_contribution', count($result->errors))
                . \html_writer::alist($result->errors);
        }
        return [
            'groupingid' => $result->groupingid,
            // The script puts it into the list as text, where escape codes would show.
            'groupingname' => format_string($result->groupingname, true, ['escape' => false]),
            'teams' => count($result->groups),
            'members' => $result->members,
            'message' => $message,
            'skipped' => count($result->errors),
        ];
    }

    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('static', 'intro', '', get_string('createteams_intro', 'mod_contribution'));

        $mform->addElement('text', 'groupingname', get_string('createteams_groupingname', 'mod_contribution'), ['size' => 30]);
        $mform->setType('groupingname', PARAM_TEXT);
        $mform->addRule('groupingname', null, 'required', null, 'client');
        $mform->addHelpButton('groupingname', 'createteams_groupingname', 'mod_contribution');

        $mform->addElement('select', 'method', get_string('createteams_method', 'mod_contribution'), [
            self::METHOD_RANDOM => get_string('createteams_method_random', 'mod_contribution'),
            self::METHOD_LIST => get_string('createteams_method_list', 'mod_contribution'),
            self::METHOD_EMPTY => get_string('createteams_method_empty', 'mod_contribution'),
        ]);
        $mform->addHelpButton('method', 'createteams_method', 'mod_contribution');

        $mform->addElement('select', 'by', get_string('createteams_by', 'mod_contribution'), [
            teams_creator::BY_MEMBERS => get_string('createteams_by_members', 'mod_contribution'),
            teams_creator::BY_TEAMS => get_string('createteams_by_teams', 'mod_contribution'),
        ]);
        $mform->addHelpButton('by', 'createteams_by', 'mod_contribution');
        $mform->hideIf('by', 'method', 'neq', self::METHOD_RANDOM);
        $mform->addElement('text', 'number', get_string('createteams_number', 'mod_contribution'), ['size' => 4]);
        $mform->setType('number', PARAM_INT);
        $mform->hideIf('number', 'method', 'neq', self::METHOD_RANDOM);

        $mform->addElement('text', 'emptycount', get_string('createteams_emptycount', 'mod_contribution'), ['size' => 4]);
        $mform->setType('emptycount', PARAM_INT);
        $mform->hideIf('emptycount', 'method', 'neq', self::METHOD_EMPTY);

        $mform->addElement('text', 'pattern', get_string('createteams_pattern', 'mod_contribution'), ['size' => 20]);
        $mform->setType('pattern', PARAM_TEXT);
        $mform->addHelpButton('pattern', 'createteams_pattern', 'mod_contribution');
        $mform->hideIf('pattern', 'method', 'eq', self::METHOD_LIST);

        $mform->addElement('select', 'onexisting', get_string('createteams_onexisting', 'mod_contribution'), [
            teams_creator::EXISTING_REFUSE => get_string('createteams_onexisting_refuse', 'mod_contribution'),
            teams_creator::EXISTING_SUFFIX => get_string('createteams_onexisting_suffix', 'mod_contribution'),
        ]);
        $mform->addHelpButton('onexisting', 'createteams_onexisting', 'mod_contribution');
        $mform->hideIf('onexisting', 'method', 'eq', self::METHOD_LIST);

        $mform->addElement('textarea', 'list', get_string('createteams_list', 'mod_contribution'), ['rows' => 8, 'cols' => 50]);
        $mform->setType('list', PARAM_RAW);
        $mform->addHelpButton('list', 'createteams_list', 'mod_contribution');
        $mform->hideIf('list', 'method', 'neq', self::METHOD_LIST);
    }

    /**
     * Checks the request.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        global $DB;
        $errors = parent::validation($data, $files);
        $courseid = (int)($data['courseid'] ?? 0);
        $name = trim((string)($data['groupingname'] ?? ''));
        if ($name === '') {
            $errors['groupingname'] = get_string('required');
        } else if ($DB->record_exists('groupings', ['courseid' => $courseid, 'name' => $name])) {
            $errors['groupingname'] = get_string('err_createteams_groupingexists', 'mod_contribution', s($name));
        }
        $method = $data['method'] ?? self::METHOD_RANDOM;
        $count = 0;
        if ($method === self::METHOD_RANDOM) {
            $students = count(teams_creator::students($courseid));
            if ((int)($data['number'] ?? 0) < 1) {
                $errors['number'] = get_string('err_createteams_count', 'mod_contribution');
            } else if (!$students) {
                $errors['number'] = get_string('err_createteams_nostudents', 'mod_contribution');
            }
            $count = teams_creator::team_count($students, (string)($data['by'] ?? ''), (int)($data['number'] ?? 0));
        } else if ($method === self::METHOD_EMPTY && ((int)($data['emptycount'] ?? 0) < 1 || (int)$data['emptycount'] > 500)) {
            $errors['emptycount'] = get_string('err_createteams_count', 'mod_contribution');
        } else if ($method === self::METHOD_EMPTY) {
            $count = (int)$data['emptycount'];
        } else if ($method === self::METHOD_LIST && trim((string)($data['list'] ?? '')) === '') {
            $errors['list'] = get_string('err_createteams_emptylist', 'mod_contribution');
        }
        // Names already taken are refused unless the teacher chose to add a number.
        if ($count && ($data['onexisting'] ?? teams_creator::EXISTING_REFUSE) !== teams_creator::EXISTING_SUFFIX) {
            $taken = teams_creator::taken_names($courseid, teams_creator::names((string)($data['pattern'] ?? ''), $count));
            if ($taken) {
                $errors['pattern'] = get_string('err_createteams_groupexists', 'mod_contribution', s(implode(', ', $taken)));
            }
        }
        return $errors;
    }
}
