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

namespace mod_contribution\local\integrity;

use core\message\message;
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The notice "flags_ready" (Section 15.4): after a run of the integrity checks raised new flags, each teacher who looks
 * at the flags (the feature "flags": mod/contribution:moderate, everyone's results, the activity reached) hears once how
 * many of them concern their teams, with a link to the round's open flags. A teacher limited to their own groups counts
 * the flags filed under those groups only, and hears nothing when none is. The notice names no person and no check
 * (M6-D3; the flags page is where a teacher reads them).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class flags_notice {
    /**
     * Sends the notices of a run's new flags.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass[] $created The flags the run wrote new (groupid each).
     * @return int How many teachers were told.
     */
    public static function send(stdClass $contribution, stdClass $round, array $created): int {
        if (!$created) {
            return 0;
        }
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course, false, MUST_EXIST);
        $context = round_manager::get_context($contribution);
        $teachers = get_enrolled_users($context, 'mod/contribution:moderate', 0, 'u.*', null, 0, 0, true);
        $url = new moodle_url('/mod/contribution/flags.php', ['id' => $cm->id, 'roundid' => $round->id,
            'status' => runner::OPEN]);
        $sent = 0;
        foreach ($teachers as $teacher) {
            if (!features::can('flags', $contribution, $cm, $context, (int)$teacher->id)) {
                continue;
            }
            $count = self::count_for($created, group_access::allowed_groups($cm, (int)$teacher->id));
            if (!$count) {
                continue;
            }
            // Written in the teacher's language (QA-03).
            $build = function () use ($contribution, $round, $context, $count, $url, $teacher): message {
                $a = (object)['activity' => format_string($contribution->name, true, ['context' => $context]),
                    'round' => format_string($round->name, true, ['context' => $context]), 'count' => $count,
                    'url' => $url->out(false)];
                $one = $count === 1 ? '_one' : '';
                $message = new message();
                $message->component = 'mod_contribution';
                $message->name = 'flags_ready';
                $message->userfrom = \core_user::get_noreply_user();
                $message->userto = $teacher;
                $message->subject = get_string('flagsready_subject' . $one, 'mod_contribution', $a);
                $message->fullmessage = get_string('flagsready_body' . $one, 'mod_contribution', $a);
                $message->fullmessageformat = FORMAT_PLAIN;
                $message->fullmessagehtml = text_to_html($message->fullmessage, false, false, true);
                $message->smallmessage = $message->subject;
                $message->notification = 1;
                $message->contexturl = $a->url;
                $message->contexturlname = get_string('flags_title', 'mod_contribution');
                $message->courseid = (int)$contribution->course;
                return $message;
            };
            if (message_send(\mod_contribution\local\recipient::compose($teacher, $build))) {
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * How many of the new flags a teacher sees: all of them, or those filed under the teacher's groups.
     *
     * @param stdClass[] $created The new flags.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int
     */
    public static function count_for(array $created, ?array $allowed): int {
        if ($allowed === null) {
            return count($created);
        }
        $allowed = array_map('intval', $allowed);
        return count(array_filter($created, fn($flag) => in_array((int)$flag->groupid, $allowed, true)));
    }
}
