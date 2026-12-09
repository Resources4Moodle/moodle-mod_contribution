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
use mod_contribution\local\results\comparison;

/**
 * The 360 degree comparison of a student's results page (Section 12.4, item 3), rendered with the
 * mod_contribution/results_comparison template: a small bar chart in SVG, one bar a round, on the 0 to 1 scale of the
 * normalised score, grouped by view (the student's own, the team's, the team lead's, the other teams'), with a table
 * of the same values for screen readers.
 *
 * The chart never says anything by colour alone: every bar carries its view and round in words above it and its
 * value at its end; the colours (one per view, in a fixed order, checked for colour-blind readers) only help the eye.
 * Text takes the page's own colour. The template cannot do sums, so the geometry is worked out here, in the units of
 * the chart's view box (pixels at full size); the chart scales down with the page.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class results_comparison implements renderable, templatable {
    /** @var int The chart's width. */
    const WIDTH = 400;
    /** @var int Where the scale starts (0). */
    const X0 = 4;
    /** @var int The length of the scale from 0 to 1. */
    const SCALE = 340;
    /** @var int The space above the first row. */
    const TOP = 4;
    /** @var int The height of a row: the bar's words, then the bar. */
    const ROW = 44;
    /** @var int Where a row's words stand (their baseline), from the row's top. */
    const LABELY = 14;
    /** @var int Where a row's bar starts, from the row's top. */
    const BARY = 20;
    /** @var int A bar's thickness. */
    const BAR = 16;
    /** @var int The rounding of a bar's end; its start, on the scale's 0, stays square. */
    const RADIUS = 4;
    /** @var int The gap between a bar's end and its value. */
    const GAP = 6;
    /** @var int The height of the axis under the rows: its ticks and their numbers. */
    const AXIS = 24;
    /** @var float[] The ticks of the axis. */
    const TICKS = [0.0, 0.5, 1.0];
    /** @var string[] Each view's colour, in the fixed order of the views (the first four of a categorical palette). */
    const FILLS = [comparison::SELF => '#2a78d6', comparison::TEAM => '#eb6834', comparison::LEAD => '#1baf7a',
        comparison::OTHERS => '#eda100'];
    /** @var int The longest words above a bar before they are shortened (the table and the tooltip keep them whole). */
    const LABELMAX = 60;

    /** @var \stdClass[] The bars, {roundid, view, value, name (the round's name, formatted)}. */
    protected $bars;

    /**
     * Sets up the section.
     *
     * @param \stdClass[] $bars The bars (local\results\comparison::bars()), each with the round's name (formatted).
     */
    public function __construct(array $bars) {
        $this->bars = array_values($bars);
    }

    /**
     * A number for the chart's geometry: up to two decimals, a point as the decimal separator, no needless zeros.
     *
     * @param float $value The number.
     * @return string
     */
    public static function num(float $value): string {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * The outline of a bar: square at the scale's 0, its end rounded; none for a bar of no length.
     *
     * @param float $x The start of the bar (the scale's 0).
     * @param float $y The top of the bar.
     * @param float $length The length of the bar.
     * @return string The path's data, or '' for none.
     */
    public static function bar_path(float $x, float $y, float $length): string {
        if ($length <= 0) {
            return '';
        }
        $r = min((float)self::RADIUS, $length, self::BAR / 2);
        $end = $x + $length;
        $arc = 'A' . self::num($r) . ' ' . self::num($r) . ' 0 0 1 ';
        return 'M' . self::num($x) . ' ' . self::num($y) . 'H' . self::num($end - $r)
            . $arc . self::num($end) . ' ' . self::num($y + $r)
            . 'V' . self::num($y + self::BAR - $r)
            . $arc . self::num($end - $r) . ' ' . self::num($y + self::BAR)
            . 'H' . self::num($x) . 'Z';
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/results_comparison: width, height, x0, x1, axisy, bars [{view, round,
     *     label, valuetext, title, fill, path, haspath, labelx, labely, trackx, tracky, trackwidth, barheight, valuex,
     *     valuey}], legend [{name, fill}], ticks [{x, tickend, labely, label, anchor}], helpicon (HTML).
     */
    public function export_for_template(renderer_base $output): array {
        $bars = [];
        $views = [];
        foreach ($this->bars as $i => $bar) {
            $top = self::TOP + $i * self::ROW;
            $y = $top + self::BARY;
            $length = round(max(0.0, min(1.0, (float)$bar->value)) * self::SCALE, 2);
            $view = get_string('results_360_' . $bar->view, 'mod_contribution');
            $label = get_string('results_360_bar', 'mod_contribution', (object)['view' => $view, 'round' => $bar->name]);
            $valuetext = format_float((float)$bar->value, 2);
            $path = self::bar_path(self::X0, $y, $length);
            $bars[] = [
                'view' => $view,
                'round' => $bar->name,
                'label' => shorten_text($label, self::LABELMAX),
                'valuetext' => $valuetext,
                'title' => get_string('results_360_bartitle', 'mod_contribution', (object)['label' => $label,
                    'value' => $valuetext]),
                'fill' => self::FILLS[$bar->view] ?? self::FILLS[comparison::TEAM],
                'path' => $path,
                'haspath' => $path !== '',
                'labelx' => self::X0,
                'labely' => $top + self::LABELY,
                'trackx' => self::X0,
                'tracky' => $y,
                'trackwidth' => self::SCALE,
                'barheight' => self::BAR,
                'valuex' => self::num(self::X0 + $length + self::GAP),
                'valuey' => $y + 12,
            ];
            $views[$bar->view] = $view;
        }
        $legend = [];
        foreach (self::FILLS as $view => $fill) {
            if (isset($views[$view])) {
                $legend[] = ['name' => $views[$view], 'fill' => $fill];
            }
        }
        $axisy = self::TOP + count($bars) * self::ROW;
        $ticks = [];
        foreach (self::TICKS as $tick) {
            $ticks[] = ['x' => self::num(self::X0 + $tick * self::SCALE), 'tickend' => $axisy + 4, 'labely' => $axisy + 16,
                'label' => format_float($tick, 1, true, true),
                'anchor' => $tick <= 0.0 ? 'start' : ($tick >= 1.0 ? 'end' : 'middle')];
        }
        return [
            'width' => self::WIDTH,
            'height' => $axisy + self::AXIS,
            'x0' => self::X0,
            'x1' => self::X0 + self::SCALE,
            'axisy' => $axisy,
            'bars' => $bars,
            'legend' => $legend,
            'ticks' => $ticks,
            'helpicon' => $output->help_icon('results_360', 'mod_contribution'),
        ];
    }
}
