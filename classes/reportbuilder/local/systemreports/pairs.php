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
use lang_string;
use mod_contribution\reportbuilder\local\entities\pair;

/**
 * The Pairs table of the allocation page (owner's decision D21): one row per pair, who rates whom,
 * with a filter for each column, sorting, paging and download in Moodle's formats.
 *
 * Before the round opens the rows are the stored preview (local\round\preview_store); once open, the
 * frozen pairs with their aliases, who made them and the rater's submission. A viewer limited to their
 * own groups sees only the pairs in which the rater or the person rated is in one of their groups: the
 * rater's and the person rated's teams in the preview, their teams in the snapshot once open.
 *
 * Parameters: roundid. Context: the activity's.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pairs extends round_report {
    /**
     * Sets up the table: main table, entities, joins, the groups limit, columns and filters.
     *
     * @return void
     */
    protected function initialise(): void {
        global $USER;
        $this->load_round();
        $open = $this->is_open();
        $p = 'mcpair';
        $this->set_main_table($open ? 'contribution_allocation' : 'contribution_preview', $p);
        $roundid = $this->round ? (int)$this->round->id : 0;
        $this->add_base_condition_simple("{$p}.roundid", $roundid);

        // The teams of the rater and of the person rated: stored in the preview; once open, the snapshot's.
        if ($open) {
            $this->add_join("LEFT JOIN {contribution_snapshot} mcrs
                                    ON mcrs.roundid = {$p}.roundid AND mcrs.userid = {$p}.raterid AND mcrs.groupid > 0");
            $this->add_join("LEFT JOIN {contribution_snapshot} mces
                                    ON mces.roundid = {$p}.roundid AND mces.userid = {$p}.rateeid AND mces.groupid > 0");
            $raterteam = 'mcrs.groupid';
            $rateeteam = 'mces.groupid';
            $this->add_join("LEFT JOIN {contribution_submission} mcsub
                                    ON mcsub.roundid = {$p}.roundid AND mcsub.raterid = {$p}.raterid");
        } else {
            $raterteam = "{$p}.ratergroupid";
            $rateeteam = "{$p}.rateegroupid";
        }
        $this->add_join("LEFT JOIN {groups} mcrg ON mcrg.id = {$raterteam}");
        $this->add_join("LEFT JOIN {groups} mceg ON mceg.id = {$p}.rateegroupid");
        if ($this->allowed !== null) {
            $mine = self::id_list($this->allowed);
            $this->add_base_condition_sql("(COALESCE({$raterteam}, 0) IN {$mine} OR COALESCE({$rateeteam}, 0) IN {$mine})");
        }

        $entity = (new pair())->configure($open, ['pair' => $p, 'raterteam' => 'mcrg', 'rateeteam' => 'mceg',
            'submission' => 'mcsub'], $this->get_context());
        $this->add_entity($entity);
        foreach (['rater' => 'raterid', 'ratee' => 'rateeid'] as $name => $field) {
            $user = (new user())->set_entity_name($name);
            $alias = $user->get_table_alias('user');
            $this->add_entity($user
                ->add_joins($user->get_joins())
                ->add_join("JOIN {user} {$alias} ON {$alias}.id = {$p}.{$field}"));
        }

        $columns = ['rater:fullname', 'pair:raterteam', 'ratee:fullname', 'pair:rateeteam'];
        if ($open) {
            $columns = array_merge($columns, ['pair:alias', 'pair:teamalias']);
        }
        $columns = array_merge($columns, ['pair:kind', 'pair:source']);
        if ($open) {
            $columns[] = 'pair:state';
        }
        $this->add_columns_from_entities($columns);
        $this->get_column('rater:fullname')->set_title(new lang_string('pairs_rater', 'mod_contribution'));
        $this->get_column('ratee:fullname')->set_title(new lang_string('pairs_ratee', 'mod_contribution'));

        $filters = ['rater:fullname', 'pair:raterteam', 'ratee:fullname', 'pair:rateeteam', 'pair:kind'];
        if ($open) {
            $filters = array_merge($filters, ['pair:alias', 'pair:teamalias', 'pair:source', 'pair:state']);
        }
        $this->add_filters_from_entities($filters);
        $this->get_filter('rater:fullname')->set_header(new lang_string('pairs_rater', 'mod_contribution'));
        $this->get_filter('ratee:fullname')->set_header(new lang_string('pairs_ratee', 'mod_contribution'));

        $this->set_initial_sort_column('rater:fullname', SORT_ASC);
        $this->set_default_no_results_notice(new lang_string('pairs_none', 'mod_contribution'));
        $name = $this->round ? format_string($this->round->name, true, ['context' => $this->get_context()]) : '';
        // Downloads need mod/contribution:exportresults, as every other download (DECISIONS M5.1-14, audit item #14).
        $this->set_downloadable(
            // Outside an activity's page there is no activity to export from.
            $this->cm !== null && \mod_contribution\local\features::can_export_results($this->get_context(), (int)$USER->id),
            get_string('pairs_download', 'mod_contribution', $name)
        );
    }
}
