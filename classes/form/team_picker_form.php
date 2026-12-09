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
 * A team picker: a type-to-search box of teams that asks the server (mod_contribution/form_search), sent by
 * GET. The allocation page's "matrix for one team" searches the round's teams (owner's decisions D21 and
 * D22); the Team leads page searches the activity's teams (scope "leads", owner's answer to M3.1-OI-4).
 *
 * Custom data: cmid, roundid (the round scope), teamid (the team shown, 0 for none), teamname (its name),
 * scope ("round", the default, or "leads").
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_picker_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $teamid = (int)($this->_customdata['teamid'] ?? 0);
        $scope = (string)($this->_customdata['scope'] ?? \mod_contribution\local\search::SCOPE_ROUND);
        $leads = $scope === \mod_contribution\local\search::SCOPE_LEADS;
        $strings = $leads ? 'leads_teampicker' : 'teampicker';
        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        if (!$leads) {
            $mform->addElement('hidden', 'roundid', $this->_customdata['roundid']);
            $mform->setType('roundid', PARAM_INT);
        }
        $mform->addElement(
            'autocomplete',
            'teamid',
            get_string($strings, 'mod_contribution'),
            $teamid ? [$teamid => (string)($this->_customdata['teamname'] ?? '')] : [],
            [
                'ajax' => 'mod_contribution/form_search',
                'data-search' => 'teams',
                'data-scope' => $scope,
                'data-cmid' => (int)$this->_customdata['cmid'],
                'data-roundid' => (int)($this->_customdata['roundid'] ?? 0),
                'noselectionstring' => get_string('teampicker_none', 'mod_contribution'),
                'valuehtmlcallback' => [pair_form::class, 'team_label'],
            ]
        );
        $mform->setType('teamid', PARAM_INT);
        $mform->addHelpButton('teamid', $strings, 'mod_contribution');
        $mform->setDefault('teamid', $teamid);
        $this->add_action_buttons(false, get_string($strings . '_show', 'mod_contribution'));
    }
}
