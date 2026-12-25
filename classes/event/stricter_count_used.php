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
 * A round released before release 1.0.5 was given the stricter count of its minimum number of raters.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class stricter_count_used extends round_base_event {
    /** @var string Update. */
    const CRUD = 'u';

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_stricter_count_used', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $changed = (int)($this->other['changed'] ?? 0);
        return "The user with id '{$this->userid}' gave the round with id '{$this->objectid}' of the Contribution 360 " .
            "activity with course module id '{$this->contextinstanceid}' the stricter count of raters: only those who really " .
            "submitted count towards its minimum. The results of {$changed} people changed.";
    }
}
