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

use context_module;
use stdClass;

/**
 * Common ground of the integrity flag events (Section 11, M6; the events of Section 18.2, M7): the object is the flag,
 * and "other" holds the round, the check and the team the flag is filed under. The log never names the people a flag
 * is about: in a round anonymous to everyone that would name raters to teachers who read the logs (Section 12.1).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class flag_base_event extends \core\event\base {
    /**
     * Creates the event for a flag.
     *
     * @param stdClass $flag The flag (contribution_flag), with its id.
     * @param context_module $context The activity's context.
     * @param array $other Extra details.
     * @return static
     */
    public static function create_from_flag(stdClass $flag, context_module $context, array $other = []): self {
        return static::create([
            'objectid' => $flag->id,
            'context' => $context,
            'other' => ['roundid' => (int)$flag->roundid, 'checktype' => (string)$flag->checktype,
                'groupid' => (int)($flag->groupid ?? 0)] + $other,
        ]);
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_flag';
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The integrity flags page of the activity.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/flags.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Checks that the round and the check are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['roundid', 'checktype'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
    }

    /**
     * Restore mapping of the object: flags are restored with the user data (M7).
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_flag', 'restore' => 'contribution_flag'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round'],
            'groupid' => ['db' => 'groups', 'restore' => 'group'], 'checktype' => \core\event\base::NOT_MAPPED,
            'action' => \core\event\base::NOT_MAPPED];
    }
}
