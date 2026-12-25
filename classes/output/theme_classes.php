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

/**
 * Theme classes that differ between Moodle 4.5 (Bootstrap 4) and Moodle 5.x (Bootstrap 5), where no class works on
 * both.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class theme_classes {
    /**
     * The class of a plain select: form-select from Moodle 5.0, custom-select before.
     *
     * @return string
     */
    public static function select(): string {
        global $CFG;
        return (int)$CFG->branch >= 500 ? 'form-select' : 'custom-select';
    }
}
