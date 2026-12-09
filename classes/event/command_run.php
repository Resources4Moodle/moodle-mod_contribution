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
 * A script of the plugin ran from the command line (SPEC 21.4), after its operator was authorised: "other" holds the
 * command, the action, the operator (operatorid), the user it acted as (asuserid), the system account and host it ran
 * under, the outcome (done, or the refusal's error code) and, for an entry on a student's behalf, the reason. When the
 * operator acted as someone else, the log's user is that person and its real user the operator (core's "log in as").
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class command_run extends \core\event\base {
    /**
     * Creates the event.
     *
     * @param \context $context The activity's context (the course's for teams.php).
     * @param array $other command, action, operatorid, asuserid, sysuser, host, outcome, reason.
     * @return self
     */
    public static function create_for(\context $context, array $other): self {
        return self::create(['context' => $context, 'relateduserid' => (int)$other['asuserid'], 'other' => $other]);
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_command_run', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $host = s((string)($this->other['host'] ?? ''));
        $sysuser = s((string)($this->other['sysuser'] ?? ''));
        return "The user with id '{$this->other['operatorid']}' ran cli/{$this->other['command']}.php " .
            "--action={$this->other['action']} as the user with id '{$this->other['asuserid']}' (system account " .
            "'$sysuser' on '$host'): {$this->other['outcome']}.";
    }

    /**
     * The activity, or the course for a script of the course.
     *
     * @return \moodle_url
     */
    public function get_url() {
        if ($this->contextlevel == CONTEXT_MODULE) {
            return new \moodle_url('/mod/contribution/view.php', ['id' => $this->contextinstanceid]);
        }
        return new \moodle_url('/course/view.php', ['id' => $this->courseid]);
    }

    /**
     * Checks that the command, the action, the operator, the user acted as and the outcome are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['command', 'action', 'operatorid', 'asuserid', 'outcome'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception('The \'' . $key . '\' value must be set in other.');
            }
        }
    }

    /**
     * No object.
     *
     * @return bool
     */
    public static function get_objectid_mapping() {
        return false;
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['operatorid' => ['db' => 'user', 'restore' => 'user'], 'asuserid' => ['db' => 'user', 'restore' => 'user'],
            'command' => \core\event\base::NOT_MAPPED, 'action' => \core\event\base::NOT_MAPPED,
            'sysuser' => \core\event\base::NOT_MAPPED, 'host' => \core\event\base::NOT_MAPPED,
            'outcome' => \core\event\base::NOT_MAPPED, 'reason' => \core\event\base::NOT_MAPPED];
    }
}
