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

/**
 * Anonymity levels (Section 12.1): who can see who wrote a rating. The level is a round setting; this
 * class gives the fixed sentence raters read on the rating page (and, from M6, on the results page).
 *
 * - visible: students and teachers see who wrote a rating;
 * - anon_students (the default): students do not, teachers do;
 * - anon_all: nobody sees it; teachers see the raters of a person numbered, never an id or a name (DECISIONS
 *   M5.1-05). A capability to see identities, with each view logged, may come with M6.
 *
 * Raters are never shown to the people they rate in M3: the pages that show ratings to others arrive
 * with M4 and M6 and follow the level.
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
}
