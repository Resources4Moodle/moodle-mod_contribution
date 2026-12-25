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

use mod_contribution\local\calculation\scores;
use mod_contribution\local\calculation\stricter_count;
use mod_contribution\local\moderation\visibility;
use mod_contribution\local\results\shield;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\round_settings;
use mod_contribution\local\round\snapshot;
use stdClass;

/**
 * What a rater is told whose rating can end up as the only one a person has.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lone_rater {
    /** @var string[] What the rater is told, one sentence each. */
    public $sentences = [];
    /** @var bool Whether the rater is the only one of everybody they rate, so that no promise is left to make. */
    public $ofeveryone = false;
    /** @var bool Whether these are all team-mates, who know that nobody else rates them. */
    public $ofteammates = false;

    /**
     * What the rater of a task is told.
     *
     * @param task $task The task.
     * @return self
     */
    public static function of(task $task): self {
        $out = new self();
        $round = $task->round;
        $raters = shield::protects($round) ? self::raters($round) : [];
        $only = ['own' => [], 'other' => []];
        $people = 0;
        $might = false;
        // In a self-placement nobody has a rater but themselves: raters() finds none.
        foreach ($raters ? $task->stored_rows() : [] as $item) {
            $people++;
            $many = $raters[(int)$item->row->rateeid] ?? 1;
            if ($many > 1) {
                $might = $might || self::counts($task->contribution, $round, $many);
            } else if (self::counts($task->contribution, $round, 1) || self::words_reach($round)) {
                $only[$item->card->own ? 'own' : 'other'][] = $item->row->label;
            }
        }
        $teachers = itemised::hidden($round) ? '_teachers' : '';
        foreach (array_filter($only) as $whose => $names) {
            $key = 'lonerater_' . $whose . (count($names) > 1 ? '_many' : '');
            $key .= self::counts($task->contribution, $round, 1) ? $teachers : '';
            $out->sentences[] = get_string($key, 'mod_contribution', implode(', ', $names));
        }
        if ($might) {
            $out->sentences[] = get_string('lonerater_might' . $teachers, 'mod_contribution');
        }
        $out->ofeveryone = $people > 0 && count($only['own']) + count($only['other']) === $people;
        $out->ofteammates = $people > 0 && count($only['own']) === $people;
        return $out;
    }

    /**
     * Whether in a round that hides its raters the result of a person can rest on one of them alone.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int $raters How many people are asked to rate the person.
     * @return bool
     */
    public static function counts(stdClass $contribution, stdClass $round, int $raters): bool {
        $type = round_manager::get_type((string)$round->roundtype);
        if (!shield::protects($round) || round_settings::rests_on_one($type, $round)) {
            return shield::protects($round);
        }
        // The older count: everyone who stays silent counts as an equal share, and towards the minimum.
        return stricter_count::offered($round) && ($contribution->missingrater ?? '') === scores::MISSING_EQUAL
            && $raters > 1 && scores::needed($round, $type, $raters) <= $raters;
    }

    /**
     * How many people rate each person of a round, those who have left it not counted.
     *
     * @param stdClass $round The round.
     * @return int[] person => raters.
     */
    protected static function raters(stdClass $round): array {
        global $DB;
        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT a.rateeid, COUNT(DISTINCT a.raterid)
               FROM {contribution_allocation} a
              WHERE a.roundid = :roundid AND a.raterid <> a.rateeid
                    AND NOT EXISTS (SELECT 1 FROM {contribution_snapshot} gone
                                     WHERE gone.roundid = a.roundid AND gone.userid = a.raterid
                                           AND gone.state IN (:withdrawn, :excluded))
           GROUP BY a.rateeid",
            ['roundid' => $round->id, 'withdrawn' => snapshot::WITHDRAWN, 'excluded' => snapshot::EXCLUDED]
        ));
    }

    /**
     * Whether words a rater writes about a person reach that person when nobody else wrote any, without the rater's
     * name: a justification that is not for teachers only, or feedback with a privacy minimum of one.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    protected static function words_reach(stdClass $round): bool {
        if (visibility::of($round) !== visibility::ANONYMOUS) {
            return false;
        }
        $feedback = trim((string)($round->prompts ?? ''), ', ') !== '' || !empty($round->askwelldone);
        return (($round->justify ?? 'none') !== 'none' && empty($round->justifyprivate))
            || ($feedback && (int)($round->feedbackmin ?? 1) < 2);
    }
}
