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

namespace mod_contribution\grades;

use core_grades\local\gradeitem\itemnumber_mapping;

/**
 * Grade item mapping (Section 14): itemnumber 0 is the "Contribution" grade.
 *
 * Itemnumber 1 (ratingquality) is reserved for a later version and not created in v1.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gradeitems implements itemnumber_mapping {
    /**
     * Returns the item names keyed by item number.
     *
     * @return array The mapping.
     */
    public static function get_itemname_mapping_for_component(): array {
        return [
            0 => '',
        ];
    }
}
