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

use mod_contribution\local\participation\excusals;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * A student asks for an extension or to be excused from a round (Section 9.8): the round, what they ask for,
 * the due date they ask for (an extension), a reason and an optional file. The request goes to the teachers.
 *
 * Custom data: cmid, rounds (roundid => name: the rounds they may ask in), defaultdue (the date first shown: a day after
 * the latest due date of those rounds).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusal_request_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', 'request');
        $mform->setType('do', PARAM_ALPHA);
        $rounds = $this->_customdata['rounds'];
        $mform->addElement('select', 'roundid', get_string('excusal_requestround', 'mod_contribution'), $rounds);
        $mform->addHelpButton('roundid', 'excusal_requestround', 'mod_contribution');
        $mform->addElement('select', 'kind', get_string('excusal_requestkind', 'mod_contribution'), [
            excusals::EXTENSION => get_string('excusal_kind_' . excusals::EXTENSION, 'mod_contribution'),
            excusals::EXCUSED => get_string('excusal_kind_' . excusals::EXCUSED, 'mod_contribution'),
        ]);
        $mform->addHelpButton('kind', 'excusal_requestkind', 'mod_contribution');
        $mform->addElement('date_time_selector', 'newdue', get_string('excusal_askdue', 'mod_contribution'));
        $mform->addHelpButton('newdue', 'excusal_askdue', 'mod_contribution');
        $mform->setDefault('newdue', (int)($this->_customdata['defaultdue'] ?? time() + DAYSECS));
        $mform->hideIf('newdue', 'kind', 'eq', excusals::EXCUSED);
        $label = get_string('excusal_requestreason', 'mod_contribution');
        $mform->addElement('textarea', 'reason', $label, ['rows' => 4, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addRule('reason', null, 'required', null, 'client');
        $mform->addHelpButton('reason', 'excusal_requestreason', 'mod_contribution');
        $mform->addElement(
            'filemanager',
            'attachment',
            get_string('excusal_file', 'mod_contribution'),
            null,
            excusals::file_options()
        );
        $mform->addHelpButton('attachment', 'excusal_file', 'mod_contribution');
        $this->add_action_buttons(true, get_string('excusal_send', 'mod_contribution'));
    }

    /**
     * Checks the reason.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (trim((string)($data['reason'] ?? '')) === '') {
            $errors['reason'] = get_string('required');
        }
        return $errors;
    }
}
