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
 * The confirmation of "Re-allocate the people affected" (Section 6.3, finding C7), with the tick box
 * "Tell the raters who get new people to rate" (owner's decision D23), which starts from the round's
 * setting. Sent by POST with the session key.
 *
 * Custom data: cmid, roundid, notify (the round's setting).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reallocate_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'roundid', $this->_customdata['roundid']);
        $mform->setType('roundid', PARAM_INT);
        $mform->addElement('hidden', 'do', 'reallocate');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'confirm', 1);
        $mform->setType('confirm', PARAM_BOOL);
        $mform->addElement('advcheckbox', 'notify', get_string('pairnotify', 'mod_contribution'));
        $mform->addHelpButton('notify', 'pairnotify', 'mod_contribution');
        $mform->setDefault('notify', empty($this->_customdata['notify']) ? 0 : 1);
        $this->add_action_buttons(true, get_string('confirm_button_reallocate', 'mod_contribution'));
    }
}
