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

use mod_contribution\local\templates\templates;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The forms of the templates page (Section 17.2): saving the activity as a template, renaming a template, importing a
 * template from a .json file.
 *
 * Custom data: cmid, mode (save, rename or import), levels (the levels the person may use: templates::COURSE, SITE),
 * template (the template renamed, for rename).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class template_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $mode = $this->_customdata['mode'];
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', $mode);
        $mform->setType('do', PARAM_ALPHA);
        if ($mode === 'rename') {
            $mform->addElement('hidden', 'templateid', (int)$this->_customdata['template']->id);
            $mform->setType('templateid', PARAM_INT);
        }
        if ($mode === 'import') {
            $options = ['accepted_types' => ['.json'], 'maxbytes' => \mod_contribution\local\templates\template_schema::MAX_BYTES];
            $mform->addElement('filepicker', 'templatefile', get_string('template_file', 'mod_contribution'), null, $options);
            $mform->addRule('templatefile', null, 'required', null, 'client');
            $mform->addHelpButton('templatefile', 'template_file', 'mod_contribution');
        }
        $mform->addElement('text', 'name', get_string('template_name', 'mod_contribution'), ['size' => 50]);
        $mform->setType('name', PARAM_TEXT);
        $mform->addHelpButton('name', 'template_name', 'mod_contribution');
        if ($mode !== 'import') {
            $mform->addRule('name', null, 'required', null, 'client');
        }
        $mform->addRule('name', get_string('maximumchars', '', templates::NAME_MAX), 'maxlength', templates::NAME_MAX, 'client');
        $size = ['rows' => 3, 'cols' => 60];
        $mform->addElement('textarea', 'description', get_string('template_description', 'mod_contribution'), $size);
        $mform->setType('description', PARAM_TEXT);
        $mform->addHelpButton('description', 'template_description', 'mod_contribution');
        if ($mode === 'rename') {
            $mform->setDefault('name', (string)$this->_customdata['template']->name);
            $mform->setDefault('description', (string)$this->_customdata['template']->description);
        }
        if ($mode !== 'rename') {
            $levels = [];
            foreach ($this->_customdata['levels'] as $level) {
                $levels[$level] = get_string('template_level_' . $level, 'mod_contribution');
            }
            $mform->addElement('select', 'level', get_string('template_level', 'mod_contribution'), $levels);
            $mform->addHelpButton('level', 'template_level', 'mod_contribution');
        }
        if ($mode === 'save') {
            $mform->addElement('advcheckbox', 'withname', get_string('template_withname', 'mod_contribution'));
            $mform->addHelpButton('withname', 'template_withname', 'mod_contribution');
        }
        $this->add_action_buttons(true, get_string('template_submit_' . $mode, 'mod_contribution'));
    }
}
