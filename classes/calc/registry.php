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

namespace mod_contribution\calc;

use core_component;
use mod_contribution\local\refused;

/**
 * The calculators: the installed contributioncalc subplugins (Section 10.3), in the order each gives
 * itself.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class registry {
    /** @var string The calculator an activity uses when nothing else is said; it can never be uninstalled. */
    const DEFAULT = 'webpa';

    /** @var calculator_base[]|null The calculators, by type. */
    protected static $calculators = null;

    /**
     * Every calculator, in display order.
     *
     * @return calculator_base[] type => calculator
     */
    public static function get_calculators(): array {
        if (self::$calculators === null) {
            $found = [];
            foreach (array_keys(core_component::get_plugin_list('contributioncalc')) as $type) {
                $class = '\\contributioncalc_' . $type . '\\calculator';
                if (class_exists($class) && is_subclass_of($class, calculator_base::class)) {
                    $found[$type] = new $class();
                }
            }
            uasort($found, fn(calculator_base $a, calculator_base $b) => [$a->get_sort_order(), $a->get_type()]
                <=> [$b->get_sort_order(), $b->get_type()]);
            self::$calculators = $found;
        }
        return self::$calculators;
    }

    /**
     * Whether a calculator is installed.
     *
     * @param string $type The type.
     * @return bool
     */
    public static function exists(string $type): bool {
        return isset(self::get_calculators()[$type]);
    }

    /**
     * One calculator.
     *
     * @param string $type The type.
     * @return calculator_base
     * @throws refused err_unknowncalculator when there is no such calculator.
     */
    public static function get(string $type): calculator_base {
        $calculators = self::get_calculators();
        if (!isset($calculators[$type])) {
            throw new refused('err_unknowncalculator', s($type));
        }
        return $calculators[$type];
    }

    /**
     * The calculator of an activity, or the default when the one stored is not installed.
     *
     * @param \stdClass $contribution The activity.
     * @return calculator_base
     */
    public static function for_activity(\stdClass $contribution): calculator_base {
        $type = (string)($contribution->calculator ?? '');
        return self::exists($type) ? self::get($type) : self::get(self::DEFAULT);
    }

    /**
     * The installed calculators by name, for a select.
     *
     * @return string[] type => name
     */
    public static function options(): array {
        return array_map(fn(calculator_base $c) => $c->get_name(), self::get_calculators());
    }

    /**
     * Forgets the cached list.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$calculators = null;
    }
}
