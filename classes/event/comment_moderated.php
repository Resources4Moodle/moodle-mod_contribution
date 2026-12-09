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
 * A teacher moderated a comment (Section 12.2 as the owner changed it, M6): approved it, or withheld it with a note.
 * The object is the step of the comment's history; "other" holds the round, the action and the field. The log names
 * neither the rater nor the person rated: in a round anonymous to everyone that would name raters to teachers who read
 * the logs (Section 12.1); the history itself keeps the step.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class comment_moderated extends \core\event\base {
    /**
     * Creates the event for a step of a comment's history.
     *
     * @param stdClass $step The step (contribution_moderation), with its id.
     * @param context_module $context The activity's context.
     * @return self
     */
    public static function create_from_step(stdClass $step, context_module $context): self {
        return self::create([
            'objectid' => $step->id,
            'context' => $context,
            'other' => ['roundid' => (int)$step->roundid, 'action' => (string)$step->action, 'field' => (string)$step->field],
        ]);
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_moderation';
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_comment_moderated', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' moderated a comment ({$this->other['action']}) in the round with id " .
            "'{$this->other['roundid']}' of the Contribution 360 activity with course module id '{$this->contextinstanceid}'.";
    }

    /**
     * The moderation page of the activity.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/moderation.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Checks that the round and the action are given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        foreach (['roundid', 'action'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The '$key' value must be set in other.");
            }
        }
    }

    /**
     * Restore mapping of the object: the moderation is restored with the user data (M7).
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_moderation', 'restore' => 'contribution_moderation'];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['roundid' => ['db' => 'contribution_round', 'restore' => 'contribution_round'],
            'action' => \core\event\base::NOT_MAPPED, 'field' => \core\event\base::NOT_MAPPED];
    }
}
