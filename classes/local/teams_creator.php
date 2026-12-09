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

use context_course;
use mod_contribution\local\rules\seeded_random;
use moodle_exception;
use stdClass;

/**
 * The "Create teams..." helper (Section 5.1): makes a grouping and its groups in a course, at random,
 * from a list, or empty for students to join later.
 *
 * Only core group functions are used, so the groups are ordinary course groups. Random teams are made
 * from the course's users who may rate in Contribution 360 activities (mod/contribution:rate) and have
 * an active enrolment.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class teams_creator {
    /** @var string Split the students into a number of teams. */
    const BY_TEAMS = 'teams';
    /** @var string Split the students into teams of a size. */
    const BY_MEMBERS = 'members';

    /** @var string A team name that is already a group of the course is refused (the default; finding C5). */
    const EXISTING_REFUSE = 'refuse';
    /** @var string A team name that is already a group gets a number added: "Team A (2)". */
    const EXISTING_SUFFIX = 'suffix';

    /** @var int The most teams one run makes (review pass 2, W8: the limit lives in the class). */
    const MAX_TEAMS = 500;

    /**
     * The course's groups by name, compared without case, worked out in PHP so that every database
     * gives the same answer (review pass 2, W7).
     *
     * @param int $courseid The course.
     * @return \stdClass[] lower-case name => group (id, name, participation)
     */
    public static function existing_groups(int $courseid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('groups', ['courseid' => $courseid], 'id', 'id, name, participation') as $group) {
            $key = \core_text::strtolower(trim($group->name));
            if (!isset($out[$key])) {
                $out[$key] = $group;
            }
        }
        return $out;
    }

    /**
     * Refuses a course that cannot hold teams (the site's front page) and a run that makes too many teams.
     *
     * @param int $courseid The course.
     * @param int $count The number of teams the run makes.
     * @return void
     * @throws refused err_createteams_sitecourse or err_createteams_count.
     */
    protected static function check_run(int $courseid, int $count): void {
        if ($courseid === (int)SITEID) {
            throw new refused('err_createteams_sitecourse');
        }
        if ($count < 1 || $count > self::MAX_TEAMS) {
            throw new refused('err_createteams_count');
        }
    }

    /**
     * The names among some that are already groups of the course.
     *
     * @param int $courseid The course.
     * @param string[] $names The names.
     * @return string[] The names taken, in the order given.
     */
    public static function taken_names(int $courseid, array $names): array {
        global $DB;
        if (!$names) {
            return [];
        }
        $existing = self::existing_groups($courseid);
        return array_values(array_filter($names, fn($n) => isset($existing[\core_text::strtolower(trim((string)$n))])));
    }

    /**
     * Team names that are not yet groups of the course: a taken name gets " (2)", " (3)" ... added.
     *
     * @param int $courseid The course.
     * @param string[] $names The wanted names.
     * @return string[] The names to use, in the same order.
     */
    public static function free_names(int $courseid, array $names): array {
        global $DB;
        $taken = array_map(fn() => true, self::existing_groups($courseid));
        $out = [];
        foreach ($names as $name) {
            $candidate = $name;
            for ($i = 2; isset($taken[\core_text::strtolower($candidate)]); $i++) {
                $candidate = get_string('createteams_suffix', 'mod_contribution', (object)['name' => $name, 'n' => $i]);
            }
            $taken[\core_text::strtolower($candidate)] = true;
            $out[] = $candidate;
        }
        return $out;
    }

    /**
     * Applies the choice for names that are already groups: refuse them, or add a number.
     *
     * @param int $courseid The course.
     * @param string[] $names The wanted names.
     * @param string $onexisting EXISTING_REFUSE or EXISTING_SUFFIX.
     * @return string[] The names to use.
     * @throws refused err_createteams_groupexists when a name is taken and the choice is to refuse.
     */
    protected static function resolve_names(int $courseid, array $names, string $onexisting): array {
        if ($onexisting === self::EXISTING_SUFFIX) {
            return self::free_names($courseid, $names);
        }
        $taken = self::taken_names($courseid, $names);
        if ($taken) {
            throw new refused('err_createteams_groupexists', s(implode(', ', $taken)));
        }
        return $names;
    }

    /**
     * Team names from a pattern: "@" becomes A, B, C ...; "#" becomes 1, 2, 3 ...; otherwise a number is added.
     *
     * @param string $pattern The pattern, e.g. "Team @".
     * @param int $count How many names.
     * @return string[]
     */
    public static function names(string $pattern, int $count): array {
        $pattern = trim($pattern) === '' ? get_string('createteams_defaultpattern', 'mod_contribution') : trim($pattern);
        $names = [];
        for ($i = 0; $i < $count; $i++) {
            if (str_contains($pattern, '@')) {
                $names[] = str_replace('@', \mod_contribution\local\rating\alias_manager::letters($i), $pattern);
            } else if (str_contains($pattern, '#')) {
                $names[] = str_replace('#', (string)($i + 1), $pattern);
            } else {
                $names[] = $pattern . ' ' . ($i + 1);
            }
        }
        return $names;
    }

    /**
     * The course's users who can be placed in teams, by id.
     *
     * @param int $courseid The course.
     * @return int[]
     */
    public static function students(int $courseid): array {
        $users = get_enrolled_users(context_course::instance($courseid), 'mod/contribution:rate', 0, 'u.id', 'u.id', 0, 0, true);
        return array_map('intval', array_keys($users));
    }

    /**
     * How many random teams a split gives.
     *
     * @param int $students The number of students.
     * @param string $by BY_TEAMS (a number of teams) or BY_MEMBERS (teams of a size).
     * @param int $number The number of teams, or the team size.
     * @return int
     */
    public static function team_count(int $students, string $by, int $number): int {
        if ($students < 1 || $number < 1) {
            return 0;
        }
        return $by === self::BY_MEMBERS ? (int)ceil($students / $number) : min($number, $students);
    }

    /**
     * Makes random teams of the course's students.
     *
     * @param int $courseid The course.
     * @param string $groupingname The grouping to make.
     * @param string $by teams (a number of teams) or members (teams of a size).
     * @param int $number The number of teams, or the team size.
     * @param string $pattern Team names, e.g. "Team @".
     * @param int|null $seed A seed for the shuffle (for tests); random when null.
     * @param string $onexisting What to do with a name that is already a group: EXISTING_REFUSE (default) or
     *     EXISTING_SUFFIX.
     * @return stdClass {groupingid, groupingname, groups: [groupid => name], members: count, errors, reused}
     */
    public static function random(
        int $courseid,
        string $groupingname,
        string $by,
        int $number,
        string $pattern,
        ?int $seed = null,
        string $onexisting = self::EXISTING_REFUSE
    ): stdClass {
        $students = self::students($courseid);
        if (!$students || $number < 1) {
            throw new refused('err_createteams_nostudents');
        }
        $teams = self::team_count(count($students), $by, $number);
        self::check_run($courseid, $teams);
        $students = (new seeded_random($seed ?? random_int(1, PHP_INT_MAX >> 1)))->shuffle($students);
        $lists = array_fill(0, $teams, []);
        foreach ($students as $i => $userid) {
            $lists[$i % $teams][] = $userid;
        }
        $names = self::resolve_names($courseid, self::names($pattern, $teams), $onexisting);
        return self::make($courseid, $groupingname, array_combine($names, $lists));
    }

    /**
     * Makes teams from a list: one "team name,person" per line, the person named by username, e-mail
     * address or ID number (finding C15).
     *
     * @param int $courseid The course.
     * @param string $groupingname The grouping to make.
     * @param string $csv The list.
     * @return stdClass As random(); errors lists every line that could not be used, each with its number,
     *     its text and why; reused the names of existing groups the list named (a list may name a group
     *     that exists; finding C5).
     */
    public static function from_list(int $courseid, string $groupingname, string $csv): stdClass {
        $enrolled = array_flip(array_map('intval', array_keys(get_enrolled_users(
            context_course::instance($courseid),
            '',
            0,
            'u.id'
        ))));
        $teams = [];
        $spelling = [];
        $errors = [];
        foreach (preg_split('/\R/', $csv) as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '\\');
            $team = trim((string)($cells[0] ?? ''));
            $who = trim((string)($cells[1] ?? ''));
            if ($n === 0 && in_array(\core_text::strtolower($team), ['team', 'group', 'groupname'], true)) {
                continue;
            }
            [$userid, $reason] = self::person($who, $enrolled);
            if ($team === '') {
                $reason = 'noteam';
            }
            if ($reason !== null) {
                $errors[] = get_string(
                    'createteams_skip_' . $reason,
                    'mod_contribution',
                    (object)['line' => $n + 1, 'text' => s($line), 'who' => s($who)]
                );
                continue;
            }
            // Names are compared without case, so "team a" and "Team A" are one team (W7).
            $key = \core_text::strtolower($team);
            $spelling[$key] = $spelling[$key] ?? $team;
            $teams[$spelling[$key]][] = $userid;
        }
        if (!$teams) {
            throw new refused('err_createteams_emptylist');
        }
        self::check_run($courseid, count($teams));
        // A list may name a group that exists: it is used as it is and reported, unless it is not a
        // participation group, which could never be a team (W7).
        $existing = self::existing_groups($courseid);
        $reused = [];
        $ids = [];
        foreach (array_keys($teams) as $name) {
            $group = $existing[\core_text::strtolower((string)$name)] ?? null;
            if ($group && empty($group->participation)) {
                throw new refused('err_createteams_notparticipation', s($group->name));
            }
            if ($group) {
                $reused[] = $group->name;
                $ids[(string)$name] = (int)$group->id;
            }
        }
        $result = self::make($courseid, $groupingname, $teams, $ids);
        $result->errors = $errors;
        $result->reused = $reused;
        return $result;
    }

    /**
     * The enrolled person a list names, by username, e-mail address (without case) or ID number; or why
     * there is none: noperson (the cell is empty), unknown (nobody has it), notenrolled (only people who
     * are not enrolled have it), ambiguous (more than one enrolled person has it).
     *
     * @param string $who The cell.
     * @param array $enrolled userid => true for the course's enrolled users.
     * @return array [userid or 0, reason or null]
     */
    protected static function person(string $who, array $enrolled): array {
        global $DB;
        if ($who === '') {
            return [0, 'noperson'];
        }
        $found = $DB->get_fieldset_select(
            'user',
            'id',
            'deleted = 0 AND (username = :u OR ' . $DB->sql_equal('email', ':e', false) . " OR (idnumber <> '' AND idnumber = :i))",
            ['u' => \core_text::strtolower($who), 'e' => $who, 'i' => $who]
        );
        if (!$found) {
            return [0, 'unknown'];
        }
        $inside = array_values(array_filter(array_map('intval', $found), fn($id) => isset($enrolled[$id])));
        if (!$inside) {
            return [0, 'notenrolled'];
        }
        return count($inside) > 1 ? [0, 'ambiguous'] : [$inside[0], null];
    }

    /**
     * Makes empty teams for students to join later (with a group self-selection tool of the site).
     *
     * @param int $courseid The course.
     * @param string $groupingname The grouping to make.
     * @param int $count The number of teams.
     * @param string $pattern Team names.
     * @param string $onexisting EXISTING_REFUSE (default) or EXISTING_SUFFIX, as for random().
     * @return stdClass As random().
     */
    public static function empty_teams(
        int $courseid,
        string $groupingname,
        int $count,
        string $pattern,
        string $onexisting = self::EXISTING_REFUSE
    ): stdClass {
        self::check_run($courseid, $count);
        $names = self::resolve_names($courseid, self::names($pattern, $count), $onexisting);
        return self::make($courseid, $groupingname, array_fill_keys($names, []));
    }

    /**
     * Creates the grouping, the groups and the memberships. A group of the same name is used as it
     * is (only lists may name one; random and empty teams resolve names first).
     *
     * @param int $courseid The course.
     * @param string $groupingname The grouping.
     * @param array $teams name => int[] userids
     * @param int[] $existing name => id of existing groups to use (list mode).
     * @return stdClass {groupingid, groupingname, groups: [groupid => name], members: count, errors: [], reused: []}
     */
    protected static function make(int $courseid, string $groupingname, array $teams, array $existing = []): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');

        $groupingname = trim($groupingname);
        if ($groupingname === '') {
            throw new refused('err_createteams_groupingname');
        }
        if ($DB->record_exists('groupings', ['courseid' => $courseid, 'name' => $groupingname])) {
            throw new refused('err_createteams_groupingexists', s($groupingname));
        }
        $transaction = $DB->start_delegated_transaction();
        $groupingid = groups_create_grouping((object)['courseid' => $courseid, 'name' => $groupingname]);
        $groups = [];
        $members = 0;
        foreach ($teams as $name => $userids) {
            $name = (string)$name;
            $groupid = (int)($existing[$name] ?? 0);
            if (!$groupid) {
                $groupid = groups_create_group((object)['courseid' => $courseid, 'name' => $name]);
            }
            groups_assign_grouping($groupingid, $groupid);
            foreach (array_unique($userids) as $userid) {
                if (groups_add_member($groupid, $userid)) {
                    $members++;
                }
            }
            $groups[$groupid] = $name;
        }
        $transaction->allow_commit();
        return (object)['groupingid' => (int)$groupingid, 'groupingname' => $groupingname, 'groups' => $groups,
            'members' => $members, 'errors' => [], 'reused' => []];
    }
}
