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

namespace mod_contribution\reportbuilder\local\entities;

use context;
use core_reportbuilder\local\entities\base;
use core_reportbuilder\local\filters\boolean_select;
use core_reportbuilder\local\filters\number;
use core_reportbuilder\local\filters\text;
use core_reportbuilder\local\report\column;
use core_reportbuilder\local\report\filter;
use lang_string;
use stdClass;

/**
 * A team of a round, for the Teams table of the allocation page (owner's decision D21): its members,
 * the pairs its members give and receive, the fewest and most raters of a member, the teams it rates
 * and is rated by, the teams it rates both ways (D24), and its checks before opening or its rating
 * progress once open.
 *
 * The report joins one derived table per figure, worked out from the stored preview before the round
 * opens and from the snapshot and the frozen pairs after, under the aliases it gives to configure().
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class team extends base {
    /** @var int How many team names a list shows before "and N more". */
    const NAMES_SHOWN = 5;

    /** @var bool Whether the round has opened. */
    protected $open = false;

    /** @var array Aliases: group (the main table), members, given, received, raters, rates, ratedby, mutual, progress. */
    protected $sql = [];

    /** @var context|null The activity's context, for team names. */
    protected $namecontext = null;

    /** @var array Cache of team names by id, for the lists of teams. */
    protected $names = null;

    /** @var int The course, for the names of its groups. */
    protected $courseid = 0;

    /**
     * The tables the entity reads; the report joins the derived tables under the aliases it gives.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['groups'];
    }

    /**
     * The entity's title.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('report_team', 'mod_contribution');
    }

    /**
     * Tells the entity where its fields are.
     *
     * @param bool $open Whether the round has opened.
     * @param array $aliases The aliases of the joined tables (see $sql).
     * @param context $context The activity's context.
     * @param int $courseid The course.
     * @return self
     */
    public function configure(bool $open, array $aliases, context $context, int $courseid): self {
        $this->open = $open;
        $this->sql = $aliases;
        $this->namecontext = $context;
        $this->courseid = $courseid;
        return $this;
    }

    /**
     * Adds the columns and filters.
     *
     * @return base
     */
    public function initialise(): base {
        foreach ($this->get_all_columns() as $column) {
            $this->add_column($column);
        }
        foreach ($this->get_all_filters() as $filter) {
            $this->add_filter($filter);
        }
        return $this;
    }

    /**
     * A list of teams for display: how many, and the first names (the database gives their ids).
     *
     * @param int|null $count How many teams.
     * @param string|null $ids Their ids, comma-separated, in name order (the database may cut a long list).
     * @return string
     */
    public function team_list(?int $count, ?string $ids): string {
        global $DB;
        $count = (int)$count;
        if (!$count) {
            return get_string('teamlist_none', 'mod_contribution');
        }
        if ($this->names === null) {
            $this->names = $DB->get_records_menu('groups', ['courseid' => $this->courseid], '', 'id, name');
        }
        $names = [];
        foreach (array_slice(array_filter(explode(',', (string)$ids), 'is_numeric'), 0, self::NAMES_SHOWN) as $id) {
            if (isset($this->names[(int)$id])) {
                $names[] = format_string($this->names[(int)$id], true, ['context' => $this->namecontext]);
            }
        }
        $a = (object)['count' => $count, 'names' => implode(', ', $names), 'more' => $count - count($names)];
        return get_string($a->more > 0 ? 'teamlist_more' : 'teamlist', 'mod_contribution', $a);
    }

    /**
     * The check codes of a team as words.
     *
     * @param string|null $codes Comma-separated codes.
     * @return string
     */
    public static function check_labels(?string $codes): string {
        $out = [];
        foreach (array_filter(explode(',', (string)$codes)) as $code) {
            $code = clean_param($code, PARAM_ALPHANUMEXT);
            $key = 'checklabel_' . $code;
            $out[] = get_string_manager()->string_exists($key, 'mod_contribution') ? get_string($key, 'mod_contribution') : $code;
        }
        return $out ? implode(', ', $out) : get_string('teamlist_none', 'mod_contribution');
    }

    /**
     * A column counting something, 0 when the derived table has no row for the team.
     *
     * @param string $name The column's name.
     * @param string $title The title's string identifier.
     * @param string $sql The field.
     * @return column
     */
    protected function count_column(string $name, string $title, string $sql): column {
        return (new column($name, new lang_string($title, 'mod_contribution'), $this->get_entity_name()))
            ->set_type(column::TYPE_INTEGER)
            ->add_field("COALESCE({$sql}, 0)", $name)
            ->set_is_sortable(true);
    }

    /**
     * A column listing teams: the count, sortable, and the first names.
     *
     * @param string $name The column's name.
     * @param string $title The title's string identifier.
     * @param string $alias The derived table with n and ids.
     * @return column
     */
    protected function list_column(string $name, string $title, string $alias): column {
        return (new column($name, new lang_string($title, 'mod_contribution'), $this->get_entity_name()))
            ->set_type(column::TYPE_INTEGER)
            ->add_field("COALESCE({$alias}.n, 0)", $name)
            ->add_field("{$alias}.ids", $name . 'ids')
            ->set_is_sortable(true, [$name])
            ->add_callback(fn($value, stdClass $row) => $this->team_list((int)$value, $row->{$name . 'ids'} ?? null));
    }

    /**
     * The columns.
     *
     * @return column[]
     */
    protected function get_all_columns(): array {
        $entity = $this->get_entity_name();
        $s = $this->sql;
        $columns = [];
        $columns[] = (new column('name', new lang_string('teams_name', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$s['group']}.name", 'name')
            ->set_is_sortable(true)
            ->add_callback(fn($value) => format_string((string)$value, true, ['context' => $this->namecontext]));
        $columns[] = $this->count_column('members', 'teams_members', "{$s['members']}.members");
        $columns[] = $this->count_column('given', 'teams_given', "{$s['given']}.req");
        $columns[] = $this->count_column('givenoptional', 'teams_givenoptional', "{$s['given']}.opt");
        $columns[] = $this->count_column('received', 'teams_received', "{$s['received']}.req");
        $columns[] = $this->count_column('fewest', 'teams_fewest', "{$s['raters']}.fewest");
        $columns[] = $this->count_column('most', 'teams_most', "{$s['raters']}.most");
        $columns[] = $this->list_column('rates', 'teams_rates', $s['rates']);
        $columns[] = $this->list_column('ratedby', 'teams_ratedby', $s['ratedby']);
        $columns[] = $this->list_column('mutual', 'teams_mutual', $s['mutual']);
        if ($this->open) {
            $columns[] = (new column('progress', new lang_string('teams_progress', 'mod_contribution'), $entity))
                ->set_type(column::TYPE_INTEGER)
                ->add_field("COALESCE({$s['progress']}.done, 0)", 'progress')
                ->add_field("COALESCE({$s['progress']}.raters, 0)", 'progressraters')
                ->set_is_sortable(true, ['progress'])
                ->add_callback(fn($value, stdClass $row) => get_string(
                    'teams_progress_value',
                    'mod_contribution',
                    (object)['done' => (int)$value, 'raters' => (int)$row->progressraters]
                ));
        } else {
            $columns[] = (new column('checks', new lang_string('teams_checks', 'mod_contribution'), $entity))
                ->set_type(column::TYPE_INTEGER)
                ->add_field("COALESCE({$s['members']}.warnings, 0)", 'checks')
                ->add_field("{$s['members']}.checks", 'checkcodes')
                ->set_is_sortable(true, ['checks'])
                ->add_callback(fn($value, stdClass $row) => self::check_labels($row->checkcodes ?? null));
        }
        return $columns;
    }

    /**
     * The filters: team name, members, has a check (before opening), rates another team both ways.
     *
     * @return filter[]
     */
    protected function get_all_filters(): array {
        $entity = $this->get_entity_name();
        $s = $this->sql;
        $filters = [
            new filter(text::class, 'name', new lang_string('teams_name', 'mod_contribution'), $entity, "{$s['group']}.name"),
            new filter(
                number::class,
                'members',
                new lang_string('teams_members', 'mod_contribution'),
                $entity,
                "COALESCE({$s['members']}.members, 0)"
            ),
            new filter(
                boolean_select::class,
                'mutual',
                new lang_string('teams_hasmutual', 'mod_contribution'),
                $entity,
                "CASE WHEN COALESCE({$s['mutual']}.n, 0) > 0 THEN 1 ELSE 0 END"
            ),
        ];
        if (!$this->open) {
            $filters[] = new filter(
                boolean_select::class,
                'haswarning',
                new lang_string('teams_haswarning', 'mod_contribution'),
                $entity,
                "CASE WHEN COALESCE({$s['members']}.warnings, 0) > 0 THEN 1 ELSE 0 END"
            );
        }
        return $filters;
    }
}
