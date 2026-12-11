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

namespace mod_contribution\local\participation;

use mod_contribution\local\calculation\engine;
use mod_contribution\local\gradebook;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Moodle's core grade penalties (Moodle 5.0 and later; Section 9.4).
 *
 * When the site has them for this activity (Site administration > Grades > Grade penalties: Contribution 360
 * among the supported activities, and a penalty plugin such as "Late submission penalties" enabled), the
 * late part goes to core: the activity's own late penalty is 0, the round form hides its late fields with a
 * note, and after each write to the gradebook core is asked to apply its penalty with the person's latest
 * late submission among the rounds of the grade (their submission time against their own due date). The
 * missed, quality and dependency penalties stay in the activity. Moodle 4.5 has no core grade penalties: the
 * activity's own late penalty always applies. Everything is detected at runtime, so nothing here can fail on
 * a site without them; grades on a scale or with no grade keep the activity's own late penalty, as core
 * penalises points only.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class core_penalty {
    /** @var string Core's penalty manager (Moodle 5.0 and later). */
    const MANAGER = '\core_grades\penalty_manager';

    /** @var string|null The class asked instead of core's manager, in a unit test only (as on 4.5, or one that fails). */
    protected static $manager = null;

    /**
     * Sets the class asked instead of core's penalty manager, for a unit test; null for core's again.
     *
     * @param string|null $class The class.
     * @return void
     */
    public static function set_manager_for_testing(?string $class): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            // @codeCoverageIgnoreStart
            // Refuses outside unit tests; PHPUnit cannot reach it.
            throw new \coding_exception('Only for unit tests');
            // @codeCoverageIgnoreEnd
        }
        self::$manager = $class;
    }

    /**
     * The penalty manager's class.
     *
     * @return string
     */
    protected static function manager(): string {
        return self::$manager ?? self::MANAGER;
    }

    /**
     * Whether this Moodle has core grade penalties at all.
     *
     * @return bool
     */
    public static function supported(): bool {
        return defined('FEATURE_GRADE_HAS_PENALTY') && class_exists(self::manager());
    }

    /**
     * Whether the site has core grade penalties on for Contribution 360: the activity among the enabled
     * modules, and a penalty plugin enabled.
     *
     * @return bool
     */
    public static function enabled_on_site(): bool {
        if (!self::supported()) {
            return false;
        }
        try {
            $manager = self::manager();
            if (!$manager::is_penalty_enabled_for_module('contribution')) {
                return false;
            }
            return class_exists('\core\plugininfo\gradepenalty')
                && (bool)\core\plugininfo\gradepenalty::get_enabled_plugins();
        } catch (\Throwable $e) {
            debugging('Core grade penalties could not be read: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * Whether core takes the late part for an activity: on for the site, and the activity graded in points.
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    public static function active(stdClass $contribution): bool {
        return (int)$contribution->grade > 0 && self::enabled_on_site();
    }

    /**
     * The submission time and due date to give core for a person: their latest late submission among the
     * rounds of the activity's grade (the one late by most), or their last submission on time.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people.
     * @return array userid => [submitted, due]
     */
    public static function dates_for(stdClass $contribution, array $userids): array {
        $rounds = engine::rounds_in_grade($contribution, round_manager::get_rounds((int)$contribution->id));
        $out = [];
        foreach ($rounds as $round) {
            foreach (status::for_round($round, $userids) as $userid => $info) {
                if (!$info->timesubmitted || $info->status === status::EXCUSED) {
                    continue;
                }
                $late = (int)$info->timesubmitted - (int)$info->dates->due;
                $best = $out[$userid] ?? null;
                if ($best === null || $late > $best[0] - $best[1]) {
                    $out[$userid] = [(int)$info->timesubmitted, (int)$info->dates->due];
                }
            }
        }
        return $out;
    }

    /**
     * Asks core to apply its late penalty to the grades just written (Section 9.4): each person's latest late
     * submission against their due date; someone not late, or without a submission, gets core's "no penalty"
     * (the date of the release against itself), so a penalty taken off before goes away.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $userids The people whose grades were written.
     * @return int How many people core was asked about.
     */
    public static function apply(stdClass $contribution, array $userids): int {
        if (!$userids || !self::active($contribution)) {
            return 0;
        }
        $item = gradebook::item($contribution);
        if (!$item) {
            return 0;
        }
        $dates = self::dates_for($contribution, $userids);
        $manager = self::manager();
        $asked = 0;
        foreach ($userids as $userid) {
            [$submitted, $due] = $dates[(int)$userid] ?? [time(), time()];
            try {
                $manager::apply_grade_penalty_to_user((int)$userid, $item, $submitted, $due);
                $asked++;
            } catch (\Throwable $e) {
                debugging('Core grade penalties could not be applied: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $asked;
    }
}
