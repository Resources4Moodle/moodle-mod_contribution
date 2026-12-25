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

namespace mod_contribution\local\integrity;

use mod_contribution\local\calculation\engine;
use mod_contribution\local\review\itemised;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The findings on the cards of a round that hides its raters from the teachers too: whatever the checks find in the
 * ratings on a team is one flag, which says that there is something to ask about and not what.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class card_findings {
    /** @var string The "check" of the flag that stands for whatever was found in the ratings on a team. */
    const CARD = 'card';
    /** @var string[] The checks whose findings say nothing of a rating. */
    const PLAIN = ['timing', 'textsimilarity'];

    /**
     * The key of the flag a finding goes into.
     *
     * @param string $checktype The check.
     * @param int $groupid The team the flag is filed under.
     * @param array $details The finding's details.
     * @return string
     */
    public static function key(string $checktype, int $groupid, array $details): string {
        if ($checktype === self::CARD) {
            return (string)$details['key'];
        }
        if (in_array($checktype, self::PLAIN, true)) {
            $raters = $details['raters'] ?? [];
            return (string)($details['key'] ?? check_base::finding($checktype, $groupid, ['raters' => $raters]));
        }
        $ofteam = $checktype === 'flatshares' && !isset($details['rater']);
        $card = ['card' => (int)($details['card'] ?? 0) ?: $groupid];
        return check_base::finding($ofteam ? $checktype : self::CARD, $groupid, $card);
    }

    /**
     * The findings a flag stands for: itself, or each that went into it.
     *
     * @param string $checktype The flag's check.
     * @param array $details The flag's details.
     * @return stdClass[] Items {checktype, details}.
     */
    public static function each(string $checktype, array $details): array {
        if ($checktype !== self::CARD) {
            return [(object)['checktype' => $checktype, 'details' => $details]];
        }
        return array_map(
            fn($one) => (object)['checktype' => (string)$one['checktype'], 'details' => (array)$one['details']],
            $details['each'] ?? []
        );
    }

    /**
     * One flag for whatever was found in the ratings on a team, and the others as they are.
     *
     * @param stdClass[] $found The flags a run found {checktype, severity, subjects, groupid, details (array), key}.
     * @return stdClass[] In the order of their keys: that they were found in is the raters' order.
     */
    public static function merge(array $found): array {
        $bykey = [];
        foreach ($found as $flag) {
            $bykey[self::key($flag->checktype, (int)$flag->groupid, $flag->details)][] = $flag;
        }
        ksort($bykey, SORT_STRING);
        $out = [];
        foreach ($bykey as $key => $flags) {
            $flag = clone $flags[0];
            $flag->key = $key;
            $flag->details = ['key' => $key] + $flag->details;
            if (str_starts_with($key, self::CARD . '|')) {
                $subjects = array_values(array_unique(array_merge(...array_map(fn($one) => $one->subjects, $flags))));
                sort($subjects);
                $flag->subjects = $subjects;
                $flag->checktype = self::CARD;
                $each = array_merge(...array_map(fn($one) => $one->checktype === self::CARD ? $one->details['each']
                    : [['checktype' => $one->checktype, 'severity' => $one->severity, 'subjects' => $one->subjects,
                    'details' => $one->details]], $flags));
                $flag->severity = self::severity($each);
                $flag->details = ['key' => $key, 'card' => (int)($flags[0]->details['card'] ?? 0) ?: (int)$flag->groupid,
                    'each' => $each];
            }
            $out[] = $flag;
        }
        return $out;
    }

    /**
     * A flag's details with other people in the findings it stands for: people whose data are deleted taken out, or
     * those of a backup as they are called where it is restored.
     *
     * @param array $details The flag's details.
     * @param callable $people Whom a finding is about: fn(int[]): int[].
     * @param callable $values A finding's own details: fn(array): array.
     * @return array The details; as they are for a flag of one finding.
     */
    public static function map_each(array $details, callable $people, callable $values): array {
        if (!isset($details['each']) || !is_array($details['each'])) {
            return $details;
        }
        $each = [];
        foreach ($details['each'] as $one) {
            $one['subjects'] = $people($one['subjects'] ?? []);
            $one['details'] = $values($one['details'] ?? []);
            if ($one['subjects']) {
                $each[] = $one;
            }
        }
        $details['each'] = $each;
        return $details;
    }

    /**
     * How a flag that stands for some findings is filed: a warning, or a note when all of them are notes.
     *
     * @param array $each The findings {checktype, severity, subjects, details}.
     * @return string
     */
    protected static function severity(array $each): string {
        return array_diff(array_column($each, 'severity'), [check_base::INFO]) ? check_base::WARN : check_base::INFO;
    }

    /**
     * What a flag found again still asks for: the findings no teacher has decided.
     *
     * @param stdClass $flag A flag of merge().
     * @param stdClass[] $rows The flags stored with its key (status, details as stored).
     * @return stdClass|null The flag, or null when every finding was decided.
     */
    public static function undecided(stdClass $flag, array $rows): ?stdClass {
        $decided = [];
        foreach ($rows as $row) {
            if (in_array($row->status, runner::DECIDED, true)) {
                $details = json_decode((string)$row->details, true) ?: [];
                foreach (self::each($row->checktype, $details) as $one) {
                    $decided[(string)($one->details['key'] ?? '')] = true;
                }
            }
        }
        if ($flag->checktype !== self::CARD) {
            return $decided ? null : $flag;
        }
        $each = array_filter($flag->details['each'], fn($one) => !isset($decided[$one['details']['key']]));
        if (!$each) {
            return null;
        }
        $flag = clone $flag;
        $flag->details['each'] = array_values($each);
        $flag->severity = self::severity($each);
        return $flag;
    }

    /**
     * Whether a flag of such a round is one no page shows: one that stands for notes only.
     *
     * @param stdClass $flag The flag (checktype, severity).
     * @return bool
     */
    public static function is_silent(stdClass $flag): bool {
        return $flag->checktype === self::CARD && $flag->severity === check_base::INFO;
    }

    /**
     * Whether a flag is open and no teacher has done anything with it.
     *
     * @param stdClass $row The flag as stored (status, actions).
     * @return bool
     */
    public static function is_untouched(stdClass $row): bool {
        return $row->status === runner::OPEN && in_array(trim((string)$row->actions), ['', '[]'], true);
    }

    /**
     * The people rated whom a flag names: those a page may count as its students.
     *
     * @param array $details The flag's details.
     * @return int[]
     */
    public static function people(array $details): array {
        return array_map('intval', isset($details['person']) ? [$details['person']] : ($details['people'] ?? []));
    }

    /**
     * The flags of a round when one of them is not in this form yet.
     *
     * @param stdClass $round The round, hidden from the teachers too.
     * @return stdClass[] All its flags, details and subjects decoded; none when every one is in form.
     */
    protected static function untidy(stdClass $round): array {
        global $DB;
        $rows = $DB->get_records('contribution_flag', ['roundid' => $round->id], 'id');
        $untidy = false;
        foreach ($rows as $row) {
            $row->details = json_decode((string)$row->details, true) ?: [];
            $row->subjects = array_map('intval', json_decode((string)$row->subjects, true) ?: []);
            $untidy = $untidy || ($row->details['key'] ?? '') !== self::key($row->checktype, (int)$row->groupid, $row->details);
        }
        return $untidy ? $rows : [];
    }

    /**
     * Whether an activity has flags of a hidden round that were stored before release 1.0.5 and are not in this form.
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    public static function are_untidy(stdClass $contribution): bool {
        foreach (self::rounds($contribution) as $round) {
            if (self::untidy($round)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Brings the flags of an activity's hidden rounds into this form.
     *
     * @param stdClass $contribution The activity.
     * @return void
     */
    public static function tidy(stdClass $contribution): void {
        global $DB;
        foreach (self::rounds($contribution) as $round) {
            $rows = self::untidy($round);
            $untouched = array_filter($rows, [self::class, 'is_untouched']);
            $flags = self::merge($untouched);
            foreach (array_diff_key($rows, $untouched) as $row) {
                // One a teacher dismissed or wrote about was on their page: it stays there, a note or not.
                [$flag] = self::merge([$row]);
                $flag->severity = $flag->checktype === self::CARD ? check_base::WARN : $flag->severity;
                $flags[] = $flag;
            }
            foreach ($flags as $flag) {
                $DB->update_record('contribution_flag', (object)['id' => $flag->id, 'checktype' => $flag->checktype,
                    'severity' => $flag->severity, 'details' => json_encode($flag->details),
                    'subjects' => json_encode($flag->subjects)]);
                unset($rows[$flag->id]);
            }
            $DB->delete_records_list('contribution_flag', 'id', array_keys($rows));
        }
    }

    /**
     * An activity's finished rounds that hide their raters from the teachers too.
     *
     * @param stdClass $contribution The activity.
     * @return stdClass[]
     */
    protected static function rounds(stdClass $contribution): array {
        return array_filter(
            round_manager::get_rounds((int)$contribution->id),
            fn($round) => itemised::guards($round) && engine::finished($round)
        );
    }
}
