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

use mod_contribution\local\calculation\engine;
use mod_contribution\local\participation\dates;
use mod_contribution\local\participation\status;
use mod_contribution\local\rating\anonymity;
use mod_contribution\local\results\shield;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\snapshot;
use stdClass;

/**
 * What teachers read of a round "hidden from students and teachers": never what one rater gave.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class itemised {
    /** @var int The fewest raters who submitted before teachers read what was written about a person, or found on their card. */
    const LEAST = 2;

    /**
     * Whether a round hides its raters from the teachers too.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function hidden(stdClass $round): bool {
        return (string)($round->anonymity ?? '') === anonymity::ANON_ALL;
    }

    /**
     * Whether teachers read no single rating of a round: a round that hides its raters from the teachers too and has
     * more than one rater to hide.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function guards(stdClass $round): bool {
        return self::hidden($round) && !shield::names_its_rater($round);
    }

    /**
     * The submissions whose comments teachers read, by their stored status: those that can reach the person rated,
     * submitted on time or late; and, in a round that hides its raters from the teachers too, one that failed the
     * quality check when its ratings count, since the review page lists it.
     *
     * @param stdClass $round The round.
     * @return string[]
     */
    public static function comment_statuses(stdClass $round): array {
        $failed = self::guards($round) && status::ratings_count(status::LOWQUALITY, $round);
        return array_merge([status::SUBMITTED, status::LATE], $failed ? [status::LOWQUALITY] : []);
    }

    /**
     * What teachers read instead when fewer than two raters are in.
     *
     * @return string
     */
    public static function notice(): string {
        return get_string('itemised_waits', 'mod_contribution');
    }

    /**
     * Until when somebody can still submit ratings, or change them, in a round that has finished: raters whose own
     * cut-off (an override, an extension) is still to come.
     *
     * @param stdClass $round The round, finished.
     * @param int|null $now The time.
     * @return int The latest of these cut-offs, or 0 when nobody can.
     */
    public static function open_until(stdClass $round, ?int $now = null): int {
        global $DB;
        $now = $now ?? time();
        $later = array_filter(
            dates::for_round($round),
            fn($own, $userid) => $userid && $own->extended && (int)$own->cutoff >= $now,
            ARRAY_FILTER_USE_BOTH
        );
        if (!$later) {
            return 0;
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($later), SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT a.raterid, s.status
               FROM {contribution_allocation} a
          LEFT JOIN {contribution_submission} s ON s.roundid = a.roundid AND s.raterid = a.raterid
              WHERE a.roundid = :roundid AND a.raterid $in",
            $params + ['roundid' => $round->id]
        );
        $until = 0;
        foreach ($rows as $row) {
            $own = $later[(int)$row->raterid];
            $done = in_array((string)$row->status, [status::SUBMITTED, status::LATE], true);
            $change = $round->editafter ?? 'locked';
            if ($done && ($change === 'locked' || ($change === 'untildue' && $now > (int)$own->due))) {
                continue;
            }
            $until = max($until, (int)$own->cutoff);
        }
        return $until;
    }

    /**
     * Whether nobody can submit ratings in a round any more: it has finished, for everyone.
     *
     * @param stdClass $round The round.
     * @param int|null $now The time.
     * @return bool
     */
    public static function settled(stdClass $round, ?int $now = null): bool {
        return engine::finished($round) && !self::open_until($round, $now);
    }

    /**
     * Whether a round hides its raters from the teachers too and somebody can still submit in it: nothing one by one
     * yet, and no check has run.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function is_open(stdClass $round): bool {
        return self::guards($round) && !self::settled($round);
    }

    /**
     * What a page that lists many rounds says of those that hide their raters from the teachers too and wait: said of
     * the round, whether there is something to show or not.
     *
     * @param stdClass[] $rounds The rounds; those switched off, and those that have not opened, are left out.
     * @param string $key The text for one that waits for a second rater, with the round's name; with "_open" the text
     *     for one in which somebody can still submit.
     * @param \context $context The activity's context.
     * @param bool $always Whether to say it of such a round also when nothing waits there.
     * @return array[] {text}
     */
    public static function notices(array $rounds, string $key, \context $context, bool $always = false): array {
        $out = [];
        foreach ($rounds as $round) {
            if (
                empty($round->enabled) || !lifecycle::is_locked($round) || !self::guards($round)
                    || (!$always && !self::waiting($round))
            ) {
                continue;
            }
            $name = format_string($round->name, true, ['context' => $context, 'escape' => false]);
            $out[] = ['text' => get_string($key . (self::settled($round) ? '' : '_open'), 'mod_contribution', $name)];
        }
        return $out;
    }

    /**
     * Whether what the checks find in two rounds may be put together: only when both let teachers see their raters or
     * both hide them, and nobody can submit in the other any more.
     *
     * @param stdClass $round The round checked.
     * @param stdClass $other Another round of the activity.
     * @return bool
     */
    public static function comparable(stdClass $round, stdClass $other): bool {
        return self::guards($round) === self::guards($other) && !self::is_open($other);
    }

    /**
     * The pairs of a round whose rating is listed one by one, as the calculation reads them (scores:for_lists()): the
     * rater submitted with a status whose ratings count in the round (status:ratings_count()), gave the person a
     * rating, did not mark them as "could not observe", and neither of the two has left the round.
     *
     * @param stdClass $round The round.
     * @return array [the FROM and WHERE clauses, their parameters]
     */
    protected static function listed(stdClass $round): array {
        global $DB;
        $statuses = array_filter(status::SUBMITTEDLIKE, fn($status) => status::ratings_count($status, $round));
        [$in, $params] = $DB->get_in_or_equal(array_values($statuses), SQL_PARAMS_NAMED, 'itst');
        return ["FROM {contribution_allocation} a
                 JOIN {contribution_submission} s ON s.roundid = a.roundid AND s.raterid = a.raterid
                WHERE a.roundid = :itround AND a.raterid <> a.rateeid AND s.status $in
                      AND EXISTS (SELECT 1 FROM {contribution_rating} rt
                                   WHERE rt.submissionid = s.id AND rt.allocationid = a.id AND rt.value IS NOT NULL)
                      AND NOT EXISTS (SELECT 1 FROM {contribution_rating} un
                                       WHERE un.submissionid = s.id AND un.allocationid = a.id AND un.criterionid = 0
                                             AND un.notobserved = 1)
                      AND NOT EXISTS (SELECT 1 FROM {contribution_snapshot} gone
                                       WHERE gone.roundid = a.roundid AND gone.userid IN (a.raterid, a.rateeid)
                                             AND gone.state IN (:itwithdrawn, :itexcluded))",
            $params + ['itround' => $round->id, 'itwithdrawn' => snapshot::WITHDRAWN, 'itexcluded' => snapshot::EXCLUDED]];
    }

    /**
     * How many of each person's raters are listed one by one in a round.
     *
     * @param stdClass $round The round.
     * @return int[] person rated => raters.
     */
    protected static function counts(stdClass $round): array {
        global $DB;
        [$sql, $params] = self::listed($round);
        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT a.rateeid, COUNT(DISTINCT a.raterid) $sql GROUP BY a.rateeid",
            $params
        ));
    }

    /**
     * The raters whose ratings of a person are listed one by one in a round.
     *
     * @param stdClass $round The round.
     * @param int $rateeid The person rated.
     * @return int[]
     */
    public static function raters(stdClass $round, int $rateeid): array {
        global $DB;
        [$sql, $params] = self::listed($round);
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT a.raterid $sql AND a.rateeid = :itratee",
            $params + ['itratee' => $rateeid]
        ));
    }

    /**
     * The raters who have a rating listed on some cards of a round.
     *
     * @param stdClass $round The round.
     * @param int[] $cards The teams rated.
     * @return array group id => [rater => the pairs listed: allocation id => person rated]
     */
    public static function on_cards(stdClass $round, array $cards): array {
        global $DB;
        if (!$cards) {
            return [];
        }
        [$sql, $params] = self::listed($round);
        [$in, $more] = $DB->get_in_or_equal(array_map('intval', $cards), SQL_PARAMS_NAMED, 'itcard');
        $rows = $DB->get_recordset_sql(
            "SELECT a.id, a.rateegroupid, a.raterid, a.rateeid $sql AND a.rateegroupid $in ORDER BY a.id",
            $params + $more
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row->rateegroupid][(int)$row->raterid][(int)$row->id] = (int)$row->rateeid;
        }
        $rows->close();
        return $out;
    }

    /**
     * Why a person's ratings in a round are not shown one by one yet, for the teacher, or null when they are.
     *
     * @param stdClass $round The round.
     * @param int $userid The person rated.
     * @return string|null
     */
    public static function reason(stdClass $round, int $userid): ?string {
        return self::reader([(int)$round->id => $round])((int)$round->id, $userid);
    }

    /**
     * Whether a person's ratings in a round still wait: for the round to close for everyone, or for a second rater.
     *
     * @param stdClass $round The round.
     * @param int $userid The person rated.
     * @return bool
     */
    public static function waits(stdClass $round, int $userid): bool {
        return self::reason($round, $userid) !== null;
    }

    /**
     * How many people's ratings in a round wait for a second rater while one is in; everyone's, at least one, while the
     * round has not closed for everyone.
     *
     * @param stdClass $round The round.
     * @param int[]|null $userids Only these people, or null for everyone rated.
     * @return int
     */
    public static function waiting(stdClass $round, ?array $userids = null): int {
        if (!self::guards($round)) {
            return 0;
        }
        $counts = self::counts($round);
        $counts = $userids === null ? $counts : array_intersect_key($counts, array_flip($userids));
        return self::settled($round) ? count(array_filter($counts, fn($n) => $n < self::LEAST)) : max(1, count($counts));
    }

    /**
     * Why people's ratings in some rounds are not shown one by one yet, for a page that lists many: a function that
     * gives the reason for one person in one round, or null when they are shown; each round is read once.
     *
     * @param stdClass[] $rounds The rounds, by id.
     * @return callable fn(int $roundid, int $userid):?string
     */
    public static function reader(array $rounds): callable {
        $counts = [];
        return function (int $roundid, int $userid) use ($rounds, &$counts): ?string {
            $round = $rounds[$roundid] ?? null;
            if (!$round || !self::guards($round)) {
                return null;
            }
            $counts[$roundid] = $counts[$roundid] ?? (self::settled($round) ? self::counts($round) : false);
            if ($counts[$roundid] === false) {
                return get_string('itemised_open', 'mod_contribution');
            }
            return ($counts[$roundid][$userid] ?? 0) < self::LEAST ? self::notice() : null;
        };
    }

    /**
     * Why a number made from a person's ratings is not given to teachers, or null when it is: one rule for every page,
     * report, export and command.
     *
     * @param stdClass[] $rounds The rounds, by id.
     * @return callable fn(int $roundid, int $userid,?string $fallback):?string, the fallback as stored with the result
     */
    public static function numbers(array $rounds): callable {
        $reader = self::reader($rounds);
        return fn(int $roundid, int $userid, ?string $fallback): ?string => (string)$fallback === '' ? null
            : $reader($roundid, $userid);
    }

    /**
     * Those of some flags of a round that teachers may not read yet, each with the reason: every flag while somebody
     * can still submit; then one about a person rated by fewer than two raters who count, or about the lists of a card
     * of which one alone is in; so does a note that the ratings cannot tell who is out of line, which names nobody but
     * comes of the lists.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $flags Its flags (groupid, details), by any key.
     * @return string[] The keys of those that wait => the reason.
     */
    public static function flags_waiting(stdClass $round, array $flags): array {
        global $DB;
        if (!$flags || !self::guards($round)) {
            return [];
        }
        if (!self::settled($round)) {
            return array_map(fn() => get_string('itemised_open', 'mod_contribution'), $flags);
        }
        $people = self::counts($round);
        [$sql, $params] = self::listed($round);
        $cards = [];
        $rows = $DB->get_recordset_sql("SELECT DISTINCT a.rateegroupid, a.raterid $sql", $params);
        foreach ($rows as $row) {
            $cards[(int)$row->rateegroupid][(int)$row->raterid] = true;
        }
        $rows->close();
        $across = (string)$round->roundtype === 'crossteam';
        $teams = [];
        $rows = $across ? $DB->get_records('contribution_snapshot', ['roundid' => $round->id], '', 'id, userid, groupid') : [];
        foreach ($rows as $row) {
            $teams[(int)$row->groupid][(int)$row->userid] = true;
        }
        $out = [];
        foreach ($flags as $key => $flag) {
            $details = is_array($flag->details) ? $flag->details : (json_decode((string)$flag->details, true) ?: []);
            if (isset($details['person'])) {
                $count = $people[(int)$details['person']] ?? 0;
            } else {
                $team = (int)$flag->groupid;
                $card = (int)($details['card'] ?? 0) ?: $team;
                // Of all cards together when the flag of a round rated across teams is about none in particular.
                $raters = $across && !isset($details['card']) ? array_replace([], ...array_values($cards)) : ($cards[$card] ?? []);
                $raters = $across && $team !== $card ? array_intersect_key($raters, $teams[$team] ?? []) : $raters;
                $count = count($raters);
                if (!empty($details['silent']) && (!$count || !empty($details['unread']))) {
                    continue;
                }
            }
            if ($count < self::LEAST) {
                $out[$key] = self::notice();
            }
        }
        return $out;
    }

    /**
     * Whether a flag waits (flags_waiting()).
     *
     * @param stdClass $flag The flag (groupid, details).
     * @param stdClass $round Its round.
     * @return bool
     */
    public static function flag_waits(stdClass $flag, stdClass $round): bool {
        return (bool)self::flags_waiting($round, [$flag]);
    }

    /**
     * The condition that leaves out the flags of an activity that no page may list or count yet: the check alone, or
     * how many there are, would tell what one list says.
     *
     * @param int $contributionid The activity.
     * @return array [SQL that begins with AND or is empty (contribution_flag is f), named parameters]
     */
    public static function where_shown(int $contributionid): array {
        global $DB;
        $open = [];
        $flags = [];
        $rounds = $DB->get_records('contribution_round', ['contributionid' => $contributionid, 'anonymity' => anonymity::ANON_ALL]);
        foreach (array_filter($rounds, fn($round) => self::guards($round) && engine::finished($round)) as $round) {
            if (!self::settled($round)) {
                $open[] = (int)$round->id;
                continue;
            }
            $fields = 'id, groupid, checktype, severity, details';
            $stored = $DB->get_records('contribution_flag', ['roundid' => $round->id], '', $fields);
            // Nor the notes of such a round, which are kept for the checks of the other rounds only.
            $silent = array_filter($stored, [\mod_contribution\local\integrity\card_findings::class, 'is_silent']);
            $flags = array_merge($flags, array_keys(self::flags_waiting($round, $stored) + $silent));
        }
        $where = '';
        $params = [];
        foreach (['f.roundid' => $open, 'f.id' => $flags] as $column => $ids) {
            if ($ids) {
                [$in, $more] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'shw', false);
                $where .= " AND $column $in";
                $params += $more;
            }
        }
        return [$where, $params];
    }
}
