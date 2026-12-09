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

use mod_contribution\local\leads as team_leads;

/**
 * Team leads from the command line (cli/leads.php): list them, set or unset one, through
 * local\leads, as the leads page does.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class leads extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'leads';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'list' => ['cmid!'],
            'set' => ['cmid!', 'groupid!', 'userid!'],
            'unset' => ['cmid!', 'groupid!', 'userid!'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return ['mod/contribution:manageleads'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return array
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context, $cm] = $this->load_activity($options);
        $this->require_any($context, ['mod/contribution:manageleads']);
        $allowed = $this->allowed($cm);
        if ($action !== 'list') {
            $leads = team_leads::set_lead(
                $contribution,
                (int)$options['groupid'],
                (int)$options['userid'],
                $action === 'set',
                $allowed
            );
            return ['groupid' => (int)$options['groupid'], 'leads' => $leads];
        }
        $leads = team_leads::get_leads($contribution);
        $out = [];
        foreach (team_leads::get_teams($contribution, $allowed) as $groupid => $group) {
            $out[] = ['groupid' => (int)$groupid, 'team' => $group->name, 'leads' => array_values($leads[$groupid] ?? [])];
        }
        return ['source' => $contribution->leadsource, 'teams' => $out];
    }
}
