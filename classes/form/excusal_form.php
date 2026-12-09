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
 * A teacher grants an extension or an excusal in one round (Section 9.8): to people and to whole teams,
 * several at once, with a reason. People are chosen in a type-to-search box (D22) once the round has opened
 * (its snapshot holds them); teams at any time.
 *
 * Custom data: cmid, roundid, opened (whether the round has opened).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusal_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $cmid = (int)$this->_customdata['cmid'];
        $roundid = (int)$this->_customdata['roundid'];
        $mform->addElement('hidden', 'id', $cmid);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'roundid', $roundid);
        $mform->setType('roundid', PARAM_INT);
        $mform->addElement('hidden', 'do', 'grant');
        $mform->setType('do', PARAM_ALPHA);

        $mform->addElement('select', 'kind', get_string('excusal_kind', 'mod_contribution'), [
            excusals::EXTENSION => get_string('excusal_kind_' . excusals::EXTENSION, 'mod_contribution'),
            excusals::EXCUSED => get_string('excusal_kind_' . excusals::EXCUSED, 'mod_contribution'),
        ]);
        $mform->addHelpButton('kind', 'excusal_kind', 'mod_contribution');

        $search = ['ajax' => 'mod_contribution/form_search', 'data-cmid' => $cmid, 'data-roundid' => $roundid,
            'multiple' => true];
        if (!empty($this->_customdata['opened'])) {
            $mform->addElement('autocomplete', 'userids', get_string('excusal_people', 'mod_contribution'), [], $search + [
                'data-search' => 'people',
                'noselectionstring' => get_string('searchperson_none', 'mod_contribution'),
                'valuehtmlcallback' => [pair_form::class, 'person_label'],
            ]);
            $mform->setType('userids', PARAM_INT);
            $mform->addHelpButton('userids', 'excusal_people', 'mod_contribution');
        } else {
            $mform->addElement(
                'static',
                'peoplelater',
                get_string('excusal_people', 'mod_contribution'),
                get_string('excusal_peoplelater', 'mod_contribution')
            );
        }
        $mform->addElement('autocomplete', 'groupids', get_string('excusal_teams', 'mod_contribution'), [], $search + [
            'data-search' => 'teams',
            'data-scope' => 'round',
            'noselectionstring' => get_string('searchteam_none', 'mod_contribution'),
            'valuehtmlcallback' => [pair_form::class, 'team_label'],
        ]);
        $mform->setType('groupids', PARAM_INT);
        $mform->addHelpButton('groupids', 'excusal_teams', 'mod_contribution');

        $mform->addElement('date_time_selector', 'newdue', get_string('excusal_newdue', 'mod_contribution'), ['optional' => true]);
        $mform->addHelpButton('newdue', 'excusal_newdue', 'mod_contribution');
        $mform->hideIf('newdue', 'kind', 'eq', excusals::EXCUSED);
        $mform->addElement(
            'date_time_selector',
            'newcutoff',
            get_string('excusal_newcutoff', 'mod_contribution'),
            ['optional' => true]
        );
        $mform->addHelpButton('newcutoff', 'excusal_newcutoff', 'mod_contribution');
        $mform->hideIf('newcutoff', 'kind', 'eq', excusals::EXCUSED);

        $mform->addElement('textarea', 'reason', get_string('excusal_reason', 'mod_contribution'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addRule('reason', null, 'required', null, 'client');
        $mform->addHelpButton('reason', 'excusal_reason', 'mod_contribution');
        $this->add_action_buttons(true, get_string('excusal_grant', 'mod_contribution'));
    }

    /**
     * Checks that someone is named and an extension has a date.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (empty($data['userids']) && empty($data['groupids'])) {
            $errors['groupids'] = get_string('err_excusal_noone', 'mod_contribution');
        }
        if (($data['kind'] ?? '') === excusals::EXTENSION && empty($data['newdue']) && empty($data['newcutoff'])) {
            $errors['newdue'] = get_string('err_excusal_nodate', 'mod_contribution');
        }
        if (trim((string)($data['reason'] ?? '')) === '') {
            $errors['reason'] = get_string('required');
        }
        return $errors;
    }
}
