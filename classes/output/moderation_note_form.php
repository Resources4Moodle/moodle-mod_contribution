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

namespace mod_contribution\output;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The note of a moderation step (Section 12.2 as the owner changed it, M6-D2): withhold a comment with a note for the
 * person rated and the rater, give a withheld comment a new note, or show a withheld comment again with a note saying
 * why. The note is required in all three. The comment is shown read-only above the note: there is no field to edit it.
 *
 * Custom data: cmid, comment (the comment's key, local\moderation\comments::key(): never its rating id), mode (withhold,
 * note or show), filters ({roundid, groupid, marked, state}) and page of the list to come back to, html (the comment,
 * escaped by the caller), current (the note in force, or '').
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderation_note_form extends \moodleform {
    /** @var string[] The modes: withhold a comment, give a withheld one a new note, show a withheld one again. */
    const MODES = ['withhold', 'note', 'show'];

    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $data = $this->_customdata;
        $mode = in_array($data['mode'] ?? '', self::MODES, true) ? $data['mode'] : 'withhold';
        $mform->addElement('hidden', 'id', (int)$data['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', $mode === 'show' ? 'approve' : 'withhold');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'comment', (string)($data['comment'] ?? ''));
        $mform->setType('comment', PARAM_ALPHANUMEXT);
        // The list to come back to: its filters and page.
        $filters = (array)($data['filters'] ?? []) + ['roundid' => 0, 'groupid' => 0, 'marked' => 0, 'state' => ''];
        $types = ['roundid' => PARAM_INT, 'groupid' => PARAM_INT, 'marked' => PARAM_INT, 'state' => PARAM_ALPHA];
        foreach ($types as $name => $type) {
            $mform->addElement('hidden', $name, $filters[$name]);
            $mform->setType($name, $type);
        }
        $mform->addElement('hidden', 'page', (int)($data['page'] ?? 0));
        $mform->setType('page', PARAM_INT);

        // The comment as written, read-only: a comment is never edited (M6-D2).
        $mform->addElement('static', 'commenttext', get_string('moderation_comment', 'mod_contribution'), (string)$data['html']);
        if ((string)($data['current'] ?? '') !== '') {
            $mform->addElement('static', 'current', get_string('moderation_notelabel', 'mod_contribution'), s($data['current']));
        }
        $field = $mode === 'show' ? 'moderation_shownote' : 'moderation_note';
        $mform->addElement('textarea', 'note', get_string($field, 'mod_contribution'), ['rows' => 4, 'cols' => 60]);
        $mform->setType('note', PARAM_TEXT);
        $mform->addHelpButton('note', $field, 'mod_contribution');
        $mform->addRule('note', null, 'required', null, 'client');
        $this->add_action_buttons(true, get_string('moderation_submit_' . $mode, 'mod_contribution'));
    }

    /**
     * The note is required, and more than spaces.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (trim((string)($data['note'] ?? '')) === '') {
            $errors['note'] = get_string('required');
        }
        return $errors;
    }
}
