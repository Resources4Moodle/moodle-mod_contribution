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
 * A teacher decided the dispute of an entry made on a student's behalf: kept, or voided (SPEC 21.10; "other" holds the
 * state).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class onbehalf_decided extends onbehalf_base_event {
    /** @var string Update. */
    const CRUD = 'u';
    /** @var int A teacher acts on the student's work. */
    const EDULEVEL = self::LEVEL_TEACHING;

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_onbehalf_decided', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' decided the dispute of the {$this->other['kind']} entered on the behalf " .
            "of the user with id '{$this->relateduserid}' ({$this->other['state']}) in the Contribution 360 activity with " .
            "course module id '{$this->contextinstanceid}'.";
    }
}
