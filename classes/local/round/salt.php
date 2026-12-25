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

namespace mod_contribution\local\round;

use mod_contribution\local\rules\salted_random;
use mod_contribution\local\rules\seeded_random;
use stdClass;

/**
 * A round's secret behind everything the plugin shuffles that a student could see or be affected by: the aliases of the
 * people and teams rated, "N random teams", the order of the backup raters, the order people are shown in and the order
 * of the feedback.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class salt {
    /** @var string The round's field that holds it. */
    const SECRET = 'salt';

    /**
     * A new salt: 64 hexadecimal characters.
     *
     * @return string
     */
    public static function draw(): string {
        return bin2hex(random_bytes(32));
    }

    /**
     * A salt as it may be stored: what draw() gives, or null for anything else (a damaged backup).
     *
     * @param mixed $value The value.
     * @return string|null
     */
    public static function clean($value): ?string {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) ? $value : null;
    }

    /**
     * A round's salt, or '' for a round made before release 1.0.5.
     *
     * @param stdClass $round The round.
     * @return string
     */
    public static function of(stdClass $round): string {
        return (string)($round->{self::SECRET} ?? '');
    }

    /**
     * The random sequence of a round for one purpose: from its salt, or, for a round without one, the sequence it
     * always had.
     *
     * @param stdClass $round The round.
     * @param string $purpose What it is for.
     * @param int $seed The seed of a round without a salt.
     * @return seeded_random
     */
    public static function random(stdClass $round, string $purpose, int $seed): seeded_random {
        $salt = self::of($round);
        return $salt === '' ? new seeded_random($seed) : new salted_random($salt, $purpose);
    }

    /**
     * A key that puts items in an order nobody can work out: 48 bits of a keyed hash (rounds with a salt only).
     *
     * @param string $salt The salt.
     * @param string $item The item, with what the order is for.
     * @return int
     */
    public static function order_key(string $salt, string $item): int {
        return (int)hexdec(substr(hash_hmac('sha256', $item, $salt), 0, 12));
    }

    /**
     * A handle for something the page must name without saying which it is (another team's card on the rating page): 16
     * hexadecimal characters of a keyed hash.
     *
     * @param string $salt The salt.
     * @param string $item The item, with what the handle is for.
     * @return string
     */
    public static function handle(string $salt, string $item): string {
        return substr(hash_hmac('sha256', 'handle:' . $item, $salt), 0, 16);
    }
}
