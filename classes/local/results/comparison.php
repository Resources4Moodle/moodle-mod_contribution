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

use stdClass;

/**
 * The 360 degree comparison of a student's results page (Section 12.4, item 3): where the student was placed in each
 * round, on the 0 to 1 scale of the normalised score, seen from each side: their own view (a self-placement round),
 * their team's (rounds within the team), their team lead's (lead rounds) and the other teams' (cross-team rounds).
 *
 * Display only: each value is the round's stored normalised score (normscore: the mean over the raters of
 * (k - p) / (k - 1) for the place p in a list of k, Section 10.1), 1 for first in every list and 0 for last. A round
 * has no bar when:
 * - it has no such score (a method that gives no places);
 * - the student's result there fell back for want of raters (Section 9.5; fallbackused set). The score stored with
 *   such a result rests on too few ratings, or on none (missing raters counted as equal shares), and would show how
 *   the one or two raters placed the student. local\results\position leaves such a round out in the same way. Self
 *   and lead rounds keep their bars: their minimum is one rater (validator::minimum_raters());
 * - a review panel rated it (PANEL_PRESETS): its raters are neither the team nor the other teams, so the round type's
 *   view would name the wrong people. A round with hand-made rules keeps its type's view.
 *
 * The comparison shows when at least two views can be set side by side.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class comparison {
    /** @var string The student's own view. */
    const SELF = 'self';
    /** @var string The team's view. */
    const TEAM = 'team';
    /** @var string The team lead's view. */
    const LEAD = 'lead';
    /** @var string The other teams' view. */
    const OTHERS = 'others';

    /** @var string[] Round type => view, in the order the views are shown. */
    const VIEWS = ['self' => self::SELF, 'inteam' => self::TEAM, 'lead' => self::LEAD, 'crossteam' => self::OTHERS];

    /** @var string[] The presets whose raters are a review panel (local\rules\presets): their rounds have no view. */
    const PANEL_PRESETS = ['panel'];

    /**
     * The view of a round type.
     *
     * @param string $roundtype The round type, as stored.
     * @return string|null SELF, TEAM, LEAD or OTHERS; null for a type that gives no view of the student.
     */
    public static function view(string $roundtype): ?string {
        return self::VIEWS[$roundtype] ?? null;
    }

    /**
     * The view of a round: its type's, or none when a review panel rated it.
     *
     * @param stdClass $round The round (roundtype, preset).
     * @return string|null SELF, TEAM, LEAD or OTHERS; null for a round that gives no view of the student.
     */
    public static function round_view(stdClass $round): ?string {
        if (in_array((string)($round->preset ?? ''), self::PANEL_PRESETS, true)) {
            return null;
        }
        return self::view((string)$round->roundtype);
    }

    /**
     * Whether a round result gives a placement to draw: a normalised score, and no fallback for want of raters.
     *
     * @param stdClass $row The student's round result (normscore, fallbackused).
     * @return bool
     */
    public static function drawable(stdClass $row): bool {
        $normscore = $row->normscore ?? null;
        if ($normscore === null || $normscore === '') {
            return false;
        }
        return (string)($row->fallbackused ?? '') === '';
    }

    /**
     * The bars of the comparison, grouped by view in the order of VIEWS, then in the order of the rounds.
     *
     * @param stdClass[] $rounds The activity's rounds by id (roundtype, preset, sortorder).
     * @param stdClass[] $rows roundid => the student's round result the student may see (sections::visible_rounds()).
     * @return stdClass[] {roundid, view, value (0 to 1)}
     */
    public static function bars(array $rounds, array $rows): array {
        $order = array_flip(array_values(self::VIEWS));
        $bars = [];
        foreach ($rows as $roundid => $row) {
            $round = $rounds[(int)$roundid] ?? null;
            $view = $round ? self::round_view($round) : null;
            if ($view === null || !self::drawable($row)) {
                continue;
            }
            $bars[] = (object)['roundid' => (int)$roundid, 'view' => $view,
                'value' => max(0.0, min(1.0, (float)$row->normscore)),
                'sortkey' => [$order[$view], (int)$round->sortorder, (int)$roundid]];
        }
        usort($bars, fn($a, $b) => $a->sortkey <=> $b->sortkey);
        foreach ($bars as $bar) {
            unset($bar->sortkey);
        }
        return $bars;
    }

    /**
     * Whether the bars compare anything: at least two views.
     *
     * @param stdClass[] $bars The bars (bars()).
     * @return bool
     */
    public static function compares(array $bars): bool {
        return count(array_unique(array_map(fn($bar) => $bar->view, $bars))) >= 2;
    }
}
