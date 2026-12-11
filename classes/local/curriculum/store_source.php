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

use stdClass;

/**
 * The terms of the Curriculum Store (tool_curriculumstore), read through its public, read-only api class only:
 * never its tables or its other classes. Every call is wrapped, so a failure of the store gives "no
 * terms" with a debugging message, never a broken page (docs/ARCHITECTURE-curriculumstore.md, 4.1).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class store_source implements term_source {
    /** @var string The store's public class. */
    const API = '\\tool_curriculumstore\\api';

    /** @var string The level of course outcomes, listed first (CS2). */
    const COURSE_OUTCOMES = 'course:co';

    /** @var int The longest title kept for an entry, in characters. */
    const TITLE_LENGTH = 80;

    /** @var string The class read: the store's api, or in a unit test a class that answers as it does. */
    protected $api;

    /**
     * The source.
     *
     * @param string $api The class to read; the store's api unless a unit test gives another.
     */
    public function __construct(string $api = self::API) {
        if ($api !== self::API && (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST)) {
            // @codeCoverageIgnoreStart
            // Refuses outside unit tests; PHPUnit cannot reach it.
            throw new \coding_exception('Only for unit tests');
            // @codeCoverageIgnoreEnd
        }
        $this->api = $api;
    }

    /**
     * Whether the store is installed and offers its api.
     *
     * @return bool
     */
    public function available(): bool {
        return class_exists($this->api);
    }

    /**
     * The record revision a course follows.
     *
     * @param int $courseid The course.
     * @return stdClass|null
     */
    public function course_revision(int $courseid): ?stdClass {
        if (!$this->available()) {
            return null;
        }
        try {
            $api = $this->api;
            $revision = $api::course_revision($courseid);
        } catch (\Throwable $e) {
            debugging('The Curriculum Store could not say which record a course follows: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
        if (!$revision) {
            return null;
        }
        return (object)['revisionid' => (int)$revision->revisionid, 'revisionno' => (int)$revision->revisionno,
            'recordid' => (int)$revision->recordid, 'name' => self::record_name($revision),
            'ispublished' => !empty($revision->ispublished), 'publishedrevisionid' => (int)($revision->publishedrevisionid ?? 0)];
    }

    /**
     * A record's name as the activity shows it, in the store's heading form: the course code, the version
     * code and the subject name, separated by spaces ("C360DEMO-54 1.0 Capstone project"). The api's identity
     * string with bars ("C360DEMO-54 | 1.0 | Capstone project") is the registry's list form; it is used only
     * when the fields are not given.
     *
     * @param stdClass $revision What the api gives for a record revision.
     * @return string
     */
    public static function record_name(stdClass $revision): string {
        $parts = [];
        foreach (['coursecode', 'versioncode', 'displayname'] as $field) {
            $value = trim((string)($revision->$field ?? ''));
            if ($value !== '') {
                $parts[] = $value;
            }
        }
        if ($parts) {
            return implode(' ', $parts);
        }
        return trim(preg_replace('/\s*\|\s*/', ' ', (string)($revision->identity ?? '')));
    }

    /**
     * The levels a record revision offers, course outcomes first.
     *
     * @param int $revisionid The record revision.
     * @param int $courseid The course that follows it.
     * @return stdClass[]
     */
    public function levels(int $revisionid, int $courseid): array {
        if (!$this->available() || !$revisionid) {
            return [];
        }
        $api = $this->api;
        $out = [];
        try {
            foreach ($api::record_frameworks($revisionid, $courseid) ?? [] as $shortname => $framework) {
                $fwrevisionid = (int)$framework->fwrevisionid;
                foreach ($api::levels((string)$shortname, $fwrevisionid) ?? [] as $key => $level) {
                    $record = $level->location === 'record';
                    $entries = $record ? $api::record_entries($revisionid, (string)$key)
                        : $api::entries((string)$key, false, $fwrevisionid);
                    $items = [];
                    foreach ($entries ?? [] as $entrykey => $entry) {
                        if (!empty($entry->retired)) {
                            continue;
                        }
                        $items[(string)$entrykey] = (object)['key' => (string)$entrykey, 'code' => (string)$entry->code,
                            'title' => self::title($entry)];
                    }
                    if (!$items) {
                        continue;
                    }
                    $out[(string)$key] = (object)['key' => (string)$key, 'name' => (string)$level->name,
                        'framework' => (string)$shortname, 'frameworkname' => (string)$framework->name,
                        'fwrevisionid' => $record ? 0 : $fwrevisionid, 'entries' => $items];
                }
            }
        } catch (\Throwable $e) {
            debugging('The Curriculum Store could not list the terms of a record: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
        return self::course_outcomes_first($out);
    }

    /**
     * An entry's short title: its short title, else its statement shortened.
     *
     * @param stdClass $entry The entry.
     * @return string
     */
    public static function title(stdClass $entry): string {
        $title = trim((string)($entry->shorttitle ?? ''));
        if ($title === '') {
            $title = trim(preg_replace('/\s+/', ' ', (string)($entry->statement ?? '')));
        }
        return shorten_text($title, self::TITLE_LENGTH);
    }

    /**
     * Levels with course outcomes first, the rest in the order given (CS2).
     *
     * @param stdClass[] $levels The levels by key.
     * @return stdClass[]
     */
    public static function course_outcomes_first(array $levels): array {
        if (isset($levels[self::COURSE_OUTCOMES])) {
            $levels = [self::COURSE_OUTCOMES => $levels[self::COURSE_OUTCOMES]] + $levels;
        }
        return $levels;
    }
}
