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
 * A student wrote or changed their contribution statement (Sections 8.5 and 18.2).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statement_updated extends \core\event\base {
    /**
     * Creates the event for a statement.
     *
     * @param \context_module $context The activity's context.
     * @param \stdClass $statement The statement.
     * @return self
     */
    public static function create_for(\context_module $context, \stdClass $statement): self {
        $event = self::create([
            'objectid' => $statement->id,
            'context' => $context,
            'relateduserid' => $statement->userid,
        ]);
        $event->add_record_snapshot('contribution_statement', $statement);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_statement';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_statement_updated', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' saved the contribution statement with id '{$this->objectid}' of the user " .
            "with id '{$this->relateduserid}' in the Contribution 360 activity with course module id " .
            "'{$this->contextinstanceid}'.";
    }

    /**
     * The statement page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/statement.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Restore mapping of the object: statements travel with user data only (M7), so not mapped yet.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_statement', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Restore mapping of "other": the event has none.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
