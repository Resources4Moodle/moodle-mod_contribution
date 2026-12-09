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

use mod_contribution\local\appeals\appeals;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * A student appeals against their released result (Section 13.4): what they ask the teachers to look at again, and
 * why, with one optional file that supports it. The appeal goes to the teachers who decide it.
 *
 * Custom data: cmid, summary (lines {label, html} shown first: the result as it stands and until when the student may
 * appeal; the html escaped by the caller).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeal_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', 'appeal');
        $mform->setType('do', PARAM_ALPHA);
        foreach ((array)($this->_customdata['summary'] ?? []) as $i => $line) {
            $mform->addElement('static', 'summary' . $i, s((string)$line['label']), (string)$line['html']);
        }
        $mform->addElement('textarea', 'text', get_string('appeals_text', 'mod_contribution'), ['rows' => 6, 'cols' => 60]);
        $mform->setType('text', PARAM_TEXT);
        $mform->addRule('text', null, 'required', null, 'client');
        $mform->addHelpButton('text', 'appeals_text', 'mod_contribution');
        $mform->addElement(
            'filemanager',
            'attachment',
            get_string('appeals_file', 'mod_contribution'),
            null,
            appeals::file_options()
        );
        $mform->addHelpButton('attachment', 'appeals_file', 'mod_contribution');
        $this->add_action_buttons(true, get_string('appeals_send', 'mod_contribution'));
    }

    /**
     * Checks the appeal's length.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $length = \core_text::strlen(trim((string)($data['text'] ?? '')));
        if ($length < appeals::MINTEXT) {
            $errors['text'] = get_string('appeals_err_text', 'mod_contribution', appeals::MINTEXT);
        } else if ($length > appeals::MAXTEXT) {
            $errors['text'] = get_string('appeals_err_toolong', 'mod_contribution', appeals::MAXTEXT);
        }
        return $errors;
    }
}
