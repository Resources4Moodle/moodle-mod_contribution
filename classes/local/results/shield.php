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

namespace mod_contribution\local\results;

use mod_contribution\local\activity_settings;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\hold;
use mod_contribution\local\calculation\scores;
use mod_contribution\local\onbehalf\entries;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\round_settings;
use stdClass;

/**
 * Whether a student's result would tell them who gave it: in a round that hides its raters from the students, a result
 * that comes from the ratings of fewer than two people who really rated is never shown to the student as a number.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class shield {
    /**
     * Whether a round's type names its one rater by itself (self-placement and lead rounds).
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function names_its_rater(stdClass $round): bool {
        return round_manager::get_type((string)$round->roundtype)->default_raters() === 1;
    }

    /**
     * Whether a round promises its raters that the students they rate cannot tell who gave what.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function protects(stdClass $round): bool {
        return round_settings::hides_raters($round) && !self::names_its_rater($round);
    }

    /**
     * Whether a person's result in a round is not shown to them as a number.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass $row The person's stored result in the round (userid, rawscore, fallbackused, nreal).
     * @return bool
     */
    public static function hides(stdClass $contribution, stdClass $round, stdClass $row): bool {
        if (!self::protects($round) || (string)($row->fallbackused ?? '') !== '' || $row->rawscore === null) {
            return false;
        }
        return self::real_raters($contribution, $round, $row) < round_settings::MINRATERS_HIDDEN;
    }

    /**
     * How many people really rated a person in a round, their rating counting: as stored with the result; for a result
     * stored before release 1.0.5, worked out now from the ratings, as the calculation counts them.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param stdClass $row The person's stored result in the round (userid, nreal).
     * @return int
     */
    public static function real_raters(stdClass $contribution, stdClass $round, stdClass $row): int {
        if (isset($row->nreal)) {
            return (int)$row->nreal;
        }
        $person = self::scores_of($contribution, $round, (int)$row->userid);
        return $person ? (int)$person->nreal : 0;
    }

    /**
     * A person's scores in a round as the calculation reads them now, the ratings left out by a teacher or by a voided
     * entry not counted; null when nobody rates the person in the round.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int $userid The person.
     * @return stdClass|null One item of scores:for_lists().
     */
    public static function scores_of(stdClass $contribution, stdClass $round, int $userid): ?stdClass {
        global $DB;
        $groups = array_map('intval', $DB->get_fieldset_select(
            'contribution_allocation',
            'DISTINCT rateegroupid',
            'roundid = ? AND rateeid = ?',
            [$round->id, $userid]
        ));
        if (!$groups) {
            return null;
        }
        $setup = engine::round_setup($round);
        $effective = overrides::effective($contribution, [$userid]);
        $missing = in_array($contribution->missingrater ?? '', activity_settings::MISSINGRATER, true)
            ? (string)$contribution->missingrater : scores::MISSING_LEAVEOUT;
        return scores::for_lists(
            $round,
            $setup->type,
            $setup->method,
            $setup->config,
            $setup->criteria,
            $groups,
            $missing,
            [$userid],
            entries::with_voided(
                overrides::excluded_in($effective, (int)$round->id),
                entries::voided_raters($contribution)[(int)$round->id] ?? [],
                [$userid]
            ),
            overrides::weights_in($effective, (int)$round->id)
        )[$userid] ?? null;
    }

    /**
     * Whether the activity's contribution factor of a person is not shown to them as a number: a round that counts
     * towards it is itself not shown, unless a teacher set the factor or the grade (the number is then the teacher's).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The activity's rounds, by id.
     * @param stdClass[] $rows The person's stored round results, by round id.
     * @param stdClass $final The person's stored result for the activity (breakdown).
     * @return bool
     */
    public static function hides_final(stdClass $contribution, array $rounds, array $rows, stdClass $final): bool {
        foreach (json_decode((string)($final->breakdown ?? ''), true) ?: [] as $line) {
            if (in_array($line['key'] ?? '', ['factoradjusted', 'gradeset'], true)) {
                return false;
            }
        }
        return self::hides_counted($contribution, $rounds, $rows);
    }

    /**
     * Whether a round that counts towards a person's contribution factor is not shown to them as a number.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The activity's rounds, by id.
     * @param stdClass[] $rows The person's stored round results, by round id.
     * @return bool
     */
    public static function hides_counted(stdClass $contribution, array $rounds, array $rows): bool {
        foreach ($rows as $roundid => $row) {
            $round = $rounds[(int)$roundid] ?? null;
            if (
                $round && !empty($round->countsforgrade) && (float)$round->weight > 0
                    && self::hides($contribution, $round, $row)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the activity's contribution factor of a person is not shown to them, their round results read here.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $final The person's stored result for the activity (userid, breakdown).
     * @param stdClass[]|null $rounds The activity's rounds by id, when the caller has them.
     * @return bool
     */
    public static function hides_final_of(stdClass $contribution, stdClass $final, ?array $rounds = null): bool {
        $rounds = $rounds ?? round_manager::get_rounds((int)$contribution->id);
        $rows = self::counted_rows($contribution, $rounds, (int)$final->userid)[(int)$final->userid] ?? [];
        return self::hides_final($contribution, $rounds, $rows, $final);
    }

    /**
     * The stored round results a contribution factor may not be shown for, read once for one person or for everyone:
     * those of the rounds in the person's grade now (released, when results come out round by round) that count and
     * hide their raters.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass[] $rounds The activity's rounds, by id.
     * @param int $userid One person, or 0 for everyone.
     * @return array userid => [roundid => result]
     */
    public static function counted_rows(stdClass $contribution, array $rounds, int $userid = 0): array {
        global $DB;
        $all = $rounds;
        $rounds = array_filter(
            engine::rounds_in_grade($contribution, $rounds),
            fn($round) => !empty($round->countsforgrade) && self::protects($round)
        );
        if (!$rounds) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($rounds), SQL_PARAMS_NAMED);
        $where = "contributionid = :c AND criterionid = 0 AND roundid $in AND fallbackused IS NULL AND rawscore IS NOT NULL";
        $params['c'] = $contribution->id;
        if ($userid) {
            $where .= ' AND userid = :u';
            $params['u'] = $userid;
        }
        $out = [];
        $fields = 'id, userid, roundid, rawscore, fallbackused, nreal';
        $rows = $DB->get_recordset_select('contribution_result', $where, $params, '', $fields);
        foreach ($rows as $row) {
            $out[(int)$row->userid][(int)$row->roundid] = $row;
        }
        $rows->close();
        foreach (array_intersect_key(hold::people($contribution), $out) as $personid => $held) {
            $out[$personid] = array_intersect_key(
                $out[$personid],
                engine::rounds_in_grade($contribution, hold::as_closed($all, $held))
            );
        }
        return $out;
    }

    /**
     * How many raters a person had, for teachers: the ones who really rated, and those counted as having given equal
     * shares beside them ("2 + 1 counted as equal shares").
     *
     * @param int $raters Everyone counted.
     * @param int|null $real The ones who really rated; null when not known.
     * @return string
     */
    public static function raters_text(int $raters, ?int $real): string {
        if ($real === null || $real >= $raters) {
            return (string)$raters;
        }
        return get_string('raters_withequal', 'mod_contribution', (object)['real' => $real, 'equal' => $raters - $real]);
    }
}
