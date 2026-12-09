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

namespace mod_contribution\output;

use context_module;
use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_contribution\local\appeals\access;
use mod_contribution\local\appeals\appeals;
use mod_contribution\local\appeals\proposal;
use mod_contribution\local\appeals\window;
use moodle_url;
use stdClass;

/**
 * A student's appeals (Section 13.4: "Students see the appeal status and the response on the results page"),
 * rendered with the mod_contribution/appeal_status template: until when they may appeal against their released result
 * and the button to do it (Section 12.4, item 7), or the date the days for appeals ended; and each of their appeals,
 * the newest first, with its status in words, their text and file, the response and whether an upheld appeal changed
 * the result (the new values are on the results page, under its gates). Shown on the student's results page and on the
 * appeals page; nothing when appeals are off and the student has none.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appeal_status implements renderable, templatable {
    /** @var string[] The badge of each status: Moodle's badge colours, always with the status in words. */
    const BADGES = [
        appeals::OPEN => 'bg-warning text-dark',
        appeals::INREVIEW => 'bg-info text-white',
        appeals::UPHELD => 'bg-success text-white',
        appeals::REJECTED => 'bg-secondary text-dark',
    ];

    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The student. */
    protected $userid;

    /**
     * Sets up the view.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The student.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context, int $userid) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->userid = $userid;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/appeal_status.
     */
    public function export_for_template(renderer_base $output): array {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $refusal = access::make_refusal($this->contribution, $this->cm, $this->context, $this->userid);
        $until = window::open_until($this->contribution, $this->userid);
        $ended = window::ended($this->contribution, $this->userid);
        $items = [];
        foreach (appeals::of_person($this->contribution, $this->userid) as $appeal) {
            $items[] = self::export_appeal($this->contribution, $this->context, $appeal, false);
        }
        $canappeal = $refusal === null;
        return [
            'show' => $canappeal || $items || ($until > 0) || ($ended > 0),
            'canappeal' => $canappeal,
            'appealurl' => $canappeal ? (new moodle_url('/mod/contribution/appeals.php', ['id' => $this->cm->id,
                'do' => 'appeal']))->out(false) : null,
            'window' => $until ? get_string('appeals_window_until', 'mod_contribution', userdate($until, $format)) : '',
            'waitingnote' => $refusal === 'appeals_err_waiting' ? get_string('appeals_window_waiting', 'mod_contribution') : '',
            'ended' => $ended ? get_string('appeals_window_ended', 'mod_contribution', userdate($ended, $format)) : '',
            'appeals' => $items,
            'hasappeals' => !empty($items),
        ];
    }

    /**
     * One appeal as the templates show it, for the student or for the teachers.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param stdClass $appeal The appeal.
     * @param bool $staff True for the teachers' queue: who took or decided it is named for the teachers only.
     * @return array {id, sent, status, statuskey, badgeclass, explain, texthtml, file ({name, url} or null),
     *     responsehtml, hasresponse, decidedon, by, change}; the html escaped, its lines kept.
     */
    public static function export_appeal(stdClass $contribution, context_module $context, stdClass $appeal, bool $staff): array {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $by = [];
        if ($staff) {
            // Who took the appeal into review and when, and who decided it: each kept in its own field (the review's
            // finding 11).
            $taker = (int)($appeal->takenby ?? 0) ? \core_user::get_user((int)$appeal->takenby) : null;
            if ($taker) {
                $by[] = (int)($appeal->timetaken ?? 0) ? get_string('appeals_takenbywhen', 'mod_contribution', (object)[
                    'name' => fullname($taker), 'time' => userdate((int)$appeal->timetaken, $format)])
                    : get_string('appeals_takenby', 'mod_contribution', fullname($taker));
            }
            $decider = in_array($appeal->status, appeals::DECIDED, true) && (int)$appeal->respondedby
                ? \core_user::get_user((int)$appeal->respondedby) : null;
            if ($decider) {
                $by[] = get_string('appeals_decidedby', 'mod_contribution', fullname($decider));
            }
        }
        $by = implode('. ', $by);
        $response = (string)($appeal->response ?? '');
        return [
            'id' => (int)$appeal->id,
            'sent' => get_string('appeals_sentwhen', 'mod_contribution', userdate((int)$appeal->timecreated, $format)),
            'status' => get_string('appeals_status_' . $appeal->status, 'mod_contribution'),
            'statuskey' => (string)$appeal->status,
            'badgeclass' => self::BADGES[$appeal->status] ?? 'bg-secondary text-dark',
            'explain' => $staff ? '' : get_string('appeals_explain_' . $appeal->status, 'mod_contribution'),
            'texthtml' => nl2br(s((string)$appeal->text)),
            'file' => appeals::file_link($context, $appeal),
            'responsehtml' => nl2br(s($response)),
            'hasresponse' => $response !== '',
            'decidedon' => (int)$appeal->timeresolved ? get_string(
                'appeals_decidedwhen',
                'mod_contribution',
                userdate((int)$appeal->timeresolved, $format)
            ) : '',
            'by' => $by,
            // Teachers read the change in figures; the student reads what became of it (waiting for a second teacher,
            // made, or not made: the review's finding 2) and the values on their results page, where its gates apply (a
            // factor the results gate hides stays hidden here too).
            'change' => $staff ? proposal::describe($contribution, $context, $appeal)
                : proposal::student_text($contribution, $appeal),
        ];
    }
}
