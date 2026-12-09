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
 * Common ground of the events of extensions and excusals (Section 9.8: every change fires an event): the
 * object is the excusal (contribution_excusal), the related user the student it names (none for a team), and
 * "other" holds the round, the team, the kind and the status. The reason is kept in the row, not in the log.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class excusal_base_event extends \core\event\base {
    /**
     * Creates the event for an excusal.
     *
     * @param stdClass $row The excusal.
     * @param context_module $context The activity's context.
     * @param bool $granted Whether a teacher granted it without a request.
     * @return static
     */
    public static function create_from_row(stdClass $row, context_module $context, bool $granted = false): self {
        $data = [
            'objectid' => $row->id,
            'context' => $context,
            'other' => ['roundid' => (int)$row->roundid, 'groupid' => (int)($row->groupid ?? 0), 'kind' => (string)$row->kind,
                'status' => (string)$row->status, 'granted' => $granted ? 1 : 0],
        ];
        if (!empty($row->userid)) {
            $data['relateduserid'] = (int)$row->userid;
        }
        $event = static::create($data);
        $event->add_record_snapshot('contribution_excusal', $row);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_excusal';
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = static::EDULEVEL;
    }

    /**
     * The excusals page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/excusals.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Checks that the round, kind and status are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['roundid', 'kind', 'status'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '{$key}' value must be set in other.");
            }
        }
    }

    /**
     * Restore mapping of the object: excusals are user data, restored with it (M7).
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_excusal', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round'],
            'groupid' => ['db' => 'groups', 'restore' => 'group'], 'kind' => \core\event\base::NOT_MAPPED,
            'status' => \core\event\base::NOT_MAPPED, 'granted' => \core\event\base::NOT_MAPPED];
    }
}
