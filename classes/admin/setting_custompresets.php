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

namespace mod_contribution\admin;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

use mod_contribution\local\rules\presets;

/**
 * The site's own rule presets, as JSON (Section 7.3); refused unless every preset is valid.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_custompresets extends \admin_setting_configtextarea {
    /**
     * Checks the JSON.
     *
     * @param string $data The submitted value.
     * @return bool|string True, or the error messages.
     */
    public function validate($data) {
        [, $errors] = presets::parse_custom((string)$data);
        return $errors ? implode(' ', $errors) : true;
    }
}
