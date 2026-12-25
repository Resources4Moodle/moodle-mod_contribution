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
use mod_contribution\local\calculation\scores;
use mod_contribution\local\results\shield;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\round_manager;
use lang_string;
use stdClass;

/**
 * A result of a person, in one round or for the activity, for the Results table (basic): the team, the raters, the
 * factor before and after the fallback or the limits, the team grade, the grade before penalties, the grade, the
 * fallback, the flags for review and the state.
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

    /** @var stdClass[]|null The activity's rounds by id, once read. */
    protected $rounds = null;

    /** @var callable|null Why a number made from the ratings is not given (itemised:numbers()), once asked. */
    protected $waits = null;

    /** @var array|null What the activity's people are marked with because of their team, once read (marks()). */
    protected $marks = null;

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
     * The raters of a result: the ones who really rated, and those counted as having given equal shares beside them.
     *
     * @param stdClass $row The row's fields {raters, nreal, ratersround, ratersuser, ratersflags}.
     * @return string
     */
    protected function raters(stdClass $row): string {
        $real = $row->nreal === null ? null : (int)$row->nreal;
        $imputed = in_array(scores::FLAG_IMPUTED, explode(',', (string)$row->ratersflags), true);
        if ($real === null && $imputed && (int)$row->ratersround) {
            $round = round_manager::get_round((int)$this->contribution->id, (int)$row->ratersround);
            $real = shield::real_raters($this->contribution, $round, (object)['userid' => (int)$row->ratersuser]);
        }
        return shield::raters_text((int)$row->raters, $real);
    }

    /**
     * A person's factor from the ratings alone in a round: in a round hidden from the teachers too, where the round's
     * fallback took its place, it waits until the round has closed for everyone and two of the person's raters are in
     * (itemised:numbers()); where it is the result it is given, as the factor beside it is.
     *
     * @param stdClass $row The row's fields {rawscore, rawscoreround, rawscoreuser, rawscorefallback}.
     * @return string
     */
    protected function rawscore(stdClass $row): string {
        $rounds = $this->rounds = $this->rounds ?? round_manager::get_rounds((int)$this->contribution->id);
        $this->waits = $this->waits ?? itemised::numbers($rounds);
        $why = $row->rawscore === null ? null
            : ($this->waits)((int)$row->rawscoreround, (int)$row->rawscoreuser, $row->rawscorefallback);
        return $why ?? self::number($row->rawscore);
    }

    /**
     * What the activity's people are marked with because of their team, read once for a page.
     *
     * @return array userid => string[]
     */
    protected function marks(): array {
        $this->marks = $this->marks ?? \mod_contribution\local\review\team_marks::for_activity($this->contribution);
        return $this->marks;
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
            ->add_field("{$r}.nreal", 'nreal')
            ->add_field("{$r}.roundid", 'ratersround')
            ->add_field("{$r}.userid", 'ratersuser')
            ->add_field("{$r}.flags", 'ratersflags')
            ->set_is_sortable(true, ["{$r}.nraters"])
            ->add_callback(fn($value, stdClass $row) => $this->raters($row));
        $numbers = ['factor' => 'results_factor', 'rawscore' => 'results_rawscore', 'teamgrade' => 'results_teamgrade'];
        foreach ($numbers as $name => $title) {
            $columns[] = (new column($name, new lang_string($title, 'mod_contribution'), $entity))
                ->set_type(column::TYPE_FLOAT)
                ->add_field("{$r}.{$name}", $name)
                ->add_field("{$r}.roundid", $name . 'round')
                ->add_field("{$r}.userid", $name . 'user')
                ->add_field("{$r}.fallbackused", $name . 'fallback')
                ->set_is_sortable(true, ["{$r}.{$name}"])
                ->add_callback(fn($value, stdClass $row) => $name === 'rawscore' ? $this->rawscore($row) : self::number($value));
        }
        foreach (['rawgrade' => 'results_rawgrade', 'grade' => 'results_grade'] as $name => $title) {
            $columns[] = (new column($name, new lang_string($title, 'mod_contribution'), $entity))
                ->set_type(column::TYPE_FLOAT)
                ->add_field("{$r}.{$name}", $name)
                ->set_is_sortable(true)
                ->add_callback(fn($value) => $this->grade($value));
        }
        // The penalties for not taking part: the total taken off, in percent of the grade.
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
        // The flags that ask for a review, in words, in the order the review page shows them; and what the person's
        // team is marked with (a lead who gave everyone the same).
        $columns[] = (new column('reviewflags', new lang_string('results_reviewflags', 'mod_contribution'), $entity))
            ->set_type(column::TYPE_TEXT)
            ->add_field("{$r}.flags", 'reviewflags')
            ->add_field("{$r}.userid", 'reviewflagsuser')
            ->add_callback(function ($value, stdClass $row): string {
                $marks = $this->marks()[(int)$row->reviewflagsuser] ?? [];
                $flags = self::flags(implode(',', \mod_contribution\local\review\flags::review_flags($row->reviewflags)));
                return implode('; ', array_filter(array_merge($marks, [$flags])));
            });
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
