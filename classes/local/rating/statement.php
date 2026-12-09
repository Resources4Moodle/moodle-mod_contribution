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

namespace mod_contribution\local\rating;

use context_module;
use mod_contribution\event\statement_updated;
use mod_contribution\local\refused;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Contribution statements (Section 8.5): what each student says they did, shown beside their alias
 * to the people who rate them in cross-team rounds. One statement per person and activity (round 0);
 * its files are in the file area "statement" with the statement's id as item.
 *
 * A statement can be written while the activity has an enabled cross-team round and no cross-team
 * round has opened yet; from then on raters read it, so it no longer changes (docs/DECISIONS.md,
 * M3-10). It may hold at most the site's number of characters (2000 by default), and it may not hold
 * the author's first name, last name or username, since it is shown under an alias.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class statement {
    /** @var string The file area of statements. */
    const FILEAREA = 'statement';

    /** @var int The default longest statement, in characters (Section 8.5). */
    const MAXCHARS = 2000;

    /** @var int The most files in one statement. */
    const MAXFILES = 5;

    /**
     * The longest statement the site allows, in characters.
     *
     * @return int
     */
    public static function max_chars(): int {
        $value = (int)get_config('mod_contribution', 'statementmaxchars');
        return $value > 0 ? $value : self::MAXCHARS;
    }

    /**
     * The options of the statement editor and its files.
     *
     * @param context_module $context The activity's context.
     * @return array
     */
    public static function editor_options(context_module $context): array {
        return ['maxfiles' => self::MAXFILES, 'maxbytes' => 0, 'subdirs' => false, 'trusttext' => false,
            'context' => $context];
    }

    /**
     * A person's statement in an activity, if any.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @return stdClass|null
     */
    public static function get(stdClass $contribution, int $userid): ?stdClass {
        global $DB;
        return $DB->get_record('contribution_statement', ['contributionid' => $contribution->id, 'roundid' => 0,
            'userid' => $userid]) ?: null;
    }

    /**
     * Why statements cannot be written now, or null when they can: the activity has an enabled
     * cross-team round, and no cross-team round has opened.
     *
     * @param stdClass $contribution The activity.
     * @return string|null An error string identifier.
     */
    public static function refusal(stdClass $contribution): ?string {
        $crossteam = array_filter(
            round_manager::get_rounds((int)$contribution->id),
            fn($round) => $round->roundtype === 'crossteam' && !empty($round->enabled)
        );
        if (!$crossteam) {
            return 'err_statement_nocrossteam';
        }
        foreach ($crossteam as $round) {
            if (lifecycle::is_locked($round)) {
                return 'err_statement_closed';
            }
        }
        return null;
    }

    /**
     * Whether the activity uses statements at all: it has an enabled cross-team round.
     *
     * @param stdClass $contribution The activity.
     * @return bool
     */
    public static function in_use(stdClass $contribution): bool {
        return self::refusal($contribution) !== 'err_statement_nocrossteam';
    }

    /**
     * The author's names that a text contains: first name, last name and username, each as a whole
     * word, without regard to capitals.
     *
     * @param string $text The text (HTML or plain).
     * @param stdClass $user The author (firstname, lastname, username).
     * @return string[] The names found, as the author's record has them.
     */
    public static function names_found(string $text, stdClass $user): array {
        $plain = \core_text::strtolower(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $found = [];
        foreach (['firstname', 'lastname', 'username'] as $field) {
            $name = trim((string)($user->$field ?? ''));
            // Scripts written without spaces (Chinese, Japanese) have no word boundaries: any occurrence counts,
            // and one character is a whole name. Elsewhere a name is a whole word of two or more characters.
            $nospaces = (bool)preg_match('/^[\p{Han}\p{Hiragana}\p{Katakana}]+$/u', $name);
            if ($name === '' || (!$nospaces && \core_text::strlen($name) < 2)) {
                continue;
            }
            $quoted = preg_quote(\core_text::strtolower($name), '/');
            $pattern = $nospaces ? '/' . $quoted . '/u' : '/(?<![\p{L}\p{N}])' . $quoted . '(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $plain)) {
                $found[] = $name;
            }
        }
        return array_values(array_unique($found));
    }

    /**
     * Checks a statement before it is saved.
     *
     * @param string $text The text (HTML).
     * @param stdClass $user The author.
     * @return string|null What is wrong, or null.
     */
    public static function check(string $text, stdClass $user): ?string {
        $length = \core_text::strlen(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($length > self::max_chars()) {
            return get_string('err_statement_toolong', 'mod_contribution', (object)['max' => self::max_chars(),
                'length' => $length]);
        }
        if ($names = self::names_found($text, $user)) {
            return get_string('err_statement_name', 'mod_contribution', implode(', ', $names));
        }
        return null;
    }

    /**
     * Saves a person's statement, with the files of an editor's draft area.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $userid The author.
     * @param string $text The text.
     * @param int $format Its format.
     * @param int $draftitemid The editor's draft area, or 0 when there are no files to take.
     * @return stdClass The statement.
     * @throws refused When statements cannot be written now, or the text is too long or names the author.
     */
    public static function save(
        stdClass $contribution,
        context_module $context,
        int $userid,
        string $text,
        int $format = FORMAT_HTML,
        int $draftitemid = 0
    ): stdClass {
        global $DB;
        if ($reason = self::refusal($contribution)) {
            throw new refused($reason);
        }
        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        if ($problem = self::check($text, $user)) {
            throw new refused('err_statement_invalid', $problem);
        }
        $record = self::get($contribution, $userid);
        if ($record) {
            $record->text = $text;
            $record->textformat = $format;
            $record->timemodified = time();
            $DB->update_record('contribution_statement', $record);
        } else {
            $record = (object)['contributionid' => $contribution->id, 'roundid' => 0, 'userid' => $userid, 'text' => $text,
                'textformat' => $format, 'timemodified' => time()];
            $record->id = $DB->insert_record('contribution_statement', $record);
        }
        if ($draftitemid) {
            $record->text = file_save_draft_area_files(
                $draftitemid,
                $context->id,
                'mod_contribution',
                self::FILEAREA,
                $record->id,
                self::editor_options($context),
                $text
            );
            $DB->set_field('contribution_statement', 'text', $record->text, ['id' => $record->id]);
        }
        statement_updated::create_for($context, $record)->trigger();
        // The rule "write a contribution statement" is now met (Section 15.1).
        \mod_contribution\local\completion_rules::update_user($contribution, $userid);
        return $record;
    }

    /**
     * The statement form's data: the text and a draft area with the files.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param stdClass|null $statement The statement, if any.
     * @param int $cmid The course module.
     * @return stdClass
     */
    public static function form_data(stdClass $contribution, context_module $context, ?stdClass $statement, int $cmid): stdClass {
        $data = (object)['id' => $cmid, 'statement' => $statement->text ?? '',
            'statementformat' => $statement->textformat ?? FORMAT_HTML];
        return file_prepare_standard_editor(
            $data,
            'statement',
            self::editor_options($context),
            $context,
            'mod_contribution',
            self::FILEAREA,
            $statement->id ?? null
        );
    }

    /**
     * The statements of some people, ready to show on a rating page: formatted, with their files'
     * addresses made into links.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int[] $userids The people.
     * @return string[] userid => HTML, for those who wrote one.
     */
    public static function for_rating(stdClass $contribution, context_module $context, array $userids): array {
        global $DB;
        $out = [];
        if (!$userids) {
            return $out;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $userids), SQL_PARAMS_NAMED);
        $params += ['contributionid' => $contribution->id];
        $rows = $DB->get_records_select(
            'contribution_statement',
            "contributionid = :contributionid AND roundid = 0 AND userid $insql",
            $params
        );
        // A statement entered on its author's behalf and voided after their dispute is read by nobody (SPEC 21.10).
        $voided = \mod_contribution\local\onbehalf\entries::voided_statement_users($contribution);
        foreach ($rows as $row) {
            if (isset($voided[(int)$row->userid])) {
                continue;
            }
            if (trim(strip_tags((string)$row->text, '<img>')) === '' && !self::has_files($context, (int)$row->id)) {
                continue;
            }
            $text = file_rewrite_pluginfile_urls(
                (string)$row->text,
                'pluginfile.php',
                $context->id,
                'mod_contribution',
                self::FILEAREA,
                (int)$row->id
            );
            $out[(int)$row->userid] = format_text($text, (int)$row->textformat, ['context' => $context]);
        }
        return $out;
    }

    /**
     * Whether a statement has files.
     *
     * @param context_module $context The activity's context.
     * @param int $statementid The statement.
     * @return bool
     */
    public static function has_files(context_module $context, int $statementid): bool {
        return !get_file_storage()->is_area_empty($context->id, 'mod_contribution', self::FILEAREA, $statementid);
    }

    /**
     * Whether a user may read the files of a statement: its author, someone who rates the author in a
     * cross-team round that has opened, or someone who sees the activity's reports.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $statementid The statement.
     * @param int $userid The reader.
     * @return bool
     */
    public static function can_read(stdClass $contribution, context_module $context, int $statementid, int $userid): bool {
        global $DB;
        $statement = $DB->get_record('contribution_statement', ['id' => $statementid, 'contributionid' => $contribution->id]);
        if (!$statement) {
            return false;
        }
        if ((int)$statement->userid === $userid || has_capability('mod/contribution:viewreports', $context, $userid)) {
            return true;
        }
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {contribution_allocation} a
               JOIN {contribution_round} r ON r.id = a.roundid
              WHERE r.contributionid = :contributionid AND r.roundtype = 'crossteam'
                AND a.raterid = :raterid AND a.rateeid = :rateeid",
            ['contributionid' => $contribution->id, 'raterid' => $userid, 'rateeid' => $statement->userid]
        );
    }

    /**
     * Deletes the statements of some people in an activity, with their files (privacy, reset).
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int[]|null $userids The people, or null for everyone.
     * @return void
     */
    public static function delete(stdClass $contribution, context_module $context, ?array $userids = null): void {
        global $DB;
        $conditions = ['contributionid' => $contribution->id];
        $rows = $DB->get_records('contribution_statement', $conditions, '', 'id, userid');
        $fs = get_file_storage();
        foreach ($rows as $row) {
            if ($userids === null || in_array((int)$row->userid, array_map('intval', $userids), true)) {
                $fs->delete_area_files($context->id, 'mod_contribution', self::FILEAREA, $row->id);
                $DB->delete_records('contribution_statement', ['id' => $row->id]);
            }
        }
    }
}
