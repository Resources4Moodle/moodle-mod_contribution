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

use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\release;
use mod_contribution\local\calculation\stricter_count;
use mod_contribution\local\calculation\team_grades;
use mod_contribution\local\group_access;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\round_manager;
use mod_contribution\task\calculate_activity;

/**
 * Calculation from the command line (cli/calculate.php): a dry run that shows every person's factors and grades without
 * storing anything, the calculation stored (--action=apply), the task queued, and the team grades typed in the
 * activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calculate extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'calculate';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'dryrun' => ['cmid!', 'teamid'],
            'apply' => ['cmid!'],
            'queue' => ['cmid!'],
            'teamgrades' => ['cmid!'],
            'teamgrade' => ['cmid!', 'teamid!', 'grade'],
            'results' => ['cmid!', 'roundid'],
            'release' => ['cmid!', 'roundid'],
            'unrelease' => ['cmid!', 'roundid'],
            'stricterpreview' => ['cmid!', 'roundid!'],
            'strictercount' => ['cmid!', 'roundid!'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action: those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        $map = ['dryrun' => ['mod/contribution:viewreports', 'mod/contribution:managerounds'],
            'results' => ['mod/contribution:viewreports', 'mod/contribution:managerounds'],
            'teamgrades' => ['mod/contribution:viewreports', 'mod/contribution:managerounds'],
            'release' => ['mod/contribution:release'], 'unrelease' => ['mod/contribution:release'],
            'stricterpreview' => ['mod/contribution:release'], 'strictercount' => ['mod/contribution:release']];
        return $map[$action] ?? ['mod/contribution:managerounds'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return mixed The result.
     */
    protected function execute(string $action, array $options) {
        global $DB;
        [$contribution, $context, $cm] = $this->load_activity($options);
        $allowed = $this->allowed($cm);
        switch ($action) {
            case 'dryrun':
                $this->require_any($context, ['mod/contribution:viewreports', 'mod/contribution:managerounds']);
                $teamids = !empty($options['teamid']) ? [(int)$options['teamid']] : $allowed;
                if ($allowed !== null && !empty($options['teamid'])) {
                    group_access::require_groups($allowed, (int)$options['teamid']);
                }
                return self::summary($contribution, engine::calculate($contribution, false, (int)$this->user->id, $teamids));
            case 'apply':
                $this->require_any($context, ['mod/contribution:managerounds']);
                group_access::require_whole($allowed);
                return self::summary($contribution, engine::run($contribution, (int)$this->user->id));
            case 'queue':
                $this->require_any($context, ['mod/contribution:managerounds']);
                group_access::require_whole($allowed);
                calculate_activity::queue((int)$contribution->id);
                return ['queued' => true];
            case 'teamgrades':
                $this->require_any($context, ['mod/contribution:viewreports', 'mod/contribution:managerounds']);
                $typed = team_grades::typed($contribution);
                $out = [];
                $teams = groups_get_all_groups((int)$contribution->course, 0, (int)$contribution->teamgrouping, 'g.id, g.name');
                foreach ($teams as $team) {
                    if ($allowed === null || in_array((int)$team->id, $allowed)) {
                        $out[] = ['teamid' => (int)$team->id, 'team' => format_string($team->name),
                            'grade' => isset($typed[$team->id]) ? $typed[$team->id] : null];
                    }
                }
                return ['source' => (string)$contribution->teamgradesource, 'teams' => $out];
            case 'teamgrade':
                $this->require_any($context, ['mod/contribution:managerounds']);
                $grade = ($options['grade'] ?? null) === null || $options['grade'] === '' ? null
                    : (float)unformat_float((string)$options['grade']);
                team_grades::set($contribution, (int)$options['teamid'], $grade, (int)$this->user->id, $allowed);
                return ['teamid' => (int)$options['teamid'], 'grade' => $grade];
            case 'results':
                if (!\mod_contribution\local\features::can_see_all_results($context, (int)$this->user->id)) {
                    throw new \mod_contribution\local\refused('err_nopermission', 'mod/contribution:viewreports');
                }
                $roundid = !empty($options['roundid']) ? (int)$this->load_round($contribution, $options)->id : 0;
                return self::stored($contribution, $roundid, $allowed);
            case 'release':
            case 'unrelease':
                $this->require_any($context, ['mod/contribution:release']);
                group_access::require_whole($allowed);
                $round = !empty($options['roundid']) ? $this->load_round($contribution, $options) : null;
                $userid = (int)$this->user->id;
                if ($action === 'release') {
                    $done = $round ? release::release_round($contribution, $round, $context, $userid)
                        : release::release_final($contribution, $context, $userid);
                } else {
                    $done = $round ? release::unrelease_round($contribution, $round, $context, $userid)
                        : release::unrelease_final($contribution, $context, $userid);
                }
                // In a large class the grades and notices follow in a task (deferred).
                return ['rounds' => $done->rounds, 'people' => $done->people, 'deferred' => $done->deferred,
                    'notified' => $done->notified, 'gradeswritten' => $done->gradebook->written ?? null,
                    'gradescleared' => $done->gradebook->cleared ?? null, 'itemlocked' => $done->gradebook->locked ?? null,
                    // Teams held back for an undecided flag, and teams released now after a hold, by round.
                    'heldteams' => $done->held, 'freedteams' => $done->freed];
            case 'stricterpreview':
            case 'strictercount':
                // The stricter count of a round released before release 1.0.5: who would change, or the change itself.
                $this->require_any($context, ['mod/contribution:release']);
                group_access::require_whole($allowed);
                $round = $this->load_round($contribution, $options);
                if (!stricter_count::offered($round)) {
                    throw new \mod_contribution\local\refused('err_strictercount');
                }
                if ($action === 'strictercount') {
                    $done = stricter_count::apply($contribution, $round, $context, (int)$this->user->id, $allowed);
                    return ['roundid' => (int)$round->id, 'changed' => $done->changed];
                }
                return ['roundid' => (int)$round->id, 'people' => array_values(array_map(
                    fn($change) => ['userid' => $change->userid, 'round' => $change->round, 'factor' => $change->factor,
                        'grade' => $change->grade],
                    stricter_count::preview($contribution, $round)
                ))];
        }
        return null;
    }

    /**
     * The stored results of an activity (round 0) or of one round, in plain values.
     *
     * @param \stdClass $contribution The activity.
     * @param int $roundid The round, or 0 for the activity's results.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return array
     */
    public static function stored(\stdClass $contribution, int $roundid, ?array $allowed): array {
        global $DB;
        $rows = \mod_contribution\local\calculation\result_store::get_round($contribution, $roundid);
        if ($allowed !== null) {
            $rows = array_filter($rows, fn($r) => in_array((int)$r->groupid, $allowed));
        }
        $names = [];
        if ($rows) {
            $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
            foreach ($DB->get_records_list('user', 'id', array_keys($rows), '', $fields) as $user) {
                $names[(int)$user->id] = fullname($user);
            }
        }
        $out = [];
        foreach ($rows as $userid => $row) {
            $out[] = ['userid' => $userid, 'name' => $names[$userid] ?? (string)$userid,
                'factor' => \mod_contribution\reportbuilder\local\entities\result::number($row->factor),
                'grade' => \mod_contribution\reportbuilder\local\entities\result::number($row->grade),
                'state' => (string)$row->state, 'flags' => (string)$row->flags];
        }
        return ['roundid' => $roundid, 'results' => $out];
    }

    /**
     * A calculation in plain values: every person with their team, their factor in each round, the combined factor
     * before and after the limits, the team grade, the grade before penalties, the grade and the flags.
     *
     * @param \stdClass $contribution The activity.
     * @param \stdClass $result From engine:calculate().
     * @return array
     */
    public static function summary(\stdClass $contribution, \stdClass $result): array {
        global $DB;
        $names = [];
        if ($result->people) {
            $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
            foreach ($DB->get_records_list('user', 'id', array_keys($result->people), '', $fields) as $user) {
                $names[(int)$user->id] = fullname($user);
            }
        }
        $teams = $DB->get_records_menu('groups', ['courseid' => $contribution->course], '', 'id, name');
        // As the result would be stored: a mean of 1.125 reads 1.12 or 1.13 with its last digit, which the lists make.
        $number = fn($v) => $v === null ? null : format_float(round((float)$v, 5), 2);
        $people = [];
        // In a round hidden from the teachers too a mean that is not the result waits, as in the reports
        // (itemised:numbers()).
        $waits = itemised::numbers(round_manager::get_rounds((int)$contribution->id));
        foreach ($result->people as $userid => $person) {
            $rounds = [];
            foreach ($person->rounds as $roundid => $round) {
                $hidden = $waits((int)$roundid, (int)$userid, $round->fallbackused);
                $rounds[] = ($hidden !== null ? ['waits' => $hidden] : []) + [
                    'round' => format_string($result->rounds[$roundid] ?? (string)$roundid),
                    'factor' => $number($round->f),
                    'beforefallback' => $hidden !== null ? null : $number($round->rawscore),
                    'raters' => (int)$round->nraters,
                    // The raters who really submitted, without those counted as having given equal shares.
                    'realraters' => (int)$round->nreal,
                    'fallback' => $round->fallbackused,
                    'ingrade' => (bool)$round->ingrade,
                ];
            }
            $people[] = [
                'userid' => (int)$userid,
                'name' => $names[$userid] ?? (string)$userid,
                'team' => isset($teams[$person->groupid]) ? format_string($teams[$person->groupid]) : null,
                'rounds' => $rounds,
                'factorbeforelimits' => $number($person->rawfactor),
                'factor' => $number($person->factor),
                'teamgrade' => $number($person->teamgrade),
                'gradebeforepenalties' => $number($person->rawgrade),
                'grade' => $number($person->grade),
                'flags' => implode(', ', $person->flags),
            ];
        }
        usort($people, fn($a, $b) => strnatcasecmp((string)$a['team'], (string)$b['team'])
            ?: strnatcasecmp($a['name'], $b['name']));
        return ['teams' => $result->teams, 'people' => $people, 'stored' => $result->stored, 'removed' => $result->removed];
    }
}
