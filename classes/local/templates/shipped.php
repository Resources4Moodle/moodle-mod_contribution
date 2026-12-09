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

namespace mod_contribution\local\templates;

/**
 * The three site templates the plugin ships (Section 17.2): "Within team, Standard", "Within + Cross-team, Standard"
 * and "Full 360 (self + within + cross)". Each names its round types only, with the Standard policy: every other
 * value (the rules of each type's default preset, the reminders, the dates) is what a round added by hand gets on the
 * site where the template is applied, so the shipped templates follow the site's defaults (DECISIONS M7-03).
 *
 * They are installed with the plugin and by the upgrade to 0.7.0, once: a shipped template a manager renamed or
 * deleted is not brought back.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class shipped {
    /** @var array[] The shipped templates: key => the round types in order. */
    const TEMPLATES = [
        'within' => ['inteam'],
        'withincross' => ['inteam', 'crossteam'],
        'full360' => ['self', 'inteam', 'crossteam'],
    ];

    /** @var string The configuration flag that says the shipped templates were installed. */
    const DONE = 'shippedtemplates';

    /**
     * The data of one shipped template.
     *
     * @param string $key A key of TEMPLATES.
     * @return array
     */
    public static function data(string $key): array {
        $rounds = array_map(fn($type) => ['type' => $type], self::TEMPLATES[$key]);
        return ['schema' => template_schema::SCHEMA, 'activity' => ['policypreset' => 'standard'], 'rounds' => $rounds];
    }

    /**
     * Installs the shipped templates once (a new site, or the upgrade to 0.7.0).
     *
     * @return int How many were installed.
     */
    public static function install(): int {
        global $DB;
        if (get_config('mod_contribution', self::DONE)) {
            return 0;
        }
        $context = \context_system::instance();
        $now = time();
        $count = 0;
        foreach (array_keys(self::TEMPLATES) as $key) {
            if ($DB->record_exists('contribution_template', ['shipkey' => $key, 'contextid' => $context->id])) {
                continue;
            }
            $DB->insert_record('contribution_template', (object)[
                'contextid' => $context->id,
                'name' => get_string('template_shipped_' . $key, 'mod_contribution'),
                'description' => get_string('template_shipped_' . $key . '_desc', 'mod_contribution'),
                'data' => json_encode(self::data($key), JSON_UNESCAPED_SLASHES),
                'shipkey' => $key,
                'createdby' => 0,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            $count++;
        }
        set_config(self::DONE, 1, 'mod_contribution');
        return $count;
    }
}
