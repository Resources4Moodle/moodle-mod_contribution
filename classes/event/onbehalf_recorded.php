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
 * A rating or a contribution statement was entered on a student's behalf from the command line, and recorded with who,
 * why and the evidence (SPEC 21.6). Logged while the operator is "logged in as" the student, so the log's user is the
 * student and its real user the operator; "other" names the operator too.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class onbehalf_recorded extends onbehalf_base_event {
    /** @var string Create. */
    const CRUD = 'c';
    /** @var int An entry of the student's part. */
    const EDULEVEL = self::LEVEL_PARTICIPATING;

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_onbehalf_recorded', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->other['operatorid']}' entered a {$this->other['kind']} on the behalf of the user " .
            "with id '{$this->relateduserid}' in the Contribution 360 activity with course module id " .
            "'{$this->contextinstanceid}'.";
    }
}
