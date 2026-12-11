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
     * Flags worked out once the round's cards have all been read: a check that compares across the round (the usual
     * agreement of the round's raters) or across rounds (patterns) gives them here (SPEC 23.7). None by default.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $found The flags the run's checks found in the round so far.
     * @return stdClass[] Flags.
     */
    public function after(stdClass $round, array $found): array {
        return [];
    }

    /**
     * Whether a round's lists are orders (ranked by place) rather than values, for within().
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function ranks(stdClass $round): bool {
        return (string)($round->rankmethod ?? '') === 'order';
    }

    /**
     * One rater's scores of a set of people as if the list had held that set alone, so two raters can be compared over
     * the people both rated (each rater's own list leaves them out, which shifts every relative score: a team that
     * agreed one order would otherwise look as if each favoured the person below themselves). An order is scored again
     * by its places within the set (ties share the mean of their places), as the calculation scores a list of that
     * length; values (points, steps) are taken over their mean within the set. 1 is an average contribution either way.
     *
     * @param array $scores person => relative score, of the people of the set.
     * @param bool $ranks Whether the round ranks people by their order.
     * @return array person => score within the set.
     */
    public static function within(array $scores, bool $ranks): array {
        $count = count($scores);
        if (!$count) {
            return [];
        }
        if (!$ranks) {
            $mean = array_sum($scores) / $count;
            return $mean > 0 ? array_map(fn($value) => $value / $mean, $scores) : array_map(fn() => 1.0, $scores);
        }
        arsort($scores);
        $keys = array_keys($scores);
        $values = array_values($scores);
        $out = [];
        $mean = ($count + 1) / 2;
        for ($i = 0; $i < $count;) {
            $j = $i;
            while ($j + 1 < $count && abs($values[$j + 1] - $values[$i]) < 0.000001) {
                $j++;
            }
            // Places i+1 to j+1 (from the top) share the mean of their Borda scores count - place + 1.
            $score = $count - ($i + $j) / 2;
            for ($k = $i; $k <= $j; $k++) {
                $out[$keys[$k]] = $score / $mean;
            }
            $i = $j + 1;
        }
        return $out;
    }

    /**
     * The spread of one rater's list on a card in points per 100 (SPEC 23.6): the highest relative score less the
     * lowest, over the number of people in the list (for points exactly the highest share less the lowest in points of
     * 100). Null for a list of fewer than two people.
     *
     * @param array $given person => relative score.
     * @return float|null
     */
    public static function spread_of(array $given): ?float {
        if (count($given) < 2) {
            return null;
        }
        return round(100 * (max($given) - min($given)) / count($given), 6);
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
     * A note that a card's ratings cannot tell who is out of line (R103-B-51): "info", filed under the card (the team
     * rated), naming nobody, one per check and card.
     *
     * @param int $card The card.
     * @return stdClass
     */
    public function cannot_tell(int $card): stdClass {
        $identity = ['card' => $card, 'cannottell' => 1];
        return $this->flag(self::INFO, [], $card, $identity, $identity);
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
