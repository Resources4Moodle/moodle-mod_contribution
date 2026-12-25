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
 * A random sequence nobody can work out without a round's secret: each number is taken from a keyed hash of the
 * sequence's purpose and its place, the key being the round's salt.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class salted_random extends seeded_random {
    /** @var string The round's salt. */
    protected $salt;
    /** @var string What the sequence is for: two purposes of one round never share a sequence. */
    protected $purpose;
    /** @var int The place of the next number. */
    protected $place = 0;

    /**
     * Starts a sequence.
     *
     * @param string $salt The round's salt.
     * @param string $purpose What the sequence is for.
     */
    public function __construct(string $salt, string $purpose) {
        $this->salt = $salt;
        $this->purpose = $purpose;
    }

    /**
     * The next number of the sequence.
     *
     * @return int Between 1 and 4294967295.
     */
    public function next(): int {
        $hash = hash_hmac('sha256', $this->purpose . '#' . $this->place++, $this->salt);
        return (int)hexdec(substr($hash, 0, 8)) ?: 1;
    }
}
