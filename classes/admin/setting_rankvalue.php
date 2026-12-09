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

/**
 * The site default of a ranking method's number setting, checked against the setting's limits, so
 * that no administrator can lock a default that no round could be saved with (review pass 2, section 2).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_rankvalue extends \admin_setting_configtext {
    /** @var float|int The smallest value allowed. */
    protected $min = 0;
    /** @var float|int The largest value allowed. */
    protected $max = PHP_INT_MAX;

    /**
     * Sets the limits.
     *
     * @param float|int $min The smallest value allowed.
     * @param float|int $max The largest value allowed.
     * @return void
     */
    public function set_limits($min, $max): void {
        $this->min = $min;
        $this->max = $max;
    }

    /**
     * Checks the value: a number of the right type within the limits.
     *
     * @param string $data The value entered.
     * @return bool|string True when valid, else the error.
     */
    public function validate($data) {
        $valid = parent::validate($data);
        if ($valid !== true) {
            return $valid;
        }
        if (!is_numeric($data) || $data < $this->min || $data > $this->max) {
            return get_string('err_rank_range', 'mod_contribution', (object)['min' => $this->min, 'max' => $this->max]);
        }
        return true;
    }
}
