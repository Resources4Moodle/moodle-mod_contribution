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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The team grades typed in the activity (team grade source "manual"; DECISIONS M4-02): one box per
 * team, out of the activity's maximum; an empty box removes the team's grade.
 *
 * Custom data: cmid, teams (groupid => name), grades (groupid => grade), max.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_grades_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $data = $this->_customdata;
        $mform->addElement('hidden', 'id', $data['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', 'teamgrades');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('static', 'teamgradesintro', '', get_string(
            'teamgrades_intro',
            'mod_contribution',
            format_float((float)$data['max'], -1)
        ));
        foreach ($data['teams'] as $groupid => $name) {
            $element = 'grade[' . (int)$groupid . ']';
            $mform->addElement('text', $element, $name, ['size' => 6]);
            $mform->setType($element, PARAM_RAW_TRIMMED);
            if (isset($data['grades'][$groupid])) {
                $mform->setDefault($element, format_float((float)$data['grades'][$groupid], -1));
            }
        }
        $this->add_action_buttons(true, get_string('teamgrades_save', 'mod_contribution'));
    }

    /**
     * Each grade, when given, is a number from 0 to the maximum.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        foreach ((array)($data['grade'] ?? []) as $groupid => $value) {
            if (trim((string)$value) === '') {
                continue;
            }
            $grade = unformat_float((string)$value, true);
            if ($grade === false || $grade === null || $grade < 0 || $grade > (float)$this->_customdata['max']) {
                $errors['grade[' . (int)$groupid . ']'] = get_string(
                    'err_teamgrade_range',
                    'mod_contribution',
                    format_float((float)$this->_customdata['max'], -1)
                );
            }
        }
        return $errors;
    }

    /**
     * The grades typed, when the form was sent: groupid => grade, or null for an empty box.
     *
     * @return array|null
     */
    public function get_grades(): ?array {
        $data = $this->get_data();
        if (!$data) {
            return null;
        }
        $out = [];
        foreach ((array)($data->grade ?? []) as $groupid => $value) {
            $out[(int)$groupid] = trim((string)$value) === '' ? null : (float)unformat_float((string)$value, true);
        }
        return $out;
    }
}
