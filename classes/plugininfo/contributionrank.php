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

namespace mod_contribution\plugininfo;

/**
 * Plugin information for ranking methods (subplugin type contributionrank; finding C1, decision D8).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class contributionrank extends \core\plugininfo\base {
    /**
     * A ranking method can be uninstalled only while no round uses it, and the default method ("Order"),
     * which every new round falls back to, never (review pass 2, P2).
     *
     * @return bool
     */
    public function is_uninstall_allowed() {
        global $DB;
        if ($this->name === \mod_contribution\rank\registry::DEFAULT) {
            return false;
        }
        return !$DB->record_exists('contribution_round', ['rankmethod' => $this->name]);
    }
}
