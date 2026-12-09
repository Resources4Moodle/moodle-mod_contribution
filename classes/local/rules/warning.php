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

namespace mod_contribution\local\rules;

/**
 * One finding of the allocation check (Section 7.4).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class warning {
    /** @var string Prevents opening the round. */
    const BLOCKING = 'blocking';
    /** @var string Worth fixing; does not prevent opening. */
    const WARNING = 'warning';
    /** @var string For information. */
    const INFO = 'info';

    /** @var string[] Levels, most serious first. */
    const LEVELS = [self::BLOCKING, self::WARNING, self::INFO];

    /** @var string The code, e.g. "noraters". */
    public $code;
    /** @var string blocking, warning or info. */
    public $level;
    /** @var int[] The users concerned. */
    public $userids;
    /** @var int[] The teams concerned. */
    public $groupids;
    /** @var mixed Extra values for the message ({$a}). */
    public $a;
    /** @var string The component whose string warning_<code> holds the message (a round type may add its own). */
    public $component;

    /**
     * Makes a finding.
     *
     * @param string $code The code; the message is the string warning_<code>.
     * @param string $level blocking, warning or info.
     * @param int[] $userids The users concerned.
     * @param int[] $groupids The teams concerned.
     * @param mixed $a Extra values for the message; by default the number of users or teams.
     * @param string $component The component of the message string.
     */
    public function __construct(
        string $code,
        string $level,
        array $userids = [],
        array $groupids = [],
        $a = null,
        string $component = 'mod_contribution'
    ) {
        $this->code = $code;
        $this->level = $level;
        $this->userids = array_values(array_map('intval', $userids));
        $this->groupids = array_values(array_map('intval', $groupids));
        $this->a = $a ?? max(count($this->userids), count($this->groupids));
        $this->component = $component;
    }

    /**
     * Whether this finding prevents opening.
     *
     * @return bool
     */
    public function is_blocking(): bool {
        return $this->level === self::BLOCKING;
    }

    /**
     * The message in plain words.
     *
     * @return string
     */
    public function get_message(): string {
        $manager = get_string_manager();
        // A code that can come at two levels may have a wording for each ("warning_mutual_blocking").
        $key = 'warning_' . $this->code;
        if ($manager->string_exists($key . '_' . $this->level, $this->component)) {
            $key .= '_' . $this->level;
        }
        // A count of one has its own wording ("1 team has ..."), where the language pack gives one.
        $count = is_object($this->a) ? ($this->a->count ?? null) : $this->a;
        if ((string)$count === '1' && $manager->string_exists($key . '_one', $this->component)) {
            $key .= '_one';
        }
        return get_string($key, $this->component, $this->a);
    }

    /**
     * Whether any finding in a list blocks.
     *
     * @param warning[] $warnings The findings.
     * @return bool
     */
    public static function any_blocking(array $warnings): bool {
        foreach ($warnings as $warning) {
            if ($warning->is_blocking()) {
                return true;
            }
        }
        return false;
    }
}
