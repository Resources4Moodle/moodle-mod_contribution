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
use core_reportbuilder\local\filters\select;
use core_reportbuilder\local\filters\text;
use core_reportbuilder\local\report\column;
use core_reportbuilder\local\report\filter;
use lang_string;

/**
 * A pair of a round, for the Pairs table of the allocation page (owner's decision D21): the teams of
 * the rater and of the person rated, required or optional, and once the round is open the aliases, who
 * made the pair and the rater's submission.
 *
 * The same columns read the stored preview before the round opens (contribution_preview) and the frozen
 * pairs after (contribution_allocation), so the table looks and behaves the same in both states. The
 * report gives the SQL of each source through configure(); the names of the people come from core's
 * user entity.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pair extends base {
    /** @var string[] Submission states a pair's rater can be in, in order. */
    const STATES = ['notstarted', 'draft', 'submitted', 'late'];

    /** @var bool Whether the round has opened. */
    protected $open = false;

    /** @var array SQL of the fields: pair (main table alias), raterteam, rateeteam (group table aliases), submission. */
    protected $sql = [];

    /** @var context|null The activity's context, for team names. */
    protected $namecontext = null;

    /**
     * The tables the entity reads; the report joins them under the aliases it gives to configure().
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['contribution_preview', 'contribution_allocation', 'contribution_submission', 'groups'];
    }

    /**
     * The entity's title.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('report_pair', 'mod_contribution');
    }

    /**
     * Tells the entity where its fields are.
     *
     * @param bool $open Whether the round has opened (the frozen pairs) or not (the preview).
     * @param array $aliases pair (the main table), raterteam and rateeteam (joined {groups}), submission (joined
     *     {contribution_submission}, once open).
     * @param context $context The activity's context.
     * @return self
     */
    public function configure(bool $open, array $aliases, context $context): self {
        $this->open = $open;
        $this->sql = $aliases;
        $this->namecontext = $context;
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
     * A team's name for display, or "No team" for a rater from outside the teams.
     *
     * @param string|null $name The stored name.
     * @return string
     */
    public function team_name(?string $name): string {
        if ($name === null || $name === '') {
            return get_string('noteam', 'mod_contribution');
        }
        return format_string($name, true, ['context' => $this->namecontext]);
    }

    /**
     * A submission state in words.
     *
     * @param string $state notstarted, draft, submitted, late ...
     * @return string
     */
    public static function state_name(string $state): string {
        $key = 'submission_' . clean_param($state, PARAM_ALPHA);
        return get_string_manager()->string_exists($key, 'mod_contribution') ? get_string($key, 'mod_contribution') : s($state);
    }

    /**
     * The columns.
     *
     * @return column[]
     */
    protected function get_all_columns(): array {
        $p = $this->sql['pair'];
        $entity = $this->get_entity_name();
        $columns = [];
        foreach (['raterteam' => 'pairs_raterteam', 'rateeteam' => 'pairs_rateeteam'] as $name => $title) {
            $columns[] = (new column($name, new lang_string($title, 'mod_contribution'), $entity))
                ->set_type(column::TYPE_TEXT)
                ->add_field("{$this->sql[$name]}.name", $name)
                ->set_is_sortable(true)
                ->add_callback(fn($value) => $this->team_name($value));
        }
        $columns[] = (new column('kind', new lang_string('pairs_kind', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_INTEGER)
            ->add_field("{$p}.optional", 'kind')
            ->set_is_sortable(true)
            ->add_callback(fn($value) => get_string($value ? 'pairkind_optional' : 'pairkind_required', 'mod_contribution'));
        $columns[] = (new column('source', new lang_string('pairs_source', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field($this->open ? "{$p}.source" : "'generated'", 'source')
            ->set_is_sortable($this->open)
            ->add_callback(fn($value) => get_string(
                'pairsource_' . ($value === 'manual' ? 'manual' : 'generated'),
                'mod_contribution'
            ));
        if ($this->open) {
            foreach (['alias' => 'pairs_alias', 'teamalias' => 'pairs_teamalias'] as $name => $title) {
                $columns[] = (new column($name, new lang_string($title, 'mod_contribution'), $entity))
                    ->set_type(column::TYPE_TEXT)
                    ->add_field("{$p}.{$name}", $name)
                    ->set_is_sortable(true)
                    ->add_callback(fn($value) => s((string)$value));
            }
            $columns[] = (new column('state', new lang_string('pairs_state', 'mod_contribution'), $entity))
                ->set_type(column::TYPE_TEXT)
                ->add_field("COALESCE({$this->sql['submission']}.status, 'notstarted')", 'state')
                ->set_is_sortable(true)
                ->add_callback(fn($value) => self::state_name((string)$value));
        }
        return $columns;
    }

    /**
     * The filters: one for each column.
     *
     * @return filter[]
     */
    protected function get_all_filters(): array {
        $p = $this->sql['pair'];
        $entity = $this->get_entity_name();
        $filters = [];
        foreach (['raterteam' => 'pairs_raterteam', 'rateeteam' => 'pairs_rateeteam'] as $name => $title) {
            $filters[] = new filter(
                text::class,
                $name,
                new lang_string($title, 'mod_contribution'),
                $entity,
                "COALESCE({$this->sql[$name]}.name, '')"
            );
        }
        $filters[] = (new filter(
            select::class,
            'kind',
            new lang_string('pairs_kind', 'mod_contribution'),
            $entity,
            "{$p}.optional"
        ))
            ->set_options([
                0 => get_string('pairkind_required', 'mod_contribution'),
                1 => get_string('pairkind_optional', 'mod_contribution'),
            ]);
        if ($this->open) {
            $filters[] = (new filter(
                select::class,
                'source',
                new lang_string('pairs_source', 'mod_contribution'),
                $entity,
                "{$p}.source"
            ))
                ->set_options([
                    'generated' => get_string('pairsource_generated', 'mod_contribution'),
                    'manual' => get_string('pairsource_manual', 'mod_contribution'),
                ]);
            foreach (['alias' => 'pairs_alias', 'teamalias' => 'pairs_teamalias'] as $name => $title) {
                $filters[] = new filter(
                    text::class,
                    $name,
                    new lang_string($title, 'mod_contribution'),
                    $entity,
                    "{$p}.{$name}"
                );
            }
            $states = [];
            foreach (self::STATES as $state) {
                $states[$state] = get_string('submission_' . $state, 'mod_contribution');
            }
            $filters[] = (new filter(
                select::class,
                'state',
                new lang_string('pairs_state', 'mod_contribution'),
                $entity,
                "COALESCE({$this->sql['submission']}.status, 'notstarted')"
            ))
                ->set_options($states);
        }
        return $filters;
    }
}
