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
 * Chooses the primary team of people who are in two or more teams of a grouping (Section 6.3).
 *
 * Custom data: cmid, roundid, people (userid => {name, teams: [groupid => team name]}).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class primaryteam_form extends \moodleform {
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
        $mform->addElement('static', 'primaryintro', '', get_string('primaryteam_intro', 'mod_contribution'));
        foreach ($this->_customdata['people'] as $userid => $person) {
            $mform->addElement(
                'select',
                "primary[{$userid}]",
                $person->name,
                [0 => get_string('choosedots')] + $person->teams
            );
            $mform->addHelpButton("primary[{$userid}]", 'primaryteam', 'mod_contribution');
        }
        $this->add_action_buttons(false, get_string('primaryteam_save', 'mod_contribution'));
    }

    /**
     * The chosen teams.
     *
     * @return array|null userid => groupid (only people with a choice), or null when nothing was submitted.
     */
    public function get_choices(): ?array {
        $data = $this->get_data();
        if (!$data) {
            return null;
        }
        $out = [];
        foreach ((array)($data->primary ?? []) as $userid => $groupid) {
            if ((int)$groupid && isset($this->_customdata['people'][$userid]->teams[(int)$groupid])) {
                $out[(int)$userid] = (int)$groupid;
            }
        }
        return $out;
    }
}
