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

namespace mod_contribution\local;

/**
 * Brings the database's statistics of some tables up to date after many rows were written at once
 * (Section 18.6; DECISIONS M3.1-09).
 *
 * PostgreSQL plans a query from statistics it gathers in the background, a minute or so after the
 * rows change. A round of a thousand teams writes tens of thousands of pairs when it opens; until the
 * statistics catch up, the Teams and Pairs tables of that round were planned as if the round had no
 * pairs and took up to minutes. After such a write the plugin asks PostgreSQL to look at its own
 * tables at once (ANALYZE, which reads a sample and takes a fraction of a second). MySQL and MariaDB
 * update their statistics as rows change and are not asked; other databases neither.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class table_statistics {
    /** @var int Fewer rows written than this never matter to a plan: nothing is asked. */
    const MIN_ROWS = 1000;

    /**
     * Asks the database to update the statistics of some of the plugin's tables, when enough rows were
     * written for the old statistics to mislead it.
     *
     * @param string[] $tables Table names without prefix, the plugin's own.
     * @param int $rows How many rows were written.
     * @param int $minimum The fewest rows that call for it.
     * @return bool Whether the statistics were updated.
     */
    public static function refresh(array $tables, int $rows, int $minimum = self::MIN_ROWS): bool {
        global $DB;
        foreach ($tables as $table) {
            if (!preg_match('/^contribution(_[a-z]+)*$/', $table)) {
                throw new \coding_exception('Not a table of the plugin: ' . $table);
            }
        }
        if ($rows < $minimum || $DB->get_dbfamily() !== 'postgres') {
            return false;
        }
        foreach ($tables as $table) {
            $DB->execute('ANALYZE {' . $table . '}');
        }
        return true;
    }
}
