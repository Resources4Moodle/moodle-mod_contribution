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

namespace mod_contribution\local;

use context_module;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The section "Round dates" of the activity's Settings (SPEC 22.5, DT-1; the network address of 22.9 (c)): for each round,
 * its opening (when it opens on a date), due date and cut-off as date pickers and its required network address, with its
 * overrides and a link to all its settings. Saving the activity saves the changed values through the round API
 * (round_manager::update_round()) with exactly the round dialogue's checks (round_manager::validate(), which holds
 * round_settings::validate() and validate_running()), against the final release date of the same form; every changed
 * round is checked first, and the activity and the rounds are written in one transaction (DECISIONS R103-12).
 *
 * The add form has no rounds yet: the section says they come after saving (or from a template).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class round_dates {
    /** @var string[] The round's fields in the section, by the element's prefix. */
    const FIELDS = ['open' => 'timeopen', 'due' => 'timedue', 'cutoff' => 'timecutoff', 'subnet' => 'subnet'];

    /**
     * The name of a round's element in the form.
     *
     * @param string $key A key of FIELDS.
     * @param int $roundid The round.
     * @return string
     */
    public static function element(string $key, int $roundid): string {
        return 'rd_' . $key . '_' . $roundid;
    }

    /**
     * Whether the person may change a round's dates here: the round dialogue's own condition (round_edit).
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @return bool
     */
    public static function can_edit(stdClass $contribution, $cm, stdClass $round, int $userid): bool {
        return features::can('round_edit', $contribution, $cm, context_module::instance($cm->id), $userid, $round);
    }

    /**
     * Adds the section to the activity's form, right after General.
     *
     * @param \MoodleQuickForm $mform The form.
     * @param stdClass|null $contribution The activity being edited, or null when adding one.
     * @param \cm_info|stdClass|null $cm Its course module.
     * @return void
     */
    public static function add_to_form(\MoodleQuickForm $mform, ?stdClass $contribution, $cm): void {
        global $OUTPUT, $USER;
        $mform->addElement('header', 'rounddateshdr', get_string('rounddates', 'mod_contribution'));
        $mform->setExpanded('rounddateshdr', true);
        if (!$contribution || !$cm) {
            $mform->addElement('static', 'rounddates_new', '', get_string('rounddates_new', 'mod_contribution'));
            return;
        }
        $rounds = round_manager::get_rounds((int)$contribution->id);
        if (!$rounds) {
            $mform->addElement('static', 'rounddates_none', '', get_string('rounddates_none', 'mod_contribution'));
            return;
        }
        $context = context_module::instance($cm->id);
        $types = round_manager::get_types();
        $overrides = features::can('dateoverrides', $contribution, $cm, $context, (int)$USER->id);
        $allowed = group_access::allowed_groups($cm, (int)$USER->id);
        $limited = false;
        foreach ($rounds as $round) {
            $id = (int)$round->id;
            $name = format_string($round->name, true, ['context' => $context]);
            $type = isset($types[$round->roundtype]) ? $types[$round->roundtype]->get_name() : s($round->roundtype);
            $state = get_string('chip_state_' . $round->status, 'mod_contribution');
            $links = [\html_writer::link(
                new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds', 'editround' => $id]),
                get_string('rounddates_allsettings', 'mod_contribution', $name)
            )];
            if ($overrides) {
                $links[] = \html_writer::link(
                    new moodle_url('/mod/contribution/overrides.php', ['id' => $cm->id, 'roundid' => $id]),
                    get_string('overrides_count', 'mod_contribution', participation\date_overrides::count_for_round(
                        $round,
                        $allowed
                    ))
                );
            }
            $mform->addElement('static', 'rd_head_' . $id, \html_writer::tag('strong', $name), get_string(
                'rounddates_round',
                'mod_contribution',
                (object)['type' => $type, 'state' => $state]
            ) . '<br>' . implode(' | ', $links));
            $locked = lifecycle::is_locked($round);
            $finished = calculation\engine::finished($round);
            $editable = self::can_edit($contribution, $cm, $round, (int)$USER->id);
            $limited = $limited || !$editable;
            $fields = [];
            if ($round->opentrigger === 'date') {
                $fields[] = 'open';
            }
            $fields[] = 'due';
            $fields[] = 'cutoff';
            foreach ($fields as $key) {
                $element = self::element($key, $id);
                if (!(int)$round->{self::FIELDS[$key]}) {
                    // A date not set yet (a draft): given in the round's settings, never set by saving this form.
                    $mform->addElement('static', $element . '_unset', get_string(
                        'rounddates_' . $key,
                        'mod_contribution',
                        $name
                    ), get_string('rounddates_unset', 'mod_contribution'));
                    continue;
                }
                $mform->addElement(
                    'date_time_selector',
                    $element,
                    get_string('rounddates_' . $key, 'mod_contribution', $name)
                );
                $mform->addHelpButton($element, 'rounddateshelp_' . $key, 'mod_contribution');
                if (!$editable || ($key === 'open' && $locked) || $finished) {
                    $mform->hardFreeze($element);
                }
            }
            if ($finished && $editable) {
                // A finished round's dates are shown, not changed (F-2): the way to more time beside them.
                $note = $round->status === lifecycle::CLOSED ? get_string('rounddates_finished_closed', 'mod_contribution')
                    : get_string('rounddates_finished_done', 'mod_contribution');
                if (features::can('round_reopen', $contribution, $cm, context_module::instance($cm->id), (int)$USER->id, $round)) {
                    $url = new moodle_url('/mod/contribution/view.php', ['id' => $cm->id, 'action' => 'rounds',
                        'do' => 'reopen', 'roundid' => $id]);
                    $note .= ' ' . \html_writer::link($url, get_string('rounddates_reopen', 'mod_contribution', $name));
                }
                $mform->addElement('static', 'rd_lock_' . $id, '', $OUTPUT->pix_icon('t/locked', '') . ' ' . $note);
            } else if ($locked && $editable) {
                // Why the dates of an opened round move only later, and what to do instead (Close now, overrides).
                $mform->addElement('static', 'rd_lock_' . $id, '', $OUTPUT->pix_icon('t/locked', '') . ' '
                    . get_string('rounddates_locked', 'mod_contribution'));
            }
            $element = self::element('subnet', $id);
            $mform->addElement('text', $element, get_string('rounddates_subnet', 'mod_contribution', $name), ['size' => 50]);
            $mform->setType($element, PARAM_TEXT);
            $mform->addHelpButton($element, 'subnet', 'mod_contribution');
            if (!$editable) {
                $mform->hardFreeze($element);
            }
        }
        if ($limited) {
            $mform->addElement('static', 'rounddates_frozen', '', get_string('rounddates_frozen', 'mod_contribution'));
        }
    }

    /**
     * The section's values from the rounds, for the form's data_preprocessing().
     *
     * @param int $contributionid The activity.
     * @return array element => value
     */
    public static function defaults(int $contributionid): array {
        $out = [];
        foreach (round_manager::get_rounds($contributionid) as $round) {
            foreach (self::FIELDS as $key => $field) {
                if ($field !== 'subnet' && !(int)$round->$field) {
                    continue;
                }
                $out[self::element($key, (int)$round->id)] = $field === 'subnet' ? (string)($round->subnet ?? '')
                    : (int)$round->$field;
            }
        }
        return $out;
    }

    /**
     * The changes the submitted form makes to the rounds the person may change: by round, the fields whose value differs
     * from the stored one (dates to the minute, as the pickers give them; the network address once normalised).
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param array $data The submitted values.
     * @param int $userid The person.
     * @return array roundid => [field => value]
     */
    public static function changes(stdClass $contribution, $cm, array $data, int $userid): array {
        $out = [];
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            $id = (int)$round->id;
            $changed = [];
            foreach (self::FIELDS as $key => $field) {
                $element = self::element($key, $id);
                $unset = $field !== 'subnet' && !(int)$round->$field;
                // A finished round's dates are not changed here (F-2): reopening it gives new ones.
                $frozen = $field !== 'subnet' && calculation\engine::finished($round);
                $notdate = $key === 'open' && $round->opentrigger !== 'date';
                if (!array_key_exists($element, $data) || $unset || $frozen || $notdate) {
                    continue;
                }
                if ($field === 'subnet') {
                    $value = participation\network::normalise((string)$data[$element]);
                    if ($value !== participation\network::normalise((string)($round->subnet ?? ''))) {
                        $changed[$field] = $value;
                    }
                    continue;
                }
                $value = (int)$data[$element];
                if (intdiv($value, MINSECS) !== intdiv((int)$round->$field, MINSECS)) {
                    $changed[$field] = $value;
                }
            }
            if ($changed && self::can_edit($contribution, $cm, $round, $userid)) {
                $out[$id] = $changed;
            }
        }
        return $out;
    }

    /**
     * Checks the changes with the round dialogue's checks (round_manager::validate()), against the activity's final
     * release date as the form sets it, and gives each error at its element. An error of another field of the round is
     * given at its due date.
     *
     * @param stdClass $contribution The activity (with the final release date the form sets).
     * @param array $changes As changes() gives them.
     * @return array element => message
     */
    public static function validate(stdClass $contribution, array $changes): array {
        $errors = [];
        foreach ($changes as $roundid => $changed) {
            $round = round_manager::get_round((int)$contribution->id, (int)$roundid);
            $found = round_manager::validate($contribution, round_manager::get_type($round->roundtype), $changed, $round);
            foreach ($found as $field => $message) {
                $key = array_search($field, self::FIELDS, true);
                $element = self::element($key === false ? 'due' : (string)$key, (int)$roundid);
                $errors[$element] = isset($errors[$element]) ? $errors[$element] . ' ' . $message : $message;
            }
        }
        return $errors;
    }

    /**
     * Saves the changes through the round API, each with the dialogue's checks: events, calendar and reminders follow as
     * for the dialogue. The caller holds the transaction that also writes the activity.
     *
     * @param stdClass $contribution The activity, as saved.
     * @param array $changes As changes() gives them.
     * @return int How many rounds were changed.
     * @throws refused err_roundinvalid when a check fails (the caller's transaction is rolled back).
     */
    public static function apply(stdClass $contribution, array $changes): int {
        foreach ($changes as $roundid => $changed) {
            $round = round_manager::get_round((int)$contribution->id, (int)$roundid);
            round_manager::update_round($contribution, $round, $changed, true, null);
        }
        return count($changes);
    }
}
