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

namespace mod_contribution\reportbuilder\local\systemreports;

use core_reportbuilder\local\entities\user;
use core_reportbuilder\local\helpers\database;
use core_reportbuilder\system_report;
use lang_string;
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\reportbuilder\local\entities\result;

/**
 * The review list: the activity's results with the flags that ask a teacher to look at them, the overrides in effect
 * and the state in the life of each mark, one row per person, with a "Review" action to the person's page.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review extends system_report {
    /**
     * Sets up the table.
     *
     * @return void
     */
    protected function initialise(): void {
        global $DB, $USER;
        $context = $this->get_context();
        $cm = $context instanceof \context_module ? get_coursemodule_from_id('contribution', $context->instanceid) : false;
        $contribution = $cm ? $DB->get_record('contribution', ['id' => $cm->instance]) : null;
        $r = 'mcrev';
        $this->set_main_table('contribution_result', $r);
        $this->add_base_condition_simple("{$r}.contributionid", $contribution ? (int)$contribution->id : 0);
        $this->add_base_condition_simple("{$r}.roundid", 0);
        $this->add_base_condition_simple("{$r}.criterionid", 0);
        $this->add_join("LEFT JOIN {groups} mcrevg ON mcrevg.id = {$r}.groupid");
        $this->add_join("LEFT JOIN (SELECT userid AS ouserid, COUNT(1) AS ocount
                                      FROM {contribution_override}
                                     WHERE contributionid = " . ($contribution ? (int)$contribution->id : 0) . "
                                           AND status = 'applied' AND target IN ('factor', 'grade', 'excluderating')
                                  GROUP BY userid) mcrevo ON mcrevo.ouserid = {$r}.userid");
        if ($this->get_parameter('flagged', 1, PARAM_INT)) {
            // A review flag (local\review\flags:REVIEW) or an override in effect.
            $likes = [];
            $params = [];
            foreach (\mod_contribution\local\review\flags::REVIEW as $flag) {
                $param = database::generate_param_name();
                $likes[] = $DB->sql_like("{$r}.flags", ':' . $param);
                $params[$param] = '%' . $DB->sql_like_escape($flag) . '%';
            }
            // And whoever the team marks: held back at release, or a lead who gave everyone the same.
            $marked = $contribution ? array_keys(\mod_contribution\local\review\team_marks::for_activity($contribution)) : [];
            [$in, $inparams] = $DB->get_in_or_equal($marked, SQL_PARAMS_NAMED, database::generate_param_name('_'), true, 0);
            $this->add_base_condition_sql(
                '(' . implode(' OR ', $likes) . " OR mcrevo.ocount > 0 OR {$r}.userid $in)",
                $params + $inparams
            );
        }
        $allowed = $cm ? group_access::allowed_groups($cm, (int)$USER->id) : null;
        if ($allowed !== null) {
            $ids = array_values(array_unique(array_map('intval', $allowed)));
            $this->add_base_condition_sql("{$r}.groupid IN (" . ($ids ? implode(', ', $ids) : '-1') . ')');
        }
        $entity = (new result())->configure(
            ['result' => $r, 'team' => 'mcrevg', 'overrides' => 'mcrevo'],
            $context,
            $contribution ?? (object)['grade' => 100]
        );
        $this->add_entity($entity);
        $user = new user();
        $alias = $user->get_table_alias('user');
        $this->add_entity($user->add_join("JOIN {user} {$alias} ON {$alias}.id = {$r}.userid"));

        $this->add_columns_from_entities(['user:fullname', 'result:team', 'result:rawscore', 'result:factor',
            'result:grade', 'result:reviewflags', 'result:overrides', 'result:state']);
        $this->add_filters_from_entities(['user:fullname', 'result:team', 'result:factor', 'result:grade', 'result:flags',
            'result:state']);
        if ($cm) {
            $this->add_base_fields("{$r}.userid");
            $this->add_action(new \core_reportbuilder\local\report\action(
                new \moodle_url('/mod/contribution/review.php', ['id' => $cm->id, 'userid' => ':userid']),
                new \pix_icon('i/search', ''),
                [],
                false,
                new lang_string('review_open', 'mod_contribution')
            ));
        }
        $this->set_initial_sort_column('user:fullname', SORT_ASC);
        $this->set_default_no_results_notice(new lang_string('review_none', 'mod_contribution'));
        $this->set_downloadable(false);
    }

    /**
     * Whoever reaches the review list (local\features 'review').
     *
     * @return bool
     */
    protected function can_view(): bool {
        global $USER;
        $context = $this->get_context();
        return $context instanceof \context_module && features::can_see_all_results($context, (int)$USER->id);
    }
}
