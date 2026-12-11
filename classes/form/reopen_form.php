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

use mod_contribution\local\round\lifecycle;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * "Reopen" asks for the new due date and cut-off in the same step (SPEC 22.4, DT-4): two date pickers (by default now
 * plus one hour), what reopening does to the raters (who will be able to rate again, "missed" back to "not submitted"),
 * and the checks of lifecycle::reopen_refusal() (the cut-off still to come among them).
 *
 * Custom data: cmid, contribution, round, again (the names of the people who will be able to rate again with the dates
 * checkdue and checkcutoff), missedback (how many of them were missed), checkdue and checkcutoff (the dates that list was
 * worked out for: the defaults, or the dates chosen and checked with "Check who rates again", F-9).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reopen_form extends \moodleform {
    /** @var int The names listed before "and n more". */
    const NAMES = 50;

    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $round = $this->_customdata['round'];
        $mform->addElement('hidden', 'id', (int)$this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'action', 'rounds');
        $mform->setType('action', PARAM_ALPHA);
        $mform->addElement('hidden', 'do', 'reopen');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'roundid', (int)$round->id);
        $mform->setType('roundid', PARAM_INT);
        $mform->addElement('hidden', 'confirm', 1);
        $mform->setType('confirm', PARAM_INT);

        $mform->addElement('static', 'reopenintro', '', get_string('confirm_reopen', 'mod_contribution', format_string(
            $round->name
        )));
        $default = time() + HOURSECS;
        foreach (['timedue' => 'reopen_timedue', 'timecutoff' => 'reopen_timecutoff'] as $field => $label) {
            $mform->addElement('date_time_selector', $field, get_string($label, 'mod_contribution'));
            $mform->addHelpButton($field, $label, 'mod_contribution');
            $mform->setDefault($field, $default);
        }
        $names = (array)($this->_customdata['again'] ?? []);
        if ($names) {
            $shown = array_slice($names, 0, self::NAMES);
            $more = count($names) - count($shown);
            $text = get_string('reopen_again', 'mod_contribution', (object)['count' => count($names),
                'names' => s(implode(', ', $shown)) . ($more ? ' ' . get_string('reopen_more', 'mod_contribution', $more) : ''),
                'missed' => (int)($this->_customdata['missedback'] ?? 0)]);
        } else {
            $text = get_string('reopen_nobody', 'mod_contribution');
        }
        // Who rates again is worked out from the dates it names (F-9): those shown when the page opened, or those chosen
        // and checked with the button below it.
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $text .= ' ' . get_string('reopen_checked', 'mod_contribution', (object)[
            'due' => userdate((int)($this->_customdata['checkdue'] ?? $default), $format),
            'cutoff' => userdate((int)($this->_customdata['checkcutoff'] ?? $default), $format)]);
        $mform->addElement('static', 'reopenwho', get_string('reopen_who', 'mod_contribution'), $text);
        $mform->addElement('submit', 'reopencheck', get_string('reopen_check', 'mod_contribution'));
        $mform->registerNoSubmitButton('reopencheck');
        $this->add_action_buttons(true, get_string('confirm_button_reopen', 'mod_contribution'));
    }

    /**
     * The checks of reopening with these dates.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $reason = lifecycle::reopen_refusal(
            $this->_customdata['contribution'],
            $this->_customdata['round'],
            (int)($data['timedue'] ?? 0),
            (int)($data['timecutoff'] ?? 0)
        );
        if ($reason !== null) {
            $errors['timecutoff'] = $reason;
        }
        return $errors;
    }
}
