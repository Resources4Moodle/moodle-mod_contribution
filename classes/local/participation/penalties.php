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

namespace mod_contribution\local\participation;

use stdClass;

/**
 * Penalties for not taking part, built into the person's own grade (Section 9.4, decision D9). Every
 * value is a percentage of the contribution grade.
 *
 * In a round, for a rater:
 * - late: the late value per hour or per day started (rounded up), at most the late cap; a lead's value
 *   and cap are multiplied by the lead policy's factor (Section 9.6);
 * - missed: fixed points (as a percentage of the maximum), a percentage, or proportional to what is
 *   missing (the value times the share of the required people, per criterion, not rated in a draft); a
 *   lead's is multiplied by the lead policy's factor;
 * - quality: a failed quality check takes the partial penalty, or the missed penalty when the round
 *   treats it as missed;
 * - dependencies: the extra penalties of the round's dependencies on earlier rounds missed or late (6.4);
 * - excused: nothing at all.
 * The new kind of P12, "cap the factor at x", is a round setting: a person who missed the round (or, when
 * the round says so, was late) has their own combined factor capped, at most x (the lowest cap of the
 * rounds that apply); it is applied with the factor, not as a percentage.
 *
 * Over the rounds in the activity's grade the penalties add up, at most the total penalty cap (a lead's
 * cap is 1.5 times it). The calculator's finish() applies the total: grade = max(floor, grade before
 * penalties x (1 - total / 100)), never below 0. When Moodle's core grade penalties take the late part
 * (core_penalty::active()), the late penalty here is 0 and the line says the gradebook applies it.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class penalties {
    /** @var float A lead's cap: this many times the total penalty cap (Section 9.6). */
    const LEADCAP = 1.5;

    /**
     * A rater's penalties in one round.
     *
     * @param stdClass $round The round.
     * @param stdClass|null $info The rater's information (status::for_round()), or null when they do not rate in it.
     * @param float $max The maximum grade (fixed points become a percentage of it).
     * @param bool $corelate Whether Moodle's core grade penalties take the late part.
     * @return stdClass {status, late, missed, quality, dep, total, cap (float or null), lines}
     */
    public static function for_round(stdClass $round, ?stdClass $info, float $max, bool $corelate = false): stdClass {
        $out = (object)['status' => $info->status ?? status::NOTREQUIRED, 'late' => 0.0, 'missed' => 0.0,
            'quality' => 0.0, 'dep' => 0.0, 'total' => 0.0, 'cap' => null, 'lines' => []];
        if (!$info || $info->status === status::NOTREQUIRED) {
            return $out;
        }
        $id = (int)$round->id;
        if ($info->status === status::EXCUSED) {
            $out->lines[] = ['pen_excused', ['round' => $id]];
            return $out;
        }
        // The person's own dates of an override, earlier or later (SPEC 22.3 (b)); the line keeps its key "pen_extended",
        // which stored breakdowns already hold.
        if (!empty($info->dates->extended) || !empty($info->dates->overridden) || !empty($info->dates->granted)) {
            $out->lines[] = ['pen_extended', ['round' => $id, 'due' => (int)$info->dates->due,
                'cutoff' => (int)$info->dates->cutoff]];
        }
        $lead = !empty($info->islead) ? \mod_contribution\local\participation\policy::lead_policy($round->leadpolicy ?? null)
            : null;
        $missedlike = status::counts_as_missed($info->status, $round);
        $latelike = !$missedlike && (int)$info->lateminutes > 0
            && in_array($info->status, [status::LATE, status::LOWQUALITY], true);

        if ($latelike && ($round->latetype ?? 'none') !== 'none') {
            if ($corelate) {
                $out->lines[] = ['pen_corelate', ['round' => $id]];
            } else {
                $times = $lead ? max(0.0, (float)$lead['latemultiplier']) : 1.0;
                $out->late = self::late($round, (int)$info->lateminutes, $times);
                if ($out->late > 0) {
                    $out->lines[] = ['pen_late' . ($lead ? '_lead' : ''), ['round' => $id, 'value' => $out->late]];
                }
            }
        }
        if ($missedlike) {
            $times = $lead ? max(0.0, (float)$lead['missedmultiplier']) : 1.0;
            $share = $info->status === status::MISSED && (int)$info->items > 0
                ? max(0.0, ((int)$info->items - (int)$info->rated) / (int)$info->items) : 1.0;
            $out->missed = self::missed($round, $max, $share) * $times;
            if ($out->missed > 0) {
                $key = $info->status === status::LOWQUALITY ? 'pen_qualitymissed' : 'pen_missed';
                $out->lines[] = [$key . ($lead ? '_lead' : ''), ['round' => $id, 'value' => $out->missed]];
            }
        } else if ($info->status === status::LOWQUALITY && ($round->qualitymode ?? '') === 'partial') {
            $out->quality = max(0.0, (float)$round->qualitypenalty);
            if ($out->quality > 0) {
                $out->lines[] = ['pen_quality', ['round' => $id, 'value' => $out->quality]];
            }
        }
        foreach ($info->deppenalties ?? [] as $dep) {
            $out->dep += (float)$dep->value;
            $out->lines[] = ['pen_dep_' . $dep->kind, ['round' => $id, 'earlier' => (int)$dep->roundid,
                'value' => (float)$dep->value]];
        }
        $out->total = $out->late + $out->missed + $out->quality + $out->dep;
        $cap = (float)($round->capfactor ?? 0);
        if ($cap > 0 && ($missedlike || ($latelike && !empty($round->capfactorlate)))) {
            $out->cap = $cap;
        }
        return $out;
    }

    /**
     * The late penalty: the value per hour or day started, at most the cap, both multiplied for a lead.
     *
     * @param stdClass $round The round.
     * @param int $minutes Minutes late.
     * @param float $times The lead policy's multiplier, or 1.
     * @return float Percent.
     */
    public static function late(stdClass $round, int $minutes, float $times = 1.0): float {
        if ($minutes <= 0) {
            return 0.0;
        }
        $units = match ((string)$round->latetype) {
            'perhour' => (int)ceil($minutes / 60),
            'perday' => (int)ceil($minutes / 1440),
            default => 0,
        };
        $value = max(0.0, (float)$round->latevalue) * $times * $units;
        return min(max(0.0, (float)$round->latecap) * $times, $value);
    }

    /**
     * The missed penalty of a member (a lead's is multiplied by the caller).
     *
     * @param stdClass $round The round.
     * @param float $max The maximum grade.
     * @param float $share The share missing, 0 to 1 (proportional type only).
     * @return float Percent.
     */
    public static function missed(stdClass $round, float $max, float $share = 1.0): float {
        $value = max(0.0, (float)$round->missedvalue);
        return match ((string)$round->missedtype) {
            'fixedpts' => $max > 0 ? $value / $max * 100 : 0.0,
            'percent' => $value,
            'proportional' => $value * max(0.0, min(1.0, $share)),
            default => 0.0,
        };
    }

    /**
     * The penalties over the rounds in the grade: their sum, at most the total penalty cap (1.5 times it for
     * someone who led their team in one of the rounds), and the lowest factor cap that applies.
     *
     * @param stdClass[] $perround roundid => for_round()'s result.
     * @param stdClass $contribution The activity (totalpenaltycap).
     * @param bool $lead Whether the person led their team in one of the rounds.
     * @return stdClass {sum, cap, total, factorcap (float or null), capfrom (round ids), lines}
     */
    public static function total(array $perround, stdClass $contribution, bool $lead): stdClass {
        $sum = 0.0;
        $lines = [];
        $factorcap = null;
        $capfrom = [];
        foreach ($perround as $roundid => $pen) {
            $sum += (float)$pen->total;
            $lines = array_merge($lines, $pen->lines);
            if ($pen->cap !== null) {
                if ($factorcap === null || $pen->cap < $factorcap - 0.000005) {
                    $factorcap = (float)$pen->cap;
                    $capfrom = [(int)$roundid];
                } else if (abs($pen->cap - $factorcap) <= 0.000005) {
                    $capfrom[] = (int)$roundid;
                }
            }
        }
        $cap = max(0.0, (float)$contribution->totalpenaltycap) * ($lead ? self::LEADCAP : 1.0);
        $total = min($cap, $sum);
        if ($sum > $cap + 0.000005) {
            $lines[] = ['pen_capped' . ($lead ? '_lead' : ''), ['sum' => round($sum, 5), 'cap' => round($cap, 5)]];
        }
        return (object)['sum' => round($sum, 5), 'cap' => round($cap, 5), 'total' => round($total, 5),
            'factorcap' => $factorcap, 'capfrom' => $capfrom, 'lines' => $lines];
    }
}
