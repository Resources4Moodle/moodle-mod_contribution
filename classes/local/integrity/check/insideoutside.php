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

namespace mod_contribution\local\integrity\check;

use mod_contribution\local\calculation\engine;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\checks;
use mod_contribution\local\integrity\runner;
use mod_contribution\local\integrity\stats;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Inside and outside views that disagree (Section 11, "inside_outside"): when a round rated within teams or across
 * teams finishes and the activity has a finished round of the other kind, each person's normalised score (0 to 1) in
 * the two is compared, the latest finished round of the other kind being used. A team whose two orders agree less
 * than the site's threshold (Spearman's rho, default 0) is a warning, and so is a person whose two scores differ by
 * more than the site's gap (default 0.5).
 *
 * The other round's normalised scores are read once per run, card by card as the runner reads a round
 * (runner::norms()), and only the scores are kept (integrity-flags-6).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class insideoutside extends check_base {
    /** @var array|null [other round or null, its normalised scores], once worked out for $otherfor. */
    protected $other = null;
    /** @var int The round $other was worked out for. */
    protected $otherfor = 0;

    /**
     * The latest finished round of the other kind and its normalised scores, once per round checked.
     *
     * @param stdClass $round The round checked.
     * @param string $otherkind The other kind (inteam or crossteam).
     * @return array [round or null, person => normalised score]
     */
    protected function other(stdClass $round, string $otherkind): array {
        if ($this->other !== null && $this->otherfor === (int)$round->id) {
            return $this->other;
        }
        $other = null;
        foreach (round_manager::get_rounds((int)$round->contributionid) as $candidate) {
            if (
                $candidate->roundtype === $otherkind && !empty($candidate->enabled) && engine::finished($candidate)
                    && (!$other || (int)$candidate->timecutoff >= (int)$other->timecutoff)
            ) {
                $other = $candidate;
            }
        }
        $this->other = [$other, $other ? runner::norms($other) : []];
        $this->otherfor = (int)$round->id;
        return $this->other;
    }
    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'insideoutside';
    }

    /**
     * The teams and people whose two views disagree.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $kinds = ['inteam' => 'crossteam', 'crossteam' => 'inteam'];
        $otherkind = $kinds[(string)$round->roundtype] ?? null;
        if ($otherkind === null) {
            return [];
        }
        if (!$teams) {
            return [];
        }
        [$other, $othernorms] = $this->other($round, $otherkind);
        if (!$other) {
            return [];
        }
        $rhomin = checks::setting('integrity_insideoutside_rho');
        $gapmax = checks::setting('integrity_insideoutside_gap');
        $out = [];
        foreach ($teams as $groupid => $team) {
            $in = $round->roundtype === 'inteam' ? $team->norms : array_intersect_key($othernorms, $team->norms);
            $cross = $round->roundtype === 'inteam' ? array_intersect_key($othernorms, $team->norms) : $team->norms;
            $both = array_keys(array_intersect_key($in, $cross));
            $rho = stats::spearman($in, $cross);
            if ($rho !== null && $rho < $rhomin) {
                $out[] = $this->flag(self::WARN, $both, (int)$groupid, ['people' => array_map('intval', $both),
                    'rho' => round($rho, 3), 'otherround' => (int)$other->id], ['team' => (int)$groupid,
                    'otherround' => (int)$other->id]);
            }
            foreach ($both as $userid) {
                $gap = abs($in[$userid] - $cross[$userid]);
                if ($gap > $gapmax) {
                    $out[] = $this->flag(self::WARN, [$userid], (int)$groupid, ['person' => (int)$userid,
                        'inteam' => round($in[$userid], 3), 'crossteam' => round($cross[$userid], 3),
                        'gap' => round($gap, 3), 'otherround' => (int)$other->id], ['person' => (int)$userid,
                        'otherround' => (int)$other->id]);
                }
            }
        }
        return $out;
    }
}
