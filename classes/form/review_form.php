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

use mod_contribution\local\review\overrides;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The review page's form for one change to a person's result (M4.1): adjust the factor, set the grade,
 * leave a rating out or count it again, take an override away, mark as reviewed, adjudicate, reopen. It
 * says what will change, asks for the value where there is one, and for the reason, which is required
 * for every change of a value and for reopening, and optional (a note) for marking as reviewed and
 * adjudicating. The form is sent by POST with the session key; nothing changes on a GET.
 *
 * Custom data: cmid, userid, do (one of DOS), roundid, rater (the rater's handle, local\review\details::handle()),
 * overrideid (the proposal decided on), summary (what will change, plain text), value (the current value), min and max
 * (the value's range).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_form extends \moodleform {
    /** @var string[] The changes the form makes; the last three decide on a proposal (Section 13.3, M6). */
    const DOS = ['factor', 'grade', 'exclude', 'include', 'removefactor', 'removegrade', 'reviewed', 'adjudicate', 'reopen',
        'withdraw', 'approveproposal', 'rejectproposal'];

    /** @var string[] The changes whose note is optional. */
    const OPTIONAL_NOTE = ['reviewed', 'adjudicate', 'withdraw', 'approveproposal'];

    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $do = (string)($this->_customdata['do'] ?? '');
        if (!in_array($do, self::DOS, true)) {
            throw new \coding_exception('Unknown change ' . $do);
        }
        $hidden = ['id' => $this->_customdata['cmid'] ?? 0, 'userid' => $this->_customdata['userid'] ?? 0,
            'roundid' => $this->_customdata['roundid'] ?? 0, 'overrideid' => $this->_customdata['overrideid'] ?? 0];
        foreach ($hidden as $name => $value) {
            $mform->addElement('hidden', $name, (int)$value);
            $mform->setType($name, PARAM_INT);
        }
        // The rater of a rating left out or counted again, by their handle: never their user id (audit item #11).
        $mform->addElement('hidden', 'rater', (string)($this->_customdata['rater'] ?? ''));
        $mform->setType('rater', PARAM_ALPHANUM);
        $mform->addElement('hidden', 'do', $do);
        $mform->setType('do', PARAM_ALPHA);
        $summary = s((string)($this->_customdata['summary'] ?? ''));
        $mform->addElement('static', 'summary', get_string('review_change', 'mod_contribution'), $summary);

        if ($do === 'factor' || $do === 'grade') {
            $mform->addElement('float', 'value', get_string('review_value_' . $do, 'mod_contribution'), ['size' => 8]);
            $mform->addHelpButton('value', 'review_value_' . $do, 'mod_contribution');
            $mform->addRule('value', null, 'required', null, 'client');
            if (isset($this->_customdata['value']) && $this->_customdata['value'] !== null) {
                $mform->setDefault('value', round((float)$this->_customdata['value'], 2));
            }
        }
        $optional = in_array($do, self::OPTIONAL_NOTE, true);
        $label = $optional ? 'review_note' : 'review_reason';
        $mform->addElement('textarea', 'reason', get_string($label, 'mod_contribution'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addHelpButton('reason', $label, 'mod_contribution');
        if (!$optional) {
            $mform->addRule('reason', null, 'required', null, 'client');
        }
        $this->add_action_buttons(true, get_string('review_submit_' . $do, 'mod_contribution'));
    }

    /**
     * Checks the value's range and the reason's length.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $do = (string)($this->_customdata['do'] ?? '');
        if (($do === 'factor' || $do === 'grade') && isset($data['value'])) {
            $min = (float)($this->_customdata['min'] ?? 0);
            $max = (float)($this->_customdata['max'] ?? 0);
            if ((float)$data['value'] < $min - 0.000005 || (float)$data['value'] > $max + 0.000005) {
                $errors['value'] = get_string('err_review_range', 'mod_contribution', (object)['min' => format_float($min, 2),
                    'max' => format_float($max, 2)]);
            }
        }
        $length = \core_text::strlen(trim((string)($data['reason'] ?? '')));
        if (!in_array($do, self::OPTIONAL_NOTE, true) && $length < overrides::MINREASON) {
            $errors['reason'] = get_string('err_review_reason', 'mod_contribution', overrides::MINREASON);
        }
        return $errors;
    }
}
