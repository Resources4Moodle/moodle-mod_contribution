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

namespace mod_contribution\event;

use context_module;
use stdClass;

/**
 * Common ground of the events of entries made on a student's behalf (SPEC 21.4, 21.6, 21.10): the object is the row of
 * contribution_onbehalf, the related user the student, and "other" holds the kind, the round, the dispute's state, the
 * operator (operatorid) and the reason. The entry itself, the dispute's text and the files stay in the activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class onbehalf_base_event extends \core\event\base {
    /**
     * Creates the event for a row.
     *
     * @param stdClass $row The row (contribution_onbehalf).
     * @param context_module $context The activity's context.
     * @return static
     */
    public static function create_from_row(stdClass $row, context_module $context): self {
        $event = static::create([
            'objectid' => $row->id,
            'context' => $context,
            'relateduserid' => (int)$row->userid,
            'other' => ['kind' => (string)$row->kind, 'roundid' => (int)$row->roundid, 'state' => (string)$row->disputestate,
                'operatorid' => (int)$row->operatorid, 'reason' => (string)$row->reason],
        ]);
        $event->add_record_snapshot('contribution_onbehalf', $row);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_onbehalf';
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = static::EDULEVEL;
    }

    /**
     * The page of entries made on students' behalf.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/onbehalf.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Checks that the student, the kind, the operator and the state are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        foreach (['kind', 'state', 'operatorid'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception('The \'' . $key . '\' value must be set in other.');
            }
        }
    }

    /**
     * Restore mapping of the object: the rows are restored with the user data.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_onbehalf', 'restore' => 'contribution_onbehalf'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round'],
            'operatorid' => ['db' => 'user', 'restore' => 'user'], 'kind' => \core\event\base::NOT_MAPPED,
            'state' => \core\event\base::NOT_MAPPED, 'reason' => \core\event\base::NOT_MAPPED];
    }
}
