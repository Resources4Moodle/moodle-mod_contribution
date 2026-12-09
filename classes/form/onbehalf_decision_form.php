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
use mod_contribution\local\review\overrides;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * A teacher decides the dispute of an entry made on a student's behalf (SPEC 21.10): keep it, with a reason the student
 * is told, or void it, with a reason (a change of results: at least the review's 20 characters; under the four-eyes
 * rule another teacher approves it); or rejects a void another teacher proposed, with a note.
 *
 * Custom data: cmid, entryid, decision (DECISIONS), summary (lines {label, html}, the html escaped by the caller).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class onbehalf_decision_form extends \moodleform {
    /** @var string Keep the entry. */
    const KEEP = 'keep';
    /** @var string Void the entry. */
    const VOID = 'void';
    /** @var string Reject a void another teacher proposed (with a note). */
    const REJECTVOID = 'rejectvoid';
    /** @var string[] The decisions. */
    const DECISIONS = [self::KEEP, self::VOID, self::REJECTVOID];

    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $decision = (string)$this->_customdata['decision'];
        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', $decision);
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'entryid', (int)$this->_customdata['entryid']);
        $mform->setType('entryid', PARAM_INT);
        foreach ((array)($this->_customdata['summary'] ?? []) as $i => $line) {
            $mform->addElement('static', 'summary' . $i, s((string)$line['label']), (string)$line['html']);
        }
        $mform->addElement(
            'textarea',
            'reason',
            get_string('onbehalf_decisionreason', 'mod_contribution'),
            ['rows' => 4, 'cols' => 60]
        );
        $mform->setType('reason', PARAM_TEXT);
        $mform->addRule('reason', null, 'required', null, 'client');
        $mform->addHelpButton('reason', 'onbehalf_decisionreason', 'mod_contribution');
        $this->add_action_buttons(true, get_string('onbehalf_do_' . $decision, 'mod_contribution'));
    }

    /**
     * Checks the reason's length: a void, as a change of results, needs the review's 20 characters.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $min = ($this->_customdata['decision'] ?? '') === self::VOID ? overrides::MINREASON : entries::MINTEXT;
        $length = \core_text::strlen(trim((string)($data['reason'] ?? '')));
        if ($length < $min || $length > entries::MAXTEXT) {
            $errors['reason'] = get_string(
                'err_onbehalf_decisionreason',
                'mod_contribution',
                (object)['min' => $min, 'max' => entries::MAXTEXT]
            );
        }
        return $errors;
    }
}
