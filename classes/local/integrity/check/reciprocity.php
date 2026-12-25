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
use mod_contribution\local\integrity\card_findings;
use mod_contribution\local\integrity\check_base;
use mod_contribution\local\integrity\checks;
use mod_contribution\local\integrity\runner;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Pairs who put each other first ("reciprocity"): in one team's matrix, a placed b first alone and b placed a first
 * alone.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class reciprocity extends check_base {
    /** @var array|null pair key => how many other rounds flagged it, once read for the round. */
    protected $earlier = null;
    /** @var int The round $earlier was read for. */
    protected $earlierfor = 0;

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'reciprocity';
    }

    /**
     * The pair's flags in the activity's other finished rounds, in one query, read once per round.
     *
     * @param stdClass $round The round.
     * @return array pair key ("a-b") => rounds.
     */
    protected function earlier(stdClass $round): array {
        global $DB;
        if ($this->earlier !== null && $this->earlierfor === (int)$round->id) {
            return $this->earlier;
        }
        // Only rounds this one may be put together with (itemised:comparable()): both hide their raters from teachers,
        // or none.
        $others = array_filter(
            round_manager::get_rounds((int)$round->contributionid),
            fn($r) => (int)$r->id !== (int)$round->id && engine::finished($r) && itemised::comparable($round, $r)
        );
        [$inothers, $params] = $DB->get_in_or_equal(array_keys($others) ?: [0], SQL_PARAMS_NAMED, 'st');
        $rows = $DB->get_records_sql(
            "SELECT f.id, f.roundid, f.checktype, f.subjects, f.details
               FROM {contribution_flag} f
              WHERE f.roundid $inothers AND f.checktype IN (:checktype, :card) AND f.status <> :cleared",
            $params + ['checktype' => $this->get_name(), 'card' => card_findings::CARD, 'cleared' => runner::CLEARED]
        );
        $rounds = [];
        foreach ($rows as $row) {
            // A flag of a round hidden from the teachers too can stand for several pairs, and for other findings
            // (card_findings).
            $pairs = [json_decode((string)$row->subjects, true) ?: []];
            if ($row->checktype === card_findings::CARD) {
                $each = card_findings::each($row->checktype, json_decode((string)$row->details, true) ?: []);
                $each = array_filter($each, fn($one) => $one->checktype === $this->get_name());
                $pairs = array_map(fn($one) => $one->details['pair'] ?? [], $each);
            }
            foreach ($pairs as $pair) {
                $rounds[implode('-', $pair)][(int)$row->roundid] = true;
            }
        }
        $this->earlier = array_map('count', $rounds);
        $this->earlierfor = (int)$round->id;
        return $this->earlier;
    }

    /**
     * The pairs of a round.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        $earlier = null;
        $warnfrom = (int)checks::setting('integrity_reciprocity_rounds');
        $out = [];
        foreach ($teams as $groupid => $team) {
            $tops = [];
            foreach ($team->raters() as $raterid) {
                $tops[$raterid] = $team->top($raterid);
            }
            foreach ($tops as $a => $b) {
                if ($b !== null && $a < $b && ($tops[$b] ?? null) === $a) {
                    $earlier = $earlier ?? $this->earlier($round);
                    $rounds = 1 + ($earlier[$a . '-' . $b] ?? 0);
                    $out[] = $this->flag(
                        $rounds >= $warnfrom ? self::WARN : self::INFO,
                        [$a, $b],
                        (int)$groupid,
                        ['pair' => [$a, $b], 'rounds' => $rounds]
                    );
                }
            }
        }
        return $out;
    }
}
