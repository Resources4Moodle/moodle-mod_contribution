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

/**
 * A teacher decided on an extension or excusal (Section 9.8): granted it, approved or rejected a request, or
 * revoked one; "status" in other says which, "granted" that it was given without a request.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusal_decided extends excusal_base_event {
    /** @var string Update: a decision. */
    const CRUD = 'u';
    /** @var int A teacher's action. */
    const EDULEVEL = self::LEVEL_TEACHING;

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_excusal_decided', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $who = $this->relateduserid ? "the user with id '{$this->relateduserid}'"
            : "the group with id '{$this->other['groupid']}'";
        return "The user with id '{$this->userid}' set the {$this->other['kind']} of {$who} to '{$this->other['status']}' " .
            "in the round with id '{$this->other['roundid']}' of the Contribution 360 activity with course module id " .
            "'{$this->contextinstanceid}'.";
    }
}
