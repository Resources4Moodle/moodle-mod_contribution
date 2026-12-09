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

use stdClass;

/**
 * The final release date of an activity came and its grade gates opened (Section 9.3, decision D11): grades
 * hidden by the grade gate are shown in the gradebook. "other" holds how many.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gate_released extends \core\event\base {
    /**
     * Creates the event for an activity.
     *
     * @param stdClass $contribution The activity.
     * @param int $grades How many grades were shown.
     * @return self
     */
    public static function create_from_activity(stdClass $contribution, int $grades): self {
        $context = \mod_contribution\local\round\round_manager::get_context($contribution);
        $event = self::create(['objectid' => $contribution->id, 'context' => $context, 'other' => ['grades' => $grades]]);
        $event->add_record_snapshot('contribution', $contribution);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_gate_released', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The final release date of the Contribution 360 activity with course module id '{$this->contextinstanceid}' " .
            "came: {$this->other['grades']} grade(s) hidden by the grade gate were shown.";
    }

    /**
     * The activity's page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/view.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Restore mapping of the object.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution', 'restore' => 'contribution'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['grades' => \core\event\base::NOT_MAPPED];
    }
}
