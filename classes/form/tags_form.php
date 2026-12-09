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

use mod_contribution\local\curriculum\tags;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The outcome tags of a round (M4.1, CS1 to CS7): for the round and for each of its criteria, the tags it
 * has (kept or taken away, each with its share) and a few rows to add entries of the course's curriculum,
 * grouped by level with course outcomes first; whether students see the outcomes; and, once the round's
 * results are released, the reason for a change (CS6).
 *
 * Custom data: cmid, roundid, items (key => {criterionid, name, inherits (bool)}), tags (key => rows of the
 * item), options (grouped entries for selectgroups, empty without a curriculum), locked (bool), showoutcomes.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tags_form extends \moodleform {
    /** @var int Empty rows offered per item to add tags. */
    const NEWROWS = 4;

    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $data = $this->_customdata;
        $mform->addElement('hidden', 'id', (int)$data['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'roundid', (int)$data['roundid']);
        $mform->setType('roundid', PARAM_INT);

        $mform->addElement('advcheckbox', 'showoutcomes', get_string('showoutcomes', 'mod_contribution'));
        $mform->addHelpButton('showoutcomes', 'showoutcomes', 'mod_contribution');
        $mform->setDefault('showoutcomes', empty($data['showoutcomes']) ? 0 : 1);

        $options = $data['options'] ?? [];
        foreach ($data['items'] as $key => $item) {
            $mform->addElement('header', 'item_' . $key, $item->name);
            $mform->setExpanded('item_' . $key, true);
            $rows = $data['tags'][$key] ?? [];
            if (!$rows) {
                $mform->addElement('static', 'none_' . $key, '', get_string(
                    $item->inherits ? 'tags_none_inherits' : 'tags_none',
                    'mod_contribution'
                ));
            }
            foreach (array_values($rows) as $index => $row) {
                $status = $row->status === tags::OK ? '' : ' (' . get_string('tagstatus_' . $row->status, 'mod_contribution') . ')';
                $group = [
                    // A plain tick box: unticked it sends nothing, and a form shown again (a reason missing) keeps it unticked.
                    $mform->createElement('checkbox', 'keep_' . $key . '_' . $index, '', get_string(
                        'tags_keep',
                        'mod_contribution'
                    )),
                    $mform->createElement(
                        'text',
                        'share_' . $key . '_' . $index,
                        get_string('tags_share', 'mod_contribution'),
                        ['size' => 5]
                    ),
                ];
                $mform->addGroup($group, 'tag_' . $key . '_' . $index, s($row->label) . $status, ' ', false);
                $mform->setType('share_' . $key . '_' . $index, PARAM_RAW_TRIMMED);
                $mform->setDefault('keep_' . $key . '_' . $index, 1);
                $mform->setDefault('share_' . $key . '_' . $index, format_float((float)$row->share, 2));
                if ($index === 0) {
                    $mform->addHelpButton('tag_' . $key . '_' . $index, 'tags_keep', 'mod_contribution');
                }
            }
            if (!$options) {
                continue;
            }
            for ($n = 0; $n < self::NEWROWS; $n++) {
                $group = [
                    $mform->createElement(
                        'selectgroups',
                        'new_' . $key . '_' . $n,
                        '',
                        ['' => ['' => get_string('choosedots')]] + $options
                    ),
                    $mform->createElement(
                        'text',
                        'newshare_' . $key . '_' . $n,
                        get_string('tags_share', 'mod_contribution'),
                        ['size' => 5]
                    ),
                ];
                $mform->addGroup($group, 'add_' . $key . '_' . $n, get_string('tags_add', 'mod_contribution'), ' ', false);
                $mform->setType('newshare_' . $key . '_' . $n, PARAM_RAW_TRIMMED);
                if ($n === 0) {
                    $mform->addHelpButton('add_' . $key . '_' . $n, 'tags_add', 'mod_contribution');
                }
            }
        }
        $mform->closeHeaderBefore('reason');
        $mform->addElement('textarea', 'reason', get_string(
            $data['locked'] ? 'review_reason' : 'review_note',
            'mod_contribution'
        ), ['rows' => 2, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addHelpButton('reason', $data['locked'] ? 'tags_reason' : 'review_note', 'mod_contribution');
        if (!empty($data['locked'])) {
            $mform->addRule('reason', null, 'required', null, 'client');
        }
        $this->add_action_buttons(true, get_string('tags_save', 'mod_contribution'));
    }

    /**
     * The chosen tags of every item, with their shares (null: an equal split).
     *
     * @param \stdClass $data The form's data.
     * @return array item key => [entrykey => share or null]
     */
    public function chosen(\stdClass $data): array {
        $out = [];
        foreach (array_keys($this->_customdata['items']) as $key) {
            $out[$key] = [];
            foreach (array_values($this->_customdata['tags'][$key] ?? []) as $index => $row) {
                if (!empty($data->{'keep_' . $key . '_' . $index})) {
                    $out[$key][(string)$row->entrykey] = self::share($data->{'share_' . $key . '_' . $index} ?? '');
                }
            }
            for ($n = 0; $n < self::NEWROWS; $n++) {
                $entry = (string)($data->{'new_' . $key . '_' . $n} ?? '');
                if ($entry !== '' && !array_key_exists($entry, $out[$key])) {
                    $out[$key][$entry] = self::share($data->{'newshare_' . $key . '_' . $n} ?? '');
                }
            }
        }
        return $out;
    }

    /**
     * A typed share: a number, or null when left blank.
     *
     * @param mixed $value The text typed.
     * @return float|null
     */
    protected static function share($value): ?float {
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        $number = unformat_float($value, true);
        return $number === false || $number === null ? -1.0 : (float)$number;
    }

    /**
     * Checks the shares of every item (CS4) and the reason once the round is released (CS6).
     *
     * @param array $data Submitted values.
     * @param array $files Submitted files.
     * @return array Errors by element.
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        foreach ($this->chosen((object)$data) as $key => $chosen) {
            if ($error = tags::check_shares(tags::shares($chosen))) {
                $element = !empty($this->_customdata['tags'][$key]) ? 'tag_' . $key . '_0' : 'add_' . $key . '_0';
                $errors[$element] = get_string($error, 'mod_contribution');
            }
        }
        $length = \core_text::strlen(trim((string)($data['reason'] ?? '')));
        $minimum = \mod_contribution\local\review\overrides::MINREASON;
        if (!empty($this->_customdata['locked']) && $length < $minimum) {
            $errors['reason'] = get_string('err_review_reason', 'mod_contribution', $minimum);
        }
        return $errors;
    }
}
