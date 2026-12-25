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

namespace mod_contribution\calc;

/**
 * What a calculator gives for one person: the grade before penalties, the grade, the lines of its breakdown and the
 * flags for review.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class grade_result {
    /** @var float|null The grade before participation penalties. */
    public $rawgrade = null;

    /** @var float|null The grade, with penalties, floor and limits applied. */
    public $grade = null;

    /** @var array Breakdown lines, items [key, value]: each is shown with the string breakdown_<key>. */
    public $lines = [];

    /** @var string[] Flags for review, e.g. teamgrade_missing. */
    public $flags = [];

    /**
     * @var float|null The contribution mark the cross-team review mark is blended with: the grade before the penalties
     *     for not taking part, after a factor cap; it holds the calculator's own penalties when the calculator applied
     *     them.
     */
    public $contribution = null;

    /** @var bool Whether the calculator applied the penalties for not taking part itself (finish()). */
    public $penaltiesapplied = false;

    /**
     * The breakdown as the JSON stored with the result.
     *
     * @return string
     */
    public function breakdown_json(): string {
        $out = [];
        foreach ($this->lines as [$key, $value]) {
            $out[] = ['key' => (string)$key, 'value' => is_float($value) ? round($value, 5) : $value];
        }
        return json_encode($out);
    }
}
