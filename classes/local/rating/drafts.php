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

use mod_contribution\local\participation\status;
use mod_contribution\local\round\lifecycle;

/**
 * Deleting old drafts (Section 15.5, the daily task cleanup_drafts): ratings saved as a draft and never submitted
 * count for nothing (DECISIONS M3-07), and once their round was released long ago they are only personal data kept
 * for no use. The task deletes the ratings of submissions never submitted in rounds released more than the site's
 * number of days ago (setting "cleanupdraftsdays", 365 shipped; 0 keeps them), with any moderation of them. The
 * submission row stays with its status, so the round's record of who took part (missed, excused, not required) does
 * not change: only the draft's texts and values go.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class drafts {
    /** @var int The shipped number of days after a release. */
    const DAYS = 365;

    /** @var int The most submissions one run cleans, so a first run on a large site stays short; the next run goes on. */
    const BATCH = 1000;

    /**
     * The site's number of days, 0 to keep drafts.
     *
     * @return int
     */
    public static function days(): int {
        $value = get_config('mod_contribution', 'cleanupdraftsdays');
        return $value === false || $value === null || $value === '' ? self::DAYS : max(0, (int)$value);
    }

    /**
     * Deletes the drafts of rounds released more than the site's days ago.
     *
     * @param int|null $now The time.
     * @return int How many draft submissions were cleaned.
     */
    public static function cleanup(?int $now = null): int {
        global $DB;
        $days = self::days();
        if ($days <= 0) {
            return 0;
        }
        $now = $now ?? time();
        // A draft never submitted: no submission time, and a status other than submitted, late or low quality (closing
        // the round marked it missed, or an excusal or a dependency excused it), with ratings left.
        [$notin, $notparams] = $DB->get_in_or_equal(status::SUBMITTEDLIKE, SQL_PARAMS_NAMED, 'st', false);
        $sql = "SELECT s.id
                  FROM {contribution_submission} s
                  JOIN {contribution_round} r ON r.id = s.roundid
                 WHERE s.timesubmitted = 0 AND s.status $notin
                       AND r.status = :released AND r.releasedtime > 0 AND r.releasedtime < :before
                       AND EXISTS (SELECT 1 FROM {contribution_rating} ra WHERE ra.submissionid = s.id)";
        $params = $notparams + ['released' => lifecycle::RELEASED, 'before' => $now - $days * DAYSECS];
        $ids = array_keys($DB->get_records_sql($sql, $params, 0, self::BATCH));
        if (!$ids) {
            return 0;
        }
        [$in, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records_select(
            'contribution_moderation',
            "ratingid IN (SELECT id FROM {contribution_rating} WHERE submissionid $in)",
            $inparams
        );
        $DB->delete_records_select('contribution_rating', "submissionid $in", $inparams);
        // The draft's evidence answers and nominations go with it (SPEC 23.3).
        evidence::delete_for_submissions("id $in", $inparams);
        $transaction->allow_commit();
        return count($ids);
    }
}
