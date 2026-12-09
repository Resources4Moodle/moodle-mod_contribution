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

use stdClass;

/**
 * What a calculator is given for one team (Section 10.3): the activity's settings and, for every
 * person of the team, their round results, combined factor, team grade and penalty.
 *
 * A person is {userid, groupid, teamgrade (float or null), rawfactor (before the limits), factor (F,
 * within the limits), penalty (percent, the capped total of Section 9.4), penaltylines (the breakdown's
 * lines of each penalty), factorcap (null, or {cap, rounds} when the person's factor is capped for not
 * rating on time, P12), participation (by round id {penalty, done, late, status}: how they took part as a
 * rater), flags, rounds}; rounds are by round id {f (the factor used, or null when the round is left out
 * for the person), rawscore, nraters, normscore, self, done, late (hours), penalty, fallbackused}. Rounds
 * are those whose results may enter the activity's grade (finished, and released when results are
 * released round by round). A calculator works with "factor"; the module runs it a second time with the
 * capped factor for people whose factor is capped.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team_context {
    /** @var stdClass The activity. */
    public $contribution;

    /** @var int The team. */
    public $groupid = 0;

    /** @var float The maximum grade: the activity's points, or 100 for a scale or no grade. */
    public $maxgrade = 100.0;

    /** @var float The lowest combined factor. */
    public $factormin = 0.85;

    /** @var float The highest combined factor. */
    public $factormax = 1.15;

    /** @var float The grade floor, percent of the team grade (0 = off). */
    public $floorpct = 0.0;

    /** @var array The calculator's configuration. */
    public $config = [];

    /** @var string The activity's formula (formula calculator). */
    public $formula = '';

    /** @var stdClass[] The rounds whose results may enter the grade, by id, in order. */
    public $rounds = [];

    /** @var stdClass[] The people, by user id. */
    public $people = [];

    /**
     * Sets up the context of one team from the activity's settings.
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team.
     * @param float $maxgrade The maximum grade.
     * @param array $config The calculator's configuration.
     * @param stdClass[] $rounds The rounds, by id.
     * @return self
     */
    public static function make(stdClass $contribution, int $groupid, float $maxgrade, array $config, array $rounds): self {
        $context = new self();
        $context->contribution = $contribution;
        $context->groupid = $groupid;
        $context->maxgrade = $maxgrade;
        $context->factormin = (float)$contribution->factorcapmin;
        $context->factormax = (float)$contribution->factorcapmax;
        $context->floorpct = (float)$contribution->gradefloor;
        $context->config = $config;
        $context->formula = (string)($contribution->calcformula ?? '');
        $context->rounds = $rounds;
        return $context;
    }
}
