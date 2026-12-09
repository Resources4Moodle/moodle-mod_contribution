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

use mod_contribution\local\appeals\appeals;
use mod_contribution\local\appeals\proposal;
use mod_contribution\local\review\overrides;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * A teacher's decision on an appeal (Section 13.4): uphold it or reject it, always with a response the student reads.
 * Upholding shows the change of the result filled in from the appeal (local\appeals\proposal): adjust the factor or
 * set the grade, with the value as it stands and a reason naming the appeal, or no change here. The change is made
 * through the review's overrides, with their limits and their reason of at least 20 characters.
 *
 * Custom data: cmid, appeal (the row), decision (uphold or reject), summary (lines {label, html} of what is decided,
 * shown first; the html escaped by the caller), prefill (proposal::prefill(), to uphold).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeal_decision_form extends \moodleform {
    /** @var string Uphold the appeal. */
    const UPHOLD = 'uphold';
    /** @var string Reject the appeal. */
    const REJECT = 'reject';
    /** @var string[] The decisions. */
    const DECISIONS = [self::UPHOLD, self::REJECT];

    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $appeal = $this->_customdata['appeal'];
        $decision = (string)($this->_customdata['decision'] ?? '');
        if (!in_array($decision, self::DECISIONS, true)) {
            throw new \coding_exception('Unknown decision ' . $decision);
        }
        $hidden = ['id' => (int)$this->_customdata['cmid'], 'appealid' => (int)$appeal->id];
        foreach ($hidden as $name => $value) {
            $mform->addElement('hidden', $name, $value);
            $mform->setType($name, PARAM_INT);
        }
        $mform->addElement('hidden', 'do', 'decide');
        $mform->setType('do', PARAM_ALPHA);
        $mform->addElement('hidden', 'decision', $decision);
        $mform->setType('decision', PARAM_ALPHA);
        // What is decided: the student, their team, the appeal and its file, the result as it stands.
        foreach ((array)($this->_customdata['summary'] ?? []) as $i => $line) {
            $mform->addElement('static', 'summary' . $i, s((string)$line['label']), (string)$line['html']);
        }
        $mform->addElement('textarea', 'response', get_string('appeals_response', 'mod_contribution'), ['rows' => 4, 'cols' => 60]);
        $mform->setType('response', PARAM_TEXT);
        $mform->addRule('response', null, 'required', null, 'client');
        $mform->addHelpButton('response', 'appeals_response', 'mod_contribution');

        if ($decision === self::UPHOLD) {
            $prefill = $this->_customdata['prefill'];
            // The stored values the form is built from travel with it: a value left as shown is no change, and a result
            // changed meanwhile is refused rather than overwritten (the review's finding 1).
            foreach (['basefactor', 'basegrade'] as $name) {
                $mform->addElement('hidden', $name, (string)($prefill->$name ?? ''));
                $mform->setType($name, PARAM_RAW_TRIMMED);
            }
            $mform->addElement('header', 'proposalhdr', get_string('appeals_proposal', 'mod_contribution'));
            $mform->setExpanded('proposalhdr');
            $mform->addElement('static', 'proposalintro', '', get_string('appeals_proposal_intro', 'mod_contribution'));
            $mform->addElement('select', 'target', get_string('appeals_target', 'mod_contribution'), [
                overrides::FACTOR => get_string('appeals_target_factor', 'mod_contribution'),
                overrides::GRADE => get_string('appeals_target_grade', 'mod_contribution'),
                proposal::NONE => get_string('appeals_target_none', 'mod_contribution'),
            ]);
            $mform->addHelpButton('target', 'appeals_target', 'mod_contribution');
            $mform->setDefault('target', $prefill->target);
            foreach ([overrides::FACTOR, overrides::GRADE] as $field) {
                $mform->addElement('float', $field, get_string('appeals_' . $field, 'mod_contribution'), ['size' => 8]);
                $mform->addHelpButton($field, 'appeals_' . $field, 'mod_contribution');
                if ($prefill->$field !== null) {
                    $mform->setDefault($field, $prefill->$field);
                }
                $mform->hideIf($field, 'target', 'neq', $field);
            }
            $mform->addElement('textarea', 'reason', get_string('appeals_reason', 'mod_contribution'), ['rows' => 3, 'cols' => 60]);
            $mform->setType('reason', PARAM_TEXT);
            $mform->addHelpButton('reason', 'appeals_reason', 'mod_contribution');
            $mform->setDefault('reason', $prefill->reason);
            $mform->hideIf('reason', 'target', 'eq', proposal::NONE);
        }
        $this->add_action_buttons(true, get_string('appeals_submit_' . $decision, 'mod_contribution'));
    }

    /**
     * Checks the response and, to uphold, the change: its value within the limits and its reason long enough.
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $length = \core_text::strlen(trim((string)($data['response'] ?? '')));
        if (!$length) {
            $errors['response'] = get_string('appeals_err_response', 'mod_contribution');
        } else if ($length > appeals::MAXTEXT) {
            $errors['response'] = get_string('appeals_err_toolong', 'mod_contribution', appeals::MAXTEXT);
        }
        if (($this->_customdata['decision'] ?? '') !== self::UPHOLD) {
            return $errors;
        }
        $prefill = $this->_customdata['prefill'];
        $target = (string)($data['target'] ?? '');
        if (!in_array($target, proposal::TARGETS, true)) {
            $errors['target'] = get_string('appeals_err_target', 'mod_contribution');
            return $errors;
        }
        if ($target === proposal::NONE) {
            return $errors;
        }
        [$min, $max] = $target === overrides::GRADE ? [0.0, (float)$prefill->grademax]
            : [(float)$prefill->factormin, (float)$prefill->factormax];
        $value = $data[$target] ?? null;
        $empty = $value === null || $value === '';
        if ($empty && isset($data['base' . $target]) && trim((string)$data['base' . $target]) === '') {
            // Nothing was filled in (the result has no such value) and nothing typed: no change, nothing to check.
            return $errors;
        }
        if ($empty || !is_numeric($value)) {
            $errors[$target] = get_string('appeals_err_value', 'mod_contribution');
        } else if ((float)$value < $min - 0.000005 || (float)$value > $max + 0.000005) {
            $errors[$target] = get_string('err_review_range', 'mod_contribution', (object)['min' => format_float($min, 2),
                'max' => format_float($max, 2)]);
        }
        if (\core_text::strlen(trim((string)($data['reason'] ?? ''))) < overrides::MINREASON) {
            $errors['reason'] = get_string('err_review_reason', 'mod_contribution', overrides::MINREASON);
        }
        return $errors;
    }
}
