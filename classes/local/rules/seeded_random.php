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

namespace mod_contribution\local\rules;

/**
 * A small seeded random number generator, so that allocation and aliases repeat exactly (Section 7.2).
 *
 * It keeps its own state instead of seeding PHP's global generator, which other code shares. The
 * sequence is a 32-bit xorshift, the same on every platform and PHP version.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class seeded_random {
    /** @var int The current state, never 0. */
    protected $state;

    /**
     * Starts a sequence.
     *
     * @param int $seed Any integer; the same seed gives the same sequence.
     */
    public function __construct(int $seed) {
        // Mix the seed so that close seeds (round 1, round 2) start far apart.
        $state = (crc32('mod_contribution:' . $seed) ^ 0x9E3779B9) & 0xFFFFFFFF;
        $this->state = $state ?: 0x12345678;
        for ($i = 0; $i < 4; $i++) {
            $this->next();
        }
    }

    /**
     * The next number of the sequence.
     *
     * @return int Between 1 and 4294967295.
     */
    public function next(): int {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->state = $x & 0xFFFFFFFF;
        return $this->state;
    }

    /**
     * A number in a range.
     *
     * @param int $min The smallest value.
     * @param int $max The largest value.
     * @return int
     */
    public function between(int $min, int $max): int {
        if ($max <= $min) {
            return $min;
        }
        return $min + $this->next() % ($max - $min + 1);
    }

    /**
     * Shuffles a list (Fisher-Yates); keys are dropped.
     *
     * @param array $items The list.
     * @return array The shuffled list.
     */
    public function shuffle(array $items): array {
        $items = array_values($items);
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $this->between(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
        return $items;
    }
}
