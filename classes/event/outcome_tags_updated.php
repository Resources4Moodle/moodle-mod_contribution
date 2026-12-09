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
 * The outcome tags of a round, or of one of its criteria, were changed or moved to the current curriculum
 * (M4.1). "other" holds the criterion (0 for the round), how many tags the item has, whether the round was
 * locked (its results released: CS6) and the reason given, which a locked round needs.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class outcome_tags_updated extends round_base_event {
    /** @var string Update. */
    const CRUD = 'u';

    /**
     * The event's name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_outcome_tags_updated', 'mod_contribution');
    }

    /**
     * What happened.
     *
     * @return string
     */
    public function get_description() {
        $reason = ($this->other['reason'] ?? '') !== '' ? " Reason: {$this->other['reason']}" : '';
        return "The user with id '{$this->userid}' changed the outcome tags of the round with id '{$this->objectid}' " .
            "(criterion '{$this->other['criterionid']}') of the Contribution 360 activity with course module id " .
            "'{$this->contextinstanceid}'.{$reason}";
    }

    /**
     * The round's outcomes page.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/tags.php', ['id' => $this->contextinstanceid, 'roundid' => $this->objectid]);
    }

    /**
     * Restore mapping of "other".
     *
     * @return array
     */
    public static function get_other_mapping() {
        return parent::get_other_mapping() + ['criterionid' => ['db' => 'contribution_criteria',
            'restore' => 'contribution_criterion'], 'count' => \core\event\base::NOT_MAPPED,
            'locked' => \core\event\base::NOT_MAPPED, 'reason' => \core\event\base::NOT_MAPPED];
    }
}
