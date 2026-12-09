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
 * Edits single pairs of an open round (Section 7.4): add a pair, remove a pair without a rating, or
 * move a person to another team.
 *
 * The people and the new team are chosen in type-to-search boxes that ask the server
 * (mod_contribution/form_search, owner's decision D22), so the form stays small in a class of any
 * size; the round's methods check every id that comes back.
 *
 * Custom data: cmid, roundid, notify (the round's setting "Tell raters about new people to rate", D23).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pair_form extends \moodleform {
    /** @var string Add a pair. */
    const ADD = 'add';
    /** @var string Remove a pair. */
    const REMOVE = 'remove';
    /** @var string Move a person to another team. */
    const MOVE = 'move';

    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $cmid = (int)$this->_customdata['cmid'];
        $roundid = (int)$this->_customdata['roundid'];
        $mform->addElement('hidden', 'id', $cmid);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'roundid', $roundid);
        $mform->setType('roundid', PARAM_INT);

        // Three changes: a short fixed list, so a plain select.
        $mform->addElement('select', 'pairaction', get_string('pairaction', 'mod_contribution'), [
            self::ADD => get_string('pairaction_add', 'mod_contribution'),
            self::REMOVE => get_string('pairaction_remove', 'mod_contribution'),
            self::MOVE => get_string('pairaction_move', 'mod_contribution'),
        ]);
        $mform->addHelpButton('pairaction', 'pairaction', 'mod_contribution');

        $search = [
            'ajax' => 'mod_contribution/form_search',
            'data-cmid' => $cmid,
            'data-roundid' => $roundid,
        ];
        $people = $search + [
            'data-search' => 'people',
            'noselectionstring' => get_string('searchperson_none', 'mod_contribution'),
            'valuehtmlcallback' => [self::class, 'person_label'],
        ];
        $mform->addElement('autocomplete', 'raterid', get_string('pairrater', 'mod_contribution'), [], $people);
        $mform->setType('raterid', PARAM_INT);
        $mform->addHelpButton('raterid', 'pairrater', 'mod_contribution');
        $mform->addElement('autocomplete', 'rateeid', get_string('pairratee', 'mod_contribution'), [], $people);
        $mform->setType('rateeid', PARAM_INT);
        $mform->addHelpButton('rateeid', 'pairratee', 'mod_contribution');
        $mform->hideIf('rateeid', 'pairaction', 'eq', self::MOVE);
        $mform->addElement('autocomplete', 'groupid', get_string('pairteam', 'mod_contribution'), [], $search + [
            'data-search' => 'teams',
            'data-scope' => 'round',
            'noselectionstring' => get_string('searchteam_none', 'mod_contribution'),
            'valuehtmlcallback' => [self::class, 'team_label'],
        ]);
        $mform->setType('groupid', PARAM_INT);
        $mform->addHelpButton('groupid', 'pairteam', 'mod_contribution');
        $mform->hideIf('groupid', 'pairaction', 'neq', self::MOVE);
        // Notices of new people to rate (D23): starts from the round's setting; removing a pair gives none.
        $mform->addElement('advcheckbox', 'notify', get_string('pairnotify', 'mod_contribution'));
        $mform->addHelpButton('notify', 'pairnotify', 'mod_contribution');
        $mform->setDefault('notify', empty($this->_customdata['notify']) ? 0 : 1);
        $mform->hideIf('notify', 'pairaction', 'eq', self::REMOVE);
        $this->add_action_buttons(false, get_string('pairapply', 'mod_contribution'));
    }

    /**
     * What a chosen person's box shows: their full name. A plain callable (not a closure), so that the
     * forms that repeat elements can copy it.
     *
     * @param mixed $userid The user id, as the form holds it.
     * @return string|false HTML, or false for no one.
     */
    public static function person_label($userid) {
        $user = (int)$userid ? \core_user::get_user((int)$userid) : false;
        return $user ? s(fullname($user)) : false;
    }

    /**
     * What a chosen team's box shows: its name. A plain callable, as above.
     *
     * @param mixed $groupid The group id, as the form holds it.
     * @return string|false HTML, or false for no team.
     */
    public static function team_label($groupid) {
        $group = (int)$groupid ? groups_get_group((int)$groupid, 'id, name') : false;
        return $group ? format_string($group->name) : false;
    }

    /**
     * Checks that the people and team needed are chosen.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (empty($data['raterid'])) {
            $errors['raterid'] = get_string('required');
        }
        if (($data['pairaction'] ?? '') === self::MOVE) {
            if (empty($data['groupid'])) {
                $errors['groupid'] = get_string('required');
            }
        } else if (empty($data['rateeid'])) {
            $errors['rateeid'] = get_string('required');
        }
        return $errors;
    }
}
