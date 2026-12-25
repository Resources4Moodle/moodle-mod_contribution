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

use mod_contribution\local\round\round_settings;

/**
 * Anonymity levels: who can see who wrote a rating.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class anonymity {
    /** @var string Identities shown to students and teachers. */
    const VISIBLE = 'visible';
    /** @var string Identities hidden from students. */
    const ANON_STUDENTS = 'anon_students';
    /** @var string Identities hidden from students and teachers. */
    const ANON_ALL = 'anon_all';

    /**
     * The sentence that tells raters who will see their ratings.
     *
     * @param string $level The round's anonymity level.
     * @return string
     */
    public static function sentence(string $level): string {
        if (!in_array($level, [self::VISIBLE, self::ANON_STUDENTS, self::ANON_ALL], true)) {
            $level = self::ANON_STUDENTS;
        }
        return get_string('anonymity_sentence_' . $level, 'mod_contribution');
    }

    /**
     * The sentence for the raters of a round: its level's, but in a round whose one rater of a team everybody knows (a
     * lead round) the truth, that nobody can hide them: the level promises what the round cannot keep.
     *
     * @param \stdClass $round The round (anonymity, roundtype).
     * @return string
     */
    public static function sentence_for(\stdClass $round): string {
        if (self::one_known_rater($round)) {
            return get_string('anonymity_sentence_lead', 'mod_contribution');
        }
        return round_settings::results_tell($round) ? get_string('anonymity_sentence_anon_all_tells', 'mod_contribution')
            : self::sentence((string)$round->anonymity);
    }

    /**
     * What a rater reads above their list: the round's sentence, with what is true of their own pairs beside it when a
     * rating of theirs can end up as a person's only one (lone_rater).
     *
     * @param task $task The rater's task.
     * @return string
     */
    public static function sentence_for_task(task $task): string {
        $lone = lone_rater::of($task);
        if (!$lone->sentences) {
            return self::sentence_for($task->round);
        }
        $said = self::sentence_for($task->round);
        if ($said === self::sentence(self::ANON_ALL)) {
            $said = get_string('anonymity_sentence_anon_all_results', 'mod_contribution');
        }
        return implode(' ', array_merge($lone->ofeveryone ? [] : [$said], $lone->sentences));
    }

    /**
     * Whether a round hides its raters from the students, yet each person has the one rater everybody knows: the team
     * lead.
     *
     * @param \stdClass $round The round.
     * @return bool
     */
    public static function one_known_rater(\stdClass $round): bool {
        $type = \mod_contribution\local\round\round_manager::get_type((string)$round->roundtype);
        return $type->default_raters() === 1 && !$type->allows_self() && (string)$round->anonymity !== self::VISIBLE;
    }
}
