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
use mod_contribution\local\integrity\team_matrix;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Inside and outside views that disagree (Section 11, "inside_outside"; SPEC 23.7, the owner's E2): when a round rated
 * within teams or across teams finishes, each team is compared with every finished round of the other kind that rated
 * it (its own review rounds, matched by the people of the team rated; not only the latest round, since release 1.0.3).
 * A team whose two orders agree less than the site's threshold (Spearman's rho, default 0) is a warning, and so is a
 * person whose two scores differ by more than the site's gap (default 0.5), and a team whose inside view is flat (every
 * rater of the team's within-team card flat by E1's measure, R103-B-38) while its outside view is differentiated (the
 * normalised scores at least the gap apart).
 *
 * The other rounds' normalised scores are read once per run, card by card as the runner reads a round
 * (runner::norms()), and only the scores are kept (integrity-flags-6).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class insideoutside extends check_base {
    /** @var float The largest spread of normalised scores that counts as a flat view. */
    const FLAT = 0.05;
    /** @var array|null [round id => [other round, its normalised scores]], once worked out for $otherfor. */
    protected $other = null;
    /** @var int The round $other was worked out for. */
    protected $otherfor = 0;
    /** @var array within-team round id => [group id => every rater flat], once per run (flat_teams()). */
    protected $flat = [];

    /**
     * The finished rounds of the other kind and their normalised scores, once per round checked.
     *
     * @param stdClass $round The round checked.
     * @param string $otherkind The other kind (inteam or crossteam).
     * @return array round id => [round, person => normalised score]
     */
    protected function others(stdClass $round, string $otherkind): array {
        if ($this->other !== null && $this->otherfor === (int)$round->id) {
            return $this->other;
        }
        $this->other = [];
        foreach (round_manager::get_rounds((int)$round->contributionid) as $candidate) {
            if ($candidate->roundtype === $otherkind && engine::finished($candidate)) {
                $this->other[(int)$candidate->id] = [$candidate, runner::norms($candidate)];
            }
        }
        $this->otherfor = (int)$round->id;
        return $this->other;
    }
    /**
     * Whether every rater of a team's within-team card who rated two people or more gave a level or nearly level list
     * (E1's measure, flatshares::is_flat()), and at least one did.
     *
     * @param team_matrix $team The card.
     * @param float $threshold The round's near-equal threshold.
     * @return bool
     */
    public static function all_flat(team_matrix $team, float $threshold): bool {
        $seen = false;
        foreach ($team->raters() as $raterid) {
            $flat = flatshares::is_flat($team, $raterid, $threshold);
            if ($flat === false) {
                return false;
            }
            $seen = $seen || $flat === true;
        }
        return $seen;
    }

    /**
     * The teams of a within-team round whose raters were all flat (all_flat()), read card batch by card batch and kept
     * as one answer per team, once per run.
     *
     * @param stdClass $inside The within-team round.
     * @return bool[] group id => whether every rater was flat.
     */
    protected function flat_teams(stdClass $inside): array {
        if (!isset($this->flat[(int)$inside->id])) {
            $threshold = flatshares::threshold_of($inside);
            $out = [];
            foreach (runner::batches(runner::cards($inside)) as $groups) {
                foreach (runner::matrices($inside, $groups) as $groupid => $team) {
                    $out[(int)$groupid] = self::all_flat($team, $threshold);
                }
            }
            $this->flat[(int)$inside->id] = $out;
        }
        return $this->flat[(int)$inside->id];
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
        $rhomin = checks::setting('integrity_insideoutside_rho');
        $gapmax = checks::setting('integrity_insideoutside_gap');
        $out = [];
        foreach ($this->others($round, $otherkind) as [$other, $othernorms]) {
            foreach ($teams as $groupid => $team) {
                $in = $round->roundtype === 'inteam' ? $team->norms : array_intersect_key($othernorms, $team->norms);
                $cross = $round->roundtype === 'inteam' ? array_intersect_key($othernorms, $team->norms) : $team->norms;
                $both = array_keys(array_intersect_key($in, $cross));
                if (count($both) < 2) {
                    // The other round did not rate this team (not its own review round).
                    continue;
                }
                $in = array_intersect_key($in, $cross);
                $cross = array_intersect_key($cross, $in);
                $rho = stats::spearman($in, $cross);
                if ($rho !== null && $rho < $rhomin) {
                    $out[] = $this->flag(self::WARN, $both, (int)$groupid, ['people' => array_map('intval', $both),
                        'rho' => round($rho, 3), 'otherround' => (int)$other->id], ['team' => (int)$groupid,
                        'otherround' => (int)$other->id]);
                }
                $flatinside = $round->roundtype === 'inteam' ? self::all_flat($team, flatshares::threshold_of($round))
                    : ($this->flat_teams($other)[(int)$groupid] ?? false);
                if ($flatinside && max($cross) - min($cross) >= $gapmax) {
                    // A flat inside view, every rater of the team flat by E1's measure (G2-13), with a differentiated
                    // outside view (E2).
                    $out[] = $this->flag(
                        self::WARN,
                        $both,
                        (int)$groupid,
                        ['people' => array_map('intval', $both),
                        'flatinside' => 1, 'outside' => round(max($cross) - min($cross), 3), 'otherround' => (int)$other->id],
                        ['team' => (int)$groupid, 'otherround' => (int)$other->id, 'flat' => 1]
                    );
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
        }
        return $out;
    }
}
