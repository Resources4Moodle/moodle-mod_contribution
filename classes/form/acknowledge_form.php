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

use mod_contribution\local\results\acknowledgement;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Acknowledging one's results with an optional action plan (Section 12.4 item 5, M7), on the student's results page.
 *
 * Custom data: cmid, ack (the person's acknowledgement, or null).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class acknowledge_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $ack = $this->_customdata['ack'] ?? null;
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', 'acknowledge');
        $mform->setType('do', PARAM_ALPHA);
        $size = ['rows' => 4, 'cols' => 60, 'maxlength' => acknowledgement::ACTIONPLAN_MAX];
        $mform->addElement('textarea', 'actionplan', get_string('ack_actionplan', 'mod_contribution'), $size);
        $mform->setType('actionplan', PARAM_TEXT);
        $mform->addHelpButton('actionplan', 'ack_actionplan', 'mod_contribution');
        if ($ack) {
            $mform->setDefault('actionplan', (string)$ack->actionplan);
        }
        $this->add_action_buttons(false, get_string($ack ? 'ack_update' : 'ack_button', 'mod_contribution'));
    }

    /**
     * Checks the length of the action plan.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (\core_text::strlen(trim((string)($data['actionplan'] ?? ''))) > acknowledgement::ACTIONPLAN_MAX) {
            $errors['actionplan'] = get_string('err_ack_toolong', 'mod_contribution', acknowledgement::ACTIONPLAN_MAX);
        }
        return $errors;
    }
}
