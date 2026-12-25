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

namespace mod_contribution\local\results;

use mod_contribution\local\calculation\engine;
use mod_contribution\local\calculation\team_grades;
use mod_contribution\local\gradebook;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * "How your grade was worked out" (item 1): the student's own numbers in a chain of plain sentences, from the team's
 * grade to theirs: "Your team's grade: 24 of 30. Your team-mates' ratings put your contribution at 0.93 of an equal
 * share. 24 x 0.93 = 22.32. No penalties. Your grade: 22.32 of 30."
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class breakdown {
    /** @var string A step of the working: a value the grade is made from, or a total. */
    const STEP = 'step';
    /** @var string A penalty taken off, with its reason. */
    const PENALTY = 'penalty';
    /** @var string Something said on the way that takes nothing off: an excusal, an extension, the cap on penalties. */
    const NOTE = 'note';
    /** @var string The grade. */
    const FINAL = 'final';

    /** @var string[] The penalties for not taking part: each a line of its own, the amount in words. */
    const DEDUCTIONS = ['pen_late', 'pen_late_lead', 'pen_missed', 'pen_missed_lead', 'pen_quality', 'pen_qualitymissed',
        'pen_qualitymissed_lead', 'pen_dep_late', 'pen_dep_missed'];

    /** @var string[] What is said about penalties and takes nothing off. */
    const NOTES = ['pen_excused', 'pen_extended', 'pen_corelate', 'pen_capped', 'pen_capped_lead'];

    /** @var stdClass The activity. */
    protected $contribution;
    /** @var string[] The flags stored with the result. */
    protected $flags;
    /** @var stdClass[]|null The activity's rounds by id, once read. */
    protected $rounds;
    /** @var bool Whether the student's factor is not shown to them (local\results\shield). */
    protected $shielded;
    /** @var array The stored lines' values, by key (the first of each). */
    protected $values = [];
    /** @var stdClass[] The sentences so far. */
    protected $out = [];

    /**
     * Sets up the working of one result.
     *
     * @param stdClass $result The result.
     * @param stdClass $contribution The activity: its team grade source, its maximum, its rounds by name.
     * @param stdClass[]|null $rounds The activity's rounds by id, when the caller has them.
     * @param bool $shielded Whether the student's factor is not shown to them.
     */
    protected function __construct(stdClass $result, stdClass $contribution, ?array $rounds, bool $shielded) {
        $this->flags = explode(',', (string)($result->flags ?? ''));
        $this->contribution = $contribution;
        $this->rounds = $rounds;
        $this->shielded = $shielded;
    }

    /**
     * How a result was worked out, sentence by sentence.
     *
     * @param stdClass $result The result (its breakdown JSON).
     * @param stdClass $contribution The activity.
     * @param stdClass[]|null $rounds The activity's rounds by id, when the caller has them.
     * @param bool $shielded Whether the student's factor is not shown to them (local\results\shield): the sentences
     *     that hold it, or a number it can be read from at once, say so instead.
     * @return stdClass[] {key, kind (STEP, PENALTY, NOTE or FINAL), text}
     */
    public static function lines(
        stdClass $result,
        stdClass $contribution,
        ?array $rounds = null,
        bool $shielded = false
    ): array {
        $lines = [];
        foreach (json_decode((string)($result->breakdown ?? ''), true) ?: [] as $line) {
            $key = is_array($line) ? clean_param((string)($line['key'] ?? ''), PARAM_ALPHANUMEXT) : '';
            if ($key !== '') {
                $lines[] = [$key, $line['value'] ?? null];
            }
        }
        $chain = new self($result, $contribution, $rounds, $shielded);
        foreach ($lines as [$key, $value]) {
            $chain->values += [$key => $value];
        }
        foreach ($lines as [$key, $value]) {
            $chain->add($key, $value);
        }
        return $chain->out;
    }

    /**
     * A number as the sentences show it: up to two decimals, no needless zeros ("24", "22.3").
     *
     * @param float $value The number.
     * @param int $decimals The most decimals.
     * @return string
     */
    public static function number(float $value, int $decimals = 2): string {
        return format_float($value, $decimals, true, true);
    }

    /**
     * The multiplier of a product as it takes to be right: the fewest decimals, from two to five, with which the team's
     * grade times the number shown gives the grade shown.
     *
     * @param float $by What the team's grade is multiplied by.
     * @param float $team The team's grade.
     * @param float $gives The grade it gave.
     * @return string
     */
    public static function multiplier(float $by, float $team, float $gives): string {
        for ($decimals = 2; $decimals < 5; $decimals++) {
            if (abs(round($team * round($by, $decimals), 2) - round($gives, 2)) < 0.000001) {
                break;
            }
        }
        return format_float($by, $decimals);
    }

    /**
     * Adds a sentence.
     *
     * @param string $key The stored line it comes from.
     * @param string $kind STEP, PENALTY, NOTE or FINAL.
     * @param string $string Its string.
     * @param mixed $a The string's values.
     * @return void
     */
    protected function say(string $key, string $kind, string $string, $a = null): void {
        $this->out[] = (object)['key' => $key, 'kind' => $kind, 'text' => get_string($string, 'mod_contribution', $a)];
    }

    /**
     * Whether a stored line is there.
     *
     * @param string $key The line's key.
     * @return bool
     */
    protected function has(string $key): bool {
        return array_key_exists($key, $this->values);
    }

    /**
     * A grade of the activity in words: "24 of 30", or a percentage on a scale.
     *
     * @param float $grade The grade, out of the activity's internal maximum.
     * @return string
     */
    protected function grade(float $grade): string {
        return (int)($this->contribution->grade ?? 0) < 0 ? get_string('chain_percent', 'mod_contribution', self::number($grade))
            : get_string('chain_of', 'mod_contribution', (object)['grade' => self::number($grade),
                'max' => self::number(gradebook::internal_max($this->contribution))]);
    }

    /**
     * The sentences of one stored line, in the order the calculation wrote them.
     *
     * @param string $key The line's key.
     * @param mixed $value Its value.
     * @return void
     */
    protected function add(string $key, $value): void {
        if (in_array($key, self::DEDUCTIONS, true)) {
            $this->say($key, self::PENALTY, 'results_line_' . $key, $this->values_of($value));
            return;
        }
        if (in_array($key, self::NOTES, true)) {
            $this->say($key, self::NOTE, 'breakdown_' . $key, $this->values_of($value));
            return;
        }
        switch ($key) {
            case 'ratingsleftout':
            case 'ratersweighted':
                $this->say($key, self::NOTE, 'breakdown_' . $key, (int)$value);
                break;
            case 'teamgrade':
                if ($value !== null) {
                    $full = ($this->contribution->teamgradesource ?? '') === team_grades::FULL;
                    $this->say($key, self::STEP, $full ? 'chain_fullmarks' : 'chain_teamgrade', $this->grade((float)$value));
                }
                break;
            case 'teamgrade_missing':
            case 'formula_error':
            case 'nograde':
                $this->say($key, self::NOTE, 'chain_' . $key);
                break;
            case 'factor':
                $this->factor((float)$value);
                break;
            case 'contributionmark':
                $this->product($key, (float)$value, true);
                break;
            case 'reviewmark':
            case 'reviewmarkclass':
                $this->say($key, self::STEP, 'chain_' . $key, $this->values_of($value));
                break;
            case 'blend':
                $a = $this->values_of($value);
                $a->rest = self::number(100 - (float)($value['weight'] ?? 0));
                $this->say($key, self::STEP, $this->shielded ? 'chain_blend_toofew' : 'chain_blend', $a);
                break;
            case 'beforepenalties':
                if (!$this->has('blend')) {
                    $this->product($key, (float)$value, false);
                }
                break;
            case 'factorcap':
            case 'factorcapblend':
                $this->say($key, self::PENALTY, 'chain_factorcap', $this->values_of($value));
                break;
            case 'penalty':
                $before = $this->before_penalties();
                $this->say($key, self::STEP, 'chain_penalty' . ($this->shielded ? '_toofew' : ''), (object)[
                    'total' => self::number((float)$value), 'before' => self::number($before),
                    'after' => self::number($before * (1 - (float)$value / 100))]);
                break;
            case 'penaltyreview':
                $this->say($key, self::PENALTY, 'chain_penaltyreview', self::number((float)$value));
                break;
            case 'floor':
                $this->say($key, self::STEP, 'chain_floor', self::number((float)$value));
                break;
            case 'gradeset':
                $this->say($key, self::STEP, 'chain_gradeset', self::number((float)$value));
                break;
            case 'final':
                if (
                    !$this->has('gradeset') && !$this->has('penalty')
                        && !array_filter($this->out, fn($line) => $line->kind === self::PENALTY)
                ) {
                    $this->say('nopenalties', self::STEP, 'chain_nopenalties');
                }
                if ($this->has('formula') && !$this->has('penalty') && !$this->has('penaltyreview') && $this->deductions()) {
                    // The teacher's formula took the penalties off itself.
                    $this->say('penaltiesinformula', self::NOTE, 'chain_penalties_informula');
                }
                $this->say($key, self::FINAL, 'chain_final', $this->grade((float)$value));
        }
    }

    /**
     * Whether some penalty was taken off.
     *
     * @return bool
     */
    protected function deductions(): bool {
        return (bool)array_intersect_key($this->values, array_flip(self::DEDUCTIONS));
    }

    /**
     * The string that says what the ratings gave: the team-mates' ratings when only they count, the ratings received
     * otherwise.
     *
     * @return string
     */
    protected function ratings_string(): string {
        $this->rounds = $this->rounds ?? round_manager::get_rounds((int)$this->contribution->id);
        $types = [];
        foreach ($this->rounds as $round) {
            if (!empty($round->enabled) && !empty($round->countsforgrade)) {
                $types[(string)$round->roundtype] = true;
            }
        }
        return array_keys($types) === ['inteam'] ? 'chain_factor' : 'chain_factor_received';
    }

    /**
     * The contribution factor: what the ratings gave, a limit of the activity reached, the teacher's own factor, or
     * that it is not shown.
     *
     * @param float $factor The factor used.
     * @return void
     */
    protected function factor(float $factor): void {
        if ($this->has('factoradjusted')) {
            $this->say('factoradjusted', self::STEP, 'chain_factoradjusted', format_float($factor, 2));
        } else if ($this->shielded) {
            $this->say('factor', self::NOTE, 'breakdown_factor_toofew');
        } else if (in_array(engine::FLAG_NOROUND, $this->flags, true)) {
            $this->say('factor', self::STEP, 'chain_noround');
        } else if ($this->has('factorlimited')) {
            $raw = (float)$this->values['factorlimited'];
            $this->say('factorlimited', self::STEP, $this->ratings_string(), format_float($raw, 2));
            $this->say('factor', self::STEP, $raw > $factor ? 'chain_limited_high' : 'chain_limited_low', format_float($factor, 2));
        } else {
            $this->say('factor', self::STEP, $this->ratings_string(), format_float($factor, 2));
        }
        if ($this->has('share') && !$this->shielded) {
            $share = (float)$this->values['share'];
            $this->say('share', self::STEP, 'chain_share', (object)['share' => self::number($share),
                'rest' => self::number(100 - $share)]);
        }
    }

    /**
     * The team's grade times the factor, as the calculator gave it; for a teacher's own formula only what it gave.
     *
     * @param string $key The stored line: beforepenalties, or contributionmark when a review mark is blended in after
     *     it.
     * @param float $gives The grade it gave.
     * @param bool $mark Whether it is the contribution mark.
     * @return void
     */
    protected function product(string $key, float $gives, bool $mark): void {
        if ($this->shielded) {
            return;
        }
        if ($this->has('formula')) {
            $this->say($key, self::STEP, 'chain_formula' . ($mark ? '_mark' : ''), self::number($gives));
            return;
        }
        $team = (float)($this->values['teamgrade'] ?? 0);
        $share = (float)($this->values['share'] ?? 100) / 100;
        $by = 1 - $share + $share * (float)($this->values['factor'] ?? 1);
        $over = $team * $by > $gives + 0.00001;
        $a = (object)['team' => self::number($team), 'gives' => self::number($gives),
            'by' => $over ? format_float($by, 2) : self::multiplier($by, $team, $gives)];
        $this->say($key, self::STEP, ($over ? 'chain_product_over' : 'chain_product') . ($mark ? '_mark' : ''), $a);
    }

    /**
     * The grade the penalties are taken off: after a cap of the factor when there is one.
     *
     * @return float
     */
    protected function before_penalties(): float {
        foreach (['factorcapblend', 'factorcap'] as $key) {
            if ($this->has($key)) {
                return (float)$this->values[$key]['grade'];
            }
        }
        return (float)($this->values['beforepenalties'] ?? 0);
    }

    /**
     * The values of a structured line, ready for its string: rounds by their name now (plain text: the sentences are
     * text, which the page's template escapes, so "R&D" reads as typed), dates as dates, numbers without needless
     * zeros.
     *
     * @param array $values The stored values.
     * @return stdClass
     */
    protected function values_of(array $values): stdClass {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $out = new stdClass();
        foreach ($values as $field => $value) {
            if (in_array($field, ['round', 'earlier'], true)) {
                $out->$field = $this->round_name((int)$value);
            } else if ($field === 'rounds') {
                $out->$field = implode(', ', array_map(fn($id) => $this->round_name((int)$id), (array)$value));
            } else if (in_array($field, ['due', 'cutoff'], true)) {
                $out->$field = userdate((int)$value, $format);
            } else {
                $out->$field = is_numeric($value) ? self::number((float)$value) : (string)$value;
            }
        }
        return $out;
    }

    /**
     * A round's name now, as plain text; a round that was deleted is called that.
     *
     * @param int $roundid The round.
     * @return string
     */
    protected function round_name(int $roundid): string {
        $this->rounds = $this->rounds ?? round_manager::get_rounds((int)$this->contribution->id);
        $round = $this->rounds[$roundid] ?? null;
        return $round ? format_string($round->name, true, ['context' => round_manager::get_context($this->contribution),
            'escape' => false]) : get_string('breakdown_roundgone', 'mod_contribution');
    }
}
