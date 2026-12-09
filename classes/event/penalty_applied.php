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
 * A calculation applied a participation penalty to a person's result in the activity (Sections 9.4 and 18.2), or
 * changed it: logged when the activity's result is written with a total penalty other than the one it had (DECISIONS
 * M7-09), so a calculation that gives the same result again logs nothing. The object is the result; the related user
 * the person; "other" holds the total penalty in percent and the one before.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class penalty_applied extends \core\event\base {
    /**
     * Creates the event for a result.
     *
     * @param stdClass $result The activity's result of the person (contribution_result), with its id.
     * @param context_module $context The activity's context.
     * @param float $before The total penalty it had (0 for a new result).
     * @return self
     */
    public static function create_from_result(stdClass $result, context_module $context, float $before): self {
        return self::create([
            'objectid' => $result->id,
            'context' => $context,
            'relateduserid' => (int)$result->userid,
            'other' => ['totalpenalty' => round((float)$result->totalpenalty, 5), 'before' => round($before, 5)],
        ]);
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_result';
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_penalty_applied', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "A penalty of {$this->other['totalpenalty']}% (before: {$this->other['before']}%) applies to the result of " .
            "the user with id '{$this->relateduserid}' in the Contribution 360 activity with course module id " .
            "'{$this->contextinstanceid}'.";
    }

    /**
     * The person's review page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/review.php', ['id' => $this->contextinstanceid,
            'userid' => $this->relateduserid]);
    }

    /**
     * Checks that the person and the penalty are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['totalpenalty'])) {
            throw new \coding_exception('The \'totalpenalty\' value must be set in other.');
        }
    }

    /**
     * Restore mapping of the object: results are restored with the user data (M7).
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_result', 'restore' => 'contribution_result'];
    }

    /**
     * Restore mapping of "other": nothing to map.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['totalpenalty' => \core\event\base::NOT_MAPPED, 'before' => \core\event\base::NOT_MAPPED];
    }
}
