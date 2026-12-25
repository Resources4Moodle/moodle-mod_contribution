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
use mod_contribution\local\participation\status;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Patterns across rounds: a rater flat in every finished round they rated (at least the site's number of rounds,
 * default 2), and a favour edge found in at least that many rounds, within-team and cross-team alike (a friend in
 * another team).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class patterns extends check_base {
    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'patterns';
    }

    /**
     * Nothing per card: the patterns come after().
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        return [];
    }

    /**
     * What some flags found, one by one: a flag of a round hidden from the teachers too can stand for several
     * (card_findings).
     *
     * @param array $flags Items {checktype, details (array)}.
     * @return stdClass[] Items {checktype, details (array)}.
     */
    protected static function findings(array $flags): array {
        $out = [];
        foreach ($flags as $flag) {
            array_push($out, ...card_findings::each($flag->checktype, (array)$flag->details));
        }
        return $out;
    }

    /**
     * The flat raters and the favour edges of some flags: [rater => true], ["rater:person" => true].
     *
     * @param array $flags Items {checktype, details (array)}.
     * @return array [flat, edges]
     */
    protected static function read(array $flags): array {
        $flat = [];
        $edges = [];
        foreach (self::findings($flags) as $flag) {
            $details = $flag->details;
            if ($flag->checktype === 'flatshares' && isset($details['rater'])) {
                $flat[(int)$details['rater']] = true;
            } else if ($flag->checktype === 'favour' && isset($details['pair'])) {
                // Whoever's data were deleted has left the pair: 0, an edge of nobody a round rates now.
                [$a, $b] = array_map('intval', $details['pair']) + [0, 0];
                $edges["$a:$b"] = true;
                $edges["$b:$a"] = true;
            } else if ($flag->checktype === 'favour' && isset($details['rater'])) {
                $edges[(int)$details['rater'] . ':' . (int)($details['person'] ?? 0)] = true;
            }
        }
        return [$flat, $edges];
    }

    /**
     * The patterns of the round with the activity's other finished rounds.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $found The flags the run found in the round.
     * @return stdClass[]
     */
    public function after(stdClass $round, array $found): array {
        global $DB;
        $others = array_filter(
            round_manager::get_rounds((int)$round->contributionid),
            fn($r) => (int)$r->id !== (int)$round->id && engine::finished($r) && itemised::comparable($round, $r)
        );
        [$flatnow, $edgesnow] = self::read($found);
        if (!$others || (!$flatnow && !$edgesnow)) {
            return [];
        }
        $least = (int)checks::setting('integrity_patterns_rounds');
        $teamof = [];
        foreach ($found as $flag) {
            foreach ($flag->subjects as $userid) {
                $teamof[(int)$userid] = $teamof[(int)$userid] ?? (int)$flag->groupid;
            }
        }
        // What the other rounds found, round by round.
        [$in, $params] = $DB->get_in_or_equal(array_keys($others), SQL_PARAMS_NAMED, 'r');
        $rows = $DB->get_records_select(
            'contribution_flag',
            "roundid $in AND checktype IN ('flatshares', 'favour', 'card')",
            $params,
            'id',
            'id, roundid, checktype, details'
        );
        $byround = [];
        foreach ($rows as $row) {
            $byround[(int)$row->roundid][] = (object)['checktype' => $row->checktype,
                'details' => json_decode((string)$row->details, true) ?: []];
        }
        $flatrounds = [];
        $edgerounds = [];
        foreach ($byround as $roundid => $flags) {
            [$flat, $edges] = self::read($flags);
            foreach (array_keys($flat) as $raterid) {
                $flatrounds[$raterid][] = $roundid;
            }
            foreach (array_keys($edges) as $edge) {
                $edgerounds[$edge][] = $roundid;
            }
        }
        $out = [];
        // Flat in every finished round the rater rated.
        if ($flatnow) {
            [$rin, $rparams] = $DB->get_in_or_equal(array_keys($others + [(int)$round->id => $round]), SQL_PARAMS_NAMED, 'rr');
            [$uin, $uparams] = $DB->get_in_or_equal(array_keys($flatnow), SQL_PARAMS_NAMED, 'u');
            [$sin, $sparams] = $DB->get_in_or_equal(status::SUBMITTEDLIKE, SQL_PARAMS_NAMED, 'st');
            $rated = $DB->get_records_sql_menu(
                "SELECT raterid, COUNT(1) AS rounds
                   FROM {contribution_submission}
                  WHERE roundid $rin AND raterid $uin AND status $sin
               GROUP BY raterid",
                $rparams + $uparams + $sparams
            );
            foreach (array_keys($flatnow) as $raterid) {
                $rounds = array_merge([(int)$round->id], $flatrounds[$raterid] ?? []);
                if (count($rounds) >= $least && count($rounds) >= (int)($rated[$raterid] ?? 0)) {
                    sort($rounds);
                    $identity = ['rater' => $raterid, 'kind' => 'flat'];
                    $out[] = $this->flag(
                        self::WARN,
                        [$raterid],
                        $teamof[$raterid] ?? 0,
                        $identity + ['rounds' => $rounds],
                        $identity
                    );
                }
            }
        }
        // The same favour edge in several rounds.
        foreach (array_keys($edgesnow) as $edge) {
            $rounds = array_merge([(int)$round->id], $edgerounds[$edge] ?? []);
            if (count($rounds) < $least) {
                continue;
            }
            [$raterid, $rateeid] = array_map('intval', explode(':', $edge));
            sort($rounds);
            $identity = ['rater' => $raterid, 'person' => $rateeid, 'kind' => 'favour'];
            $out[] = $this->flag(
                self::HIGH,
                [$raterid, $rateeid],
                $teamof[$raterid] ?? 0,
                $identity + ['rounds' => $rounds],
                $identity
            );
        }
        return $out;
    }
}
