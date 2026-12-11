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

/**
 * A teacher looked at who rated a person, and how (Sections 12.1 and 18.2): the person's review page, which names the
 * raters beside their ratings in every round not anonymous to everyone (DECISIONS M4.1-07). Logged once per opening of
 * the page that shows a named rater (DECISIONS M7-08). The related user is the person whose raters were seen; "other"
 * holds how many rounds named their raters.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class identities_viewed extends \core\event\base {
    /**
     * Creates the event.
     *
     * @param context_module $context The activity's context.
     * @param int $subjectid The person whose raters were seen.
     * @param int $rounds How many rounds named their raters.
     * @return self
     */
    public static function create_for(context_module $context, int $subjectid, int $rounds): self {
        return self::create([
            'context' => $context,
            'relateduserid' => $subjectid,
            'other' => ['rounds' => $rounds],
        ]);
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
    }

    /**
     * Restore mapping of the object: the event has none (the person seen is its related user).
     *
     * @return string
     */
    public static function get_objectid_mapping() {
        return \core\event\base::NOT_MAPPED;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_identities_viewed', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' viewed who rated the user with id '{$this->relateduserid}' in the " .
            "Contribution 360 activity with course module id '{$this->contextinstanceid}'.";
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
     * Checks that the person is given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (empty($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
    }

    /**
     * Restore mapping of "other": nothing to map.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['rounds' => \core\event\base::NOT_MAPPED];
    }
}
