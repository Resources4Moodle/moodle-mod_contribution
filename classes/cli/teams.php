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

namespace mod_contribution\cli;

use mod_contribution\local\refused;
use mod_contribution\local\teams_creator;

/**
 * "Create teams" from the command line (cli/teams.php): a new grouping with its groups, at random,
 * from a list file ("team name,username" per line) or empty, through local\teams_creator, as the
 * dialogue of the activity form does.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class teams extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'teams';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'random' => ['courseid!', 'grouping!', 'by', 'number!', 'pattern', 'onexisting', 'seed'],
            'list' => ['courseid!', 'grouping!', 'file!'],
            'empty' => ['courseid!', 'grouping!', 'number!', 'pattern', 'onexisting'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return ['moodle/course:managegroups'];
    }

    /**
     * The operator is checked in the course's context (--courseid): teams are groups of the course.
     *
     * @param array $options The options.
     * @return \context
     * @throws refused When there is no such course.
     */
    protected function operator_context(array $options): \context {
        global $DB;
        $courseid = (int)($options['courseid'] ?? 0);
        if (!$courseid || !$DB->record_exists('course', ['id' => $courseid])) {
            throw new refused('err_cli_value', 'courseid');
        }
        return \context_course::instance($courseid);
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return array {groupingid, groupingname, teams (id => name), members, skipped (lines), reused (names)}
     */
    protected function execute(string $action, array $options) {
        global $DB;
        $courseid = (int)$options['courseid'];
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            throw new refused('err_cli_value', 'courseid');
        }
        $this->require_any(\context_course::instance($courseid), ['moodle/course:managegroups']);
        $onexisting = (string)($options['onexisting'] ?? teams_creator::EXISTING_REFUSE);
        if (!in_array($onexisting, [teams_creator::EXISTING_REFUSE, teams_creator::EXISTING_SUFFIX], true)) {
            throw new refused('err_cli_value', 'onexisting');
        }
        $pattern = (string)($options['pattern'] ?? '');
        $grouping = (string)$options['grouping'];
        if ($action === 'list') {
            $file = (string)$options['file'];
            if (!is_readable($file)) {
                throw new refused('err_cli_value', 'file');
            }
            $result = teams_creator::from_list($courseid, $grouping, (string)file_get_contents($file));
        } else if ($action === 'empty') {
            $result = teams_creator::empty_teams($courseid, $grouping, (int)$options['number'], $pattern, $onexisting);
        } else {
            $by = (string)($options['by'] ?? teams_creator::BY_MEMBERS);
            if (!in_array($by, [teams_creator::BY_MEMBERS, teams_creator::BY_TEAMS], true)) {
                throw new refused('err_cli_value', 'by');
            }
            $seed = isset($options['seed']) ? (int)$options['seed'] : null;
            $result = teams_creator::random($courseid, $grouping, $by, (int)$options['number'], $pattern, $seed, $onexisting);
        }
        return [
            'groupingid' => $result->groupingid,
            'groupingname' => $result->groupingname,
            'teams' => $result->groups,
            'members' => $result->members,
            'skipped' => $result->errors,
            'reused' => $result->reused,
        ];
    }
}
