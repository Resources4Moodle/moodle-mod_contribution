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
 * A student asked for an extension or to be excused from a round (Section 9.8).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class excusal_requested extends excusal_base_event {
    /** @var string Create: a request. */
    const CRUD = 'c';
    /** @var int A student's action. */
    const EDULEVEL = self::LEVEL_PARTICIPATING;

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_excusal_requested', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' asked for an {$this->other['kind']} in the round with id " .
            "'{$this->other['roundid']}' of the Contribution 360 activity with course module id '{$this->contextinstanceid}'.";
    }
}
