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

namespace mod_contribution\local\rating;

use stdClass;

/**
 * The comments a person received in a round, for teachers on the results page: each submitted rating's
 * justification with its prompt answers, the text on what the person did well among them (DECISIONS
 * M4-15). Who wrote them is never given, whatever the round's anonymity, and they come in no particular
 * order; the moderation and the students' view of Section 12 arrive in M6.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class comments {
    /**
     * The comments a person received in a round, from submitted ratings only.
     *
     * @param stdClass $round The round.
     * @param int $userid The person rated.
     * @return array Items {justification, answers: [{label, text}]}, sorted by their text.
     */
    public static function received(stdClass $round, int $userid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT rt.id, rt.justification, rt.feedback
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
               JOIN {contribution_submission} s ON s.id = rt.submissionid
              WHERE a.roundid = :roundid AND a.rateeid = :userid AND rt.criterionid = 0
                    AND s.status IN ('submitted', 'late') AND a.raterid <> a.rateeid",
            ['roundid' => $round->id, 'userid' => $userid]
        );
        $out = [];
        foreach ($rows as $row) {
            $answers = [];
            foreach (json_decode((string)$row->feedback, true) ?: [] as $prompt => $text) {
                $key = 'prompt_' . clean_param((string)$prompt, PARAM_ALPHA);
                if (trim((string)$text) === '') {
                    continue;
                }
                $answers[] = ['label' => get_string_manager()->string_exists($key, 'mod_contribution')
                    ? get_string($key, 'mod_contribution') : s($prompt), 'text' => (string)$text];
            }
            if (trim((string)$row->justification) === '' && !$answers) {
                continue;
            }
            $out[] = (object)['justification' => (string)$row->justification, 'answers' => $answers];
        }
        usort($out, fn($a, $b) => strcmp($a->justification . json_encode($a->answers), $b->justification
            . json_encode($b->answers)));
        return $out;
    }
}
