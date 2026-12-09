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

/**
 * Backup step that annotates the ids named by rule rows, for mod_contribution.
 *
 * @package    mod_contribution
 * @category   backup
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Annotates the groups, groupings and roles that rule rows name, so a backup carries them and
 * restore can map them (Section 17.1).
 *
 * A rule's parameter is a group, grouping or role id depending on its set type, so the structure
 * step cannot annotate the field as one kind of id.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_contribution_annotate_rule_params_step extends backup_execution_step {
    /** @var string[] Annotation item names keyed by the rule set types whose parameter is an id. */
    const ITEMNAMES = ['group' => 'group', 'grouping' => 'grouping', 'role' => 'role'];

    /**
     * Annotates every id named by a rule of the activity.
     *
     * @return void
     */
    protected function define_execution() {
        global $DB;

        $rules = $DB->get_recordset_sql(
            'SELECT ru.id, ru.ratersettype, ru.raterparam, ru.rateesettype, ru.rateeparam
               FROM {contribution_rule} ru
               JOIN {contribution_round} r ON r.id = ru.roundid
              WHERE r.contributionid = ?',
            [$this->task->get_activityid()]
        );
        foreach ($rules as $rule) {
            foreach (['ratersettype' => 'raterparam', 'rateesettype' => 'rateeparam'] as $typefield => $paramfield) {
                $itemname = self::ITEMNAMES[$rule->$typefield] ?? null;
                if ($itemname !== null && !empty($rule->$paramfield)) {
                    backup_structure_dbops::insert_backup_ids_record($this->get_backupid(), $itemname, $rule->$paramfield);
                }
            }
        }
        $rules->close();
    }
}
