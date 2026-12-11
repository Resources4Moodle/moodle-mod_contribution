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

use mod_contribution\local\participation\date_overrides;
use mod_contribution\local\participation\network;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * An override of a round's dates and network address for one student or one team (SPEC 22.1, 22.9), as quiz's
 * override form: the student or team (chosen when adding or copying, kept when editing), the opening, the due date and
 * the cut-off (each optional: left out, it follows the round), the network address (as the round, no restriction, or
 * its own list) and a note. The round's own dates are shown first. The checks are date_overrides::validate()'s.
 *
 * Custom data: cmid, contribution, round, do (add, edit or copy), mode (user or group), existing (the override edited
 * or copied, or null), people (userid => name: the round's students the teacher may choose), teams (groupid => name).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dateoverride_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $round = $this->_customdata['round'];
        $do = (string)$this->_customdata['do'];
        $mode = (string)$this->_customdata['mode'];
        $existing = $this->_customdata['existing'] ?? null;
        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'do', $do);
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'roundid', (int)$round->id);
        $mform->setType('roundid', PARAM_INT);
        $mform->addElement('hidden', 'mode', $mode);
        $mform->setType('mode', PARAM_ALPHA);
        $mform->addElement('hidden', 'overrideid', $existing ? (int)$existing->id : 0);
        $mform->setType('overrideid', PARAM_INT);

        $format = get_string('strftimedatetimeshort', 'langconfig');
        $a = (object)['open' => $round->opentrigger === 'date' ? userdate((int)$round->timeopen, $format)
                : get_string('opens_trigger', 'mod_contribution'),
            'due' => userdate((int)$round->timedue, $format), 'cutoff' => userdate((int)$round->timecutoff, $format),
            'subnet' => trim((string)($round->subnet ?? '')) !== '' ? s((string)$round->subnet)
                : get_string('override_subnet_none', 'mod_contribution')];
        $mform->addElement('static', 'rounddates', get_string('override_round', 'mod_contribution'), format_string(
            $round->name
        ) . '<br>' . get_string('override_rounddates', 'mod_contribution', $a));

        if ($mode === 'several') {
            // The same override for several students or teams (SPEC 23.11): chosen on the bulk list, named here.
            $mform->addElement('hidden', 'targets', implode(',', (array)$this->_customdata['targets']));
            $mform->setType('targets', PARAM_RAW);
            $mform->addElement('hidden', 'bulkaction', 'add');
            $mform->setType('bulkaction', PARAM_ALPHA);
            $mform->addElement('hidden', 'what', 'add');
            $mform->setType('what', PARAM_ALPHA);
            $names = (array)$this->_customdata['names'];
            $mform->addElement(
                'static',
                'who',
                get_string('override_several', 'mod_contribution', count($names)),
                s(implode(', ', $names))
            );
            $mform->addElement('static', 'replaces', '', get_string('override_several_replaces', 'mod_contribution'));
        } else if ($mode === 'user') {
            if ($do === 'edit') {
                $mform->addElement(
                    'static',
                    'who',
                    get_string('override_student', 'mod_contribution'),
                    s((string)($this->_customdata['people'][(int)$existing->userid] ?? '-'))
                );
                $mform->addElement('hidden', 'userid', (int)$existing->userid);
                $mform->setType('userid', PARAM_INT);
            } else {
                $people = [0 => get_string('choosedots')] + (array)$this->_customdata['people'];
                $mform->addElement(
                    'autocomplete',
                    'userid',
                    get_string('override_student', 'mod_contribution'),
                    $people,
                    ['noselectionstring' => get_string('searchperson_none', 'mod_contribution')]
                );
                $mform->setType('userid', PARAM_INT);
                $mform->addRule('userid', null, 'required', null, 'client');
                $mform->addHelpButton('userid', 'override_student', 'mod_contribution');
            }
        } else {
            if ($do === 'edit') {
                $mform->addElement(
                    'static',
                    'who',
                    get_string('override_team', 'mod_contribution'),
                    s((string)($this->_customdata['teams'][(int)$existing->groupid] ?? '-'))
                );
                $mform->addElement('hidden', 'groupid', (int)$existing->groupid);
                $mform->setType('groupid', PARAM_INT);
            } else {
                $teams = [0 => get_string('choosedots')] + (array)$this->_customdata['teams'];
                $mform->addElement('select', 'groupid', get_string('override_team', 'mod_contribution'), $teams);
                $mform->setType('groupid', PARAM_INT);
                $mform->addRule('groupid', null, 'required', null, 'client');
                $mform->addHelpButton('groupid', 'override_team', 'mod_contribution');
            }
        }

        foreach (['timeopen', 'timedue', 'timecutoff'] as $field) {
            $mform->addElement(
                'date_time_selector',
                $field,
                get_string('override_' . $field, 'mod_contribution'),
                ['optional' => true]
            );
            $mform->addHelpButton($field, 'override_' . $field, 'mod_contribution');
        }

        $modes = [];
        foreach (network::MODES as $value) {
            $modes[$value] = get_string('override_subnet_' . $value, 'mod_contribution');
        }
        $mform->addElement('select', 'subnetmode', get_string('override_subnetmode', 'mod_contribution'), $modes);
        $mform->addHelpButton('subnetmode', 'override_subnetmode', 'mod_contribution');
        $mform->setDefault('subnetmode', network::ROUND);
        $mform->addElement('text', 'subnet', get_string('override_subnet', 'mod_contribution'), ['size' => 50]);
        $mform->setType('subnet', PARAM_TEXT);
        $mform->addHelpButton('subnet', 'subnet', 'mod_contribution');
        $mform->hideIf('subnet', 'subnetmode', 'neq', network::OWN);

        $mform->addElement('textarea', 'reason', get_string('override_reason', 'mod_contribution'), ['rows' => 3, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addHelpButton('reason', 'override_reason', 'mod_contribution');

        $this->add_action_buttons(true, get_string('override_save', 'mod_contribution'));
    }

    /**
     * The checks of date_overrides::validate(), each at its field.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $mode = (string)$this->_customdata['mode'];
        if ($mode === 'several') {
            // Each student or team is checked on its own when the override is saved for them; here only what holds for
            // every one of them.
            return $errors + self::shape_errors(date_overrides::normalise($data));
        }
        if ($mode === 'user' && empty($data['userid'])) {
            $errors['userid'] = get_string('required');
            return $errors;
        }
        if ($mode === 'group' && empty($data['groupid'])) {
            $errors['groupid'] = get_string('required');
            return $errors;
        }
        $clean = date_overrides::normalise($data + ($mode === 'user' ? ['groupid' => 0] : ['userid' => 0]));
        $existing = ($this->_customdata['do'] ?? '') === 'edit' ? $this->_customdata['existing'] : null;
        if (!$existing) {
            // A student or team that has an override already has it replaced, as quiz does: checked against it.
            $existing = date_overrides::find((int)$this->_customdata['round']->id, $clean['userid'], $clean['groupid']);
        }
        foreach (
            date_overrides::validate(
                $this->_customdata['contribution'],
                $this->_customdata['round'],
                $clean,
                $existing,
                $this->_customdata['allowed'] ?? null
            ) as $field => $message
        ) {
            $errors[$field] = $message;
        }
        return $errors;
    }

    /**
     * The checks of an override that do not depend on its student or team: some date or a network address of its own,
     * a valid list, a note not too long, and the dates it sets in order among themselves.
     *
     * @param array $clean The override (date_overrides::normalise()).
     * @return array Errors by element.
     */
    public static function shape_errors(array $clean): array {
        $errors = [];
        if (
            $clean['timeopen'] === null && $clean['timedue'] === null && $clean['timecutoff'] === null
                && $clean['subnetmode'] === network::ROUND
        ) {
            $errors['timedue'] = get_string('err_override_nodates', 'mod_contribution');
        }
        if ($clean['subnetmode'] === network::OWN && !network::items((string)$clean['subnet'])) {
            $errors['subnet'] = get_string('err_subnet_empty', 'mod_contribution');
        } else if ($clean['subnetmode'] === network::OWN && ($error = network::refusal((string)$clean['subnet']))) {
            $errors['subnet'] = get_string($error, 'mod_contribution');
        }
        if (\core_text::strlen($clean['reason']) > date_overrides::MAXTEXT) {
            $errors['reason'] = get_string('err_excusal_toolong', 'mod_contribution', date_overrides::MAXTEXT);
        }
        if ($clean['timeopen'] !== null && $clean['timedue'] !== null && $clean['timedue'] <= $clean['timeopen']) {
            $errors['timedue'] = get_string('err_due_beforeopen', 'mod_contribution');
        }
        if ($clean['timedue'] !== null && $clean['timecutoff'] !== null && $clean['timecutoff'] < $clean['timedue']) {
            $errors['timecutoff'] = get_string('err_cutoff_beforedue', 'mod_contribution');
        }
        return $errors;
    }
}
