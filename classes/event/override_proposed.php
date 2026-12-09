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
 * A teacher proposed a change of a person's result (Section 13.3, M6; the event of Section 18.2, M7): nothing changes
 * until someone who approves changes decides it. "other" holds the target, the round and the status (proposed).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class override_proposed extends result_base_event {
    /** @var string Create: a proposal is written. */
    const CRUD = 'c';

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_override_proposed', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' proposed a change of the result of the user with id " .
            "'{$this->relateduserid}' ({$this->other['target']}) in the Contribution 360 activity with course module id " .
            "'{$this->contextinstanceid}'.";
    }
}
