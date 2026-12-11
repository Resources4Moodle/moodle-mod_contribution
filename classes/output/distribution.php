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

namespace mod_contribution\output;

use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_contribution\local\results\distribution as numbers;

/**
 * The distribution of the factors as a picture and a table (SPEC 23.10), rendered with mod_contribution/distribution:
 * an SVG histogram (no library) with the normal curve over it and, for a student, their own factor marked; the mean,
 * the standard deviation and the skewness with their plain explanation; and the same numbers as a table.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class distribution implements renderable, templatable {
    /** @var int The picture's width. */
    const WIDTH = 400;
    /** @var int The picture's height. */
    const HEIGHT = 160;

    /** @var string A unique id for the page. */
    protected $id;
    /** @var string The title. */
    protected $title;
    /** @var float[] The factors. */
    protected $factors;
    /** @var float|null The viewer's own factor, or null. */
    protected $own;

    /**
     * Sets the view up.
     *
     * @param string $id A unique id for the page.
     * @param string $title The title (the activity's, or a round's name).
     * @param float[] $factors The factors.
     * @param float|null $own The viewer's own factor (a student), or null (a teacher).
     */
    public function __construct(string $id, string $title, array $factors, ?float $own = null) {
        $this->id = $id;
        $this->title = $title;
        $this->factors = $factors;
        $this->own = $own;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array {id, title, hasdata, stats, explanations, width, height, bars, curve, own, ownx, axis, rows, owntext}
     */
    public function export_for_template(renderer_base $output): array {
        $summary = numbers::summary($this->factors);
        $out = ['id' => $this->id, 'title' => $this->title, 'hasdata' => $summary->n > 0, 'width' => self::WIDTH,
            'height' => self::HEIGHT, 'bars' => [], 'curve' => '', 'own' => $this->own !== null, 'ownx' => 0,
            'rows' => [], 'stats' => '', 'explanations' => [], 'axis' => [], 'owntext' => null];
        if (!$summary->n) {
            return $out;
        }
        $out['stats'] = get_string('distribution_stats', 'mod_contribution', (object)['n' => $summary->n,
            'mean' => format_float($summary->mean, 2), 'sd' => format_float($summary->sd, 2),
            'skewness' => format_float($summary->skewness, 2)]);
        $out['explanations'] = array_map(fn($text) => ['text' => $text], numbers::explanations($summary));
        $bins = $summary->bins;
        $top = max(1.0, max(array_map(fn($b) => max($b->count, $b->curve), $bins)));
        $from = $bins[0]->from;
        $to = end($bins)->to;
        $x = fn(float $value): float => round(($value - $from) / ($to - $from) * self::WIDTH, 1);
        $y = fn(float $value): float => round(self::HEIGHT - $value / $top * (self::HEIGHT - 10), 1);
        $points = [];
        foreach ($bins as $bin) {
            $owned = $this->own !== null && $this->own >= $bin->from - 1e-9 && $this->own < $bin->to - 1e-9;
            $out['bars'][] = ['x' => $x($bin->from) + 1, 'y' => $y($bin->count), 'width' => max(1, $x($bin->to) - $x($bin->from)
                - 2), 'height' => round(self::HEIGHT - $y($bin->count), 1)];
            $points[] = $x(($bin->from + $bin->to) / 2) . ',' . $y($bin->curve);
            $out['rows'][] = ['range' => get_string('distribution_range', 'mod_contribution', (object)[
                'from' => format_float($bin->from, 2), 'to' => format_float($bin->to, 2)]), 'count' => $bin->count,
                'own' => $owned];
        }
        $out['curve'] = implode(' ', $points);
        $out['axis'] = [['x' => 0, 'text' => format_float($from, 2)], ['x' => self::WIDTH, 'text' => format_float($to, 2)]];
        if ($this->own !== null) {
            $out['ownx'] = $x(max($from, min($to, $this->own)));
            $out['owntext'] = get_string('distribution_own', 'mod_contribution', format_float($this->own, 2));
        }
        return $out;
    }
}
