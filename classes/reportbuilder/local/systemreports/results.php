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
use core_reportbuilder\system_report;
use lang_string;
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\reportbuilder\local\entities\result;

/**
 * The Results table (Section 12.4, basic; owner's decision D21 for tables): one row per person, for the
 * activity (roundid 0) or one round, with filters, sorting, paging and, for holders of
 * mod/contribution:exportresults, download in Moodle's formats. A viewer limited to their own groups
 * sees the people of their teams only.
 *
 * Parameters: roundid (0 for the activity). Context: the activity's.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class results extends system_report {
    /** @var \stdClass|null The activity. */
    protected $contribution = null;

    /**
     * Sets up the table.
     *
     * @return void
     */
    protected function initialise(): void {
        global $DB, $USER;
        $context = $this->get_context();
        $cm = $context instanceof \context_module ? get_coursemodule_from_id('contribution', $context->instanceid) : false;
        $this->contribution = $cm ? $DB->get_record('contribution', ['id' => $cm->instance]) : null;
        $r = 'mcres';
        $this->set_main_table('contribution_result', $r);
        $this->add_base_condition_simple("{$r}.contributionid", $this->contribution ? (int)$this->contribution->id : 0);
        $this->add_base_condition_simple("{$r}.roundid", $this->get_parameter('roundid', 0, PARAM_INT));
        $this->add_base_condition_simple("{$r}.criterionid", 0);
        $this->add_join("LEFT JOIN {groups} mcresg ON mcresg.id = {$r}.groupid");
        $allowed = $cm ? group_access::allowed_groups($cm, (int)$USER->id) : null;
        if ($allowed !== null) {
            $ids = array_values(array_unique(array_map('intval', $allowed)));
            $this->add_base_condition_sql("{$r}.groupid IN (" . ($ids ? implode(', ', $ids) : '-1') . ')');
        }
        $entity = (new result())->configure(
            ['result' => $r, 'team' => 'mcresg'],
            $context,
            $this->contribution ?? (object)['grade' => 100]
        );
        $this->add_entity($entity);
        $user = new user();
        $alias = $user->get_table_alias('user');
        $this->add_entity($user->add_join("JOIN {user} {$alias} ON {$alias}.id = {$r}.userid"));

        $this->add_columns_from_entities(['user:fullname', 'result:team', 'result:raters', 'result:rawscore', 'result:factor',
            'result:teamgrade', 'result:rawgrade', 'result:grade', 'result:penalty', 'result:fallback', 'result:flags',
            'result:state']);
        $this->add_filters_from_entities(['user:fullname', 'result:team', 'result:factor', 'result:grade', 'result:flags',
            'result:state']);
        $roundid = $this->get_parameter('roundid', 0, PARAM_INT);
        if (!$roundid && $cm) {
            // The person's result on the review page (M4.1): the ratings received, the flags, the changes.
            $this->add_base_fields("{$r}.userid");
            $this->add_action(new \core_reportbuilder\local\report\action(
                new \moodle_url('/mod/contribution/review.php', ['id' => $cm->id, 'userid' => ':userid']),
                new \pix_icon('i/search', ''),
                [],
                false,
                new lang_string('review_open', 'mod_contribution')
            ));
        }
        if ($roundid && $cm) {
            // The comments a person received in the round, with the justifications (never who wrote them).
            $this->add_base_fields("{$r}.userid");
            $this->add_action(new \core_reportbuilder\local\report\action(
                new \moodle_url('/mod/contribution/results.php', ['id' => $cm->id, 'roundid' => $roundid, 'do' => 'comments',
                    'userid' => ':userid']),
                new \pix_icon('t/message', ''),
                [],
                false,
                new lang_string('results_comments', 'mod_contribution')
            ));
        }
        $this->set_initial_sort_column('user:fullname', SORT_ASC);
        $this->set_default_no_results_notice(new lang_string('results_none', 'mod_contribution'));
        $this->set_downloadable(
            features::can_export_results($context, (int)$USER->id),
            get_string('results_download', 'mod_contribution', $this->contribution ? format_string($this->contribution->name) : '')
        );
    }

    /**
     * Whoever sees everyone's results.
     *
     * @return bool
     */
    protected function can_view(): bool {
        global $USER;
        $context = $this->get_context();
        return $context instanceof \context_module && features::can_see_all_results($context, (int)$USER->id);
    }
}
