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

use mod_contribution\local\rules\seeded_random;

/**
 * Aliases for the people rated (Section 7.2, step 5) and for teams in cross-team rounds (Section 8.1).
 *
 * Each person rated in a round gets one alias, the same for every rater, so teacher reports can refer
 * to it. Aliases are shuffled per round with a generator seeded with the round id, and a person does
 * not get an alias they had in an earlier round of the activity where that can be avoided. Styles:
 * letters (A to Z, then AA ...), numbers (1 to N) or word pairs; the words and the team names come
 * from language strings, so translations can replace them.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class alias_manager {
    /** @var string[] Alias styles. */
    const STYLES = ['letters', 'numbers', 'words'];

    /**
     * The n-th letter alias: 0 is A, 25 is Z, 26 is AA, 701 is ZZ, 702 is AAA.
     *
     * @param int $index From 0.
     * @return string
     */
    public static function letters(int $index): string {
        $out = '';
        $n = $index + 1;
        while ($n > 0) {
            $n--;
            $out = chr(65 + $n % 26) . $out;
            $n = intdiv($n, 26);
        }
        return $out;
    }

    /**
     * A list of distinct aliases in a style, in a fixed order.
     *
     * @param string $style letters, numbers or words.
     * @param int $count How many.
     * @return string[]
     */
    public static function generate(string $style, int $count): array {
        $out = [];
        if ($style === 'numbers') {
            for ($i = 1; $i <= $count; $i++) {
                $out[] = (string)$i;
            }
            return $out;
        }
        if ($style === 'words') {
            $first = self::word_list('aliaswords_first');
            $second = self::word_list('aliaswords_second');
            $pairs = count($first) * count($second);
            for ($i = 0; $i < $count; $i++) {
                $j = $i % max(1, $pairs);
                $word = get_string('aliaswordpair', 'mod_contribution', (object)[
                    'first' => $first[$j % count($first)],
                    'second' => $second[intdiv($j, count($first)) % count($second)],
                ]);
                $out[] = $i < $pairs ? $word : $word . ' ' . (intdiv($i, $pairs) + 1);
            }
            return $out;
        }
        for ($i = 0; $i < $count; $i++) {
            $out[] = self::letters($i);
        }
        return $out;
    }

    /**
     * Gives the people rated in a round their aliases.
     *
     * @param int $roundid The round (the seed).
     * @param string $style The round's alias style.
     * @param int[] $rateeids The people rated.
     * @param array $previous userid => [aliases they had in earlier rounds of the activity]
     * @return array userid => alias
     */
    public static function assign(int $roundid, string $style, array $rateeids, array $previous = []): array {
        $rateeids = array_values(array_unique(array_map('intval', $rateeids)));
        sort($rateeids);
        if (!$rateeids) {
            return [];
        }
        $random = new seeded_random($roundid * 7 + 1);
        $aliases = $random->shuffle(self::generate($style, count($rateeids)));
        $map = array_combine($rateeids, $aliases);

        // Avoid giving someone an alias they had before: swap with a person for whom the swap is harmless.
        $reused = fn(int $userid, string $alias) => in_array($alias, $previous[$userid] ?? [], true);
        foreach ($rateeids as $userid) {
            if (!$reused($userid, $map[$userid])) {
                continue;
            }
            foreach ($rateeids as $other) {
                if ($other !== $userid && !$reused($userid, $map[$other]) && !$reused($other, $map[$userid])) {
                    [$map[$userid], $map[$other]] = [$map[$other], $map[$userid]];
                    break;
                }
            }
        }
        return $map;
    }

    /**
     * Gives the teams rated in a round their team aliases ("Team Alpha" ...).
     *
     * @param int $roundid The round (the seed).
     * @param int[] $groupids The teams.
     * @return array groupid => team alias
     */
    public static function assign_teams(int $roundid, array $groupids): array {
        $groupids = array_values(array_unique(array_map('intval', $groupids)));
        sort($groupids);
        if (!$groupids) {
            return [];
        }
        $names = self::word_list('teamaliases');
        $labels = [];
        foreach (array_keys($groupids) as $i) {
            $name = $names[$i % count($names)];
            if ($i >= count($names)) {
                $name .= ' ' . (intdiv($i, count($names)) + 1);
            }
            $labels[] = get_string('teamalias', 'mod_contribution', $name);
        }
        $random = new seeded_random($roundid * 7 + 3);
        return array_combine($groupids, $random->shuffle($labels));
    }

    /**
     * A comma-separated list from a language string.
     *
     * @param string $identifier The string.
     * @return string[] Non-empty, trimmed items.
     */
    protected static function word_list(string $identifier): array {
        $items = array_values(array_filter(array_map('trim', explode(',', get_string($identifier, 'mod_contribution')))));
        return $items ?: ['?'];
    }
}
