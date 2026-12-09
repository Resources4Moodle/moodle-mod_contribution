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

use context_module;
use core_text;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\snapshot;
use mod_contribution\local\rules\membership;
use stdClass;

/**
 * The searches behind the type-to-search boxes (owner's decision D22): people of a round and teams,
 * by name, as many as LIMIT, best matches first (the whole name, then names that start with the text,
 * then the others, each in natural order). People are searched by full name only, never by email.
 *
 * A caller limited to their own groups (separate groups) finds only the people and teams of those
 * groups. The server still checks every id a form sends back: a search only helps to choose.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class search {
    /** @var int The most matches a search returns. */
    const LIMIT = 50;

    /** @var string Teams of the round. */
    const SCOPE_ROUND = 'round';
    /** @var string Every group of the course (the rules editor). */
    const SCOPE_COURSE = 'course';
    /** @var string The activity's teams (the Team leads page, M4.1). */
    const SCOPE_LEADS = 'leads';

    /**
     * People taking part in an open or closed round (as frozen in its snapshot) whose full name
     * contains the text.
     *
     * @param stdClass $round The round.
     * @param string $query The text typed.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param int $limit The most matches.
     * @return array {matches: [{id, name, team}], more (bool: there were more matches)}
     */
    public static function people(stdClass $round, string $query, ?array $allowed = null, int $limit = self::LIMIT): array {
        global $DB;
        if (!lifecycle::is_locked($round)) {
            return ['matches' => [], 'more' => false];
        }
        $query = trim($query);
        [$instates, $params] = $DB->get_in_or_equal([snapshot::ACTIVE, snapshot::LATEJOIN], SQL_PARAMS_NAMED, 'st');
        $params['roundid'] = $round->id;
        $where = "s.roundid = :roundid AND s.state $instates AND u.deleted = 0";
        if ($allowed !== null) {
            if (!$allowed) {
                return ['matches' => [], 'more' => false];
            }
            [$ingroups, $gparams] = $DB->get_in_or_equal(array_map('intval', $allowed), SQL_PARAMS_NAMED, 'gr');
            $where .= " AND s.groupid $ingroups";
            $params += $gparams;
        }
        $fullname = $DB->sql_fullname('u.firstname', 'u.lastname');
        if ($query !== '') {
            $where .= ' AND ' . $DB->sql_like($fullname, ':query', false, false);
            $params['query'] = '%' . $DB->sql_like_escape($query) . '%';
        }
        $fields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $sql = "SELECT s.id AS snapshotid, u.id, s.groupid, $fields
                  FROM {contribution_snapshot} s
                  JOIN {user} u ON u.id = s.userid
                 WHERE $where";
        // Every match is read (a round's people are few compared with a site's users), then ranked here,
        // so that the best matches come first on every database.
        $rows = $DB->get_records_sql($sql, $params);
        $teams = [];
        $found = [];
        foreach ($rows as $row) {
            if (isset($found[(int)$row->id])) {
                continue;
            }
            $name = fullname($row);
            $found[(int)$row->id] = ['id' => (int)$row->id, 'name' => $name, 'groupid' => (int)$row->groupid];
            $teams[(int)$row->groupid] = (int)$row->groupid;
        }
        $found = self::rank(array_values($found), $query);
        $more = count($found) > $limit;
        $found = array_slice($found, 0, $limit);
        $names = $teams ? $DB->get_records_list('groups', 'id', array_values($teams), '', 'id, name') : [];
        foreach ($found as &$person) {
            $group = $names[$person['groupid']] ?? null;
            $person['team'] = $group ? format_string($group->name) : get_string('noteam', 'mod_contribution');
            unset($person['groupid']);
        }
        return ['matches' => $found, 'more' => $more];
    }

    /**
     * Teams whose name contains the text: the round's teams (its grouping's teams, and once open the
     * teams of its snapshot), the activity's teams (scope leads: those of the Team leads page), or every
     * group of the course.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass|null $round The round (the round scope), or null.
     * @param context_module $context The activity's context.
     * @param string $query The text typed.
     * @param string $scope round, leads or course.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @param int $limit The most matches.
     * @return array {matches: [{id, name}], more (bool)}
     */
    public static function teams(
        stdClass $contribution,
        ?stdClass $round,
        context_module $context,
        string $query,
        string $scope = self::SCOPE_ROUND,
        ?array $allowed = null,
        int $limit = self::LIMIT
    ): array {
        global $DB;
        $courseid = (int)$contribution->course;
        if ($scope === self::SCOPE_LEADS) {
            $groups = leads::get_teams($contribution);
        } else if ($scope === self::SCOPE_COURSE || $round === null) {
            $groups = groups_get_all_groups($courseid, 0, 0, 'g.id, g.name');
        } else {
            $groups = membership::teams_of_grouping($courseid, membership::grouping_of($contribution, $round));
            if (lifecycle::is_locked($round)) {
                $frozen = $DB->get_fieldset_select(
                    'contribution_snapshot',
                    'DISTINCT groupid',
                    'roundid = ? AND groupid > 0',
                    [$round->id]
                );
                $missing = array_diff(array_map('intval', $frozen), array_map('intval', array_keys($groups)));
                if ($missing) {
                    $groups += $DB->get_records_list('groups', 'id', array_values($missing), '', 'id, name');
                }
            }
        }
        $mine = $allowed === null ? null : array_flip(array_map('intval', $allowed));
        $query = trim($query);
        $needle = core_text::strtolower($query);
        $found = [];
        foreach ($groups as $group) {
            if ($mine !== null && !isset($mine[(int)$group->id])) {
                continue;
            }
            $name = format_string($group->name, true, ['context' => $context]);
            if ($needle === '' || core_text::strpos(core_text::strtolower(strip_tags($name)), $needle) !== false) {
                $found[] = ['id' => (int)$group->id, 'name' => $name];
            }
        }
        $found = self::rank($found, $query);
        return ['matches' => array_slice($found, 0, $limit), 'more' => count($found) > $limit];
    }

    /**
     * Orders matches: the whole name first, then names that start with the text, then the others; each
     * group in natural order of the name, then by id.
     *
     * @param array $found Items with id and name.
     * @param string $query The text typed.
     * @return array The items, ordered.
     */
    public static function rank(array $found, string $query): array {
        $needle = core_text::strtolower(trim($query));
        $grade = function (string $name) use ($needle): int {
            $name = core_text::strtolower(strip_tags($name));
            if ($needle === '' || $name === $needle) {
                return 0;
            }
            return core_text::strpos($name, $needle) === 0 ? 1 : 2;
        };
        usort($found, fn($a, $b) => $grade($a['name']) <=> $grade($b['name'])
            ?: strnatcasecmp(strip_tags($a['name']), strip_tags($b['name']))
            ?: $a['id'] <=> $b['id']);
        return $found;
    }
}
