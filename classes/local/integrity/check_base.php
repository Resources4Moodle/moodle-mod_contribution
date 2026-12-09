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

use stdClass;

/**
 * An integrity check (Section 11): looks at a finished round, one team's matrix at a time, and returns flags for a
 * teacher. A check never changes a grade (D12). New checks extend this class in the namespace
 * mod_contribution\local\integrity\check and are named in checks::NAMES.
 *
 * The runner calls run() with the round's cards a few at a time (the teams rated, SPEC 10.6 and 18.6), and once with the
 * teams of the raters for a check that looks at the raters' own teams (per_team_of_raters()). A check object lives for
 * one run, so it may keep what it read once (another round's scores, earlier flags) between the calls.
 *
 * Each flag carries the key of its finding (finding()): the check, the team it is filed under and what identifies the
 * finding (the people, the rater, the person rated, the other round). A teacher's decision on a flag holds for its
 * finding only (integrity-flags-1).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class check_base {
    /** @var string A note for the teacher. */
    const INFO = 'info';
    /** @var string A warning. */
    const WARN = 'warn';
    /** @var string A strong sign. */
    const HIGH = 'high';

    /**
     * The check's name, one of checks::NAMES.
     *
     * @return string
     */
    abstract public function get_name(): string;

    /**
     * The flags of a round.
     *
     * @param stdClass $round The round, finished.
     * @param team_matrix[] $teams Some of the round's teams, by group id.
     * @return stdClass[] Flags {checktype, severity, subjects (user ids), groupid, details (array), key}.
     */
    abstract public function run(stdClass $round, array $teams): array;

    /**
     * Whether the check looks at the raters' own teams rather than at the teams rated: the runner then calls run()
     * once, with one matrix per team of raters holding their submission times (the timing check).
     *
     * @return bool
     */
    public function per_team_of_raters(): bool {
        return false;
    }

    /**
     * Whether a round is rated across teams, where a card's raters come from other teams.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    protected static function across(stdClass $round): bool {
        return (string)($round->roundtype ?? '') === 'crossteam';
    }

    /**
     * A flag.
     *
     * @param string $severity INFO, WARN or HIGH.
     * @param int[] $subjects The people concerned.
     * @param int $groupid The team it is filed under (whose teachers see it).
     * @param array $details The numbers behind the flag.
     * @param array $identity What identifies the finding besides the check and the team; the subjects when empty.
     * @return stdClass
     */
    protected function flag(string $severity, array $subjects, int $groupid, array $details, array $identity = []): stdClass {
        $subjects = array_values(array_unique(array_map('intval', $subjects)));
        sort($subjects);
        $key = self::finding($this->get_name(), $groupid, $identity ?: ['subjects' => $subjects]);
        $details['key'] = $key;
        return (object)['checktype' => $this->get_name(), 'severity' => $severity, 'subjects' => $subjects,
            'groupid' => $groupid, 'details' => $details, 'key' => $key];
    }

    /**
     * The key of a finding: the check, the team and what identifies it, as one string.
     *
     * @param string $checktype The check.
     * @param int $groupid The team the flag is filed under.
     * @param array $identity What identifies the finding (people's ids sorted where order does not matter).
     * @return string
     */
    public static function finding(string $checktype, int $groupid, array $identity): string {
        ksort($identity);
        return $checktype . '|' . $groupid . '|' . json_encode($identity);
    }
}
