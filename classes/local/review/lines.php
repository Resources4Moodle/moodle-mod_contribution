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

namespace mod_contribution\local\review;

use mod_contribution\local\integrity\card_findings;
use mod_contribution\local\integrity\flag_store;
use stdClass;

/**
 * What a rater wrote when asked why: the line that confirms a list on which everyone gets (nearly) the same, one for
 * each card, and the reason for points far from what their own evidence answers proposed, one for each person.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lines {
    /** @var stdClass The round. */
    protected $round;
    /** @var bool Whether the round hides more than one rater from the teachers too. */
    protected $apart;
    /** @var array group id => [rater => {level: string, reasons: [person => text], people: [person => pair]}]: who wrote something. */
    protected $cards = [];
    /** @var int[] group id => how many raters have a rating listed there. */
    protected $raters = [];

    /**
     * Reads the lines of some cards of a round at once.
     *
     * @param stdClass $round The round.
     * @param int[] $cards The teams rated.
     */
    public function __construct(stdClass $round, array $cards) {
        global $DB;
        $this->round = $round;
        $this->apart = itemised::guards($round);
        if ($this->apart && !itemised::settled($round)) {
            return;
        }
        $listed = itemised::on_cards($round, $cards);
        if (!$listed) {
            return;
        }
        $level = [];
        $rows = $DB->get_recordset_select(
            'contribution_submission',
            'roundid = :roundid AND flatreason IS NOT NULL',
            ['roundid' => $round->id],
            '',
            'id, raterid, flatreason'
        );
        foreach ($rows as $row) {
            $level[(int)$row->raterid] = json_decode((string)$row->flatreason, true) ?: [];
        }
        $rows->close();
        [$in, $params] = $DB->get_in_or_equal(array_keys($listed), SQL_PARAMS_NAMED);
        $reasons = $DB->get_records_sql_menu(
            "SELECT rt.allocationid, rt.proposalreason
               FROM {contribution_rating} rt
               JOIN {contribution_allocation} a ON a.id = rt.allocationid
              WHERE a.roundid = :roundid AND a.rateegroupid $in AND rt.criterionid = 0 AND rt.proposalreason IS NOT NULL",
            $params + ['roundid' => $round->id]
        );
        foreach ($listed as $groupid => $raters) {
            $this->raters[$groupid] = count($raters);
            foreach ($raters as $raterid => $pairs) {
                $mine = (object)['level' => trim((string)($level[$raterid]['g' . $groupid] ?? '')), 'reasons' => [],
                    'people' => array_flip($pairs)];
                foreach (array_intersect_key($pairs, $reasons) as $allocationid => $rateeid) {
                    if (trim((string)$reasons[$allocationid]) !== '') {
                        $mine->reasons[$rateeid] = trim((string)$reasons[$allocationid]);
                    }
                }
                if ($mine->level !== '' || $mine->reasons) {
                    $this->cards[$groupid][$raterid] = $mine;
                }
            }
        }
    }

    /**
     * What a rater wrote about a person they rated, and about the card that person is on, for beside the rating;
     * nothing where the lines stand by themselves (alone()).
     *
     * @param int $raterid The rater.
     * @param int $rateeid The person rated.
     * @return string[]
     */
    public function beside(int $raterid, int $rateeid): array {
        $out = [];
        foreach ($this->apart ? [] : $this->cards as $raters) {
            $mine = $raters[$raterid] ?? null;
            if (!$mine || !isset($mine->people[$rateeid])) {
                continue;
            }
            $out[] = $mine->level === '' ? null : get_string('lines_level', 'mod_contribution', $mine->level);
            $out[] = !isset($mine->reasons[$rateeid]) ? null
                : get_string('lines_reason', 'mod_contribution', $mine->reasons[$rateeid]);
        }
        return array_values(array_filter($out));
    }

    /**
     * Every line of some cards by itself, in the order of the words; nothing where the lines stand beside their raters,
     * nor for a card of which one rater's list alone is in.
     *
     * @param int[] $cards The teams rated.
     * @param bool $level Whether to take the lines about level lists.
     * @param bool $reasons Whether to take the reasons for points far from the answers.
     * @return string[]
     */
    public function alone(array $cards, bool $level = true, bool $reasons = true): array {
        $out = [];
        foreach ($this->apart ? array_intersect_key($this->cards, array_flip($cards)) : [] as $groupid => $raters) {
            foreach ($this->raters[$groupid] < itemised::LEAST ? [] : $raters as $mine) {
                $out[] = $level && $mine->level !== '' ? get_string('lines_level', 'mod_contribution', $mine->level) : null;
                foreach ($reasons ? $mine->reasons : [] as $text) {
                    $out[] = get_string('lines_reason', 'mod_contribution', $text);
                }
            }
        }
        $out = array_values(array_filter($out));
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Whether a flag is about a list its rater was asked to explain: a level list, or points far from the rater's
     * answers.
     *
     * @param stdClass $flag The flag (checktype, details).
     * @return bool
     */
    public static function belong_to(stdClass $flag): bool {
        $details = json_decode((string)$flag->details, true) ?: [];
        return in_array($flag->checktype, ['flatshares', card_findings::CARD], true)
            || ($flag->checktype === 'evidence' && isset($details['deviations']));
    }

    /**
     * What the raters of a flag's list wrote, for the flag's row: each with the rater's name where teachers see it, and
     * the person a reason is about; every such line of the card by itself where the round hides its raters from the
     * teachers too.
     *
     * @param stdClass $flag The flag.
     * @param string[] $names id => full name, of the raters and the people rated.
     * @return string[]
     */
    public function of_flag(stdClass $flag, array $names): array {
        if (!self::belong_to($flag)) {
            return [];
        }
        $card = flag_store::card($flag, $this->round);
        $level = $flag->checktype === 'flatshares';
        if ($this->apart) {
            // All of them with the flag that does not say what was found.
            return $this->alone([$card], $level || $flag->checktype === card_findings::CARD, !$level);
        }
        $details = json_decode((string)$flag->details, true) ?: [];
        $about = array_flip(array_column($details['deviations'] ?? [], 'person'));
        $out = [];
        foreach (array_intersect_key($this->cards[$card] ?? [], array_flip(flag_store::raters($flag))) as $raterid => $mine) {
            // Whoever leads the team is known; the round's words do not name them.
            $a = (object)['rater' => itemised::hidden($this->round) ? get_string('lines_lead', 'mod_contribution')
                : ($names[$raterid] ?? '-')];
            if ($level && $mine->level !== '') {
                $a->text = $mine->level;
                $out[] = get_string('lines_level_by', 'mod_contribution', $a);
            }
            foreach (array_intersect_key($mine->reasons, $level ? [] : $about) as $rateeid => $text) {
                $a->text = $text;
                $a->person = $names[$rateeid] ?? '-';
                $out[] = get_string('lines_reason_by', 'mod_contribution', $a);
            }
        }
        return $out;
    }

    /**
     * The people whose names of_flag() uses.
     *
     * @param stdClass $flag The flag.
     * @return int[]
     */
    public static function people_of(stdClass $flag): array {
        $details = json_decode((string)$flag->details, true) ?: [];
        return self::belong_to($flag) ? array_merge(flag_store::raters($flag), array_map(
            'intval',
            array_column($details['deviations'] ?? [], 'person')
        )) : [];
    }
}
