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
 * The form that dismisses an integrity flag with a note (Section 11, M6-D3): it says what the flag found and asks why it
 * is dismissed. Sent by POST with the session key; nothing changes on a GET.
 *
 * Custom data: cmid, flagid, summary (what the flag says, plain text).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flag_dismiss_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        foreach (['id' => $this->_customdata['cmid'] ?? 0, 'flagid' => $this->_customdata['flagid'] ?? 0] as $name => $value) {
            $mform->addElement('hidden', $name, (int)$value);
            $mform->setType($name, PARAM_INT);
        }
        $mform->addElement('hidden', 'do', 'dismiss');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement(
            'static',
            'summary',
            get_string('flags_found', 'mod_contribution'),
            s((string)($this->_customdata['summary'] ?? ''))
        );
        $mform->addElement('textarea', 'note', get_string('flags_note', 'mod_contribution'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('note', PARAM_TEXT);
        $mform->addHelpButton('note', 'flags_note', 'mod_contribution');
        $mform->addRule('note', null, 'required', null, 'client');
        $this->add_action_buttons(true, get_string('flags_dismiss', 'mod_contribution'));
    }

    /**
     * A note is needed.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (trim((string)($data['note'] ?? '')) === '') {
            $errors['note'] = get_string('err_flag_note', 'mod_contribution');
        }
        return $errors;
    }
}
