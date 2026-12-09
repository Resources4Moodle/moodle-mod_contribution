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
 * A proposed change of a person's result was decided (Section 13.3, M6; the event of Section 18.2, M7): approved (the
 * row's status is then applied or removed, and result_overridden is logged as well), rejected, or withdrawn by its
 * proposer. "other" holds the target, the round and the row's status after the decision.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class override_decided extends result_base_event {
    /** @var string Update: the proposal's decision is written. */
    const CRUD = 'u';

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_override_decided', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' decided a proposed change of the result of the user with id " .
            "'{$this->relateduserid}' ({$this->other['target']}, now {$this->other['status']}) in the Contribution 360 " .
            "activity with course module id '{$this->contextinstanceid}'.";
    }
}
