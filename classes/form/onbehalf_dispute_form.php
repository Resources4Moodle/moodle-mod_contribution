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

use mod_contribution\local\onbehalf\entries;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * A student disputes an entry made on their behalf (SPEC 21.10): why, with one optional file that supports it (the
 * rules of a request's file). The dispute goes to the teachers who decide it.
 *
 * Custom data: cmid, entryid, mark (the entry's mark, plain text).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class onbehalf_dispute_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', 'dispute');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'entryid', (int)$this->_customdata['entryid']);
        $mform->setType('entryid', PARAM_INT);
        $mform->addElement(
            'static',
            'mark',
            get_string('onbehalf_entry', 'mod_contribution'),
            s((string)($this->_customdata['mark'] ?? ''))
        );
        $mform->addElement(
            'textarea',
            'text',
            get_string('onbehalf_disputetext', 'mod_contribution'),
            ['rows' => 6, 'cols' => 60]
        );
        $mform->setType('text', PARAM_TEXT);
        $mform->addRule('text', null, 'required', null, 'client');
        $mform->addHelpButton('text', 'onbehalf_disputetext', 'mod_contribution');
        $mform->addElement(
            'filemanager',
            'attachment',
            get_string('onbehalf_disputefile', 'mod_contribution'),
            null,
            \mod_contribution\local\participation\excusals::file_options()
        );
        $mform->addHelpButton('attachment', 'onbehalf_disputefile', 'mod_contribution');
        $this->add_action_buttons(true, get_string('onbehalf_disputesend', 'mod_contribution'));
    }

    /**
     * Checks the dispute's length.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $length = \core_text::strlen(trim((string)($data['text'] ?? '')));
        if ($length < entries::MINTEXT || $length > entries::MAXTEXT) {
            $errors['text'] = get_string(
                'err_onbehalf_disputetext',
                'mod_contribution',
                (object)['min' => entries::MINTEXT, 'max' => entries::MAXTEXT]
            );
        }
        return $errors;
    }
}
