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

namespace mod_contribution\rank;

use coding_exception;
use core_component;
use mod_contribution\local\refused;

/**
 * The ranking methods: the installed contributionrank subplugins (Section 8.2), in the order each
 * method gives itself (method_base::get_sort_order()).
 *
 * Tests can add a method of their own with add_for_testing() (correction 2 of order R1: no core
 * helper for fake plugins is needed, which Moodle 4.5 may not have).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class registry {
    /** @var string The method a round uses when nothing else is said; it can never be uninstalled. */
    const DEFAULT = 'order';

    /** @var method_base[]|null The methods, by type. */
    protected static $methods = null;

    /** @var method_base[] Methods added by tests, by type. */
    protected static $extra = [];

    /**
     * Every ranking method, in display order.
     *
     * @return method_base[] type => method
     */
    public static function get_methods(): array {
        if (self::$methods === null) {
            $found = [];
            foreach (array_keys(core_component::get_plugin_list('contributionrank')) as $type) {
                $class = '\\contributionrank_' . $type . '\\method';
                if (class_exists($class) && is_subclass_of($class, method_base::class)) {
                    $found[$type] = new $class();
                }
            }
            foreach (self::$extra as $type => $method) {
                $found[$type] = $method;
            }
            uasort($found, fn(method_base $a, method_base $b) => [$a->get_sort_order(), $a->get_type()]
                <=> [$b->get_sort_order(), $b->get_type()]);
            self::$methods = $found;
        }
        return self::$methods;
    }

    /**
     * One ranking method.
     *
     * @param string $type The method's type.
     * @return method_base
     * @throws refused When there is no such method.
     */
    public static function get_method(string $type): method_base {
        $methods = self::get_methods();
        if (!isset($methods[$type])) {
            throw new refused('err_unknownmethod', s($type));
        }
        return $methods[$type];
    }

    /**
     * Whether a method is installed.
     *
     * @param string $type The type.
     * @return bool
     */
    public static function exists(string $type): bool {
        return isset(self::get_methods()[$type]);
    }

    /**
     * A round's method configuration, decoded and completed, as stored (no site lock applied).
     *
     * @param string $type The method.
     * @param string|array|null $config The stored JSON, an array, or null for the defaults.
     * @return array Key => value.
     */
    public static function config(string $type, $config): array {
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        return self::get_method($type)->normalise_config(is_array($config) ? $config : []);
    }

    /**
     * A method configuration to store when a round that has not opened is saved: JSON of the completed
     * configuration, with the site's locks applied (owner's decision F4). Rounds that have opened keep
     * their stored configuration: their method settings are not saved again.
     *
     * @param string $type The method.
     * @param string|array|null $config The configuration, or null for the defaults.
     * @return string
     */
    public static function encode(string $type, $config): string {
        return json_encode(self::get_method($type)->apply_site_locks(self::config($type, $config)));
    }

    /**
     * The installed methods, each with its own description, as an HTML list: shown under the method
     * field of the round form and in the site setting, so a method added later explains itself
     * (review pass 2, P4).
     *
     * @return string HTML.
     */
    public static function descriptions_html(): string {
        $items = [];
        foreach (self::get_methods() as $method) {
            $items[] = \html_writer::tag('strong', s($method->get_name())) . ': ' . s($method->get_description());
        }
        return \html_writer::alist($items, ['class' => 'small text-muted mb-0']);
    }

    /**
     * Adds a method for a test (PHPUnit only), under its own type; reset_caches() removes it again.
     *
     * @param method_base $method The method.
     * @return void
     * @throws coding_exception Outside PHPUnit.
     */
    public static function add_for_testing(method_base $method): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            // @codeCoverageIgnoreStart
            // Refuses outside unit tests; PHPUnit cannot reach it.
            throw new coding_exception('Ranking methods can be added only in unit tests.');
            // @codeCoverageIgnoreEnd
        }
        self::$extra[$method->get_type()] = $method;
        self::$methods = null;
    }

    /**
     * Forgets the cached list and any method added by a test.
     *
     * @return void
     */
    public static function reset_caches(): void {
        self::$methods = null;
        self::$extra = [];
    }
}
