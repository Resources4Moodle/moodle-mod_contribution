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
 * Common ground of the submission events (Section 18.2): a rater's ratings in a round. The object is
 * the round, as for the other round events; "other" holds the round id, the submission id and the
 * submission's status.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class submission_event extends round_base_event {
    /**
     * Creates the event for a rater's submission.
     *
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param stdClass $submission The submission.
     * @return static
     */
    public static function create_from_submission(stdClass $round, context_module $context, stdClass $submission): self {
        $event = static::create_from_round($round, $context, ['submissionid' => (int)$submission->id,
            'status' => (string)$submission->status]);
        $event->add_record_snapshot('contribution_submission', $submission);
        return $event;
    }

    /**
     * Sets the basic properties: a rater taking part.
     *
     * @return void
     */
    protected function init() {
        parent::init();
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    }

    /**
     * The rating page of the round.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/contribution/rate.php', ['id' => $this->contextinstanceid,
            'roundid' => $this->other['roundid']]);
    }

    /**
     * Checks that the submission is given.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['submissionid'])) {
            throw new \coding_exception('The \'submissionid\' value must be set in other.');
        }
    }

    /**
     * Restore mapping of "other": submissions travel with user data only (M7), so not mapped yet.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return parent::get_other_mapping() + ['submissionid' => \core\event\base::NOT_MAPPED];
    }
}
