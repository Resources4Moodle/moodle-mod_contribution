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

use mod_contribution\local\onbehalf\entries;
use mod_contribution\local\rating\statement as statements;
use mod_contribution\local\refused;

/**
 * Contribution statements on a student's behalf from the command line (cli/statement.php, SPEC 21): the operator
 * (--operator, who holds mod/contribution:enteronbehalf) shows the statement of the student named by --asuser, or writes
 * it for them (--text, plain text or HTML) through local\rating\statement as the statement page does, while the site
 * allows entries on a student's behalf. Writing needs --reason and, unless the site makes it optional, --evidence; the
 * entry is recorded with who, why and the evidence, counts at once and the student is told. A statement the student
 * wrote is never overwritten.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statement extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'statement';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'show' => ['cmid!'],
            'write' => ['cmid!', 'text!', 'reason!', 'evidence'],
        ];
    }

    /**
     * Every action acts as the student named by --asuser: an entry on their behalf (SPEC 21.1).
     *
     * @return bool
     */
    public function on_behalf(): bool {
        return true;
    }

    /**
     * The operator holds mod/contribution:enteronbehalf (SPEC 21.2).
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return ['mod/contribution:enteronbehalf'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return array
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context] = $this->load_activity($options);
        $this->require_any($context, ['mod/contribution:writestatement']);
        $studentid = (int)$this->user->id;
        $row = null;
        if ($action === 'write') {
            // Everything the entry needs, before anything is written (SPEC 21.5).
            $reason = entries::check_reason((string)$options['reason']);
            $this->runreason = $reason;
            $evidence = entries::check_evidence($options['evidence'] ?? null, $context);
            if ($refusal = entries::own_entry_refusal(entries::STATEMENT, $contribution, 0, $studentid)) {
                throw new refused($refusal);
            }
            $saved = statements::save($contribution, $context, $studentid, (string)$options['text'], FORMAT_HTML);
            $row = entries::record(
                $contribution,
                $context,
                entries::STATEMENT,
                0,
                (int)$saved->id,
                $studentid,
                (int)$this->operator->id,
                $this->sysuser,
                $this->host,
                $reason,
                $evidence
            );
        }
        $record = statements::get($contribution, $studentid);
        $reasonnow = statements::refusal($contribution);
        $latest = $row ?? ($record ? entries::for_entry(entries::STATEMENT, (int)$record->id) : null);
        return [
            'text' => $record ? (string)$record->text : '',
            'timemodified' => $record ? (int)$record->timemodified : 0,
            'canwrite' => $reasonnow === null,
            'reason' => $reasonnow === null ? '' : get_string($reasonnow, 'mod_contribution'),
            'maxchars' => statements::max_chars(),
            'onbehalf' => $latest ? entries::mark_text($latest, false) : '',
            'onbehalfid' => $row ? (int)$row->id : 0,
        ];
    }
}
