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

namespace mod_contribution\local\curriculum;

use mod_contribution\event\outcome_tags_updated;
use mod_contribution\local\refused;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Outcome tags of rounds and criteria (owner's decisions CS1 to CS7; docs/ARCHITECTURE-curriculumstore.md):
 * an item (a round, or a criterion of a round ranked per criterion) carries entries of the course's
 * curriculum, each with a share of the item's marks in percent; a criterion without tags of its own
 * takes its round's (CS1).
 *
 * A tag keeps its stable entry key ("framework:level:code"), the record revision it was made under and
 * the framework revision pinned to it, and a label (code and short title) shown when the curriculum
 * plugin is gone; so results and evidence never change because a curriculum did. A tag is "ok",
 * "changed" (moved to a newer revision where its key now has other wording: left out of the evidence until
 * a teacher confirms it by saving the item again) or "unresolved" (its key is not in the curriculum it was
 * moved or restored to: left out of the evidence). A tag whose revision is not the one the course follows
 * now is "outdated": still valid in its own revision, shown with "Move tags to the current curriculum".
 *
 * Tagging needs mod/contribution:managerounds (CS5). Once a round's results are released its tags lock:
 * changing them then needs a reason, logged with the event outcome_tags_updated (CS6).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tags {
    /** @var string Valid in the revision it was made under. */
    const OK = 'ok';
    /** @var string Moved to a revision where its key has other wording: to be confirmed. */
    const CHANGED = 'changed';
    /** @var string Its key is not in the curriculum it was moved or restored to. */
    const UNRESOLVED = 'unresolved';

    /** @var float The most an item's tags of one level may share, in percent (CS4). */
    const MAXSHARE = 100.0;

    /** @var term_source|null The source the tests set. */
    protected static $testsource = null;

    /**
     * The curriculum source: the Curriculum Store when installed, else none.
     *
     * @return term_source
     */
    public static function source(): term_source {
        if (self::$testsource) {
            return self::$testsource;
        }
        return class_exists(store_source::API) ? new store_source() : new no_source();
    }

    /**
     * Sets the source for a unit test (null: back to the real one).
     *
     * @param term_source|null $source The source.
     * @return void
     */
    public static function set_source_for_testing(?term_source $source): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            // @codeCoverageIgnoreStart
            // Refuses outside unit tests; PHPUnit cannot reach it.
            throw new \coding_exception('Only for unit tests');
            // @codeCoverageIgnoreEnd
        }
        self::$testsource = $source;
    }

    /**
     * The level of an entry key: "framework:level".
     *
     * @param string $entrykey The key.
     * @return string
     */
    public static function level_of(string $entrykey): string {
        $parts = explode(':', $entrykey);
        return count($parts) >= 2 ? $parts[0] . ':' . $parts[1] : $entrykey;
    }

    /**
     * The course's curriculum now: whether a plugin answers, the record revision the course follows and the
     * levels it offers.
     *
     * @param stdClass $contribution The activity.
     * @return stdClass {available, revision (stdClass or null), levels}
     */
    public static function curriculum(stdClass $contribution): stdClass {
        $source = self::source();
        $revision = $source->available() ? $source->course_revision((int)$contribution->course) : null;
        $levels = $revision ? $source->levels((int)$revision->revisionid, (int)$contribution->course) : [];
        return (object)['available' => $source->available(), 'revision' => $revision, 'levels' => $levels];
    }

    /**
     * The tags of an activity.
     *
     * @param int $contributionid The activity.
     * @return stdClass[] id => row, by round, criterion, level and key.
     */
    public static function for_activity(int $contributionid): array {
        global $DB;
        return $DB->get_records('contribution_tag', ['contributionid' => $contributionid], 'roundid, criterionid, entrykey, id');
    }

    /**
     * The tags of a round by item: criterionid (0 for the round) => entrykey => row.
     *
     * @param int $roundid The round.
     * @return array
     */
    public static function for_round(int $roundid): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records('contribution_tag', ['roundid' => $roundid], 'criterionid, entrykey, id') as $row) {
            $out[(int)$row->criterionid][(string)$row->entrykey] = $row;
        }
        return $out;
    }

    /**
     * The tags an item carries: its own, or, for a criterion without tags of its own, its round's (CS1). Each
     * row gets "inherited".
     *
     * @param array $roundtags From for_round().
     * @param int $criterionid The criterion, or 0 for the round.
     * @return stdClass[] entrykey => row
     */
    public static function effective(array $roundtags, int $criterionid): array {
        $own = $roundtags[$criterionid] ?? [];
        $inherited = $criterionid && !$own;
        $rows = $inherited ? ($roundtags[0] ?? []) : $own;
        $out = [];
        foreach ($rows as $key => $row) {
            $copy = clone $row;
            $copy->inherited = $inherited;
            $out[$key] = $copy;
        }
        return $out;
    }

    /**
     * Whether a tag is outdated: valid, but made under a revision other than the one the course follows now.
     *
     * @param stdClass $row The tag.
     * @param stdClass|null $revision The course's revision now (curriculum()->revision).
     * @return bool
     */
    public static function outdated(stdClass $row, ?stdClass $revision): bool {
        return $revision !== null && $row->status === self::OK && (int)$row->recordrevisionid !== (int)$revision->revisionid;
    }

    /**
     * Shares for chosen entries (CS4): given shares stay; within each level, entries without a share split
     * what is left of 100 equally (one tag alone gets 100).
     *
     * @param array $chosen entrykey => share (float) or null.
     * @return array entrykey => share
     */
    public static function shares(array $chosen): array {
        $bylevel = [];
        foreach ($chosen as $key => $share) {
            $bylevel[self::level_of((string)$key)][(string)$key] = $share === null || $share === '' ? null : (float)$share;
        }
        $out = [];
        foreach ($bylevel as $entries) {
            $given = array_sum(array_filter($entries, fn($s) => $s !== null));
            $blank = array_keys(array_filter($entries, fn($s) => $s === null));
            $each = $blank ? floor(max(0.0, self::MAXSHARE - $given) / count($blank) * 100) / 100 : 0.0;
            foreach ($entries as $key => $share) {
                $out[$key] = round($share === null ? $each : $share, 2);
            }
        }
        return $out;
    }

    /**
     * Checks shares: each above 0 and at most 100, and per level at most 100 in total (CS4).
     *
     * @param array $shares entrykey => share
     * @return string|null An error string identifier, or null.
     */
    public static function check_shares(array $shares): ?string {
        $totals = [];
        foreach ($shares as $key => $share) {
            if ($share <= 0 || $share > self::MAXSHARE) {
                return 'err_tags_share';
            }
            $level = self::level_of((string)$key);
            $totals[$level] = ($totals[$level] ?? 0.0) + $share;
        }
        foreach ($totals as $total) {
            if ($total > self::MAXSHARE + 0.005) {
                return 'err_tags_total';
            }
        }
        return null;
    }

    /**
     * Whether a round's tags are locked: its results are released (CS6).
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function locked(stdClass $round): bool {
        return $round->status === lifecycle::RELEASED;
    }

    /**
     * Saves the tags of one item: the chosen entries with their shares. Entries already on the item stay as
     * they are (an outdated tag keeps its revision); a new entry must be offered by the course's curriculum
     * now. A tag waiting for confirmation ("changed") is confirmed by saving it again. Once the round is
     * released, a reason is needed and logged (CS6).
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param int $criterionid The criterion, or 0 for the round.
     * @param array $chosen entrykey => share (float or null for an equal split).
     * @param string $reason Why, needed once the round is released.
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null; a limited caller is refused, since
     *     a round's tags act on every team's evidence (DECISIONS M5.1-04, audit item #33).
     * @return int How many tags the item has afterwards.
     * @throws refused When an entry is not offered, a share is out of range, the reason is missing, or the caller is
     *     limited to some groups.
     */
    public static function save_item(
        stdClass $contribution,
        stdClass $round,
        int $criterionid,
        array $chosen,
        string $reason,
        int $actorid,
        ?array $allowed = null
    ): int {
        global $DB;
        \mod_contribution\local\group_access::require_whole($allowed);
        if ($criterionid && !$DB->record_exists('contribution_criteria', ['id' => $criterionid, 'roundid' => $round->id])) {
            throw new refused('err_tags_criterion');
        }
        $locked = self::locked($round);
        $reason = $locked ? overrides::check_reason($reason) : trim($reason);
        $current = self::for_round((int)$round->id)[$criterionid] ?? [];
        $shares = self::shares($chosen);
        if ($error = self::check_shares($shares)) {
            throw new refused($error);
        }
        $offered = [];
        $new = array_diff_key($shares, $current);
        if ($new) {
            $curriculum = self::curriculum($contribution);
            if (!$curriculum->revision) {
                throw new refused($curriculum->available ? 'err_tags_norecord' : 'err_tags_nostore');
            }
            foreach ($curriculum->levels as $level) {
                foreach ($level->entries as $key => $entry) {
                    $offered[$key] = (object)['entry' => $entry, 'level' => $level];
                }
            }
            foreach (array_keys($new) as $key) {
                if (!isset($offered[$key])) {
                    throw new refused('err_tags_unknown', s($key));
                }
            }
        }
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        foreach ($current as $key => $row) {
            if (!array_key_exists($key, $shares)) {
                $DB->delete_records('contribution_tag', ['id' => $row->id]);
                continue;
            }
            $changes = [];
            if (abs((float)$row->share - $shares[$key]) > 0.0001) {
                $changes['share'] = $shares[$key];
            }
            if ($row->status === self::CHANGED) {
                $changes['status'] = self::OK;
            }
            if ($changes) {
                $DB->update_record('contribution_tag', (object)(['id' => $row->id, 'usermodified' => $actorid,
                    'timemodified' => $now] + $changes));
            }
        }
        foreach ($new as $key => $share) {
            $found = $offered[$key];
            $DB->insert_record('contribution_tag', (object)['contributionid' => $contribution->id, 'roundid' => $round->id,
                'criterionid' => $criterionid, 'entrykey' => $key, 'entrylevel' => self::level_of($key),
                'recordrevisionid' => (int)$curriculum->revision->revisionid, 'fwrevisionid' => (int)$found->level->fwrevisionid,
                'share' => $share, 'label' => self::label($found->entry), 'status' => self::OK, 'usermodified' => $actorid,
                'timecreated' => $now, 'timemodified' => $now]);
        }
        $transaction->allow_commit();
        outcome_tags_updated::create_from_round($round, round_manager::get_context($contribution), [
            'criterionid' => $criterionid, 'count' => count($shares), 'locked' => (int)$locked, 'reason' => $reason,
        ])->trigger();
        return count($shares);
    }

    /**
     * Shows a round's outcomes to students, or not (CS7: the round's "Show the outcomes to students").
     *
     * @param stdClass $round The round; its showoutcomes is updated.
     * @param bool $show Whether students see them.
     * @return void
     */
    public static function set_showoutcomes(stdClass $round, bool $show): void {
        global $DB;
        if ((int)!empty($round->showoutcomes) === (int)$show) {
            return;
        }
        $DB->update_record('contribution_round', (object)['id' => $round->id, 'showoutcomes' => (int)$show,
            'timemodified' => time()]);
        $round->showoutcomes = (int)$show;
    }

    /**
     * Moves the activity's outdated tags to the revision the course follows now ("Move tags to the current
     * curriculum"): a key found with the same wording is moved; found with other wording, moved and marked
     * "changed" (to be confirmed); not found, marked "unresolved". Never automatic.
     *
     * @param stdClass $contribution The activity.
     * @param string $reason Why, needed when a released round's tags move (CS6).
     * @param int $actorid Who.
     * @param int[]|null $allowed The caller's groups when limited to them, or null (refused, DECISIONS M5.1-04).
     * @return stdClass {moved, changed, unresolved}
     * @throws refused When the course follows no record, a released round's tags move without a reason, or the
     *     caller is limited to some groups.
     */
    public static function remap(stdClass $contribution, string $reason, int $actorid, ?array $allowed = null): stdClass {
        global $DB;
        \mod_contribution\local\group_access::require_whole($allowed);
        $curriculum = self::curriculum($contribution);
        if (!$curriculum->revision) {
            throw new refused($curriculum->available ? 'err_tags_norecord' : 'err_tags_nostore');
        }
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $outdated = array_filter(
            self::for_activity((int)$contribution->id),
            fn($row) => (int)$row->recordrevisionid !== (int)$curriculum->revision->revisionid
        );
        foreach ($outdated as $row) {
            if (isset($rounds[$row->roundid]) && self::locked($rounds[$row->roundid])) {
                $reason = overrides::check_reason($reason);
                break;
            }
        }
        $out = (object)['moved' => 0, 'changed' => 0, 'unresolved' => 0];
        $now = time();
        $touched = [];
        foreach ($outdated as $row) {
            $update = self::relocate($row, $curriculum);
            $update->id = $row->id;
            $update->usermodified = $actorid;
            $update->timemodified = $now;
            $DB->update_record('contribution_tag', $update);
            $out->{$update->status === self::OK ? 'moved' : $update->status}++;
            $touched[(int)$row->roundid] = true;
        }
        $context = round_manager::get_context($contribution);
        foreach (array_keys($touched) as $roundid) {
            if (isset($rounds[$roundid])) {
                outcome_tags_updated::create_from_round($rounds[$roundid], $context, ['criterionid' => 0,
                    'count' => count(array_filter($outdated, fn($r) => (int)$r->roundid === $roundid)),
                    'locked' => (int)self::locked($rounds[$roundid]), 'reason' => trim($reason)])->trigger();
            }
        }
        return $out;
    }

    /**
     * Where a tag lands in another curriculum: {recordrevisionid, fwrevisionid, label, status}.
     *
     * @param stdClass $row The tag.
     * @param stdClass $curriculum From curriculum(), with a revision.
     * @return stdClass The fields to update.
     */
    public static function relocate(stdClass $row, stdClass $curriculum): stdClass {
        foreach ($curriculum->levels as $level) {
            $entry = $level->entries[$row->entrykey] ?? null;
            if ($entry) {
                $label = self::label($entry);
                return (object)['recordrevisionid' => (int)$curriculum->revision->revisionid,
                    'fwrevisionid' => (int)$level->fwrevisionid, 'label' => $label,
                    'status' => $label === (string)$row->label ? self::OK : self::CHANGED];
            }
        }
        return (object)['recordrevisionid' => (int)$row->recordrevisionid, 'fwrevisionid' => (int)$row->fwrevisionid,
            'label' => (string)$row->label, 'status' => self::UNRESOLVED];
    }

    /**
     * A tag's label: the entry's code and short title.
     *
     * @param stdClass $entry The entry {code, title}.
     * @return string
     */
    public static function label(stdClass $entry): string {
        $title = trim((string)($entry->title ?? ''));
        return \core_text::substr((string)$entry->code . ($title !== '' ? ': ' . $title : ''), 0, 255);
    }

    /**
     * After a restore into another course (or site): every tag is moved to the curriculum the course follows,
     * by its key ("remap by code"), or marked unresolved when the course has none or lacks the key ("or flag").
     *
     * @param stdClass $contribution The restored activity.
     * @return stdClass {moved, changed, unresolved}
     */
    public static function after_restore(stdClass $contribution): stdClass {
        global $DB;
        $curriculum = self::curriculum($contribution);
        $out = (object)['moved' => 0, 'changed' => 0, 'unresolved' => 0];
        foreach (self::for_activity((int)$contribution->id) as $row) {
            if ($curriculum->revision) {
                $update = self::relocate($row, $curriculum);
            } else {
                // No curriculum to move to: kept as they were, flagged.
                $update = (object)['status' => self::UNRESOLVED];
            }
            $update->id = $row->id;
            $DB->update_record('contribution_tag', $update);
            $out->{$update->status === self::OK ? 'moved' : $update->status}++;
        }
        return $out;
    }

    /**
     * Copies a round's tags to its copy (round_manager::duplicate_round()): the round's own, and each
     * criterion's to the criterion in the same place of the copy.
     *
     * @param int $fromroundid The round copied.
     * @param stdClass $to The copy.
     * @return int How many tags were copied.
     */
    public static function copy_round(int $fromroundid, stdClass $to): int {
        global $DB;
        $sql = 'SELECT id FROM {contribution_criteria} WHERE roundid = ? ORDER BY sortorder, id';
        $from = array_values(array_map('intval', $DB->get_fieldset_sql($sql, [$fromroundid])));
        $into = array_values(array_map('intval', $DB->get_fieldset_sql($sql, [(int)$to->id])));
        $map = [0 => 0];
        foreach ($from as $index => $criterionid) {
            if (isset($into[$index])) {
                $map[$criterionid] = $into[$index];
            }
        }
        $count = 0;
        foreach ($DB->get_records('contribution_tag', ['roundid' => $fromroundid], 'id') as $row) {
            if (!isset($map[(int)$row->criterionid])) {
                continue;
            }
            unset($row->id);
            $row->roundid = (int)$to->id;
            $row->contributionid = (int)$to->contributionid;
            $row->criterionid = $map[(int)$row->criterionid];
            $DB->insert_record('contribution_tag', $row);
            $count++;
        }
        return $count;
    }

    /**
     * Deletes the tags of a round (round_manager::delete_round()), or of one criterion (delete_criterion()).
     *
     * @param int $roundid The round, or 0 with a criterion.
     * @param int $criterionid The criterion, or 0 for the whole round.
     * @return void
     */
    public static function delete(int $roundid, int $criterionid = 0): void {
        global $DB;
        if ($criterionid) {
            $DB->delete_records('contribution_tag', ['criterionid' => $criterionid]);
        } else {
            $DB->delete_records('contribution_tag', ['roundid' => $roundid]);
        }
    }

    /**
     * How many tags use some revisions of a record, and in how many activities (the store's record_usage hook).
     *
     * @param int[] $revisionids The record's revisions.
     * @return stdClass {tags, activities}
     */
    public static function usage(array $revisionids): stdClass {
        global $DB;
        $revisionids = array_values(array_unique(array_filter(array_map('intval', $revisionids))));
        if (!$revisionids) {
            return (object)['tags' => 0, 'activities' => 0];
        }
        [$in, $params] = $DB->get_in_or_equal($revisionids, SQL_PARAMS_NAMED);
        $row = $DB->get_record_sql(
            "SELECT COUNT(1) AS tags, COUNT(DISTINCT contributionid) AS activities
               FROM {contribution_tag}
              WHERE recordrevisionid $in",
            $params
        );
        return (object)['tags' => (int)$row->tags, 'activities' => (int)$row->activities];
    }

    /**
     * What students see of a round's outcomes when the round shows them (CS7): the labels of the round's
     * own tags and of each criterion's (own or the round's), valid ones only.
     *
     * @param stdClass $round The round.
     * @return array criterionid (0 for the round) => string[] labels; empty when the round does not show them.
     */
    public static function for_students(stdClass $round): array {
        global $DB;
        if (empty($round->showoutcomes)) {
            return [];
        }
        $roundtags = self::for_round((int)$round->id);
        $out = [];
        $criteria = array_keys($DB->get_records_menu(
            'contribution_criteria',
            ['roundid' => $round->id],
            'sortorder, id',
            'id, name'
        ));
        foreach (array_merge([0], array_map('intval', $criteria)) as $criterionid) {
            $labels = [];
            foreach (self::effective($roundtags, $criterionid) as $row) {
                if ($row->status === self::OK) {
                    $labels[] = (string)$row->label;
                }
            }
            if ($labels) {
                $out[$criterionid] = $labels;
            }
        }
        return $out;
    }
}
