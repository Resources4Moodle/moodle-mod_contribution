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
 * A teacher changed an open round's allocation or snapshot (Sections 6.3 and 7.4); "action" in other
 * is add, remove, move, keep, reallocate or exclude, with the users concerned.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class allocation_edited extends round_base_event {
    /** @var string Update. */
    const CRUD = 'u';

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_allocation_edited', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $action = $this->other['action'] ?? '';
        $details = [];
        foreach (['raterid' => 'user', 'rateeid' => 'person rated', 'groupid' => 'team', 'count' => 'count'] as $key => $label) {
            if (isset($this->other[$key])) {
                $details[] = "{$label} '{$this->other[$key]}'";
            }
        }
        $suffix = $details ? ' (' . implode(', ', $details) . ')' : '';
        return "The user with id '{$this->userid}' edited the allocation of the round with id '{$this->objectid}' of the " .
            "Contribution 360 activity with course module id '{$this->contextinstanceid}': {$action}{$suffix}.";
    }

    /**
     * Checks that the action is given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['action'])) {
            throw new \coding_exception('The \'action\' value must be set in other.');
        }
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return parent::get_other_mapping() + [
            'raterid' => ['db' => 'user', 'restore' => 'user'],
            'rateeid' => ['db' => 'user', 'restore' => 'user'],
            'groupid' => ['db' => 'groups', 'restore' => 'group'],
        ];
    }
}
