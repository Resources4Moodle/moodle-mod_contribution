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
use mod_contribution\local\integrity\team_matrix;
use mod_contribution\local\round\current_rules;
use stdClass;

/**
 * Turns at the top: in a round rated within the team every rater shows a difference, as the round asks, yet the
 * differences cancel out and everybody ends at about an equal share.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class turns extends check_base {
    /** @var int The round the cards belong to. */
    protected $roundid = 0;
    /** @var array Candidates: card => [mean difference or null, raters]. */
    protected $candidates = [];
    /** @var float[] The mean differences of the other cards. */
    protected $usual = [];

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'turns';
    }

    /**
     * The mean difference of a card's raters, two by two, over the people both rated; null when no two raters rated two
     * people in common (a team of three or fewer).
     *
     * @param team_matrix $team The card.
     * @param bool $ranks Whether the round ranks people by their order.
     * @return float|null
     */
    public static function disagreement(team_matrix $team, bool $ranks): ?float {
        $raters = $team->raters();
        $differences = [];
        foreach ($raters as $i => $a) {
            foreach (array_slice($raters, $i + 1) as $b) {
                $differences[] = blocs::difference($team, $a, $b, $ranks);
            }
        }
        $differences = array_filter($differences, fn($difference) => $difference !== null);
        return $differences ? array_sum($differences) / count($differences) : null;
    }

    /**
     * Whether a card's lists all show a difference and yet cancel out.
     *
     * @param stdClass $setup The round's setup.
     * @param float $threshold The round's near-equal threshold.
     * @param team_matrix $team The card.
     * @return bool
     */
    protected static function cancels_out(stdClass $setup, float $threshold, team_matrix $team): bool {
        $lists = 0;
        foreach ($team->raters() as $raterid) {
            $spread = $team->spread($raterid);
            if ($spread === null) {
                continue;
            }
            $least = $setup->method->least_apart($setup->config, count($team->given($raterid)));
            $shown = $least ? $spread * (int)($setup->config['total'] ?? 100) / 100 >= $least - 0.000001
                : $spread > $threshold + 0.000001;
            if (!$shown) {
                return false;
            }
            $lists++;
        }
        $distance = checks::setting('integrity_turns_distance');
        $far = array_filter($team->factors, fn($factor) => abs($factor - 1) > $distance + 0.000001);
        return $lists >= 2 && !$far;
    }

    /**
     * Reads some cards; the flags come in after(), once the whole round is known.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[] None.
     */
    public function run(stdClass $round, array $teams): array {
        if ((string)$round->roundtype !== 'inteam' || !current_rules::has($round)) {
            return [];
        }
        if ($this->roundid !== (int)$round->id) {
            $this->roundid = (int)$round->id;
            $this->candidates = [];
            $this->usual = [];
        }
        $setup = engine::round_setup($round);
        $threshold = flatshares::threshold_of($round);
        foreach ($teams as $groupid => $team) {
            $difference = self::disagreement($team, self::ranks($round));
            if (self::cancels_out($setup, $threshold, $team)) {
                $this->candidates[(int)$groupid] = [$difference, $team->raters()];
            } else if ($difference !== null) {
                $this->usual[] = $difference;
            }
        }
        return [];
    }

    /**
     * The round's flags: the candidates whose raters disagree more than usual, and a note for each that cannot be
     * compared.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $found Not used.
     * @return stdClass[]
     */
    public function after(stdClass $round, array $found): array {
        $usual = $this->usual;
        sort($usual);
        $count = count($usual);
        $median = $count ? ($usual[intdiv($count - 1, 2)] + $usual[intdiv($count, 2)]) / 2 : null;
        $times = checks::setting('integrity_turns_usual');
        $limit = $median === null ? 0.0 : $times * $median;
        // How many teams can be measured at all: with one alone there is no other to compare it with.
        $measured = $count + count(array_filter($this->candidates, fn($candidate) => $candidate[0] !== null));
        $out = [];
        foreach ($this->candidates as $card => [$difference, $raters]) {
            if ($difference === null || ($times > 0 && $measured < 2)) {
                $out[] = $this->cannot_tell((int)$card);
            } else if ($difference > $limit + 0.000001) {
                $identity = ['card' => $card];
                $numbers = ['difference' => $difference, 'usual' => $median];
                $out[] = $this->flag(self::WARN, $raters, $card, $identity + ['raters' => $raters] + array_map(
                    fn($number) => round($number, 3),
                    array_filter($numbers, fn($number) => $number !== null)
                ), $identity);
            }
        }
        $this->candidates = [];
        $this->usual = [];
        $this->roundid = 0;
        return $out;
    }
}
