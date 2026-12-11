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

/**
 * What a rater sends besides values, marks and texts (SPEC 23.3 to 23.5): the evidence answers, the nominations, the
 * reasons for points that differ from the proposal, and the lines confirming a (nearly) equal split. The page, the web
 * service and the command line fill one; ranking_validator checks it and submission stores it.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class extras {
    /** @var array allocationid => [questionid => level (0 to 3)]. */
    public $answers = [];
    /** @var array kind (most, next) => the team-mate named, 0 for "I would rather not say". */
    public $nominations = [];
    /** @var array allocationid => why the points differ from the proposal. */
    public $reasons = [];
    /** @var array card key => the line confirming a (nearly) equal split. */
    public $flatreasons = [];

    /**
     * Sets the extras up.
     *
     * @param array $answers allocationid => [questionid => level].
     * @param array $nominations kind => user id (0 for "I would rather not say").
     * @param array $reasons allocationid => text.
     * @param array $flatreasons card key => text.
     */
    public function __construct(array $answers = [], array $nominations = [], array $reasons = [], array $flatreasons = []) {
        foreach ($answers as $allocationid => $levels) {
            foreach ((array)$levels as $questionid => $level) {
                if ($level !== '' && $level !== null) {
                    $this->answers[(int)$allocationid][(int)$questionid] = is_numeric($level) ? (int)$level : -1;
                }
            }
        }
        foreach ($nominations as $kind => $userid) {
            if ($userid !== '' && $userid !== null) {
                $this->nominations[(string)$kind] = (int)$userid;
            }
        }
        foreach ($reasons as $allocationid => $text) {
            if (trim((string)$text) !== '') {
                $this->reasons[(int)$allocationid] = trim((string)$text);
            }
        }
        foreach ($flatreasons as $key => $text) {
            if (trim((string)$text) !== '') {
                $this->flatreasons[(string)$key] = trim((string)$text);
            }
        }
    }
}
