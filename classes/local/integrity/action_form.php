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

namespace mod_contribution\local\integrity;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The form of a teacher's action on an integrity flag (Section 11), besides dismissing it: "Leave a rater out"
 * (the rater, of those the flag names, and the reason, at least overrides::MINREASON characters; it says whether the
 * change takes effect at once or waits for approval) or "Write to the people" (who will receive it, and the teacher's
 * words, at least flag_store::MINMESSAGE characters). Sent by POST with the session key; nothing changes on a GET.
 *
 * Custom data: cmid, flagid, do (exclude or message), summary (what the flag says, plain text), raters (id => name,
 * for exclude), propose (bool, for exclude), recipients (text, for message).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class action_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $data = $this->_customdata;
        $do = (string)($data['do'] ?? 'message');
        foreach (['id' => $data['cmid'] ?? 0, 'flagid' => $data['flagid'] ?? 0] as $name => $value) {
            $mform->addElement('hidden', $name, (int)$value);
            $mform->setType($name, PARAM_INT);
        }
        $mform->addElement('hidden', 'do', $do);
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement(
            'static',
            'summary',
            get_string('flags_found', 'mod_contribution'),
            s((string)($data['summary'] ?? ''))
        );
        if ($do === 'exclude') {
            $raters = $data['raters'] ?? [];
            $mform->addElement('select', 'raterid', get_string('flags_exclude_rater', 'mod_contribution'), $raters);
            $mform->setType('raterid', PARAM_INT);
            $mform->addHelpButton('raterid', 'flags_exclude_rater', 'mod_contribution');
            $mform->addElement('static', 'effect', '', get_string(
                !empty($data['propose']) ? 'flags_exclude_proposes' : 'flags_exclude_applies',
                'mod_contribution'
            ));
            $label = get_string('flags_exclude_reason', 'mod_contribution');
            $mform->addElement('textarea', 'reason', $label, ['rows' => 3, 'cols' => 60]);
            $mform->setType('reason', PARAM_TEXT);
            $mform->addHelpButton('reason', 'flags_exclude_reason', 'mod_contribution');
            $mform->addRule('reason', null, 'required', null, 'client');
            $this->add_action_buttons(true, get_string('flags_exclude', 'mod_contribution'));
            return;
        }
        $recipients = s((string)($data['recipients'] ?? ''));
        $mform->addElement('static', 'to', get_string('flags_message_to', 'mod_contribution'), $recipients);
        $mform->addElement('textarea', 'text', get_string('flags_message_text', 'mod_contribution'), ['rows' => 6, 'cols' => 60]);
        $mform->setType('text', PARAM_TEXT);
        $mform->addHelpButton('text', 'flags_message_text', 'mod_contribution');
        $mform->addRule('text', null, 'required', null, 'client');
        $this->add_action_buttons(true, get_string('flags_message', 'mod_contribution'));
    }

    /**
     * A reason long enough, a rater the flag names, or a message long enough.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (($data['do'] ?? '') === 'exclude') {
            $min = \mod_contribution\local\review\overrides::MINREASON;
            if (\core_text::strlen(trim((string)($data['reason'] ?? ''))) < $min) {
                $errors['reason'] = get_string('err_review_reason', 'mod_contribution', $min);
            }
            if (!array_key_exists((int)($data['raterid'] ?? 0), $this->_customdata['raters'] ?? [])) {
                $errors['raterid'] = get_string('err_flag_exclude_rater', 'mod_contribution');
            }
        } else if (\core_text::strlen(trim((string)($data['text'] ?? ''))) < flag_store::MINMESSAGE) {
            $errors['text'] = get_string('err_flag_message', 'mod_contribution', flag_store::MINMESSAGE);
        }
        return $errors;
    }
}
