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
 * A file size setting whose choices always hold its default and the value already stored, whatever the upload limit
 * of the process that builds them (DECISIONS R102-01).
 *
 * Core's list of sizes (get_max_upload_sizes()) keeps only the sizes below the running process's upload limit; on the
 * command line that is often 2 MB, so a default of 10 MB was not a choice, and core's select setting stores nothing
 * that is not a choice: installing or upgrading by the command line never stored the setting. Here the choices are
 * core's list with its "Site upload limit" entry, plus the default and the stored value where core's list lacks them;
 * a size above the site's upload limit says in its label that the site's limit still applies. The choices are built
 * when first needed, not each time the settings tree is built.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_maxbytes extends \admin_setting_configselect {
    /**
     * Makes the setting; its choices are built by load_choices().
     *
     * @param string $name The setting's name, 'mod_contribution/name'.
     * @param string|\lang_string $visiblename The label.
     * @param string|\lang_string $description The help text.
     * @param int $defaultsetting The default size in bytes.
     */
    public function __construct($name, $visiblename, $description, $defaultsetting) {
        parent::__construct($name, $visiblename, $description, $defaultsetting, null);
    }

    /**
     * Builds the choices once: core's sizes for the site's upload limit, with the default and the stored value.
     *
     * @return bool Always true.
     */
    public function load_choices() {
        if (!is_array($this->choices)) {
            $this->choices = self::sizes((int)$this->get_defaultsetting(), $this->get_setting());
        }
        return true;
    }

    /**
     * The sizes to offer: core's list for the site's upload limit ($CFG->maxbytes and the process's own limits), its
     * "Site upload limit" entry (0) first, then the largest first; the given sizes are added where core's list lacks
     * them, and a size above the site's upload limit says that the limit still applies.
     *
     * @param int $default The default size in bytes.
     * @param mixed $stored The value stored (bytes as a string of digits), or null or false when none is.
     * @return string[] bytes => label
     */
    public static function sizes(int $default, $stored = null): array {
        global $CFG;
        $sitebytes = $CFG->maxbytes ?? 0;
        $choices = get_max_upload_sizes($sitebytes, 0, 0, $default);
        $limit = (int)get_max_upload_file_size($sitebytes);
        $wanted = [$default];
        if (is_numeric($stored) && (int)$stored > 0) {
            $wanted[] = (int)$stored;
        }
        foreach ($wanted as $bytes) {
            if ($bytes > 0 && !array_key_exists($bytes, $choices)) {
                $label = display_size($bytes, 0);
                if ($bytes > $limit) {
                    $label = get_string('settings_maxbytes_abovelimit', 'mod_contribution', $label);
                }
                $choices[$bytes] = $label;
            }
        }
        $first = array_key_exists(0, $choices) ? [0 => $choices[0]] : [];
        unset($choices[0]);
        krsort($choices, SORT_NUMERIC);
        return $first + $choices;
    }
}
