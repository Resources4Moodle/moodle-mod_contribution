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
 * Common ground of the appeal events (Section 13.4, M6; the events of Section 18.2, M7): the object is the appeal, the
 * related user the student who appealed, and "other" holds the round (0 for the activity's result) and the appeal's
 * status. The appeal's text and the response stay in the appeal, not in the log.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class appeal_base_event extends \core\event\base {
    /**
     * Creates the event for an appeal.
     *
     * @param stdClass $appeal The appeal (contribution_appeal).
     * @param context_module $context The activity's context.
     * @return static
     */
    public static function create_from_appeal(stdClass $appeal, context_module $context): self {
        $event = static::create([
            'objectid' => $appeal->id,
            'context' => $context,
            'relateduserid' => (int)$appeal->userid,
            'other' => ['roundid' => (int)$appeal->roundid, 'status' => (string)$appeal->status],
        ]);
        $event->add_record_snapshot('contribution_appeal', $appeal);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_appeal';
        $this->data['crud'] = static::CRUD;
        $this->data['edulevel'] = static::EDULEVEL;
    }

    /**
     * The appeals page of the activity.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/appeals.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Checks that the student and the status are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['status'])) {
            throw new \coding_exception('The \'status\' value must be set in other.');
        }
    }

    /**
     * Restore mapping of the object: appeals are restored with the user data (M7).
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_appeal', 'restore' => 'contribution_appeal'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round'],
            'status' => \core\event\base::NOT_MAPPED];
    }
}
