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
 * The three site templates the plugin ships: "Within team, Standard", "Within + Cross-team, Standard" and "Full 360
 * (self + within + cross)".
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

    /** @var array[] The recommended set-ups in the order they are offered: key => the activity's settings and the rounds. */
    const SETUPS = [
        'setup_simple' => ['activity' => ['policypreset' => 'standard'], 'rounds' => [['type' => 'inteam']]],
        // The reviews by other teams decide 30% of the grade through the review mark, not through the contribution
        // factor.
        'setup_reviews' => ['activity' => ['policypreset' => 'standard', 'reviewweight' => 30], 'rounds' => [
            ['type' => 'inteam'], ['type' => 'crossteam', 'countsforgrade' => 0, 'reviewmark' => 1]]],
        // No grade, so no penalties either.
        'setup_feedback' => ['activity' => ['policypreset' => 'gentle', 'grade' => 0], 'rounds' => [
            ['type' => 'inteam', 'countsforgrade' => 0]]],
    ];

    /** @var string The configuration flag that says which shipped templates were installed: 1 the first three, 2 all. */
    const DONE = 'shippedtemplates';

    /**
     * The data of one shipped template.
     *
     * @param string $key A key of TEMPLATES or SETUPS.
     * @return array
     */
    public static function data(string $key): array {
        if (isset(self::SETUPS[$key])) {
            return ['schema' => template_schema::SCHEMA] + self::SETUPS[$key];
        }
        $rounds = array_map(fn($type) => ['type' => $type], self::TEMPLATES[$key]);
        return ['schema' => template_schema::SCHEMA, 'activity' => ['policypreset' => 'standard'], 'rounds' => $rounds];
    }

    /**
     * Installs the shipped templates that the site has not had yet: all on a new site, the set-ups in the upgrade to
     * 1.0.5.
     *
     * @return int How many were installed.
     */
    public static function install(): int {
        global $DB;
        $done = (int)get_config('mod_contribution', self::DONE);
        $keys = array_merge($done < 1 ? array_keys(self::TEMPLATES) : [], $done < 2 ? array_keys(self::SETUPS) : []);
        $context = \context_system::instance();
        $now = time();
        $count = 0;
        foreach ($keys as $key) {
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
        set_config(self::DONE, 2, 'mod_contribution');
        return $count;
    }
}
