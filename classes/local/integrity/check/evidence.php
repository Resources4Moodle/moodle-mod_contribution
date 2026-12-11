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
use mod_contribution\local\participation\status;
use mod_contribution\local\rating\evidence as answers;
use stdClass;

/**
 * Answers and nominations against points (SPEC 23.7, the owner's E3): a rater whose points differ from what their own
 * evidence answers proposed beyond the tolerance (a note, with their reasons); a rater who named someone "contributed
 * most" and gave them less than an equal share (a warning); a person most often named "contributed most" on a card (at
 * least two raters, strictly the most) whose shared view is below an equal share (a warning).
 *
 * The proposals and reasons of a batch of cards are read in one query; the round's nominations once per run.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class evidence extends check_base {
    /** @var array [round id, rater => [kind => person]] read once per round. */
    protected $nominations = [0, []];

    /**
     * The check's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'evidence';
    }

    /**
     * The round's submitted nominations: rater => [kind => person].
     *
     * @param stdClass $round The round.
     * @return array
     */
    protected function nominations(stdClass $round): array {
        global $DB;
        if ($this->nominations[0] !== (int)$round->id) {
            [$in, $params] = $DB->get_in_or_equal(status::SUBMITTEDLIKE, SQL_PARAMS_NAMED, 'st');
            $rows = $DB->get_recordset_sql(
                "SELECT n.id, s.raterid, n.kind, n.rateeid
                   FROM {contribution_nomination} n
                   JOIN {contribution_submission} s ON s.id = n.submissionid
                  WHERE s.roundid = :roundid AND s.status $in AND n.rateeid > 0",
                $params + ['roundid' => $round->id]
            );
            $out = [];
            foreach ($rows as $row) {
                $out[(int)$row->raterid][(string)$row->kind] = (int)$row->rateeid;
            }
            $rows->close();
            $this->nominations = [(int)$round->id, $out];
        }
        return $this->nominations[1];
    }

    /**
     * The flags of some cards.
     *
     * @param stdClass $round The round.
     * @param array $teams The teams' matrices.
     * @return stdClass[]
     */
    public function run(stdClass $round, array $teams): array {
        global $DB;
        $out = [];
        if (!$teams) {
            return $out;
        }
        $setup = engine::round_setup($round);
        $tolerance = answers::tolerance((int)($setup->config['total'] ?? 100));
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', array_keys($teams)), SQL_PARAMS_NAMED, 'g');
        [$stin, $stparams] = $DB->get_in_or_equal(status::SUBMITTEDLIKE, SQL_PARAMS_NAMED, 'st');
        $rows = $DB->get_recordset_sql(
            "SELECT rt.id, a.raterid, a.rateeid, a.rateegroupid, rt.value, rt.proposal, rt.proposalreason
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
               JOIN {contribution_submission} s ON s.id = rt.submissionid
              WHERE a.roundid = :roundid AND a.rateegroupid $in AND rt.criterionid = 0 AND rt.proposal IS NOT NULL
                    AND rt.value IS NOT NULL AND s.status $stin
           ORDER BY a.rateegroupid, a.raterid, a.rateeid",
            $params + $stparams + ['roundid' => $round->id]
        );
        $deviations = [];
        foreach ($rows as $row) {
            $team = $teams[(int)$row->rateegroupid];
            if (!isset($team->scores[(int)$row->raterid][(int)$row->rateeid])) {
                // Only what the calculation counts.
                continue;
            }
            if (abs((float)$row->value - (int)$row->proposal) > $tolerance + 0.000001) {
                $deviations[(int)$row->rateegroupid][(int)$row->raterid][] = ['person' => (int)$row->rateeid,
                    'points' => (float)$row->value, 'proposal' => (int)$row->proposal,
                    'reason' => (string)$row->proposalreason];
            }
        }
        $rows->close();
        foreach ($deviations as $groupid => $raters) {
            foreach ($raters as $raterid => $people) {
                $teamid = self::across($round) ? $teams[$groupid]->team_of($raterid) : (int)$groupid;
                $identity = ['rater' => $raterid, 'card' => (int)$groupid, 'kind' => 'proposal'];
                $out[] = $this->flag(self::INFO, [$raterid], $teamid, $identity + ['deviations' => $people], $identity);
            }
        }

        $nominations = $this->nominations($round);
        foreach ($teams as $groupid => $team) {
            $named = [];
            foreach ($team->raters() as $raterid) {
                $most = $nominations[$raterid]['most'] ?? 0;
                $given = $team->given($raterid);
                if (!$most || !isset($given[$most])) {
                    continue;
                }
                $named[$most] = ($named[$most] ?? 0) + 1;
                if ($given[$most] < 1 - 0.000001) {
                    // Named "contributed most" and given less than an equal share.
                    $identity = ['rater' => $raterid, 'person' => $most, 'card' => (int)$groupid, 'kind' => 'nomination'];
                    $out[] = $this->flag(self::WARN, [$raterid, $most], (int)$groupid, $identity + [
                        'score' => round($given[$most], 3)], $identity);
                }
            }
            arsort($named);
            $top = array_slice($named, 0, 2, true);
            $person = (int)array_key_first($top);
            $count = (int)reset($top);
            $second = count($top) > 1 ? (int)array_values($top)[1] : 0;
            $view = $team->consensus()[$person] ?? null;
            if ($count >= 2 && $count > $second && $view !== null && $view < 1 - 0.000001) {
                $identity = ['person' => $person, 'card' => (int)$groupid, 'kind' => 'mostnamed'];
                $out[] = $this->flag(self::WARN, [$person], (int)$groupid, $identity + ['count' => $count,
                    'score' => round($view, 3)], $identity);
            }
        }
        return $out;
    }
}
