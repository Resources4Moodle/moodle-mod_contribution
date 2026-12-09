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
use mod_contribution\local\status as chips;

/**
 * Status chips and next steps from the command line (cli/status.php; the owner's requirement O5),
 * for the activity or one round, as seen by a user (the one acting, by default), through
 * local\status, which the pages show.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'status';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'activity' => ['cmid!', 'userid'],
            'round' => ['cmid!', 'roundid!', 'userid'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return ['mod/contribution:view'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return mixed
     */
    protected function execute(string $action, array $options) {
        global $DB;
        [$contribution, $context, $cm] = $this->load_activity($options);
        $this->require_any($context, ['mod/contribution:view']);
        $userid = isset($options['userid']) ? (int)$options['userid'] : (int)$this->user->id;
        if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            throw new refused('err_cli_value', 'userid');
        }
        if ($userid !== (int)$this->user->id) {
            // Another user's view of the activity is for staff only.
            $this->require_any($context, ['mod/contribution:managerounds', 'mod/contribution:viewreports']);
        }
        if ($action === 'round') {
            return chips::round($contribution, $this->load_round($contribution, $options), $context, $userid, null, $cm);
        }
        $status = chips::activity($contribution, $context, $userid, null, $cm);
        $status->rounds = array_values($status->rounds);
        return $status;
    }
}
