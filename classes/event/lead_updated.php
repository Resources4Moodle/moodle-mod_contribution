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
 * A teacher set or removed a team lead flag (finding C16; docs/DECISIONS.md, M3-03). The related user
 * is the person flagged; "other" holds the team (groupid) and the action (set or unset).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lead_updated extends \core\event\base {
    /** @var string The flag was set. */
    const SET = 'set';
    /** @var string The flag was removed. */
    const UNSET = 'unset';

    /**
     * Creates the event for one flag.
     *
     * @param \context_module $context The activity's context.
     * @param int $flagid The id of the flag's row (deleted already when it was removed).
     * @param int $groupid The team.
     * @param int $userid The person flagged.
     * @param string $action SET or UNSET.
     * @return self
     */
    public static function create_for(\context_module $context, int $flagid, int $groupid, int $userid, string $action): self {
        return self::create([
            'objectid' => $flagid,
            'context' => $context,
            'relateduserid' => $userid,
            'other' => ['groupid' => $groupid, 'action' => $action],
        ]);
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_leads';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_lead_updated', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $verb = ($this->other['action'] ?? '') === self::SET ? 'made' : 'removed';
        $role = $verb === 'made' ? 'a lead of' : 'as a lead from';
        return "The user with id '{$this->userid}' {$verb} the user with id '{$this->relateduserid}' {$role} the team with " .
            "id '{$this->other['groupid']}' in the Contribution 360 activity with course module id '{$this->contextinstanceid}'.";
    }

    /**
     * The team leads page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/leads.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Checks that the person, the team and the action are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['groupid'])) {
            throw new \coding_exception('The \'groupid\' value must be set in other.');
        }
        if (!in_array($this->other['action'] ?? '', [self::SET, self::UNSET], true)) {
            throw new \coding_exception('The \'action\' value must be set or unset.');
        }
    }

    /**
     * Restore mapping of the object: lead flags travel with user data only (M7), so not mapped yet.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_leads', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['groupid' => ['db' => 'groups', 'restore' => 'group']];
    }
}
