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
 * Common ground of the round events (Section 18.2): the object is a round, and the round id is in
 * "other" as well.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class round_base_event extends \core\event\base {
    /**
     * Creates the event for a round.
     *
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param array $other Extra details.
     * @return static
     */
    public static function create_from_round(stdClass $round, context_module $context, array $other = []): self {
        $event = static::create([
            'objectid' => $round->id,
            'context' => $context,
            'other' => ['roundid' => (int)$round->id, 'name' => (string)$round->name] + $other,
        ]);
        $event->add_record_snapshot('contribution_round', $round);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_round';
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The page of the activity's rounds.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/view.php', ['id' => $this->contextinstanceid, 'action' => 'rounds']);
    }

    /**
     * Checks that the round id is given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['roundid'])) {
            throw new \coding_exception('The \'roundid\' value must be set in other.');
        }
    }

    /**
     * Restore mapping of the object.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_round', 'restore' => 'contribution_round'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round']];
    }
}
