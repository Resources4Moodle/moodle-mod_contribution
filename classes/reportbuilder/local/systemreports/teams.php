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

use lang_string;
use mod_contribution\reportbuilder\local\entities\team;

/**
 * The Teams table of the allocation page (owner's decision D21): one row per team of the round, with
 * its members, the pairs they give and receive, the fewest and most raters of a member, the teams it
 * rates and is rated by, the teams it rates both ways (D24), and its checks before opening or its
 * rating progress once open. Filters by team name, members, "rates a team both ways" and, before
 * opening, "has a check"; sorting, paging and download.
 *
 * The figures come from one derived table each, worked out from the stored preview before the round
 * opens and from the snapshot, the frozen pairs and the submissions after. A viewer limited to their
 * own groups sees only their teams.
 *
 * Parameters: roundid. Context: the activity's.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class teams extends round_report {
    /**
     * Sets up the table: the teams of the round, the derived tables, columns and filters.
     *
     * @return void
     */
    protected function initialise(): void {
        global $DB, $USER;
        $this->load_round();
        $open = $this->is_open();
        $r = $this->round ? (int)$this->round->id : 0;
        $g = 'mcteam';
        $this->set_main_table('groups', $g);

        // The edges of the round: rater team to the team of the person rated, with the pair's kind.
        if ($open) {
            $edges = "SELECT s.groupid AS a, al.rateegroupid AS b, al.optional
                        FROM {contribution_allocation} al
                        JOIN {contribution_snapshot} s ON s.roundid = al.roundid AND s.userid = al.raterid AND s.groupid > 0
                       WHERE al.roundid = {$r}";
            $teamsql = "SELECT groupid FROM {contribution_snapshot} WHERE roundid = {$r} AND groupid > 0";
            $members = "SELECT groupid, COUNT(1) AS members
                          FROM {contribution_snapshot}
                         WHERE roundid = {$r} AND groupid > 0 AND state IN ('active', 'latejoin')
                      GROUP BY groupid";
            $raters = "SELECT x.groupid, MIN(x.n) AS fewest, MAX(x.n) AS most
                         FROM (SELECT s.groupid, s.userid, COUNT(al.id) AS n
                                 FROM {contribution_snapshot} s
                            LEFT JOIN {contribution_allocation} al
                                      ON al.roundid = s.roundid AND al.rateeid = s.userid AND al.optional = 0
                                WHERE s.roundid = {$r} AND s.groupid > 0 AND s.isratee = 1
                                      AND s.state IN ('active', 'latejoin')
                             GROUP BY s.groupid, s.userid) x
                     GROUP BY x.groupid";
            $this->add_join("LEFT JOIN (SELECT s.groupid, COUNT(1) AS raters,
                                               SUM(CASE WHEN sub.status IN ('submitted', 'late') THEN 1 ELSE 0 END) AS done
                                          FROM {contribution_snapshot} s
                                     LEFT JOIN {contribution_submission} sub ON sub.roundid = s.roundid AND sub.raterid = s.userid
                                         WHERE s.roundid = {$r} AND s.groupid > 0 AND s.israter = 1 AND s.state = 'active'
                                      GROUP BY s.groupid) mcprog ON mcprog.groupid = {$g}.id");
        } else {
            $edges = "SELECT ratergroupid AS a, rateegroupid AS b, optional
                        FROM {contribution_preview}
                       WHERE roundid = {$r} AND ratergroupid > 0";
            $teamsql = "SELECT groupid FROM {contribution_preview_team} WHERE roundid = {$r} AND groupid > 0";
            $members = "SELECT groupid, members, warnings, checks
                          FROM {contribution_preview_team}
                         WHERE roundid = {$r} AND groupid > 0";
            $raters = "SELECT groupid, fewestraters AS fewest, mostraters AS most
                         FROM {contribution_preview_team}
                        WHERE roundid = {$r} AND groupid > 0";
        }
        $this->add_base_condition_sql("{$g}.id IN ({$teamsql})");
        if ($this->allowed !== null) {
            $this->add_base_condition_sql("{$g}.id IN " . self::id_list($this->allowed));
        }
        $this->add_join("LEFT JOIN ({$members}) mcmem ON mcmem.groupid = {$g}.id");
        $this->add_join("LEFT JOIN ({$raters}) mcrat ON mcrat.groupid = {$g}.id");
        $this->add_join("LEFT JOIN (SELECT e.a AS groupid, SUM(1 - e.optional) AS req, SUM(e.optional) AS opt
                                      FROM ({$edges}) e
                                  GROUP BY e.a) mcgiv ON mcgiv.groupid = {$g}.id");
        $this->add_join("LEFT JOIN (SELECT e.b AS groupid, SUM(1 - e.optional) AS req, SUM(e.optional) AS opt
                                      FROM ({$edges}) e
                                  GROUP BY e.b) mcrec ON mcrec.groupid = {$g}.id");
        // Distinct team to team links between different teams; a list joins the other team's name for its order.
        $links = "SELECT DISTINCT e.a, e.b FROM ({$edges}) e WHERE e.a <> e.b";
        $concat = $DB->sql_group_concat('l.other', ',', 'gn.name');
        $this->add_join("LEFT JOIN (SELECT l.team AS groupid, COUNT(1) AS n, {$concat} AS ids
                                      FROM (SELECT k.a AS team, k.b AS other FROM ({$links}) k) l
                                      JOIN {groups} gn ON gn.id = l.other
                                  GROUP BY l.team) mcrates ON mcrates.groupid = {$g}.id");
        $this->add_join("LEFT JOIN (SELECT l.team AS groupid, COUNT(1) AS n, {$concat} AS ids
                                      FROM (SELECT k.b AS team, k.a AS other FROM ({$links}) k) l
                                      JOIN {groups} gn ON gn.id = l.other
                                  GROUP BY l.team) mcratedby ON mcratedby.groupid = {$g}.id");
        // Links found both ways: a join of the distinct links with themselves rather than a test for each
        // link, so the database never works out the pairs again per link (Section 18.6).
        $this->add_join("LEFT JOIN (SELECT l.team AS groupid, COUNT(1) AS n, {$concat} AS ids
                                      FROM (SELECT k.a AS team, k.b AS other
                                              FROM ({$links}) k
                                              JOIN ({$links}) back ON back.a = k.b AND back.b = k.a) l
                                      JOIN {groups} gn ON gn.id = l.other
                                  GROUP BY l.team) mcmutual ON mcmutual.groupid = {$g}.id");

        $entity = (new team())->configure($open, ['group' => $g, 'members' => 'mcmem', 'raters' => 'mcrat',
            'given' => 'mcgiv', 'received' => 'mcrec', 'rates' => 'mcrates', 'ratedby' => 'mcratedby',
            'mutual' => 'mcmutual', 'progress' => 'mcprog'], $this->get_context(), (int)($this->contribution->course ?? 0));
        $this->add_entity($entity);

        $columns = ['team:name', 'team:members', 'team:given', 'team:givenoptional', 'team:received', 'team:fewest',
            'team:most', 'team:rates', 'team:ratedby', 'team:mutual', $open ? 'team:progress' : 'team:checks'];
        $this->add_columns_from_entities($columns);
        $filters = ['team:name', 'team:members', 'team:mutual'];
        if (!$open) {
            $filters[] = 'team:haswarning';
        }
        $this->add_filters_from_entities($filters);

        $this->set_initial_sort_column('team:name', SORT_ASC);
        $this->set_default_no_results_notice(new lang_string('teams_none', 'mod_contribution'));
        $name = $this->round ? format_string($this->round->name, true, ['context' => $this->get_context()]) : '';
        // Downloads need mod/contribution:exportresults, as every other download (DECISIONS M5.1-14, audit item #14).
        $this->set_downloadable(
            // Outside an activity's page there is no activity to export from.
            $this->cm !== null && \mod_contribution\local\features::can_export_results($this->get_context(), (int)$USER->id),
            get_string('teams_download', 'mod_contribution', $name)
        );
    }
}
