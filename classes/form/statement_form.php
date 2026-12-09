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

use mod_contribution\local\rating\statement;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The contribution statement form (Section 8.5): rich text with files, the warning not to include
 * one's name, and the checks of statement::check() (length, the author's own names).
 *
 * Custom data: cmid, context, user (the author: firstname, lastname, username).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statement_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement(
            'editor',
            'statement_editor',
            get_string('statement', 'mod_contribution'),
            ['rows' => 10],
            statement::editor_options($this->_customdata['context'])
        );
        $mform->setType('statement_editor', PARAM_RAW);
        $mform->addHelpButton('statement_editor', 'statement', 'mod_contribution');
        $mform->addElement('static', 'statementwarning', '', \html_writer::div(
            s(get_string('statement_warning', 'mod_contribution')),
            'alert alert-warning py-2 mb-0'
        ));
        $this->add_action_buttons(true, get_string('statement_save', 'mod_contribution'));
    }

    /**
     * Checks the statement: not too long, and free of the author's names.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $text = (string)($data['statement_editor']['text'] ?? '');
        if ($problem = statement::check($text, $this->_customdata['user'])) {
            $errors['statement_editor'] = $problem;
        }
        return $errors;
    }
}
