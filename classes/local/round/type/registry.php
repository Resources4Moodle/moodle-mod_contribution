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

namespace mod_contribution\local\round\type;

use mod_contribution\local\round\round_base;
use moodle_exception;

/**
 * The round types (Section 6.1), in display order: within team, cross-team, self, lead.
 *
 * Round types are plain classes since R1 (finding C1, decision D8): they differ only in defaults and
 * a few checks, so the subplugin seam moved to the ranking methods (mod_contribution\rank\registry).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class registry {
    /** @var string[] The types by stored name, in display order. */
    const TYPES = [
        inteam::NAME => inteam::class,
        crossteam::NAME => crossteam::class,
        self_placement::NAME => self_placement::class,
        lead::NAME => lead::class,
    ];

    /** @var round_base[]|null The type objects, by name. */
    protected static $types = null;

    /**
     * Every round type, in display order.
     *
     * @return round_base[] name => type
     */
    public static function get_types(): array {
        if (self::$types === null) {
            self::$types = [];
            foreach (self::TYPES as $name => $class) {
                self::$types[$name] = new $class();
            }
        }
        return self::$types;
    }

    /**
     * One round type.
     *
     * @param string $name The stored name.
     * @return round_base
     * @throws moodle_exception When there is no such type.
     */
    public static function get_type(string $name): round_base {
        $types = self::get_types();
        if (!isset($types[$name])) {
            throw new \mod_contribution\local\refused('err_unknowntype', s($name));
        }
        return $types[$name];
    }

    /**
     * Whether a name is a round type.
     *
     * @param string $name The name.
     * @return bool
     */
    public static function exists(string $name): bool {
        return isset(self::TYPES[$name]);
    }
}
