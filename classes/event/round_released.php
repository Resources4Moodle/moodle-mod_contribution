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
 * A round's results were released: students see them and the activity's grade includes them.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class round_released extends round_base_event {
    /** @var string Update. */
    const CRUD = 'u';

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_round_released', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $teams = fn(string $key) => implode(', ', array_map('intval', (array)($this->other[$key] ?? [])));
        $what = $teams('freedteams') === '' ? 'the results'
            : 'the results held back of the teams with ids ' . $teams('freedteams');
        $but = $teams('heldteams') === '' ? '' : ' The results of the teams with ids ' . $teams('heldteams') . ' were held back.';
        return "The user with id '{$this->userid}' released {$what} of the round with id '{$this->objectid}' of the " .
            "Contribution 360 activity with course module id '{$this->contextinstanceid}'." . $but;
    }

    /**
     * The results page of the round.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/results.php', ['id' => $this->contextinstanceid,
            'roundid' => $this->objectid]);
    }
}
