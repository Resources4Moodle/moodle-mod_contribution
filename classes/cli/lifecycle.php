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

use mod_contribution\local\round\lifecycle as rounds_lifecycle;

/**
 * Opening, closing and reopening rounds from the command line (cli/lifecycle.php), through
 * local\round\lifecycle, under the activity's lock.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lifecycle extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'lifecycle';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'open' => ['cmid!', 'roundid!'],
            'close' => ['cmid!', 'roundid!'],
            // Reopening asks for the new due date and cut-off (SPEC 22.4); without them the stored ones are kept, and a
            // cut-off that has passed is refused.
            'reopen' => ['cmid!', 'roundid!', 'timedue', 'timecutoff'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return ['mod/contribution:managerounds'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return array The round afterwards.
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context, $cm] = $this->load_activity($options);
        $this->require_any($context, ['mod/contribution:managerounds']);
        $round = $this->load_round($contribution, $options);
        if ($action === 'reopen') {
            $due = ($options['timedue'] ?? null) !== null ? (int)$options['timedue'] : null;
            $cutoff = ($options['timecutoff'] ?? null) !== null ? (int)$options['timecutoff'] : null;
            $round = rounds_lifecycle::reopen($contribution, $round, $context, $this->allowed($cm), $due, $cutoff);
        } else {
            $round = rounds_lifecycle::$action($contribution, $round, $context, $this->allowed($cm));
        }
        return rounds::summary($round);
    }
}
