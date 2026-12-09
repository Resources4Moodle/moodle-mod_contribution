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

namespace mod_contribution\local\participation;

use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * What a round does to someone who missed, or was late in, an earlier round (Section 6.4, decision D7:
 * the teacher decides, per earlier round, in the round's Dependencies section).
 *
 * | missed the earlier round | late in it |
 * |---|---|
 * | allow normally (the default) | allow normally |
 * | allow, with an extra penalty | allow, with an extra penalty |
 * | block from this round (not required; their ratings are not collected) | |
 * | allow to rate, but hide their own results from this round | |
 *
 * "Missed" is the effective status missed in the earlier round (or a low-quality submission treated as
 * missed); excused is never missed. Blocking is worked out when the round opens and again on each page
 * load, from the statuses as they are then. A dependency penalty is a percentage of the contribution grade
 * in the dependent round, inside the total penalty cap.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dependencies {
    /** @var string Allow normally. */
    const ALLOW = 'allow';
    /** @var string Allow, with an extra penalty. */
    const ALLOWPENALTY = 'allowpenalty';
    /** @var string Block from the round. */
    const BLOCK = 'block';
    /** @var string Allow to rate, but hide the person's own results from the round. */
    const EXCLUDERESULTS = 'excluderesults';

    /**
     * The dependencies of a round on earlier rounds, with the earlier rounds. A dependency on a disabled earlier
     * round is ignored: that round no longer counts, so it blocks, penalises and hides nothing (audit item #18).
     *
     * @param stdClass $round The dependent round.
     * @return stdClass[] dependsonid => {dep (the row), earlier (the round)}
     */
    public static function of_round(stdClass $round): array {
        global $DB;
        $rows = $DB->get_records('contribution_round_dep', ['roundid' => $round->id], 'id');
        if (!$rows) {
            return [];
        }
        $earlier = round_manager::earlier_rounds($round);
        $out = [];
        foreach ($rows as $row) {
            $other = $earlier[(int)$row->dependsonid] ?? null;
            if ($other && !empty($other->enabled)) {
                $out[(int)$row->dependsonid] = (object)['dep' => $row, 'earlier' => $other];
            }
        }
        return $out;
    }

    /**
     * What the round's dependencies do to some raters, from their statuses in the earlier rounds now.
     *
     * @param stdClass $round The dependent round.
     * @param int[] $userids The raters.
     * @param int|null $now The time.
     * @return stdClass[] userid => {blocked (earlier round id or 0), hidesresults (earlier round id or 0),
     *     penalties: [{roundid (the earlier round), kind (missed or late), value (percent)}]}; only people a
     *     dependency touches.
     */
    public static function for_raters(stdClass $round, array $userids, ?int $now = null): array {
        $deps = self::of_round($round);
        if (!$deps || !$userids) {
            return [];
        }
        $now = $now ?? time();
        $out = [];
        foreach ($deps as $earlierid => $item) {
            $dep = $item->dep;
            $touches = $dep->onmissed !== self::ALLOW || $dep->onlate !== self::ALLOW;
            if (!$touches) {
                continue;
            }
            $statuses = status::for_round($item->earlier, $userids, $now);
            foreach ($statuses as $userid => $info) {
                $missed = status::counts_as_missed($info->status, $item->earlier);
                $late = $info->status === status::LATE;
                if (!$missed && !$late) {
                    continue;
                }
                $mine = $out[$userid] ?? (object)['blocked' => 0, 'hidesresults' => 0, 'penalties' => []];
                if ($missed) {
                    if ($dep->onmissed === self::BLOCK && !$mine->blocked) {
                        $mine->blocked = $earlierid;
                    } else if ($dep->onmissed === self::EXCLUDERESULTS && !$mine->hidesresults) {
                        $mine->hidesresults = $earlierid;
                    } else if ($dep->onmissed === self::ALLOWPENALTY && (float)$dep->extrapenalty > 0) {
                        $mine->penalties[] = (object)['roundid' => $earlierid, 'kind' => 'missed',
                            'value' => (float)$dep->extrapenalty];
                    }
                }
                if ($late && $dep->onlate === self::ALLOWPENALTY && (float)$dep->latepenalty > 0) {
                    $mine->penalties[] = (object)['roundid' => $earlierid, 'kind' => 'late', 'value' => (float)$dep->latepenalty];
                }
                if ($mine->blocked || $mine->hidesresults || $mine->penalties) {
                    // Only the people a dependency touches.
                    $out[$userid] = $mine;
                }
            }
        }
        return $out;
    }

    /**
     * The earlier round that blocks someone from a round, or null (Section 6.4: "You can't take part in this
     * round because you didn't submit Round A").
     *
     * @param stdClass $round The dependent round.
     * @param int $userid The person.
     * @param int|null $now The time.
     * @return stdClass|null The earlier round.
     */
    public static function blocking_round(stdClass $round, int $userid, ?int $now = null): ?stdClass {
        $info = self::for_raters($round, [$userid], $now)[$userid] ?? null;
        if (!$info || !$info->blocked) {
            return null;
        }
        return round_manager::get_rounds((int)$round->contributionid)[$info->blocked] ?? null;
    }

    /**
     * Brings the statuses of the rounds that depend on a round in step after a change in it (a status
     * set to missed, an excusal): a block applies or lifts.
     *
     * @param stdClass $round The earlier round.
     * @param int[]|null $userids The people concerned, or null for everyone.
     * @return void
     */
    public static function refresh_dependants(stdClass $round, ?array $userids = null): void {
        global $DB;
        $dependants = $DB->get_fieldset_select('contribution_round_dep', 'roundid', 'dependsonid = ?', [$round->id]);
        if (!$dependants) {
            return;
        }
        $rounds = round_manager::get_rounds((int)$round->contributionid);
        foreach (array_unique(array_map('intval', $dependants)) as $roundid) {
            if (isset($rounds[$roundid])) {
                status::refresh($rounds[$roundid], $userids);
            }
        }
    }
}
