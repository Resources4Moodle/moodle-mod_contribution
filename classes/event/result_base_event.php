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
 * Common ground of the events of a result's review (Section 18.2, M4.1): the object is the row of the
 * record (contribution_override) that the change wrote, the related user is the person whose result it
 * is, and "other" holds the target and the round. The reason is kept in the record, not in the log.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class result_base_event extends \core\event\base {
    /**
     * Creates the event for a row of the record.
     *
     * @param stdClass $row The row (contribution_override).
     * @param context_module $context The activity's context.
     * @return static
     */
    public static function create_from_row(stdClass $row, context_module $context): self {
        $event = static::create([
            'objectid' => $row->id,
            'context' => $context,
            'relateduserid' => (int)$row->userid,
            'other' => ['target' => (string)$row->target, 'roundid' => (int)$row->roundid, 'status' => (string)$row->status],
        ]);
        // A row built in memory names no decision when it belongs to none: as stored, 0 (SPEC 23.8).
        $event->add_record_snapshot('contribution_override', (object)((array)$row + ['decisionid' => 0]));
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_override';
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The review page of the person.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/review.php', ['id' => $this->contextinstanceid,
            'userid' => $this->relateduserid]);
    }

    /**
     * Checks that the person and the target are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['target'])) {
            throw new \coding_exception('The \'target\' value must be set in other.');
        }
    }

    /**
     * Restore mapping of the object: the record of changes is restored with the user data (M7).
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_override', 'restore' => 'contribution_override'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round'],
            'target' => \core\event\base::NOT_MAPPED, 'status' => \core\event\base::NOT_MAPPED];
    }
}
