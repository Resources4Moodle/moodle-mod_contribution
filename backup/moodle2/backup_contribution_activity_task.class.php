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
 * Backup task for mod_contribution.
 *
 * @package    mod_contribution
 * @category   backup
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/contribution/backup/moodle2/backup_contribution_stepslib.php');
require_once($CFG->dirroot . '/mod/contribution/backup/moodle2/backup_contribution_annotate_rule_params_step.class.php');

/**
 * Provides the steps to back up one Contribution 360 activity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_contribution_activity_task extends backup_activity_task {
    /**
     * The activity has no backup settings of its own.
     *
     * @return void
     */
    protected function define_my_settings() {
    }

    /**
     * Adds the structure step and the annotation of the groups the activity refers to.
     *
     * Core annotates the groups of annotated groupings before an activity's own steps run, so it
     * misses the groupings this activity annotates (teams, inspection, rounds, rules): without the
     * second pass an activity backup would carry those groupings empty.
     *
     * @return void
     */
    protected function define_my_steps() {
        $this->add_step(new backup_contribution_activity_structure_step('contribution_structure', 'contribution.xml'));
        $this->add_step(new backup_contribution_annotate_rule_params_step('contribution_rule_params'));
        if ($this->get_setting_value('groups')) {
            $this->add_step(new backup_annotate_groups_from_groupings('contribution_grouping_groups'));
        }
    }

    /**
     * Encodes links to the activity's pages so restore can rewrite them.
     *
     * @param string $content Content with links.
     * @return string Content with encoded links.
     */
    public static function encode_content_links($content) {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, '/');
        $content = preg_replace(
            "/({$base}\/mod\/contribution\/index.php\?id\=)([0-9]+)/",
            '$@CONTRIBUTIONINDEX*$2@$',
            $content
        );
        $content = preg_replace(
            "/({$base}\/mod\/contribution\/view.php\?id\=)([0-9]+)/",
            '$@CONTRIBUTIONVIEWBYID*$2@$',
            $content
        );
        return $content;
    }
}
