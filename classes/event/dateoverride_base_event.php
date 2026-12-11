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
 * Common ground of the events of overrides of a round's dates (SPEC 22.8), as core's quiz override events: the object
 * is the override (contribution_dateoverride), the related user the student of a student override, and "other" holds the
 * round and, for a team override, the team. The dates and the note stay in the row, not in the log.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class dateoverride_base_event extends \core\event\base {
    /**
     * Creates the event for an override.
     *
     * @param stdClass $row The override.
     * @param context_module $context The activity's context.
     * @return static
     */
    public static function create_from_row(stdClass $row, context_module $context): self {
        $data = [
            'objectid' => $row->id,
            'context' => $context,
            'other' => ['roundid' => (int)$row->roundid],
        ];
        if (!empty($row->userid)) {
            $data['relateduserid'] = (int)$row->userid;
        } else {
            $data['other']['groupid'] = (int)$row->groupid;
        }
        $event = static::create($data);
        $event->add_record_snapshot('contribution_dateoverride', $row);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_dateoverride';
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The Overrides page of the round.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/overrides.php', ['id' => $this->contextinstanceid,
            'roundid' => $this->other['roundid']]);
    }

    /**
     * Who the override is for, in words for a description.
     *
     * @return string
     */
    protected function target(): string {
        return $this->relateduserid ? "the user with id '{$this->relateduserid}'"
            : "the group with id '{$this->other['groupid']}'";
    }

    /**
     * Checks that the round is given, and the student or the team.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['roundid'])) {
            throw new \coding_exception("The 'roundid' value must be set in other.");
        }
        if (static::TEAM && !isset($this->other['groupid'])) {
            throw new \coding_exception("The 'groupid' value must be set in other.");
        }
        if (!static::TEAM && empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
    }

    /**
     * Restore mapping of the object: a team override travels with the activity, a student override with user data.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_dateoverride', 'restore' => 'contribution_dateoverride'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round'],
            'groupid' => ['db' => 'groups', 'restore' => 'group']];
    }
}
