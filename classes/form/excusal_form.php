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
 * A teacher grants an excusal in one round (Section 9.8): to people and to whole teams, several at once, with a reason.
 * People are chosen in a type-to-search box (D22) once the round has opened (its snapshot holds them); teams at any time.
 * Other dates are overrides since 1.0.3 (SPEC 22.2, DECISIONS R103-04): the form gives the excusal only and points to
 * the Overrides page.
 *
 * Custom data: cmid, roundid, opened (whether the round has opened), overridesurl (the Overrides page for the round, or
 * null when the teacher does not reach it).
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

        $mform->addElement('hidden', 'kind', excusals::EXCUSED);
        $mform->setType('kind', PARAM_ALPHA);
        $overrides = $this->_customdata['overridesurl'] ?? null;
        // The link's address escaped for the attribute (its "&" as "&amp;").
        $mform->addElement('static', 'otherdates', '', $overrides
            ? get_string('excusal_otherdates_link', 'mod_contribution', s((string)$overrides))
            : get_string('excusal_otherdates', 'mod_contribution'));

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

        $mform->addElement('textarea', 'reason', get_string('excusal_reason', 'mod_contribution'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addRule('reason', null, 'required', null, 'client');
        $mform->addHelpButton('reason', 'excusal_reason', 'mod_contribution');
        $this->add_action_buttons(true, get_string('excusal_grant', 'mod_contribution'));
    }

    /**
     * Checks that someone is named and a reason given; the kind is an excusal (other dates are overrides).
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
        if (($data['kind'] ?? excusals::EXCUSED) !== excusals::EXCUSED) {
            $errors['groupids'] = get_string('err_excusal_extension_override', 'mod_contribution');
        }
        if (trim((string)($data['reason'] ?? '')) === '') {
            $errors['reason'] = get_string('required');
        }
        return $errors;
    }
}
