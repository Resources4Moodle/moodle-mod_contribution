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

use stdClass;

/**
 * A template of an activity's setup was saved (Section 17.2): from an activity, shared with the site, or imported. The
 * context is the course's (a course template) or the system's (a site template); "other" holds the level and the
 * activity it was saved from (0 when shared or imported).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class template_saved extends \core\event\base {
    /**
     * Creates the event for a template.
     *
     * @param stdClass $template The template (contribution_template), with its id.
     * @param \context $context Its context.
     * @param int $contributionid The activity it was saved from, or 0.
     * @return self
     */
    public static function create_from_template(stdClass $template, \context $context, int $contributionid = 0): self {
        $event = self::create([
            'objectid' => $template->id,
            'context' => $context,
            'other' => ['level' => $context->contextlevel == CONTEXT_SYSTEM ? 'site' : 'course',
                'contributionid' => $contributionid],
        ]);
        $event->add_record_snapshot('contribution_template', $template);
        return $event;
    }

    /**
     * Sets the basic properties.
     *
     * @return void
     */
    protected function init() {
        $this->data['objecttable'] = 'contribution_template';
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_template_saved', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '{$this->userid}' saved the {$this->other['level']} template of Contribution 360 with id " .
            "'{$this->objectid}'.";
    }

    /**
     * Checks that the level is given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['level'])) {
            throw new \coding_exception('The \'level\' value must be set in other.');
        }
    }

    /**
     * Restore mapping of the object: templates are not part of an activity's backup.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'contribution_template', 'restore' => \core\event\base::NOT_MAPPED];
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['level' => \core\event\base::NOT_MAPPED,
            'contributionid' => ['db' => 'contribution', 'restore' => 'contribution']];
    }
}
