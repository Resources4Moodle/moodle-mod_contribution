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
 * A teacher made a decision on a cluster of flags, a selection or a team, or undid one (SPEC 23.8, 23.9): one event for
 * the decision, besides the events of each change it made. "other" holds its kind, its team, how many members and flags
 * it named, how many changes it made, proposed or had refused, and whether it was undone.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class decision_made extends \core\event\base {
    /**
     * Creates the event for a decision.
     *
     * @param stdClass $decision The row of contribution_decision.
     * @param context_module $context The activity's context.
     * @param array $counts done, proposed, refused.
     * @return self
     */
    public static function create_from_decision(stdClass $decision, context_module $context, array $counts): self {
        $event = self::create(['objectid' => $decision->id, 'context' => $context, 'other' => [
            'kind' => (string)$decision->kind,
            'groupid' => (int)$decision->groupid,
            'members' => count(json_decode((string)$decision->members, true) ?: []),
            'flags' => count(json_decode((string)$decision->flags, true) ?: []),
            'done' => (int)($counts['done'] ?? 0),
            'proposed' => (int)($counts['proposed'] ?? 0),
            'refused' => (int)($counts['refused'] ?? 0),
            'undone' => (string)$decision->status !== 'applied' ? 1 : 0,
        ]]);
        $event->add_record_snapshot('contribution_decision', $decision);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_decision';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_decision_made', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $what = !empty($this->other['undone']) ? 'undid' : 'made';
        return "The user with id '{$this->userid}' $what the decision with id '{$this->objectid}' ({$this->other['kind']}) " .
            "in the Contribution 360 activity with course module id '{$this->contextinstanceid}': " .
            "{$this->other['done']} change(s) made, {$this->other['proposed']} proposed, {$this->other['refused']} refused.";
    }

    /**
     * The flags page, where the recent decisions are listed.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/flags.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Restore mapping of the object.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_decision', 'restore' => 'contribution_decision'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['groupid' => ['db' => 'groups', 'restore' => 'group'], 'kind' => \core\event\base::NOT_MAPPED,
            'members' => \core\event\base::NOT_MAPPED, 'flags' => \core\event\base::NOT_MAPPED,
            'done' => \core\event\base::NOT_MAPPED, 'proposed' => \core\event\base::NOT_MAPPED,
            'refused' => \core\event\base::NOT_MAPPED, 'undone' => \core\event\base::NOT_MAPPED];
    }
}
