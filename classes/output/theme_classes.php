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
 * Theme classes that differ between Moodle 4.5 (Bootstrap 4) and Moodle 5.x (Bootstrap 5), where no class works on both.
 *
 * Moodle 5.x marks Bootstrap 4's classes as deprecated (Behat and the theme designer mode outline them), and 4.5 does
 * not know some of Bootstrap 5's (audit A1-09). Spacing and badges use classes both know; the visually hidden text
 * and bold text use the plugin's own classes (styles.css); a select's class is chosen here.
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
