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
 * A teacher's decision on an extension or excusal (Section 9.8): approve a request (an extension's dates may
 * be changed), reject it, or revoke one approved, with a note to the student (required to reject or revoke).
 *
 * Custom data: cmid, excusal (the row), decision (approve, reject or revoke), summary (lines {label, html} of what is
 * decided, shown first; the html is escaped by the caller).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusal_decision_form extends \moodleform {
    /** @var string[] The decisions. */
    const DECISIONS = ['approve', 'reject', 'revoke'];

    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $row = $this->_customdata['excusal'];
        $decision = (string)$this->_customdata['decision'];
        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', 'decide');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'excusalid', (int)$row->id);
        $mform->setType('excusalid', PARAM_INT);
        $mform->addElement('hidden', 'decision', $decision);
        $mform->setType('decision', PARAM_ALPHA);
        // What is being decided (audit item #37): who or which team, the round, the kind, the dates asked for,
        // the reason and the file.
        foreach ((array)($this->_customdata['summary'] ?? []) as $i => $line) {
            $mform->addElement('static', 'summary' . $i, s((string)$line['label']), (string)$line['html']);
        }
        if ($decision === 'approve' && $row->kind === excusals::EXTENSION) {
            $mform->addElement(
                'date_time_selector',
                'newdue',
                get_string('excusal_newdue', 'mod_contribution'),
                ['optional' => true]
            );
            $mform->addHelpButton('newdue', 'excusal_newdue', 'mod_contribution');
            $mform->setDefault('newdue', (int)$row->newdue);
            $mform->addElement(
                'date_time_selector',
                'newcutoff',
                get_string('excusal_newcutoff', 'mod_contribution'),
                ['optional' => true]
            );
            $mform->addHelpButton('newcutoff', 'excusal_newcutoff', 'mod_contribution');
            $mform->setDefault('newcutoff', (int)$row->newcutoff);
        }
        $mform->addElement('textarea', 'note', get_string('excusal_note', 'mod_contribution'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('note', PARAM_TEXT);
        $mform->addHelpButton('note', 'excusal_note', 'mod_contribution');
        if ($decision !== 'approve') {
            $mform->addRule('note', null, 'required', null, 'client');
        }
        $this->add_action_buttons(true, get_string('excusal_do_' . $decision, 'mod_contribution'));
    }

    /**
     * A note is needed to reject or revoke.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (($data['decision'] ?? '') !== 'approve' && trim((string)($data['note'] ?? '')) === '') {
            $errors['note'] = get_string('required');
        }
        return $errors;
    }
}
