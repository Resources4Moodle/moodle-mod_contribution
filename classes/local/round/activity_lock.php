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

use core\lock\lock_config;
use core\lock\lock_factory;
use moodle_exception;
use stdClass;

/**
 * One core lock per activity around the changes that must never run twice at once (finding C8,
 * SPEC Section 15.5): opening, closing, reopening and re-allocating a round, calculating and releasing
 * results.
 *
 * The lock comes from core's lock factory for the component (`lock_config::get_lock_factory`), so it
 * holds across web servers and the command line. One factory object serves the whole request, so a
 * second attempt in the same request is refused as it would be from another request, except a change run() makes
 * inside another run() of the same activity: it runs under the lock already held (SPEC 23.8, a decision on a cluster).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class activity_lock {
    /** @var int Seconds to wait for the lock before giving up. */
    const TIMEOUT = 2;

    /** @var lock_factory|null The factory, shared by the request. */
    protected static $factory = null;

    /**
     * The lock factory of the component.
     *
     * @return lock_factory
     */
    public static function factory(): lock_factory {
        if (self::$factory === null) {
            self::$factory = lock_config::get_lock_factory('mod_contribution');
        }
        return self::$factory;
    }

    /**
     * Takes the activity's lock.
     *
     * @param stdClass $contribution The activity.
     * @param int $timeout Seconds to wait.
     * @return \core\lock\lock
     * @throws moodle_exception err_busy when another change holds the lock.
     */
    public static function acquire(stdClass $contribution, int $timeout = self::TIMEOUT): \core\lock\lock {
        $lock = self::factory()->get_lock('contribution_' . (int)$contribution->id, $timeout);
        if (!$lock) {
            throw new \mod_contribution\local\refused('err_busy');
        }
        return $lock;
    }

    /**
     * Runs a change under the activity's lock and releases it afterwards, also on failure.
     *
     * @param stdClass $contribution The activity.
     * @param callable $change The change.
     * @param int $timeout Seconds to wait for the lock (a calculation waits longer than a teacher's change).
     * @return mixed What the change returns.
     * @throws moodle_exception err_busy when another change holds the lock.
     */
    public static function run(stdClass $contribution, callable $change, int $timeout = self::TIMEOUT) {
        $id = (int)$contribution->id;
        if (isset(self::$held[$id])) {
            // A change made inside another one of the same request (a decision on a cluster writing its overrides, SPEC
            // 23.8) runs under the lock already held.
            return $change();
        }
        $lock = self::acquire($contribution, $timeout);
        self::$held[$id] = true;
        try {
            return $change();
        } finally {
            unset(self::$held[$id]);
            $lock->release();
        }
    }

    /** @var bool[] The activities whose lock run() holds now in this request, by id. */
    protected static $held = [];
}
