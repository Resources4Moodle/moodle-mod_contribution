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
use core_reportbuilder\local\filters\number;
use core_reportbuilder\local\filters\select;
use core_reportbuilder\local\filters\text;
use core_reportbuilder\local\report\column;
use core_reportbuilder\local\report\filter;
use lang_string;
use stdClass;

/**
 * A result of a person, in one round or for the activity, for the Results table (Section 12.4, basic):
 * the team, the raters, the factor before and after the fallback or the limits, the team grade, the
 * grade before penalties, the grade, the fallback, the flags for review and the state.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class result extends base {
    /** @var array SQL aliases: result (the main table), team (joined {groups}). */
    protected $sql = [];

    /** @var context|null The activity's context, for team names. */
    protected $namecontext = null;

    /** @var stdClass|null The activity, for the grade's display. */
    protected $contribution = null;

    /** @var string[] The scale's items when the activity is graded on a scale. */
    protected $scaleitems = [];

    /**
     * The tables the entity reads.
     *
     * @return string[]
     */
    protected function get_default_tables(): array {
        return ['contribution_result', 'groups'];
    }

    /**
     * The entity's title.
     *
     * @return lang_string
     */
    protected function get_default_entity_title(): lang_string {
        return new lang_string('report_result', 'mod_contribution');
    }

    /**
     * Tells the entity where its fields are and what it shows.
     *
     * @param array $aliases result (the main table), team (joined {groups}).
     * @param context $context The activity's context.
     * @param stdClass $contribution The activity.
     * @return self
     */
    public function configure(array $aliases, context $context, stdClass $contribution): self {
        global $DB;
        $this->sql = $aliases;
        $this->namecontext = $context;
        $this->contribution = $contribution;
        if ((int)$contribution->grade < 0) {
            $scale = $DB->get_field('scale', 'scale', ['id' => -(int)$contribution->grade]);
            $this->scaleitems = $scale === false ? [] : array_map('trim', explode(',', (string)$scale));
        }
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
     * A number with two decimals, or a dash.
     *
     * @param mixed $value The value.
     * @return string
     */
    public static function number($value): string {
        return $value === null || $value === '' ? '-' : format_float((float)$value, 2);
    }

    /**
     * A grade as the activity shows it: points, a scale's item, or a percentage when there is no grade.
     *
     * @param mixed $value The grade, out of the activity's internal maximum.
     * @return string
     */
    public function grade($value): string {
        if ($value === null || $value === '') {
            return '-';
        }
        if ((int)$this->contribution->grade > 0) {
            return format_float((float)$value, 2);
        }
        if ($this->scaleitems) {
            $items = count($this->scaleitems);
            $item = (int)\mod_contribution\local\gradebook::to_gradebook($this->contribution, (float)$value, $items);
            return format_string($this->scaleitems[$item - 1] ?? '');
        }
        return get_string('percents', 'moodle', format_float((float)$value, 2));
    }

    /**
     * Flags in words.
     *
     * @param string|null $flags Comma-separated codes.
     * @return string
     */
    public static function flags(?string $flags): string {
        $out = [];
        foreach (array_filter(explode(',', (string)$flags)) as $code) {
            $key = 'flag_' . clean_param($code, PARAM_ALPHANUMEXT);
            $out[] = get_string_manager()->string_exists($key, 'mod_contribution') ? get_string($key, 'mod_contribution')
                : s($code);
        }
        return implode('; ', $out);
    }

    /**
     * The columns.
     *
     * @return column[]
     */
    protected function get_all_columns(): array {
        $r = $this->sql['result'];
        $entity = $this->get_entity_name();
        $columns = [];
        $columns[] = (new column('team', new lang_string('results_team', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$this->sql['team']}.name", 'team')
            ->set_is_sortable(true)
            ->add_callback(fn($value) => $value === null || $value === '' ? get_string('noteam', 'mod_contribution')
                : format_string($value, true, ['context' => $this->namecontext]));
        $columns[] = (new column('raters', new lang_string('results_raters', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_INTEGER)
            ->add_field("{$r}.nraters", 'raters')
            ->set_is_sortable(true);
        $numbers = ['factor' => 'results_factor', 'rawscore' => 'results_rawscore', 'teamgrade' => 'results_teamgrade'];
        foreach ($numbers as $name => $title) {
            $columns[] = (new column($name, new lang_string($title, 'mod_contribution'), $entity))
                ->set_type(column::TYPE_FLOAT)
                ->add_field("{$r}.{$name}", $name)
                ->set_is_sortable(true)
                ->add_callback(fn($value) => self::number($value));
        }
        foreach (['rawgrade' => 'results_rawgrade', 'grade' => 'results_grade'] as $name => $title) {
            $columns[] = (new column($name, new lang_string($title, 'mod_contribution'), $entity))
                ->set_type(column::TYPE_FLOAT)
                ->add_field("{$r}.{$name}", $name)
                ->set_is_sortable(true)
                ->add_callback(fn($value) => $this->grade($value));
        }
        // The penalties for not taking part (Section 9.4, M5): the total taken off, in percent of the grade.
        $columns[] = (new column('penalty', new lang_string('results_penalty', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_FLOAT)
            ->add_field("{$r}.totalpenalty", 'penalty')
            ->set_is_sortable(true)
            ->add_callback(fn($value) => $value === null || (float)$value <= 0 ? '-'
                : get_string('results_penaltyvalue', 'mod_contribution', format_float((float)$value, 2)));
        $columns[] = (new column('fallback', new lang_string('results_fallback', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$r}.fallbackused", 'fallback')
            ->set_is_sortable(true)
            ->add_callback(fn($value) => $value ? get_string('fallback_' . clean_param($value, PARAM_ALPHA), 'mod_contribution')
                : '-');
        $columns[] = (new column('flags', new lang_string('results_flags', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$r}.flags", 'flags')
            ->add_callback(fn($value) => self::flags($value));
        $columns[] = (new column('state', new lang_string('results_state', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$r}.state", 'state')
            ->set_is_sortable(true)
            ->add_callback(fn($value) => get_string_manager()->string_exists('resultstate_' . $value, 'mod_contribution')
                ? get_string('resultstate_' . $value, 'mod_contribution') : s($value));
        // The flags that ask for a review (M4.1), in words, in the order the review page shows them.
        $columns[] = (new column('reviewflags', new lang_string('results_reviewflags', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$r}.flags", 'reviewflags')
            ->add_callback(fn($value) => self::flags(implode(',', \mod_contribution\local\review\flags::review_flags($value))));
        if (!empty($this->sql['overrides'])) {
            // The teachers' changes in effect, counted by the report's join (systemreports\review).
            $columns[] = (new column('overrides', new lang_string('results_overrides', 'mod_contribution'), $entity))
                ->set_type(column::TYPE_INTEGER)
                ->add_field("COALESCE({$this->sql['overrides']}.ocount, 0)", 'overrides')
                ->set_is_sortable(true);
        }
        return $columns;
    }

    /**
     * The filters.
     *
     * @return filter[]
     */
    protected function get_all_filters(): array {
        $r = $this->sql['result'];
        $entity = $this->get_entity_name();
        $filters = [];
        $filters[] = new filter(
            text::class,
            'team',
            new lang_string('results_team', 'mod_contribution'),
            $entity,
            "COALESCE({$this->sql['team']}.name, '')"
        );
        $filters[] = new filter(
            number::class,
            'factor',
            new lang_string('results_factor', 'mod_contribution'),
            $entity,
            "{$r}.factor"
        );
        $filters[] = new filter(
            number::class,
            'grade',
            new lang_string('results_grade', 'mod_contribution'),
            $entity,
            "{$r}.grade"
        );
        $filters[] = new filter(
            text::class,
            'flags',
            new lang_string('results_flags', 'mod_contribution'),
            $entity,
            "COALESCE({$r}.flags, '')"
        );
        $filters[] = (new filter(
            select::class,
            'state',
            new lang_string('results_state', 'mod_contribution'),
            $entity,
            "{$r}.state"
        ))
            ->set_options(array_combine(
                \mod_contribution\local\calculation\result_store::STATES,
                array_map(
                    fn($state) => get_string('resultstate_' . $state, 'mod_contribution'),
                    \mod_contribution\local\calculation\result_store::STATES
                )
            ));
        return $filters;
    }
}
